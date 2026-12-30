<?php

namespace App\Services\WorkingPapers;

use App\Models\ClientFile;
use App\Models\Company;
use App\Models\DocumentRequest;
use App\Models\PreparedPaper;
use App\Models\User;
use App\Services\Portal\Workspace;
use Illuminate\Support\Collection;

/**
 * «إعادة الاحتساب» in the client's requests (2026-12-19): each recalculation explained (what it does, its rule, what it is compared
 * with in the trial balance, the data it copies from the documents), with the requests it is prepared from (config
 * recalculations.guide): each found in the client's list by the words of its title, with its status and its files, the client's and
 * the office's. A need the list lacks is said, and its line of the checklist's «إعادة الاحتساب» can be added from there.
 * PaperMaker reads only these requests.
 */
final class RecalcGuide
{
    /** @return list<array> every recalculation for the client's year */
    public function all(Company $company, int $year): array
    {
        $requests = $this->requests($company, $year);
        $papers = PreparedPaper::withoutGlobalScopes()->where('company_id', $company->id)->where('year', $year)->where('kind', 'recalc')->get()->keyBy('key');

        return array_map(fn ($key) => $this->one($company, $year, $key, $requests, $papers->get($key)), array_keys((array) config('recalculations.papers')));
    }

    public function find(Company $company, int $year, string $key): ?array
    {
        if (! isset(config('recalculations.papers')[$key])) {
            return null;
        }
        $paper = PreparedPaper::withoutGlobalScopes()->where('company_id', $company->id)->where('year', $year)->where('kind', 'recalc')->where('key', $key)->first();

        return $this->one($company, $year, $key, $this->requests($company, $year), $paper);
    }

    /**
     * The requests a recalculation is prepared from (main ones first), the year's requests found by its needs; null when none of
     * them is in the client's list (an older or hand-made list: PaperMaker then falls back to the sections of paper_sources).
     *
     * @return ?list<DocumentRequest>
     */
    public function linked(Company $company, int $year, string $key): ?array
    {
        $found = [];
        foreach ($this->needs($key) as $need) {
            foreach ($this->matching($this->requests($company, $year), $need) as $r) {
                $found[$r->id] = $r;
            }
        }

        return $found === [] ? null : array_values($found);
    }

    /**
     * Adds the requests a recalculation needs and the client's list lacks (one need, or every main one): each its line of the checklist's
     * recalculations section, numbered as there. @return int how many
     */
    public function addMissing(Company $company, int $year, string $key, ?string $need, ?User $by): int
    {
        $requests = $this->requests($company, $year);
        $added = 0;
        foreach ($this->needs($key) as $n) {
            $line = self::line($n);
            // Every one at once: the main ones only (2026-12-20); an optional one is added by itself, when the main file lacks it.
            if (($need !== null && $n['key'] !== $need) || ($need === null && ! $n['main']) || $line === null || $this->matching($requests, $n)->isNotEmpty()) {
                continue;
            }
            $request = app(Workspace::class)->addChecklistLine($company, $year, $line, $by);
            if ($request) {
                $request->update(['instructions' => $n['why']]);
                $added++;
            }
        }
        $this->cache = [];   // the list changed

        return $added;
    }

    /**
     * The main files of a recalculation not uploaded yet, in short (the checklist line's words between «—» and «:»): said in the
     * prepared paper's notes, since it is prepared from what there is (2026-12-20). @return list<string>
     */
    public function notUploaded(Company $company, int $year, string $key): array
    {
        $requests = $this->requests($company, $year);
        $out = [];
        foreach ($this->needs($key) as $n) {
            if ($n['main'] && self::state($this->matching($requests, $n)) !== 'has_files') {
                $title = (string) (self::line($n)['title'] ?? $n['match'][0]);
                $title = preg_replace('/^[^—]*—\s*/u', '', $title);
                $out[] = trim(preg_replace('/\s*[:(].*$/us', '', $title));
            }
        }

        return $out;
    }

