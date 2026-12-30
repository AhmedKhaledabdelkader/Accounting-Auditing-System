<?php

namespace App\Services\Portal;

use App\Jobs\ReviewClientFile;
use App\Models\ClientArchive;
use App\Models\ClientFile;
use App\Models\ClientMessage;
use App\Models\Company;
use App\Models\DocumentRequest;
use App\Services\Statements\PriorPdf\Llm;
use App\Services\WorkingPapers\Papers;
use App\Support\Llm\ToolCall;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * A client sends one compressed file with everything in it; this unpacks it (ArchiveExtractor), the AI reads the files' names and
 * the folders they sit in and says which of the client's requests each answers (a «ميزان مراجعة 2025.xlsx» is the trial balance), and
 * every file is put in its request as if the client had uploaded it there. Files the names don't place go to a request of their own,
 * «unsorted», where the content review (DocumentReviewer: it reads the file itself) moves each to the request it answers when it can.
 * The AI only names the request; PHP files the document and keeps every count.
 */
final class ArchiveSorter
{
    /** The request that holds what could not be placed by its name. */
    public const UNSORTED = 'unsorted';

    // 2026-12-14: 40 names a call made the answer long and slow (a call timing out after 4 minutes, three tries): 15 answer fast.
    private const CHUNK = 15;

    private const MIN_BATCH = 5;

    public function __construct(private ArchiveExtractor $extractor, private Llm $llm) {}

    public function sort(ClientArchive $archive): void
    {
        $archive->update(['status' => ClientArchive::SORTING, 'error' => null]);
        $dir = storage_path('app/private/tmp-archives/'.Str::uuid());
        try {
            $company = Company::withoutGlobalScopes()->findOrFail($archive->company_id);
            $path = Storage::disk('local')->path($archive->path);
            ['files' => $files, 'skipped' => $skipped] = $this->extractor->extract($path, pathinfo($archive->original_name, PATHINFO_EXTENSION), $dir);
            if ($files === []) {
                throw new RuntimeException('empty');
            }
            $requests = DocumentRequest::withoutGlobalScopes()->where('company_id', $company->id)->where('year', $archive->year)
                ->where(fn ($q) => $q->whereNull('paper')->orWhere('paper', '<>', self::UNSORTED))->orderBy('position')->get(['id', 'title', 'section']);
            // How far it is, for the page's bar: the names read, then the files put in their requests.
            $say = fn (string $phase, int $done) => $archive->update(['summary' => ['progress' => ['phase' => $phase, 'done' => $done, 'total' => count($files)]]]);
            $say('reading', 0);
            $assigned = $this->assign($path, $files, $requests->mapWithKeys(fn ($r) => [$r->id => "{$r->title} ({$r->section})"])->all(), fn (int $done) => $say('reading', $done));
            // 2026-12-14 (Lwlwa: 164 of 226 left unsorted): a file the AI didn't place takes the request of its folder's placed files.
            $assigned = self::byFolder(array_column($files, 'path'), $assigned);
            $summary = $this->file($archive, $company, $files, $assigned, $skipped, fn (int $done) => $say('filing', $done));
            $archive->update(['status' => ClientArchive::DONE, 'summary' => $summary]);
        } catch (RuntimeException $e) {
            // Only the reasons the page has words for; anything else is the AI being unavailable, never a raw message on the page.
            $known = ['unreadable', 'encrypted', 'no_tool', 'too_big', 'too_many_files', 'empty'];
            $archive->update(['status' => ClientArchive::FAILED, 'error' => in_array($e->getMessage(), $known, true) ? $e->getMessage() : 'ai_unavailable']);
        } catch (\Throwable $e) {
            report($e);
            $archive->update(['status' => ClientArchive::FAILED, 'error' => 'ai_unavailable']);
        } finally {
            File::deleteDirectory($dir);
        }
    }

