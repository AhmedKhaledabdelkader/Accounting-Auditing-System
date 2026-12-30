<?php

namespace App\Services\Documents;

use App\Models\Company;
use App\Models\FinancialReport;
use App\Services\Audit\Materiality;
use App\Services\Portal\Workspace;
use App\Services\Statements\CurrentYearStatements;
use App\Services\Statements\Figure;
use App\Services\Statements\ReportSource;
use App\Services\Statements\ReportStatements;
use App\Support\Hijri;
use Throwable;

/**
 * What the office's documents say about a client's year, read from what the system already holds: the company (name, legal
 * form, registration, city), the office (its profile), the period, the statements of the year (their lines and note numbers)
 * and the classified trial balance's parties (customers, suppliers, related parties, employees, banks) with their balances.
 * Nothing is typed twice; nothing is guessed: a value the system doesn't have is left blank for the document to show.
 */
final class EngagementFacts
{
    /** The statement lines whose accounts are each kind of party (closing balance's side: debit for an asset). */
    private const PARTY_LINES = [
        'customers' => ['sofp.trade_receivables'],
        'suppliers' => ['sofp.trade_payables'],
        'related_parties' => ['sofp.due_from_related_parties', 'sofp.due_to_related_parties', 'sofp.due_to_related_parties_non_current'],
        'employees' => ['sofp.prepayments_other_receivables'],
        'banks' => ['sofp.cash'],
    ];

    private ?array $built = null;
    private bool $builtRead = false;

    public function __construct(public readonly Company $company, public readonly int $year) {}

    /** The values every document can use (strings, as printed). */
    public function values(?\DateTimeInterface $date = null): array
    {
        $c = $this->company;
        $office = $c->office ?? \App\Models\Office::find($c->office_id);
        $o = $office?->documentProfile() ?? ['firm_name' => '', 'firm_title' => '', 'license' => '', 'city' => '', 'address' => '', 'email' => '', 'phone' => '', 'partners' => []];
        $period = Workspace::periodOf($c, $this->year);
        $date ??= now();

        return [
            'office_name' => trim($o['firm_name'].' '.$o['firm_title']),
            'office_name_line1' => $o['firm_name'],
            'office_name_line2' => $o['firm_title'],
            'office_license' => $o['license'],
            'office_address' => $o['address'],
            'office_email' => $o['email'],
            'office_phone' => $o['phone'],
            'company_name' => (string) $c->name_ar,
            'legal_form' => $c->legalFormText(),
            'cr_number' => (string) ($c->cr_number ?? ''),
            'cr_date_hijri' => (string) ($c->cr_date_hijri ?? ''),
            'unified_number' => (string) ($c->unified_number ?? ''),
            'city' => (string) ($c->city ?: $o['city']),
            'year' => (string) $this->year,
            'period_start' => $period['start']->format('d/m/Y'),
            'period_end' => $period['end']->format('d/m/Y'),
            'period_start_text' => Hijri::gregorian($period['start']),
            'period_end_text_plain' => mb_substr(Hijri::gregorian($period['end']), 0, -1),
            'period_end_text' => Hijri::gregorian($period['end']),
            'date' => $date->format('d/m/Y'),
            'date_text' => Hijri::gregorian($date),
            'date_hijri' => Hijri::text($date),
        ];
    }

    public function isLlc(): bool
    {
        return $this->company->legal_form !== 'sole_proprietorship';
    }

    /** The partners as the articles of association list them (name, capital share). */
    public function partners(): array
    {
        $a = (array) ($this->company->profile['articles'] ?? []);
        $capital = (float) ($a['capital'] ?? 0);
        $out = [];
        foreach ((array) ($a['partners'] ?? []) as $p) {
            $share = isset($p['percentage']) && $capital > 0 ? $capital * (float) $p['percentage'] / 100
                : (isset($p['shares'], $a['share_value']) ? (float) $p['shares'] * (float) $a['share_value'] : null);
            $out[] = ['name' => (string) ($p['name'] ?? ''), 'capital' => $share === null ? '' : number_format($share, 0)];
        }

        return $out;
    }

    /* ---------- the statements ---------- */

    public function report(): ?FinancialReport
    {
        return Materiality::report($this->company, $this->year);
    }

    /** The statements of the year as built (the report's, else the trial balance's alone); null without either. */
    public function built(): ?array
    {
        if ($this->builtRead) {
            return $this->built;
        }
        $this->builtRead = true;
        try {
            $report = $this->report();
            if ($report !== null) {
                return $this->built = app(ReportStatements::class)->build($report);
            }
            $run = Materiality::run($this->company, null);

            return $this->built = $run ? app(CurrentYearStatements::class)->build($run, (string) config('financial_statements.template_version', 'sa-ifrs-smes-3'), ['prior' => ['source' => 'none']]) : null;
        } catch (Throwable) {
            return $this->built = null;
        }
    }

    /** A balance-sheet or income-statement line's amount this year (as the statement shows it); null when unknown. */
    public function line(string $key): ?float
    {
        foreach (['financial_position', 'comprehensive_income'] as $st) {
            foreach ($this->built()['statements'][$st] ?? [] as $r) {
                if (($r['key'] ?? null) === $key) {
                    $f = $r['current'] ?? null;

                    return $f instanceof Figure && ! $f->isMissing() ? round($f->amount, 2) : (is_array($f) && isset($f['amount']) ? (float) $f['amount'] : null);
                }
            }
        }

        return null;
    }