    private function one(Company $company, int $year, string $key, Collection $requests, ?PreparedPaper $paper): array
    {
        $guide = (array) config("recalculations.guide.{$key}");
        $needs = [];
        foreach ($this->needs($key) as $n) {
            $found = $this->matching($requests, $n)->values();
            $needs[] = ['key' => $n['key'], 'main' => (bool) $n['main'], 'why' => $n['why'],
                'label' => $found->isNotEmpty() ? $found->first()->title : (self::line($n)['title'] ?? $n['match'][0]),
                'requests' => $found->map(fn (DocumentRequest $r) => self::request($r))->all(),
                'can_add' => $found->isEmpty() && self::line($n) !== null,
                'state' => self::state($found)];
        }
        $main = array_filter($needs, fn ($n) => $n['main']);
        // Every file is optional (2026-12-20): `ready` the main ones are in, `partial` something is (prepared from it, the rest
        // empty), `missing` nothing yet.
        $readiness = match (true) {
            $main !== [] && array_filter($main, fn ($n) => $n['state'] !== 'has_files') === [] => 'ready',
            array_filter($needs, fn ($n) => $n['state'] === 'has_files') !== [] => 'partial',
            default => 'missing',
        };
        $spec = ((array) config('tb_matching.papers'))["recalc.{$key}"] ?? null;
        $books = $spec ? PaperMaker::booksTotal($company, $year, "recalc.{$key}") : null;
        $documents = count(app(PaperMaker::class)->sources($company, $year, "recalc.{$key}"));
        $a = $paper?->analysis;

        return [
            'key' => $key, 'title' => (string) config("recalculations.papers.{$key}"),
            'what' => $guide['what'] ?? '', 'how' => strtr((string) ($guide['how'] ?? ''), [':bands' => self::bands()]),
            'books' => $spec ? ['label' => implode(' / ', array_slice($spec['classes'], 0, 2)), 'amount' => $books] : null,
            'columns' => array_map(fn ($c) => $c[1], Recalculations::inputColumns($key)),
            'needs' => $needs, 'readiness' => $readiness, 'documents' => $documents,
            'paper' => [
                'id' => $paper?->id, 'status' => $paper?->status ?? 'none', 'state' => $state = PreparedPaper::stateOf($paper), 'state_text' => __("portal.maker.state.{$state}"),
                'not_applicable' => $paper?->not_applicable ? array_intersect_key($paper->not_applicable, array_flip(['reason', 'name', 'at'])) : null,
                'progress' => ['done' => (int) ($paper?->progress_done ?? 0), 'total' => (int) ($paper?->progress_total ?? 0)],
                'summary' => $a ? Papers::summary($a) : null, 'notes' => $paper?->notes ?? [], 'sources' => $paper?->sources ?? [], 'error' => $paper?->error,
                'prepared_at' => $paper?->prepared_at?->toIso8601String(),
                'result' => is_array($a) && ($a['kind'] ?? null) === 'recalc' ? ['rows' => (int) ($a['rows_used'] ?? 0), 'computed' => $a['computed'] ?? null, 'book' => $a['book'] ?? null,
                    'difference' => $a['difference'] ?? null, 'trial_balance' => $a['trial_balance'] ?? null, 'vs_trial_balance' => $a['computed_vs_tb'] ?? null,
                    'differing' => count((array) ($a['differing'] ?? [])), 'missing' => array_slice((array) ($a['missing'] ?? []), 0, 10)]
                    + (isset($a['loans']) ? ['loans' => $a['loans']] : []) : null,
                'download_url' => $paper?->status === PreparedPaper::DONE && $paper->path ? "/api/v1/clients/{$company->id}/prepared-papers/{$paper->id}/download" : null,
            ],
        ];
    }