    /**
     * Which request each file answers, from its name and folders: the AI names an id of the client's requests, never invents one;
     * a file it is not sure of is left unplaced.
     *
     * @param list<array{path: string}> $files
     * @param array<int, string> $catalogue id → «title (section)»
     * @return array<int, ?int> file index → request id
     */
    public function assign(string $archivePath, array $files, array $catalogue, ?\Closure $progress = null): array
    {
        $list = implode("\n", array_map(fn ($id, $t) => "[{$id}] {$t}", array_keys($catalogue), $catalogue));
        $out = array_fill_keys(array_keys($files), null);
        $done = 0;
        foreach (array_chunk(array_keys($files), self::CHUNK) as $indexes) {
            foreach ($this->assignChunk($archivePath, $files, $indexes, $list, $catalogue) as $i => $id) {
                $out[$i] = $id;
            }
            $done += count($indexes);
            $progress !== null && $progress($done);
        }

        return $out;
    }

    /**
     * One batch of files. The answer can be cut off (the model's limit, its reasoning crowding out the list) or come back empty: the
     * batch is then split in two and each half asked again, down to a few files; what still cannot be answered is left unplaced (it goes to
     * the unsorted request for the accountant), never failing the whole archive. A provider failure (key, credit) still stops it.
     *
     * @return array<int, ?int> file index → request id
     */
    private function assignChunk(string $archivePath, array $files, array $indexes, string $list, array $catalogue): array
    {
        $out = array_fill_keys($indexes, null);
        $lines = implode("\n", array_map(fn ($i) => "[{$i}] {$files[$i]['path']} ({$files[$i]['ext']}, ".round($files[$i]['size'] / 1024).' KB)', $indexes));
        $page = crc32(implode(',', $indexes));   // each batch (and each half of a split one) is kept under its own key
        try {
            $answer = $this->llm->ask($archivePath, 'archive-names-v2', $page, crc32($list) % 997, fn () => new ToolCall([['text' => self::RULES."\n\nThe client's requests:\n{$list}"]], self::TOOL,
                "The files in the archive:\n{$lines}", 12000));
        } catch (RuntimeException $e) {
            if (count($indexes) <= self::MIN_BATCH) {
                return $out;
            }
            $half = intdiv(count($indexes), 2);

            return $this->assignChunk($archivePath, $files, array_slice($indexes, 0, $half), $list, $catalogue)
                + $this->assignChunk($archivePath, $files, array_slice($indexes, $half), $list, $catalogue);
        }
        foreach ((array) ($answer->input['assignments'] ?? []) as $a) {
            $i = (int) ($a['index'] ?? -1);
            if (array_key_exists($i, $out)) {
                $id = isset($a['request_id']) ? (int) $a['request_id'] : null;
                $out[$i] = $id !== null && isset($catalogue[$id]) && ($a['confident'] ?? false) === true ? $id : null;
            }
        }

        return $out;
    }

    /**
     * A file left unplaced goes where the other files of its folder went: from its own folder up, the first folder holding placed
     * files gives its request when most of them (60%) went to one request; a folder whose files went everywhere (the archive's root,
     * «الدفعة الأولى») gives none, and the file stays for the accountant. Folders are what the client sorted by: «02 النقدية لدى
     * البنوك/بنك الراجحي/05 2025/454000010006086280324.xls» is a bank statement although its name says nothing.
     *
     * @param array<int, string> $paths file index → its path in the archive
     * @param array<int, ?int> $assigned file index → request id (null: unplaced)
     * @return array<int, ?int>
     */
    public static function byFolder(array $paths, array $assigned): array
    {
        $dirs = array_map(fn ($p) => array_values(array_filter(explode('/', str_replace('\\', '/', dirname(str_replace('\\', '/', $p)))), fn ($d) => $d !== '' && $d !== '.')), $paths);
        // The folders every file sits in (the archive's own wrapper folder) say nothing: never vote from them.
        $common = 0;
        $first = $dirs[array_key_first($dirs)] ?? [];
        while ($common < count($first) && array_reduce($dirs, fn ($ok, $d) => $ok && ($d[$common] ?? null) === $first[$common], true)) {
            $common++;
        }
        $out = $assigned;
        foreach ($paths as $i => $p) {
            if (($assigned[$i] ?? null) !== null) {
                continue;
            }
            for ($depth = count($dirs[$i]); $depth > $common; $depth--) {
                $prefix = array_slice($dirs[$i], 0, $depth);
                $votes = [];
                foreach ($paths as $j => $q) {
                    if (($assigned[$j] ?? null) !== null && array_slice($dirs[$j], 0, $depth) === $prefix) {
                        $votes[$assigned[$j]] = ($votes[$assigned[$j]] ?? 0) + 1;
                    }
                }
                if ($votes === []) {
                    continue;
                }
                arsort($votes);
                $top = array_key_first($votes);
                if ($votes[$top] / array_sum($votes) >= 0.8) {
                    $out[$i] = (int) $top;
                }
                break;   // a mixed folder: going higher only mixes more
            }
        }

        return $out;
    }

