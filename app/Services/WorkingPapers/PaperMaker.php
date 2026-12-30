<?php

namespace App\Services\WorkingPapers;

use App\Models\AuditLog;
use App\Models\ClassificationRun;
use App\Models\ClientFile;
use App\Models\Company;
use App\Models\DocumentRequest;
use App\Models\PreparedPaper;
use App\Models\User;
use App\Services\Audit\TrialBalanceBook;
use App\Services\Portal\DocumentReviewer;
use App\Services\Portal\Workspace;
use App\Services\Statements\PriorPdf\Llm;
use App\Support\ImportNormalizer;
use App\Support\Llm\ToolCall;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * The AI prepares the working papers and the recalculations, not the accountant and not the client (the user's rule). The client only
 * sends the documents (the requirements); for each paper the AI reads the documents that belong to it (config/paper_sources.php), one
 * by one, and COPIES from them what the paper asks for, row by row (an employee, an asset, a contract, a customer…), and copies the
 * figure of the trial balance the paper is compared with. It never calculates and never invents: what a document does not show stays
 * empty and is said in the notes. PHP then writes the rows into the firm's form (the recalculation papers' formulas are the same ones
 * that recalculate in PHP), and `analyse` recalculates and compares with the books exactly as it does for a paper filled by hand.
 */
final class PaperMaker
{
    public const VERSION = 1;

    /** @var array<string, string> a stored file's hash, by its path */
    private array $hashes = [];

    public function __construct(private Llm $llm, private DocumentReviewer $reader) {}

    /** @return array<string, array{kind: string, key: string, title: string}> «kind.key» → the paper: the recalculations first, then the working papers */
    public static function catalogue(): array
    {
        $out = [];
        foreach ((array) config('recalculations.papers') as $key => $title) {
            $out["recalc.{$key}"] = ['kind' => 'recalc', 'key' => $key, 'title' => (string) $title];
        }
        $paths = array_filter(array_combine($keys = array_keys((array) config('working_papers.papers')), array_map(fn ($k) => Papers::path($k), $keys)));
        // The titles are in the forms' workbooks: opened once until a form changes, not on every look at the page (it looks every few seconds).
        $titles = Cache::remember('paper-titles:'.md5(json_encode(array_map(fn ($p) => [$p, filemtime($p)], $paths))), now()->addDays(7),
            fn () => array_map(fn ($p) => WorkingPaperReader::read($p)['title'], $paths));
        foreach (array_keys($paths) as $key) {
            $out["paper.{$key}"] = ['kind' => 'paper', 'key' => $key, 'title' => ($titles[$key] ?? '') ?: $key];
        }

        return $out;
    }

    /** Says a paper doesn't apply to the client's year, with why (logged), or takes it back (`$reason` null). */
    public static function setNotApplicable(Company $company, int $year, string $kind, string $key, ?string $reason, User $by): PreparedPaper
    {
        $paper = PreparedPaper::withoutGlobalScopes()->firstOrNew(['company_id' => $company->id, 'year' => $year, 'kind' => $kind, 'key' => $key],
            ['office_id' => $company->office_id, 'status' => PreparedPaper::NONE]);
        $before = $paper->not_applicable;
        $paper->not_applicable = $reason === null ? null : ['reason' => $reason, 'by' => $by->id, 'name' => $by->name, 'at' => now()->toIso8601String()];
        $paper->save();
        AuditLog::record($company, $year, $reason === null ? 'paper_applies' : 'paper_not_applicable', 'prepared_paper', "{$kind}.{$key}",
            $before === null ? null : ['reason' => $before['reason'] ?? null], $reason === null ? null : ['reason' => $reason]);

        return $paper;
    }

    /** Puts a paper in the queue (again, if it was prepared before): the AI starts at once on a queue worker. */
    public static function queue(Company $company, int $year, string $kind, string $key): PreparedPaper
    {
        $paper = PreparedPaper::withoutGlobalScopes()->updateOrCreate(
            ['company_id' => $company->id, 'year' => $year, 'kind' => $kind, 'key' => $key],
            ['office_id' => $company->office_id, 'status' => PreparedPaper::QUEUED, 'progress_done' => 0, 'progress_total' => 0, 'error' => null],
        );
        \App\Jobs\PreparePaper::dispatch($paper->id);

        return $paper;
    }

