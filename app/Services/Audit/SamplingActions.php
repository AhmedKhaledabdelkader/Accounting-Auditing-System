<?php

namespace App\Services\Audit;

use App\Models\AuditPlan;
use App\Models\Company;
use App\Models\MaterialityVersion;
use App\Models\User;
use App\Services\Engagement\JournalTesting;
use App\Services\Engagement\RiskRegister;
use App\Services\Portal\Workspace;
use App\Support\Llm\AiBudget;
use App\Support\SpreadsheetFile;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * 13. The samples of a client's year, as the sampling page and the API both do them: the sales list read and kept, a sample
 * drawn (on the list's revenue or any account of the trial balance), its audited amounts, its removal, and the page's view
 * of it (each sample flagged when the materiality in force is another version than the one it was drawn on).
 */
class SamplingActions
{
    public function __construct(private readonly Materiality $materiality, private readonly RevenueSampling $sampling, private readonly SalesListReader $reader) {}

    public static function salesRules(Request $request): array
    {
        return ['year' => ['required', 'integer', 'between:2000,2100'],
            'file' => ['required', 'file', strtolower((string) $request->file('file')?->getClientOriginalExtension()) === 'pdf' ? 'mimes:pdf' : SpreadsheetFile::rule(), 'max:30720', \App\Support\FileContent::rule()]];
    }

    public static function drawRules(Request $request): array
    {
        return ['year' => ['required', 'integer', 'between:2000,2100'],
            'assurance' => ['required', Rule::in(array_keys(config('audit.sampling.factors')))],
            'method' => ['required', Rule::in(RevenueSampling::METHODS)], 'strata' => ['nullable', 'integer', 'between:2,10'],
            // `main:<class>`: a main account of the year's trial balance (all its sub-accounts); `tb:<row>`: one account of it;
            // else a population of the sales list (a revenue account, `all`).
            'account' => ['required', 'string', 'max:200'],
            // That account's own statement, when the accounts' statements file doesn't hold it.
            'statement' => ['nullable', 'file', strtolower((string) $request->file('statement')?->getClientOriginalExtension()) === 'pdf' ? 'mimes:pdf' : SpreadsheetFile::rule(), 'max:30720', \App\Support\FileContent::rule()],
            // The brief's sample: the expected misstatement, the decision above the cap and its justification, a ledger of another year.
            'expected' => ['nullable', 'numeric', 'min:0'], 'cap_decision' => ['nullable', Rule::in(config('audit.sampling.cap_decisions'))],
            'cap_justification' => ['nullable', 'string', 'max:1000'], 'year_override' => ['nullable', 'string', 'max:500'],
            // Targeted testing (the primary method): the threshold (an amount, or a % of the performance materiality), the
            // basis of selection, and the rest: sampled by a method, or not, with a justification (mandatory then).
            'threshold_type' => ['required_if:method,targeted', 'nullable', Rule::in(['amount', 'pm_percent'])],
            'threshold_value' => ['required_if:method,targeted', 'nullable', 'numeric', 'gt:0',
                ...($request->input('threshold_type') === 'pm_percent' ? ['max:100'] : [])],
            'remainder' => ['required_if:method,targeted', 'nullable', Rule::in(RevenueSampling::REMAINDERS)],
            'remainder_justification' => ['nullable', 'string', 'max:2000'],
            'basis' => ['nullable', 'string', 'max:1000']];
    }

    public static function resultsRules(): array
    {
        return ['year' => ['required', 'integer', 'between:2000,2100'], 'audited' => ['nullable', 'array'], 'audited.*' => ['nullable', 'numeric'],
            'note' => ['nullable', 'array'], 'note.*' => ['nullable', 'string', 'max:500'],
            // خطة 9/10 (البند 6): what's done about a misstatement found, with its reason.
            'deviation' => ['nullable', Rule::in(['extend', 'alternative', 'accept_misstatement'])], 'deviation_note' => ['nullable', 'required_with:deviation', 'string', 'max:1000']];
    }

    /** The page's view: the materiality, the samples (flagged to reassess), the accounts to sample, the default assurance. */
    public function view(Company $company, int $year): array
    {
        $m = $this->materiality->build($company, $year);
        $built = $this->sampling->build($company, $year, $m);
        // A sample drawn on another version of the materiality than the one in force: to be reassessed.
        $flag = fn (?array $x) => $x === null ? null : $x + ['reassess' => ($m['approved'] ?? null) !== null && ($x['materiality_version_id'] ?? null) !== $m['approved']['id']];
        $built['samples'] = array_map($flag, $built['samples']);
        $built['sample'] = $flag($built['sample']);

        return ['m' => $m, 's' => $built, 'defaultAssurance' => RiskRegister::assurance($company, $year, 'revenue'),
            // Any account of the year's trial balance can be sampled (like the firm's working papers).
            'tbAccounts' => $tb = RevenueSampling::trialBalanceAccounts(Materiality::run($company, $m['report'])),
            // The populations offered: the trial balance's main accounts (the accountant samples a main account, not a sub-account).
            'mainAccounts' => array_map(fn ($a) => array_diff_key($a, ['accounts' => 1]), RevenueSampling::mainAccounts($tb))];
    }

    /**
     * The client's sales list (Excel or PDF) read and kept on the year's plan; a new one drops the samples that read their
     * entries from the file replaced. Returns the number of entries read. A file not read is a validation error on `file`.
     */
    public function storeSales(Company $company, int $year, UploadedFile $file, User $user): int
    {
        $ext = strtolower($file->getClientOriginalExtension() ?: $file->extension());
        if ($ext === 'pdf' && ($refusal = AiBudget::refusal($user->id)) !== null) {
            throw ValidationException::withMessages(['file' => $refusal]);
        }
        $path = $file->storeAs("audit-sales/{$company->id}", Str::uuid().".{$ext}", 'local');
        try {
            $read = $this->reader->read(Storage::disk('local')->path($path), $ext);
        } catch (Throwable $e) {
            Log::info('sales list not read', ['company' => $company->id, 'error' => $e->getMessage()]);
            throw ValidationException::withMessages(['file' => __(match ($e->getMessage()) {
                'no_header' => 'audit_plan.sampling.errors.no_header', 'not_sales' => 'audit_plan.sampling.errors.not_sales',
                'no_sales_account' => 'audit_plan.sampling.errors.no_sales_account', default => 'audit_plan.sampling.errors.unreadable',
            })]);
        }
        if ($read['usage'] !== null) {
            AiBudget::record($user->id, 'sales_list', $read['usage']);
        }
        if ($read['rows'] === []) {
            throw ValidationException::withMessages(['file' => __('audit_plan.sampling.errors.empty')]);
        }
        $plan = AuditPlan::of($company, $year);
        $plan->sales = ['file' => $path, 'name' => $file->getClientOriginalName(), 'kind' => $read['kind'], 'columns' => $read['columns'], 'accounts' => $read['accounts'] ?? [],
            'rows' => $read['rows'], 'read_at' => now()->toIso8601String()];
        // The samples keep their entries (drawn since 2026-11-22): they stay; an older one read its entries from the file replaced.
        $kept = array_values(array_filter(RevenueSampling::samples($plan->sampling), fn ($x) => array_filter($x['selected'], fn ($i) => ! isset($i['row'])) === []));
        $plan->sampling = $kept === [] ? null : ['samples' => $kept];
        $plan->updated_by = $user->id;
        $plan->save();

        return count($read['rows']);
    }

    /**
     * A new sample (the working paper's «عينة جديدة»): on one account of the sales list (sales, other revenue, or the whole
     * list) or of the trial balance, by a method (monetary unit, or stratified by amount or by month) and an assurance; added
     * to the year's samples. Returns the sample's id, or [field, message] when it is refused.
     *
     * @return array{id: ?string, error: ?array{0: string, 1: string}}
     */
    public function draw(Company $company, array $data, ?UploadedFile $statement, User $user): array
    {
        $refuse = fn (string $field, string $message) => ['id' => null, 'error' => [$field, $message]];
        if (in_array($data['cap_decision'] ?? null, ['lower_assurance', 'capped_with_approval'], true) && trim((string) ($data['cap_justification'] ?? '')) === '') {
            return $refuse('cap_decision', __('engagement.sampling.errors.justification'));
        }
        // The rest left untested after a targeted test: only with its justification, kept in the working paper (ISA 530).
        $targeted = null;
        if ($data['method'] === 'targeted') {
            $why = trim((string) ($data['remainder_justification'] ?? ''));
            if ($data['remainder'] === 'none' && mb_strlen($why) < 10) {
                return $refuse('remainder_justification', __('engagement.sampling.errors.remainder_justification'));
            }
            $targeted = ['threshold_type' => $data['threshold_type'], 'threshold_value' => (float) $data['threshold_value'], 'remainder' => $data['remainder'],
                'justification' => $why, 'basis' => $data['basis'] ?? null];
        }
        $year = (int) $data['year'];
        $plan = AuditPlan::of($company, $year);
        // No sample without an approved materiality: its performance materiality, and its version kept on the sample.
        $version = MaterialityVersion::current($company, $year);
        if ($version === null || $version->performance <= 0) {
            return $refuse('assurance', __('engagement.sampling.needs_approved'));
        }

        $tb = null;
        $main = null;
        if (str_starts_with($data['account'], 'tb:') || str_starts_with($data['account'], 'main:')) {
            // An account of the trial balance (`tb:<row>`), or a main account (`main:<class>`: all its sub-accounts): its
            // entries on its natural side, from its own statement or the accounts' file.
            $accounts = RevenueSampling::trialBalanceAccounts(Materiality::run($company, Materiality::report($company, $year)));
            if (str_starts_with($data['account'], 'main:')) {
                $main = collect(RevenueSampling::mainAccounts($accounts))->firstWhere('key', $data['account']);
                $tb = $main === null ? null : ['number' => null, 'name' => $main['name'], 'side' => $main['side'], 'movement' => $main['movement'],
                    'balance' => $main['balance'], 'main_class' => $main['name']];
            } else {
                $tb = collect($accounts)->firstWhere('row', (int) substr($data['account'], 3));
            }
            if ($tb === null) {
                return $refuse('account', __('audit_plan.sampling.errors.no_population'));
            }
            if ($statement !== null) {
                $ext = strtolower($statement->getClientOriginalExtension());
                if ($ext === 'pdf' && ($refusal = AiBudget::refusal($user->id)) !== null) {
                    throw ValidationException::withMessages(['statement' => $refusal]);
                }
                try {
                    $read = $this->reader->read((string) $statement->getRealPath(), $ext);
                } catch (Throwable) {
                    throw ValidationException::withMessages(['statement' => __('audit_plan.sampling.errors.unreadable')]);
                }
                if (($read['usage'] ?? null) !== null) {
                    AiBudget::record($user->id, 'sales_list', $read['usage']);
                }
                $rows = match (true) {
                    ($read['accounts'] ?? []) === [] => RevenueSampling::onSide($read['rows'], $tb['side']),
                    $main !== null                   => RevenueSampling::mainPopulation($read, $main)['rows'],
                    default                          => RevenueSampling::ledgerPopulation($read, $tb['number'], $tb['name'], $tb['side']),
                };
                $source = $statement->getClientOriginalName();
            } else {
                // The accounts' file read for the samples; else the journal already uploaded for the entries' test (2026-12-30).
                $ledger = null;
                $rows = [];
                $source = null;
                foreach ([fn () => $plan->sales, function () use ($plan, &$ledger) {
                    return $ledger = JournalTesting::ledger($plan);
                }] as $file) {
                    if ($rows !== [] || ($file = $file()) === null) {
                        continue;
                    }
                    $rows = $main !== null ? RevenueSampling::mainPopulation($file, $main)['rows']
                        : RevenueSampling::ledgerPopulation($file, $tb['number'], $tb['name'], $tb['side']);
                    $source = $file['name'] ?? null;
                }
                if ($rows === [] && $plan->sales === null && $ledger === null) {
                    return $refuse('account', __('audit_plan.sampling.errors.no_list_for_account'));
                }
            }
            if ($rows === []) {
                return $refuse('account', __('audit_plan.sampling.errors.account_not_in_file', ['account' => trim(($tb['number'] ?? '').' '.$tb['name'])]));
            }
            $name = trim(($tb['number'] ? $tb['number'].' — ' : '').$tb['name']);
        } else {
            if ($plan->sales === null) {
                return $refuse('file', __('audit_plan.sampling.errors.no_list'));
            }
            $population = RevenueSampling::populations($plan->sales)[$data['account']] ?? null;
            if ($population === null || $population['rows'] === []) {
                return $refuse('account', __('audit_plan.sampling.errors.no_population'));
            }
            [$rows, $name, $source] = [$population['rows'], $population['name'], $plan->sales['name'] ?? null];
        }

        $samples = RevenueSampling::samples($plan->sampling);
        $id = 's'.(count($samples) === 0 ? 1 : max(array_map(fn ($x) => (int) substr($x['id'], 1), $samples)) + 1);
        // A ledger of another year: refused, unless the accountant says why.
        $period = Workspace::periodOf($company, $year);
        [$from, $to] = [$period['start']->format('Y-m-d'), $period['end']->format('Y-m-d')];
        $dates = array_values(array_filter(array_map(fn ($d) => preg_match('/^\d{4}-\d{2}-\d{2}/', (string) $d) ? substr((string) $d, 0, 10) : null, array_column($rows, 'date'))));
        $outside = count(array_filter($dates, fn ($d) => $d < $from || $d > $to));
        if ($dates !== [] && $outside * 2 > count($dates) && trim((string) ($data['year_override'] ?? '')) === '') {
            return $refuse('year_override', __('engagement.sampling.errors.other_year', ['count' => $outside, 'total' => count($dates), 'from' => $from, 'to' => $to]));
        }
        $raw = RevenueSampling::draw($rows, $version->performance, $data['assurance'], null, $data['method'], (int) ($data['strata'] ?? 3),
            (float) ($data['expected'] ?? 0), $data['cap_decision'] ?? null, $targeted);
        if (! empty($raw['needs_decision'])) {
            return $refuse('cap_decision', __('engagement.sampling.errors.above_cap', ['n' => number_format($raw['calculated_size']), 'cap' => $raw['cap'],
                'cf' => $raw['achieved_cf_at_cap'] ?? '—']));
        }
        // A targeted test's coverage: of the account's balance in the trial balance when it is one (else of the population).
        if ($raw['targeted'] !== null) {
            $balance = $tb === null ? null : abs((float) ($tb['balance'] ?? 0));
            $base = $balance !== null && $balance > 0.005 ? $balance : (float) $raw['population']['total'];
            $raw['targeted'] += ['coverage_of' => $balance !== null && $balance > 0.005 ? 'balance' : 'population', 'coverage_base' => round($base, 2)];
            $raw['targeted']['coverage'] = $base > 0 ? round($raw['targeted']['total'] / $base * 100, 1) : null;
        }
        $drawn = RevenueSampling::keepRows($raw, $rows) + ['materiality_version_id' => $version->id, 'materiality_version' => $version->version,
            'cap_justification' => trim((string) ($data['cap_justification'] ?? '')) ?: null, 'decided_by' => $raw['cap_decision'] ? $user->name : null,
            'year_override' => trim((string) ($data['year_override'] ?? '')) ?: null];
        $samples[] = ['id' => $id, 'account' => $data['account'], 'account_name' => $name, 'source' => $source, 'results' => [],
            // The account in the trial balance: its side, the year's movement on it and its balance, against the population.
            'tb' => $tb === null ? null : ['side' => $tb['side'], 'movement' => $tb['movement'], 'balance' => $tb['balance'], 'main_class' => $tb['main_class']]
                + ($main === null ? [] : ['accounts' => $main['count']])] + $drawn;
        $plan->sampling = ['samples' => $samples];
        $plan->updated_by = $user->id;
        $plan->save();

        return ['id' => $id, 'error' => null];
    }

    /** The audited amount (and a note) of each entry of a sample: the misstatement and its projection follow. False: no such sample. */
    public function results(Company $company, string $sample, array $data, User $user): bool
    {
        $plan = AuditPlan::of($company, (int) $data['year']);
        $samples = RevenueSampling::samples($plan->sampling);
        $at = array_search($sample, array_column($samples, 'id'), true);
        if ($at === false) {
            return false;
        }
        $results = [];
        foreach (array_map('strval', array_column($samples[$at]['selected'], 'index')) as $i) {
            $audited = $data['audited'][$i] ?? null;
            $note = trim((string) ($data['note'][$i] ?? ''));
            if ($audited !== null || $note !== '') {
                $results[$i] = ['audited' => $audited === null ? null : (float) $audited, 'note' => $note === '' ? null : $note];
            }
        }
        $samples[$at]['results'] = $results;
        if (array_key_exists('deviation', $data)) {
            $samples[$at]['deviation'] = empty($data['deviation']) ? null
                : ['choice' => $data['deviation'], 'note' => trim((string) ($data['deviation_note'] ?? '')), 'by' => $user->name, 'at' => now()->toDateString()];
        }
        $plan->sampling = ['samples' => $samples];
        $plan->updated_by = $user->id;
        $plan->save();

        return true;
    }

    /** Removes a sample. False: no such sample. */
    public function delete(Company $company, int $year, string $sample, User $user): bool
    {
        $plan = AuditPlan::of($company, $year);
        $samples = RevenueSampling::samples($plan->sampling);
        $left = array_values(array_filter($samples, fn ($x) => $x['id'] !== $sample));
        if (count($left) === count($samples)) {
            return false;
        }
        $plan->sampling = ['samples' => $left];
        $plan->updated_by = $user->id;
        $plan->save();

        return true;
    }
}