    /**
     * Sorts again what an archive left in the unsorted request (`php artisan archives:resort {id}`): the names asked again with the
     * folder rules, then the folders' votes; each file placed is moved, said in the chats, and the archive's summary updated.
     *
     * @return array{asked: int, moved: int, left: int}
     */
    public function resort(ClientArchive $archive): array
    {
        $company = Company::withoutGlobalScopes()->findOrFail($archive->company_id);
        $s = (array) ($archive->summary ?? []);
        $unsortedPaths = array_values((array) ($s['unsorted_files'] ?? []));
        $holder = DocumentRequest::withoutGlobalScopes()->where('company_id', $company->id)->where('year', $archive->year)->where('paper', self::UNSORTED)->first();
        if ($unsortedPaths === [] || $holder === null) {
            return ['asked' => 0, 'moved' => 0, 'left' => count($unsortedPaths)];
        }
        // The archive's files in the unsorted request, in the order they were filed (the order of unsorted_files), checked by name.
        $pool = ClientFile::withoutGlobalScopes()->where('document_request_id', $holder->id)->where('created_at', '>=', $archive->created_at)->orderBy('id')->get();
        $records = [];
        foreach ($unsortedPaths as $k => $path) {
            $name = basename(str_replace('\\', '/', $path));
            foreach ($pool as $pi => $f) {
                if ($f->original_name === Str::limit($name, 200, '')) {
                    $records[$k] = $f;
                    $pool->forget($pi);
                    break;
                }
            }
        }
        $requests = DocumentRequest::withoutGlobalScopes()->where('company_id', $company->id)->where('year', $archive->year)
            ->where(fn ($q) => $q->whereNull('paper')->orWhere('paper', '<>', self::UNSORTED))->orderBy('position')->get(['id', 'title', 'section']);
        $catalogue = $requests->mapWithKeys(fn ($r) => [$r->id => "{$r->title} ({$r->section})"])->all();
        // The placed files vote too (by_request), the unsorted ones are asked again.
        $paths = [];
        $assigned = [];
        foreach ((array) ($s['by_request'] ?? []) as $b) {
            foreach ((array) $b['files'] as $f) {
                $paths[] = $f;
                $assigned[] = isset($catalogue[$b['request_id']]) ? (int) $b['request_id'] : null;
            }
        }
        $offset = count($paths);
        $ask = [];
        foreach ($unsortedPaths as $k => $path) {
            $paths[$offset + $k] = $path;
            $assigned[$offset + $k] = null;
            $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
            $ask[$offset + $k] = ['path' => $path, 'ext' => $ext, 'size' => (int) ($records[$k]->size ?? 0)];
        }
        $archivePath = Storage::disk('local')->path($archive->path);
        foreach ($this->assign($archivePath, $ask, $catalogue) as $i => $id) {
            $assigned[$i] = $id;
        }
        $assigned = self::byFolder($paths, $assigned);
        $moved = 0;
        $left = [];
        $byRequest = [];
        foreach ((array) ($s['by_request'] ?? []) as $b) {
            $byRequest[$b['request_id']] = (array) $b['files'];
        }
        foreach ($unsortedPaths as $k => $path) {
            $id = $assigned[$offset + $k] ?? null;
            $file = $records[$k] ?? null;
            if ($id === null || $file === null) {
                $left[] = $path;
                continue;
            }
            $request = DocumentRequest::withoutGlobalScopes()->find($id);
            $file->update(['document_request_id' => $request->id]);
            $archive->from_client && $request->update(['status' => DocumentRequest::UPLOADED]);
            $this->say($request, $archive, __('portal.archive.filed', ['file' => $path, 'archive' => $archive->original_name]));
            $byRequest[$request->id][] = $path;
            $moved++;
        }
        $s['by_request'] = array_map(fn ($id, $names) => ['request_id' => $id, 'files' => $names], array_keys($byRequest), $byRequest);
        $s['placed'] = array_sum(array_map('count', $byRequest));
        $s['unsorted'] = count($left);
        $s['unsorted_files'] = $left;
        $archive->update(['summary' => $s]);

        return ['asked' => count($ask), 'moved' => $moved, 'left' => count($left)];
    }