    /**
     * The documents the paper is prepared from, for the year. A recalculation reads the requests it needs (RecalcGuide: found by
     * their titles, the main ones first); a working paper, or a recalculation none of whose requests is in the client's list, the
     * requests of its sections (config/paper_sources.php). The client's uploads and the office's (uploaded for the client: «رفع ملف
     * من المكتب», the office's zip) both count (2026-12-19: office uploads were left out and the recalculation waited for ever).
     * A request sent back to the client is not read.
     */
    public function sources(Company $company, int $year, string $key): array
    {
        [$kind, $paperKey] = array_pad(explode('.', $key, 2), 2, '');
        $linked = $kind === 'recalc' ? app(RecalcGuide::class)->linked($company, $year, $paperKey) : null;
        $files = collect();
        if ($linked !== null) {
            $order = array_flip(array_map(fn ($r) => $r->id, $linked));
            $files = ClientFile::withoutGlobalScopes()->where('company_id', $company->id)
                ->whereIn('document_request_id', array_keys($order))
                ->whereHas('documentRequest', fn ($q) => $q->where('status', '<>', 'returned'))
                ->orderBy('id')->get()->sortBy(fn ($f) => [$order[$f->document_request_id], $f->id])->values();
        }
        // Nothing uploaded on a recalculation's own requests (all optional since 2026-12-20): what the client gave in the paper's
        // sections (the fixed assets, the receivables, …) is read instead, so it is prepared from whatever there is.
        if ($files->isEmpty()) {
            $words = (array) (config('paper_sources.sources')[$key] ?? []);   // not a dot path: the keys have dots
            // The requests of those sections, and those linked to the paper by the accountant or by their title (2026-12-30: a
            // request in the accountant's own words was never found, and its paper waited for the client for ever).
            $ids = DocumentRequest::withoutGlobalScopes()->where('company_id', $company->id)->where('year', $year)->where('status', '<>', 'returned')->get()
                ->filter(fn (DocumentRequest $r) => RequestPapers::serves($r, $key, $words))->pluck('id');
            $files = ClientFile::withoutGlobalScopes()->where('company_id', $company->id)->whereIn('document_request_id', $ids)
                ->with('documentRequest')->orderBy('id')->get()
                // The request made for the paper before the rest of its section (the most files read is limited).
                ->sortBy(fn ($f) => [RequestPapers::serves($f->documentRequest, $key) ? 0 : 1, $f->id])->values();
        }

        // One file sent for two requests (the payroll for the salaries and for the end of service) is read once: the same
        // bytes, the same rows, never counted or paid for twice.
        // Only files of one size can be the same: the others aren't opened (the page asks this for every paper every few seconds).
        $seen = [];
        $disk = Storage::disk('local');
        $files = $files->filter(fn ($f) => in_array(strtolower(pathinfo($f->path, PATHINFO_EXTENSION)), ['pdf', 'jpg', 'jpeg', 'png', 'xlsx', 'xls', 'csv', 'docx', 'txt'], true));
        $sizes = $files->mapWithKeys(fn ($f) => [$f->id => $disk->exists($f->path) ? $disk->size($f->path) : null])->all();
        $same = array_count_values(array_filter($sizes, fn ($s) => $s !== null));

        return $files
            ->filter(function ($f) use (&$seen, $disk, $sizes, $same) {
                $size = $sizes[$f->id];
                if ($size === null || $same[$size] === 1) {
                    return true;
                }
                $hash = $this->hashes[$f->path] ??= (string) md5_file($disk->path($f->path));   // a stored file never changes

                return ! isset($seen[$hash]) && ($seen[$hash] = true);
            })
            ->take((int) config('paper_sources.max_files', 12))->values()->all();
    }