    /** The number of a note as the statements number it (null when hidden or unknown), and the last note's. */
    public function noteNumber(string $key): ?int
    {
        foreach ($this->built()['notes'] ?? [] as $n) {
            if (($n['key'] ?? null) === $key) {
                return ($n['visible'] ?? false) ? (int) $n['number'] : null;
            }
        }

        return null;
    }

    public function lastNote(): ?int
    {
        $max = null;
        foreach ($this->built()['notes'] ?? [] as $n) {
            if (($n['visible'] ?? false) && isset($n['number'])) {
                $max = max($max ?? 0, (int) $n['number']);
            }
        }

        return $max;
    }

    /** The going-concern indicators the auditor's report and the partners' resolution speak of. */
    public function goingConcern(): array
    {
        $re = $this->line('sofp.retained_earnings');
        $capital = $this->line('sofp.share_capital');
        $ca = $this->line('sofp.total_current_assets');
        $cl = $this->line('sofp.total_current_liabilities');
        $losses = $re !== null && $re < 0 ? -$re : 0.0;

        return [
            'accumulated_losses' => $losses,
            'capital' => $capital,
            'losses_percent' => $capital ? round($losses * 100 / $capital, 1) : null,
            'losses_half_capital' => $capital !== null && $capital > 0 && $losses >= $capital / 2,
            'working_capital_deficit' => $ca !== null && $cl !== null && $cl > $ca ? round($cl - $ca, 2) : 0.0,
            'net_loss' => ($np = $this->line('is.net_profit')) !== null && $np < 0 ? -$np : 0.0,
        ];
    }

    /* ---------- the parties ---------- */

    /**
     * The accounts of a kind of party with a balance at the year end, largest first: name, number, balance (whole riyals
     * as printed), side (مدين / دائن), opening.
     *
     * @return list<array{name: string, account: string, balance: string, side: string, amount: float, opening: string, closing: string}>
     */
    public function parties(string $kind, ?int $limit = null): array
    {
        if (! isset(self::PARTY_LINES[$kind]) || ($read = $this->source()) === null) {
            return [];
        }
        $profile = $read['profile'];
        $out = [];
        foreach ($read['rows'] as $row) {
            $n = (int) ($row['row'] ?? -1);
            $lines = array_keys((array) ($read['mapping']['rows'][$n]['lines']['closing'] ?? []));
            if (array_intersect($lines, self::PARTY_LINES[$kind]) === [] || ($row['row_type'] ?? 'account') !== 'account' && isset($row['row_type'])) {
                continue;
            }
            $name = trim((string) ($row['account_name'] ?? ''));
            if (preg_match('/مخصص|allowance|provision/iu', $name) || ! $this->isKind($kind, $name, (string) ($row['sub_class'] ?? ''))) {
                continue;
            }
            $closing = (float) ($profile->closing($row) ?? 0.0);
            if (abs($closing) < 0.5) {
                continue;
            }
            $opening = $profile->opening($row);
            $out[] = ['name' => $name, 'account' => (string) ($row['account_number'] ?? ''), 'amount' => $closing,
                'balance' => number_format(abs($closing), 2), 'side' => $closing > 0 ? 'مدين' : 'دائن',
                'opening' => $opening === null ? '' : number_format(abs($opening), 2).($opening < 0 ? ' دائن' : ($opening > 0 ? ' مدين' : '')),
                'closing' => number_format(abs($closing), 2).($closing < 0 ? ' دائن' : ' مدين')];
        }
        usort($out, fn ($a, $b) => abs($b['amount']) <=> abs($a['amount']));
        $limit ??= (int) config('letters.max_parties', 40);

        return array_slice($out, 0, max(1, $limit));
    }

    private ?array $source = null;
    private bool $sourceRead = false;

    /** The classified trial balance read with the report's template (rows, mapping, layout); null without one. */
    private function source(): ?array
    {
        if ($this->sourceRead) {
            return $this->source;
        }
        $this->sourceRead = true;
        $report = $this->report();
        $run = Materiality::run($this->company, $report);
        if ($run === null) {
            return null;
        }
        try {
            return $this->source = app(ReportSource::class)->read($run, (string) ($report?->template_version ?: config('financial_statements.template_version', 'sa-ifrs-smes-3')));
        } catch (Throwable) {
            return null;
        }
    }

    /** Within a line, the accounts that are this kind of party: banks (not the cash box), employees' advances and custody. */
    private function isKind(string $kind, string $name, string $subClass): bool
    {
        return match ($kind) {
            'banks' => ! preg_match('/صندوق|نقدية بالخزينة|خزينة|عهد/u', $name) && (bool) preg_match('/بنك|مصرف|الراجحي|الأهلي|الاهلي|الرياض|الإنماء|الانماء|البلاد|ساب|الجزيرة|الفرنسي|العربي|bank/iu', $name.' '.$subClass),
            'employees' => (bool) preg_match('/عهد|عهده|سلف|سلفة|موظف|العاملين/u', $name.' '.$subClass),
            default => true,
        };
    }

    /** A dormant year: no revenue and no bank account in the trial balance. */
    public function dormant(): bool
    {
        $rev = $this->line('is.revenue');

        return ($rev === null || abs($rev) < 0.5) && $this->parties('banks', 1) === [] && $this->built() !== null;
    }
}