    /** Puts every file in its request (or the unsorted one), says so in the chats, starts the content reviews. */
    private function file(ClientArchive $archive, Company $company, array $files, array $assigned, array $skipped, ?\Closure $progress = null): array
    {
        $placed = [];
        $unsorted = [];
        $created = [];
        $limit = (int) config('portal.max_file_kb') * 1024;
        $n = 0;
        foreach ($files as $i => $f) {
            $n++ % 5 === 0 && $progress !== null && $progress($n - 1);
            if ($f['size'] > $limit) {
                $skipped[] = ['name' => $f['path'], 'reason' => 'too_big'];
                continue;
            }
            $request = isset($assigned[$i]) ? DocumentRequest::withoutGlobalScopes()->find($assigned[$i]) : null;
            $request ??= $this->unsortedRequest($company, $archive->year);
            $stored = "client-files/{$company->office_id}/{$company->id}/".Str::uuid().'.'.$f['ext'];
            $stream = fopen($f['abs'], 'rb');
            Storage::disk('local')->put($stored, $stream);
            is_resource($stream) && fclose($stream);
            $file = ClientFile::withoutGlobalScopes()->create(['office_id' => $company->office_id, 'company_id' => $company->id, 'document_request_id' => $request->id,
                'uploaded_by' => $archive->uploaded_by, 'from_client' => $archive->from_client, 'original_name' => Str::limit($f['name'], 200, ''), 'path' => $stored, 'size' => $f['size']]);
            $archive->from_client && $request->update(['status' => DocumentRequest::UPLOADED]);
            $this->say($request, $archive, __('portal.archive.filed', ['file' => $f['path'], 'archive' => $archive->original_name]));
            // A working paper in the archive is read like one uploaded to its request.
            if ($request->paper !== null && $request->paper !== self::UNSORTED && $archive->from_client) {
                app(Papers::class)->analyse($request, $stored);
            }
            $request->paper === self::UNSORTED ? $unsorted[] = $f['path'] : $placed[$request->id][] = $f['path'];
            $created[] = $file->id;
        }
        $summary = ['total' => count($files), 'placed' => array_sum(array_map('count', $placed)), 'unsorted' => count($unsorted), 'skipped' => $skipped,
            'by_request' => array_map(fn ($id, $names) => ['request_id' => $id, 'files' => $names], array_keys($placed), $placed), 'unsorted_files' => $unsorted];
        $this->say(null, $archive, __('portal.archive.done', ['archive' => $archive->original_name, 'total' => $summary['total'], 'placed' => $summary['placed'],
            'unsorted' => $summary['unsorted'], 'skipped' => count($skipped)]), $company);
        if ($archive->from_client && config('portal.ai_review') !== 'off') {
            foreach ($created as $id) {
                ReviewClientFile::dispatch($id);
            }
        }

        return $summary;
    }