    public function make(PreparedPaper $paper): void
    {
        $company = Company::withoutGlobalScopes()->findOrFail($paper->company_id);
        $files = $this->sources($company, $paper->year, "{$paper->kind}.{$paper->key}");
        if ($files === []) {
            $paper->update(['status' => PreparedPaper::BLOCKED, 'sources' => [], 'notes' => null, 'path' => null, 'analysis' => null, 'error' => null]);

            return;
        }
        $paper->update(['status' => PreparedPaper::WORKING, 'progress_done' => 0, 'progress_total' => count($files), 'sources' => array_map(fn ($f) => $f->original_name, $files), 'error' => null]);

        $spec = $this->spec($paper);
        $period = Workspace::periodOf($company, $paper->year);
        $end = Carbon::parse($period['end'])->toDateString();
        if ($spec['columns'] === []) {
            // A paper with no table to copy rows into (an analytical one: payroll analytics, equity): the AI has nothing to
            // fill (its tool would have no columns, and the service refuses an empty one). The firm's form, the company's
            // details in, for the auditor to fill.
            $stored = "papers/{$company->office_id}/{$company->id}/{$paper->year}/{$paper->kind}-{$paper->key}.xlsx";
            $full = Storage::disk('local')->path($stored);
            @mkdir(dirname($full), 0777, true);
            $this->write($paper, $spec, $company, $end, [], null, $full);
            $paper->update(['status' => PreparedPaper::DONE, 'path' => $stored, 'analysis' => WorkingPaperReader::analyse($full),
                'notes' => [__('portal.maker.no_table', [], 'ar')], 'prepared_at' => now(), 'error' => null, 'progress_done' => count($files)]);

            return;
        }
        $system = $this->rules($spec, $paper, $end).$this->trialBalance($company);
        $rows = [];
        $rowFile = [];
        $notes = [];
        $tbTotal = null;
        if ($paper->kind === 'recalc' && ($gaps = app(RecalcGuide::class)->notUploaded($company, $paper->year, $paper->key)) !== []) {
            // Prepared from what was uploaded: the files it would have read too, said (their columns may be empty).
            $notes[] = __('portal.maker.prepared_without', ['files' => implode('، ', $gaps)], 'ar');
        }
        $byKey = [];
        foreach ($files as $i => $file) {
            $answer = $this->read($file, $spec, $system, $paper, $end);
            $taken = [];
            foreach ((array) ($answer['rows'] ?? []) as $row) {
                if (! is_array($row) || trim((string) ($row[$spec['key']] ?? '')) === '') {
                    continue;
                }
                // The same employee, asset, contract or customer in an earlier file: this file fills the columns it lacks (the
                // employee schedule's dates, the GOSI print's wage; the payroll, the payments and the bank on one row), never a
                // second row. Within one file every row is its own (two assets of one name), and a row is filled once per file.
                $k = self::rowKey((string) $row[$spec['key']]);
                $at = null;
                foreach ($byKey[$k] ?? [] as $j) {
                    if ($rowFile[$j] !== $i && ! isset($taken[$j])) {
                        $at = $j;
                        break;
                    }
                }
                // Named shorter or longer in this file («التأمين الطبي» for «وثيقة التأمين الطبي للموظفين»): the one row of
                // another file whose name holds all the words of the other (two words at least); none or several, a row of its own.
                if ($at === null && ! isset($byKey[$k])) {
                    $words = array_values(array_unique(explode(' ', $k)));
                    $like = [];
                    foreach ($byKey as $other => $js) {
                        $theirs = array_values(array_unique(explode(' ', (string) $other)));
                        $small = count($words) <= count($theirs) ? $words : $theirs;
                        if (count($small) >= 2 && array_diff($small, count($words) <= count($theirs) ? $theirs : $words) === []) {
                            foreach ($js as $j) {
                                $rowFile[$j] !== $i && ! isset($taken[$j]) && $like[] = $j;
                            }
                        }
                    }
                    $at = count($like) === 1 ? $like[0] : null;
                }
                if ($at === null) {
                    $rows[] = $row;
                    $rowFile[count($rows) - 1] = $i;
                    $byKey[$k][] = count($rows) - 1;
                    continue;
                }
                $taken[$at] = true;
                foreach ($row as $col => $value) {
                    if (($rows[$at][$col] ?? null) === null || $rows[$at][$col] === '') {
                        $rows[$at][$col] = $value;
                    }
                }
            }
            $tbTotal ??= is_numeric($answer['trial_balance_total'] ?? null) ? (float) $answer['trial_balance_total'] : null;
            foreach ((array) ($answer['notes'] ?? []) as $n) {
                is_string($n) && trim($n) !== '' && $notes[] = "{$file->original_name}: ".trim($n);
            }
            $paper->update(['progress_done' => $i + 1]);
        }
        // Nothing in the documents belongs to the paper: not «ready» with an empty table, but said, with what the AI found instead.
        if ($rows === []) {
            $paper->update(['status' => PreparedPaper::FAILED, 'path' => null, 'analysis' => null, 'notes' => $notes ?: null, 'prepared_at' => null,
                'error' => __('portal.maker.unsuitable', ['files' => Str::limit(implode('، ', array_map(fn ($f) => $f->original_name, $files)), 90)], 'ar')]);

            return;
        }
        // The books' figure the paper is compared with: the trial balance's own (its accounts by their classification), the AI's copy only
        // where the paper has no such accounts.
        // A paper the trial balance has no figure for (config: null; the payroll is compared with the payments and the bank) takes none.
        $papers = (array) config('tb_matching.papers');
        if (array_key_exists("{$paper->kind}.{$paper->key}", $papers) && $papers["{$paper->kind}.{$paper->key}"] === null) {
            $tbTotal = null;
        } elseif (($fromBooks = self::booksTotal($company, $paper->year, "{$paper->kind}.{$paper->key}")) !== null) {
            $tbTotal = $fromBooks;
        } elseif ($tbTotal !== null) {
            $notes[] = __('portal.maker.tb_from_ai');
        }
        $capacity = $spec['capacity'];
        if (count($rows) > $capacity) {
            $notes[] = __('portal.maker.rows_over', ['kept' => $capacity, 'found' => count($rows)]);
            $rows = array_slice($rows, 0, $capacity);
        }

        $stored = "papers/{$company->office_id}/{$company->id}/{$paper->year}/{$paper->kind}-{$paper->key}.xlsx";
        $full = Storage::disk('local')->path($stored);
        @mkdir(dirname($full), 0777, true);
        if ($paper->kind === 'recalc') {
            $rows = Recalculations::tidy($paper->key, $rows, Carbon::parse($period['start'])->toDateString());
        }
        $this->write($paper, $spec, $company, $end, $rows, $tbTotal, $full);
        $analysis = $paper->kind === 'recalc' ? (new Recalculations())->analyse($paper->key, $full) : WorkingPaperReader::analyse($full);

        if ($paper->kind === 'recalc' && $paper->key === 'loans') {
            $analysis = Recalculations::withFinanceBooked($analysis, self::financeBooked($company, $paper->year));
        }

        $paper->update(['status' => PreparedPaper::DONE, 'path' => $stored, 'analysis' => $analysis, 'notes' => $notes ?: null, 'prepared_at' => now(), 'error' => null]);
    }