    /** A need's state: no request for it, requests without a file, or a file to read. */
    private static function state(Collection $found): string
    {
        return match (true) {
            $found->isEmpty() => 'no_request',
            $found->contains(fn (DocumentRequest $r) => $r->status !== DocumentRequest::RETURNED && $r->files->isNotEmpty()) => 'has_files',
            $found->every(fn (DocumentRequest $r) => $r->status === DocumentRequest::NOT_APPLICABLE) => 'not_applicable',
            default => 'no_files',
        };
    }

    private static function request(DocumentRequest $r): array
    {
        return ['id' => $r->id, 'number' => $r->number, 'section' => $r->section, 'title' => $r->title, 'status' => $r->status,
            'status_text' => __("portal.status.{$r->status}"),
            'files' => $r->files->map(fn (ClientFile $f) => ['id' => $f->id, 'name' => $f->original_name, 'from_client' => (bool) $f->from_client,
                'download_url' => route('api.clients.files.download', [$r->company_id, $f->id], false)])->values()->all()];
    }

    /** The ECL rate of each age band, as the paper's header has them. */
    private static function bands(): string
    {
        return implode('، ', array_map(fn ($b) => $b[0].' '.rtrim(rtrim(number_format($b[1] * 100, 2), '0'), '.').'%', (array) config('recalculations.ecl.bands')));
    }

    /** @return list<array> */
    private function needs(string $key): array
    {
        $needs = (array) config("recalculations.guide.{$key}.needs", []);
        $first = array_search(true, array_column($needs, 'main'), true);

        return array_map(fn ($n, $i) => $n + ['paper' => "recalc.{$key}", 'first' => $i === $first,
            'others' => array_merge(...array_map(fn ($o) => (array) $o['match'], array_values(array_diff_key($needs, [$i => 1]))))], $needs, array_keys($needs));
    }

    /** A need's line in the checklist's recalculations section (config recalculations.checklist_section): the first its words find. */
    public static function line(array $need): ?array
    {
        $section = (string) config('recalculations.checklist_section');
        $words = array_filter(array_map(self::plain(...), (array) $need['match']));
        foreach (Workspace::checklist() as $line) {
            if ($line['section'] !== $section) {
                continue;
            }
            $title = self::plain($line['title']);
            foreach ($words as $w) {
                if (mb_strpos($title, $w) !== false) {
                    return $line;
                }
            }
        }

        return null;
    }

    /** @var array<string, Collection> */
    private array $cache = [];

    private function requests(Company $company, int $year): Collection
    {
        return $this->cache["{$company->id}.{$year}"] ??= DocumentRequest::withoutGlobalScopes()->where('company_id', $company->id)->where('year', $year)
            ->with('files')->orderBy('position')->orderBy('id')->get();
    }

    private function matching(Collection $requests, array $need): Collection
    {
        return $requests->filter(function (DocumentRequest $r) use ($need) {
            $linked = (array) ($r->papers ?? []);
            if ($linked !== [] && ! in_array($need['paper'], $linked, true)) {
                return false;   // linked by the accountant to other papers
            }
            if (self::holds((string) $r->title, (array) $need['match'])) {
                return true;
            }

            // A request in the accountant's own words (or linked by hand) that no need's words find: the recalculation's main file.
            return $need['first'] && ! self::holds((string) $r->title, $need['others']) && RequestPapers::serves($r, $need['paper']);
        });
    }

    /** Whether a title holds one of the phrases, both compared plainly. */
    private static function holds(string $title, array $phrases): bool
    {
        $title = self::plain($title);
        foreach ($phrases as $w) {
            $w = self::plain($w);
            if ($w !== '' && mb_strpos($title, $w) !== false) {
                return true;
            }
        }

        return false;
    }

    /** Arabic compared plainly: no diacritics or tatweel, one alif, ة as ه, ى as ي, single spaces. */
    public static function plain(string $s): string
    {
        $s = preg_replace('/[\x{064B}-\x{0652}\x{0670}\x{0640}]/u', '', $s);
        $s = strtr($s, ['أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', 'ٱ' => 'ا', 'ة' => 'ه', 'ى' => 'ي']);

        return trim(preg_replace('/\s+/u', ' ', $s));
    }
}