    /** A file of the unsorted request put in its request by hand: the archive it came in counts it as placed. */
    public static function placed(ClientFile $file, DocumentRequest $to): void
    {
        $archives = ClientArchive::withoutGlobalScopes()->where('company_id', $file->company_id)->where('year', $to->year)->where('status', ClientArchive::DONE)
            ->where('created_at', '<=', $file->created_at)->orderByDesc('id')->get();
        foreach ($archives as $archive) {
            $s = (array) $archive->summary;
            foreach ((array) ($s['unsorted_files'] ?? []) as $k => $path) {
                if (Str::limit(basename(str_replace('\\', '/', $path)), 200, '') !== $file->original_name) {
                    continue;
                }
                unset($s['unsorted_files'][$k]);
                $s['unsorted_files'] = array_values($s['unsorted_files']);
                $s['unsorted'] = count($s['unsorted_files']);
                $s['placed'] = (int) ($s['placed'] ?? 0) + 1;
                $at = array_search($to->id, array_column($s['by_request'] ?? [], 'request_id'), true);
                $at === false ? $s['by_request'][] = ['request_id' => $to->id, 'files' => [$path]] : $s['by_request'][$at]['files'][] = $path;
                $archive->update(['summary' => $s]);

                return;
            }
        }
    }

    /** The request holding the files that could not be placed: not asked of the client, open only while it has files. */
    public function unsortedRequest(Company $company, int $year): DocumentRequest
    {
        $request = DocumentRequest::withoutGlobalScopes()->where('company_id', $company->id)->where('year', $year)->where('paper', self::UNSORTED)->first();
        if ($request === null) {
            $period = Workspace::periodOf($company, $year);
            $request = DocumentRequest::withoutGlobalScopes()->create(['office_id' => $company->office_id, 'company_id' => $company->id, 'year' => $year,
                'period_start' => $period['start'], 'period_end' => $period['end'], 'section' => __('portal.archive.unsorted_section'), 'title' => __('portal.archive.unsorted_title'),
                'paper' => self::UNSORTED, 'optional' => true, 'status' => DocumentRequest::NOT_APPLICABLE,
                'position' => 100000]);
        }

        return $request;
    }

    private function say(?DocumentRequest $request, ClientArchive $archive, string $body, ?Company $company = null): void
    {
        ClientMessage::withoutGlobalScopes()->create(['office_id' => $archive->office_id, 'company_id' => $request?->company_id ?? $company->id, 'document_request_id' => $request?->id,
            'user_id' => $archive->uploaded_by, 'from_client' => $archive->from_client, 'kind' => ClientMessage::EVENT, 'body' => $body]);
    }

    private const TOOL = [
        'name' => 'submit_assignments', 'description' => 'For each file of the archive, the client request it answers by its name.', 'strict' => true,
        'schema' => ['type' => 'object', 'additionalProperties' => false, 'required' => ['assignments'], 'properties' => [
            'assignments' => ['type' => 'array', 'items' => ['type' => 'object', 'additionalProperties' => false, 'required' => ['index', 'request_id', 'confident'],
                'properties' => ['index' => ['type' => 'integer'], 'request_id' => ['type' => ['integer', 'null']], 'confident' => ['type' => 'boolean']]]],
        ]],
    ];

    private const RULES = <<<'TXT'
        A client of an audit firm sent one compressed file with all their documents. You get the files in it, each with the folders it sat
        in and its name (Arabic or English, Saudi), and the list of requests the firm made to this client (id, title, section). For every
        file say which request it answers, judging by the words in its folders AND its name. The folders are how the client sorted the
        documents and count as much as the name: a file under «02 النقدية لدى البنوك/بنك الراجحي/05 2025» is a bank statement even when
        its name is only an account number, «Records_25052025.xlsx» or «Our books.xls»; under «03 المخزون» an inventory listing; under
        «08 العقود» a contract; under «05 الموردين» a supplier statement or the payables analysis. Examples by name: «ميزان مراجعة» the
        trial balance; «سجل تجاري» the commercial registration; «غرفة تجارية» the chamber of commerce certificate (official papers);
        «كشف حساب بنك», «SNB», «AlRajhi», «bank» a bank statement; «SoA» (statement of account) a statement from that supplier or
        customer; «عقد إيجار» a lease. Bank statements of the next year («أحداث لاحقة», 2026) still go to the bank statements request.
        When two requests are close (the bank statements and the bank reconciliation memo), choose the one that asks for this very
        document (a statement is a statement; a reconciliation is a reconciliation). Use only ids from the list. confident is true when
        the folders or the name point to one request; false only when nothing in them says what the document is (a bare «scan001.pdf» in
        the archive's root). Never invent an id; never judge the content, you only see names.
        TXT;
}