    /** The trial balance's figure a paper is compared with (config/tb_matching.php `papers`), on its natural side; null without one. */
    public static function booksTotal(Company $company, int $year, string $paper): ?float
    {
        $spec = ((array) config('tb_matching.papers'))[$paper] ?? null;   // not a dot path: the keys have dots
        $book = $spec ? TrialBalanceBook::for($company, $year) : null;
        $accounts = $book?->in($spec['classes'], (bool) ($spec['sub_only'] ?? false)) ?? [];

        return $accounts === [] ? null : TrialBalanceBook::total($accounts, $spec['side']);
    }

    /** The interest and profit on loans the trial balance charged to the year (config tb_matching.loans_finance); null without such accounts. */
    public static function financeBooked(Company $company, int $year): ?float
    {
        $wanted = array_map(ImportNormalizer::text(...), (array) config('tb_matching.loans_finance'));
        // Not TrialBalanceBook::in(): it matches balances, and leaves the income statement's accounts out.
        $accounts = array_filter(TrialBalanceBook::for($company, $year)?->accounts ?? [], fn ($a) => in_array(ImportNormalizer::text($a['sub']), $wanted, true));

        return $accounts === [] ? null : TrialBalanceBook::total($accounts, 'debit');
    }

    /**
     * The loans' part due after 12 months as the recalculation has it, for the statements' «الجزء المتداول» question: only from a
     * paper that is whole (every loan's parts known) and whose loans are the trial balance's own (else it would hide a difference).
     */
    public static function loansNonCurrent(string $companyId, int $year): ?float
    {
        $a = PreparedPaper::withoutGlobalScopes()->where('company_id', $companyId)->where('year', $year)->where('kind', 'recalc')->where('key', 'loans')
            ->where('status', PreparedPaper::DONE)->whereNull('not_applicable')->first()?->analysis;

        return isset($a['loans']['non_current'], $a['computed_vs_tb']) && abs($a['computed_vs_tb']) <= (float) config('recalculations.tolerance', 1.0)
            ? (float) $a['loans']['non_current'] : null;
    }

    /**
     * What the paper asks for.
     *
     * @return array{key: string, columns: list<array{id: string, label: string, type: string, letter: string}>, capacity: int, title: string}
     */
    private function spec(PreparedPaper $paper): array
    {
        if ($paper->kind === 'recalc') {
            return ['key' => 'name', 'title' => (string) config("recalculations.papers.{$paper->key}"), 'capacity' => Recalculations::ROWS,
                'columns' => array_map(fn ($c) => ['id' => $c[0], 'label' => $c[1], 'type' => $c[2], 'letter' => $c[3]], Recalculations::inputColumns($paper->key))];
        }
        $read = WorkingPaperReader::read((string) Papers::path($paper->key));
        $inputs = array_values(array_filter($read['columns'], fn ($c) => $c['input']));

        return ['key' => $inputs[0]['column'] ?? 'C', 'title' => $read['title'], 'capacity' => max(1, $read['sample_rows']),
            'columns' => array_map(fn ($c) => ['id' => $c['column'], 'label' => $c['label'], 'type' => preg_match('/تاريخ|date/iu', $c['label']) ? 'date' : 'any', 'letter' => $c['column']], $inputs)];
    }

    private function rules(array $spec, PreparedPaper $paper, string $end): string
    {
        $cols = implode("\n", array_map(fn ($c) => "- {$c['id']}: {$c['label']}".($c['type'] === 'date' ? ' (date, YYYY-MM-DD)' : ($c['type'] === 'num' ? ' (number)' : '')), $spec['columns']));

        return "You prepare an audit working paper from a client's document: «{$spec['title']}». The financial period ends {$end}.\n"
            ."RULES. Copy only what the document shows, row by row: one row for each employee, asset, contract, customer, account or item the paper is about. "
            ."Never calculate, estimate or invent a figure or a date; a field the document does not show is null. Dates as Gregorian YYYY-MM-DD (convert a Hijri date). "
            ."Amounts as plain numbers (no currency, no thousands separators), in the document's own currency and unit. Text exactly as printed. "
            ."The document may give only some of the columns (another document of the client may give the rest: a GOSI print the wages, a bank statement the "
            ."amounts paid): still give a row for each person or item it names, with what it shows and the rest null; name each row exactly as printed. "
            ."If this document has nothing for this paper, return no rows and say so in notes. Put anything the accountant should know (a column missing, unreadable parts, "
            ."a doubt) in notes, in Arabic. trial_balance_total: copy from the trial balance below the closing balance of the accounts this paper is compared with "
            ."(the sum of those accounts), or null if you cannot tell. The columns of each row:\n{$cols}\n"
            .(($extra = config("recalculations.read_rules.{$paper->key}")) && $paper->kind === 'recalc' ? "{$extra}\n" : '');
    }

    /** The closing balances of the client's latest classified trial balance, for the AI to copy the books' figure from. */
    private function trialBalance(Company $company): string
    {
        $run = ClassificationRun::withoutGlobalScopes()->where('company_id', $company->id)->where('status', 'done')->latest()->first();
        if ($run === null) {
            return "\nThere is no trial balance for this client yet: trial_balance_total is null and the books' column stays null.\n";
        }
        $lines = [];
        foreach (array_slice((array) ($run->result['data'] ?? []), 0, (int) config('paper_sources.tb_rows', 600)) as $r) {
            $net = (float) ($r['closing_debit'] ?? 0) - (float) ($r['closing_credit'] ?? 0);
            if (abs($net) > 0.004 && ($r['row_type'] ?? 'account') === 'account') {
                $lines[] = ($r['account_number'] ?? '').' | '.($r['account_name'] ?? '').' | '.($r['sub_class'] ?? '').' | '.round($net, 2);
            }
        }

        return "\nThe trial balance (closing balance, debit positive, credit negative): number | account | class | balance\n".implode("\n", $lines)."\n";
    }

    /** One document, read by the AI (kept by the file's hash: the same document and the same paper are not asked twice). */
    private function read(ClientFile $file, array $spec, string $system, PreparedPaper $paper, string $end): array
    {
        $path = Storage::disk('local')->path($file->path);
        $ext = strtolower(pathinfo($file->path, PATHINFO_EXTENSION));
        [$bytes, $mime, $text] = [null, null, ''];
        switch ($ext) {
            case 'pdf':
                $bytes = (string) file_get_contents($path);
                break;
            case 'jpg': case 'jpeg': case 'png':
                $bytes = (string) file_get_contents($path);
                $mime = $ext === 'png' ? 'image/png' : 'image/jpeg';
                break;
            case 'docx':
                $text = $this->reader->docxText($path);
                break;
            case 'txt':
                $text = mb_substr((string) file_get_contents($path), 0, (int) config('portal.review_text_chars'));
                break;
            default:
                $text = $this->reader->spreadsheetText($path, (int) config('paper_sources.sheet_rows', 400));
        }
        $content = "Document «{$file->original_name}»".($file->documentRequest ? " (the client's answer to: {$file->documentRequest->title})" : '').".\n"
            .($text !== '' ? "Its content, as text:\n{$text}\n" : '')."Give the rows of the paper «{$spec['title']}» this document shows.";
        $variant = self::VERSION * 1000 + (crc32($system) % 997);

        return $this->llm->ask($path, "paper-{$paper->kind}-{$paper->key}", 0, $variant, fn () => new ToolCall([['text' => $system, 'cache' => true]], $this->tool($spec), $content, 8000, false, $bytes, $mime))->input;
    }

    private function tool(array $spec): array
    {
        $types = ['text' => ['string', 'null'], 'date' => ['string', 'null'], 'num' => ['number', 'null'], 'choice' => ['string', 'null'], 'any' => ['string', 'number', 'null']];
        $props = [];
        foreach ($spec['columns'] as $c) {
            $props[$c['id']] = ['type' => $types[$c['type']] ?? ['string', 'null'], 'description' => $c['label']];
        }

        return ['name' => 'submit_paper_rows', 'description' => 'The rows of the working paper that this document shows, copied from it.', 'strict' => true, 'schema' => ['type' => 'object', 'additionalProperties' => false,
            'required' => ['rows', 'trial_balance_total', 'notes'], 'properties' => [
                'rows' => ['type' => 'array', 'items' => ['type' => 'object', 'additionalProperties' => false, 'required' => array_keys($props), 'properties' => $props]],
                'trial_balance_total' => ['type' => ['number', 'null']],
                'notes' => ['type' => 'array', 'items' => ['type' => 'string']],
            ]]];
    }

    /** A row's name as compared across files: normalised, without diacritics, hamza forms and extra spaces. */
    private static function rowKey(string $name): string
    {
        // A word in brackets («(سنة)») is not the name: the same contract in another file goes without it. A code in brackets
        // («(F5)», «(V1)»: it has a digit) tells two assets apart, and stays.
        $name = trim(preg_replace('/\s*[(（\[][^)）\]\d]*[)）\]]\s*/u', ' ', $name)) ?: $name;

        return RecalcGuide::plain(preg_replace('/\s+/u', ' ', mb_strtolower(trim($name))));
    }

    /** The rows go into the firm's form (the recalculation paper's own, or the blank of the working paper), the entity and the period with them. */
    private function write(PreparedPaper $paper, array $spec, Company $company, string $end, array $rows, ?float $tbTotal, string $target): void
    {
        $source = $paper->kind === 'recalc' ? tempnam(sys_get_temp_dir(), 'pm') : (string) Papers::path($paper->key);
        if ($paper->kind === 'recalc') {
            file_put_contents($source, (new Recalculations())->cachedTemplate($paper->key));
        }
        $book = IOFactory::load($source);
        $sheet = $book->getSheet(0);
        $date = fn (string $v) => ($t = strtotime($v)) === false ? null : Date::PHPToExcel($t);
        $put = function (string $coord, mixed $value, string $type) use ($sheet, $date) {
            if ($value === null || $value === '') {
                return;
            }
            if ($type === 'date' && ($serial = $date((string) $value)) !== null) {
                $sheet->setCellValue($coord, $serial);
                $sheet->getStyle($coord)->getNumberFormat()->setFormatCode('yyyy-mm-dd');
            } elseif ($type === 'num' || (is_numeric($value) && $type === 'any')) {
                $sheet->setCellValue($coord, (float) $value);
            } else {
                $sheet->setCellValue($coord, (string) $value);
            }
        };
        if ($paper->kind === 'recalc') {
            $sheet->setCellValue('D3', (string) $company->name_ar);
            $put('D4', $end, 'date');
            $tbTotal !== null && $sheet->setCellValue('D5', $tbTotal);
            $first = Recalculations::FIRST_ROW;
        } else {
            $read = WorkingPaperReader::read($source);
            foreach ($read['entity_cells'] as $label => $coord) {
                if (preg_match('/المنشأة|الشركة|العميل/u', $label)) {
                    $put($coord, $company->name_ar, 'text');
                } elseif (preg_match('/الفترة|تاريخ|السنة/u', $label)) {
                    $put($coord, $end, 'text');
                }
            }
            $first = $read['first_row'] ?? 1;
        }
        foreach ($rows as $i => $row) {
            foreach ($spec['columns'] as $c) {
                $put($c['letter'].($first + $i), $row[$c['id']] ?? null, $c['type']);
            }
        }
        (new Xlsx($book))->save($target);
        $paper->kind === 'recalc' && @unlink($source);
    }
}
