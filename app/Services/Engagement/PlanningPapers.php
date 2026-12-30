<?php

namespace App\Services\Engagement;

use App\Models\AdjustingEntry;
use App\Models\AuditPlan;
use App\Models\AuditRisk;
use App\Models\Company;
use App\Models\MaterialityVersion;
use App\Services\Access\Team;
use App\Services\Audit\AuditProcedures;
use App\Services\Audit\Materiality;
use App\Services\Audit\RevenueSampling;
use App\Services\Documents\EngagementFacts;
use App\Services\Portal\Workspace;
use Carbon\CarbonImmutable;

/**
 * The planning papers that were «قريبًا» (2026-12-07): understanding the entity (ISA 315), the internal control evaluation
 * (ISA 315 Appendix 3 / ISA 265) and the planning memo (ISA 300).
 *
 * The office's rule: whatever the trial balance and the client's documents already say is read from them, never asked again
 * («أي حاجة يحاول يفهمها من الميزان والمستندات»). So each paper comes with what was found — the registration, the articles,
 * the trial balance's accounts, last year's statements and policies, the materiality, the risks, the team — and its texts
 * suggested from it; the accountant confirms or edits, and only what they saved counts towards completing the step.
 */
final class PlanningPapers
{
    /** The understanding's text fields; the required ones complete the step with the policies' assessment and the analytics' conclusion. */
    public const UNDERSTANDING_FIELDS = ['nature', 'revenue', 'customers_suppliers', 'ownership', 'governance', 'regulatory', 'related_parties', 'it_environment', 'going_concern'];

    public const UNDERSTANDING_REQUIRED = ['nature', 'revenue', 'ownership', 'governance', 'regulatory'];

    /** The memo's dates, in order; the three marked complete the memo with the approach. */
    public const MEMO_DATES = ['planning_meeting', 'interim_visit', 'fieldwork_start', 'fieldwork_end', 'manager_review', 'partner_review', 'report_deadline', 'filing_deadline'];

    public const MEMO_DATES_REQUIRED = ['fieldwork_start', 'fieldwork_end', 'report_deadline'];

    public const MEMO_TEXTS = ['strategy', 'experts', 'communications', 'other'];

    /** A change of a line from last year that asks for an explanation: at least the performance materiality and 10%. */
    public const FLUCTUATION_PCT = 10.0;

    public function __construct(private readonly Materiality $materiality) {}

    /** @var array<string, array> Materiality::build() once per client and year */
    private array $builds = [];

    /** The year's classified trial balance (the report's run, else the client's latest). */
    private function run(Company $company, array $m): ?\App\Models\ClassificationRun
    {
        return $m['run'] ?? Materiality::run($company, $m['report'] ?? null);
    }

    private function built(Company $company, int $year): array
    {
        return $this->builds["{$company->id}:{$year}"] ??= $this->materiality->build($company, $year);
    }

    /* ======================= understanding the entity (ISA 315) ======================= */

    public function understanding(Company $company, int $year): array
    {
        $plan = AuditPlan::of($company, $year);
        $saved = (array) ($plan->understanding ?? []);
        $m = $this->built($company, $year);
        $facts = new EngagementFacts($company, $year);
        $tb = RevenueSampling::trialBalanceAccounts($this->run($company, $m));
        $main = RevenueSampling::mainAccounts($tb);
        $profile = $this->profile($company, $year, $m);
        $analytics = $this->analytics($m, MaterialityVersion::current($company, $year), (array) ($saved['explanations'] ?? []));
        $suggested = $this->suggestUnderstanding($company, $profile, $m, $main, $facts, $analytics);

        $fields = [];
        foreach (self::UNDERSTANDING_FIELDS as $f) {
            $value = trim((string) ($saved[$f] ?? ''));
            $fields[$f] = ['value' => $value !== '' ? $value : $suggested[$f]['text'], 'saved' => $value !== '', 'suggested' => $suggested[$f]['text'],
                'sources' => $suggested[$f]['sources'], 'required' => in_array($f, self::UNDERSTANDING_REQUIRED, true)];
        }
        $policies = $this->policies($m['report'] ?? null);
        $done = self::understandingDone($saved, self::significantKeys($analytics));

        return ['year' => $year, 'fields' => $fields, 'profile' => $profile, 'policies' => $policies,
            'policies_assessment' => $saved['policies_assessment'] ?? null, 'policies_comment' => (string) ($saved['policies_comment'] ?? ''),
            'analytics' => $analytics, 'analytics_conclusion' => (string) ($saved['analytics_conclusion'] ?? ''),
            'analytics_conclusion_suggested' => $this->conclusionSuggestion($analytics),
            'unexplained' => $done['unexplained'], 'started' => $done['started'], 'complete' => $done['complete'], 'missing' => $done['missing'],
            'updated_at' => $saved === [] ? null : $plan->updated_at?->toIso8601String()];
    }

    /** The lines of the analytics that ask for an explanation. */
    public static function significantKeys(array $analytics): array
    {
        return array_values(array_map(fn ($r) => $r['key'], array_filter($analytics['rows'], fn ($r) => $r['significant'])));
    }

    /**
     * Whether the understanding is done, from what was saved alone: the required texts, the policies' assessment, an
     * explanation for each significant change (those of the figures now, else those stored when it was saved) and the conclusion.
     *
     * @return array{started: bool, complete: bool, unexplained: int, missing: list<string>}
     */
    public static function understandingDone(array $saved, ?array $significant = null): array
    {
        $missing = [];
        foreach (self::UNDERSTANDING_REQUIRED as $f) {
            if (trim((string) ($saved[$f] ?? '')) === '') {
                $missing[] = "field:{$f}";
            }
        }
        if (! in_array($saved['policies_assessment'] ?? null, ['appropriate', 'changes_needed'], true)) {
            $missing[] = 'policies_assessment';
        }
        if (($saved['policies_assessment'] ?? null) === 'changes_needed' && trim((string) ($saved['policies_comment'] ?? '')) === '') {
            $missing[] = 'policies_comment';
        }
        $explained = (array) ($saved['explanations'] ?? []);
        $unexplained = count(array_filter($significant ?? (array) ($saved['significant'] ?? []), fn ($k) => trim((string) ($explained[$k] ?? '')) === ''));
        if ($unexplained > 0) {
            $missing[] = 'explanations';
        }
        if (trim((string) ($saved['analytics_conclusion'] ?? '')) === '') {
            $missing[] = 'analytics_conclusion';
        }

        return ['started' => $saved !== [], 'complete' => $missing === [], 'unexplained' => $unexplained, 'missing' => $missing];
    }

    /** @return array{started: bool, complete: bool, unanswered: int, missing: list<string>} */
    public static function controlsDone(array $saved): array
    {
        $answers = (array) ($saved['answers'] ?? []);
        $unanswered = 0;
        foreach ((array) config('internal_control.components') as $c) {
            foreach (array_keys($c['questions']) as $code) {
                $unanswered += in_array($answers[$code]['answer'] ?? null, (array) config('internal_control.answers'), true) ? 0 : 1;
            }
        }
        $approach = in_array($saved['approach'] ?? null, (array) config('internal_control.approaches'), true) ? $saved['approach'] : null;
        $missing = [];
        if ($unanswered > 0) {
            $missing[] = 'answers';
        }
        if ($approach === null) {
            $missing[] = 'approach';
        }
        if ($approach === 'combined' && trim((string) ($saved['reliance'] ?? '')) === '') {
            $missing[] = 'reliance';
        }

        return ['started' => $saved !== [], 'complete' => $missing === [], 'unanswered' => $unanswered, 'missing' => $missing];
    }

    /** @return array{started: bool, complete: bool, missing: list<string>} */
    public static function memoDone(array $saved, bool $materialityApproved): array
    {
        $missing = [];
        foreach (self::MEMO_DATES_REQUIRED as $d) {
            if (empty($saved['dates'][$d])) {
                $missing[] = "date:{$d}";
            }
        }
        if (trim((string) ($saved['strategy'] ?? '')) === '') {
            $missing[] = 'strategy';
        }
        if (! $materialityApproved) {
            $missing[] = 'materiality';
        }
        $order = array_values(array_filter([$saved['dates']['fieldwork_start'] ?? null, $saved['dates']['fieldwork_end'] ?? null, $saved['dates']['report_deadline'] ?? null]));
        $sorted = $order;
        sort($sorted);
        if (count($order) === 3 && $order !== $sorted) {
            $missing[] = 'dates_order';
        }

        return ['started' => $saved !== [], 'complete' => $missing === [], 'missing' => $missing];
    }

    /** What is known of the client without asking: its registration, articles, period, framework, size. */
    private function profile(Company $company, int $year, array $m): array
    {
        $reg = (array) ($company->profile['registration'] ?? []);
        $articles = (array) ($company->profile['articles'] ?? []);
        $period = Workspace::periodOf($company, $year);
        $source = $m['report']?->prior_figures['source'] ?? 'none';
        $partners = [];
        foreach ((array) ($articles['partners'] ?? []) as $p) {
            $partners[] = ['name' => (string) ($p['name'] ?? ''), 'nationality' => (string) ($p['nationality'] ?? ''),
                'percentage' => isset($p['percentage']) && is_numeric($p['percentage']) ? (float) $p['percentage'] : null];
        }

        return [
            'name' => (string) $company->name_ar,
            'legal_form' => $company->legalFormText(),
            'cr_number' => (string) ($company->cr_number ?: ($reg['number'] ?? '')),
            'cr_date' => substr((string) ($company->cr_date ?: ($reg['issue_date'] ?? '')), 0, 10),
            'activity' => trim((string) ($company->activity ?: ($reg['activity'] ?? ''))),
            'city' => (string) ($company->city ?: ($reg['city'] ?? '')),
            'branches' => $company->branches,
            'capital' => isset($articles['capital']) ? (float) $articles['capital'] : null,
            'partners' => $partners,
            'framework' => (string) ($company->framework ?? ''),
            'currency' => (string) ($company->currency ?: 'SAR'),
            'period_start' => $period['start']->format('Y-m-d'),
            'period_end' => $period['end']->format('Y-m-d'),
            'first_year' => $source === 'none',
            'documents' => ['registration' => ! empty($reg['file']), 'articles' => ! empty($articles['file']), 'trial_balance' => ($m['run'] ?? null) !== null,
                'prior_statements' => in_array($source, ['statements', 'report'], true)],
            'figures' => $m['figures'] ?? [],
        ];
    }

    /** The understanding's texts as the data gives them, each with where it was read. */
    private function suggestUnderstanding(Company $company, array $p, array $m, array $main, EngagementFacts $facts, array $analytics): array
    {
        $n = fn ($v) => number_format((float) $v, 0);
        $f = $m['figures'] ?? [];
        $prior = $m['prior'] ?? [];
        $out = array_fill_keys(self::UNDERSTANDING_FIELDS, ['text' => '', 'sources' => []]);

        // The nature: the registration's activity, the form, the city, the size of the year.
        $lines = [];
        if ($p['activity'] !== '') {
            $lines[] = 'تعمل المنشأة في: '.$p['activity'].'.';
        }
        $lines[] = trim('الشكل النظامي: '.$p['legal_form'].($p['cr_number'] !== '' ? '، سجل تجاري رقم '.$p['cr_number'] : '').($p['cr_date'] !== '' ? ' بتاريخ '.$p['cr_date'] : '')
            .($p['city'] !== '' ? '، المدينة: '.$p['city'] : '')).'.';
        if (isset($f['revenue'])) {
            $lines[] = 'إيرادات السنة '.$n($f['revenue']).' ريال'.(! empty($prior['revenue']) ? ' مقابل '.$n($prior['revenue']).' ريال في السنة السابقة' : '')
                .(isset($f['total_assets']) ? '، وإجمالي الأصول '.$n($f['total_assets']).' ريال' : '').'.';
        }
        if (isset($f['net_profit'])) {
            $lines[] = ($f['net_profit'] >= 0 ? 'صافي ربح السنة ' : 'صافي خسارة السنة ').$n(abs($f['net_profit'])).' ريال.';
        }
        $out['nature'] = ['text' => implode("\n", $lines), 'sources' => array_values(array_filter([$p['documents']['registration'] ? 'registration' : null, 'trial_balance']))];

        // The revenue: the trial balance's revenue accounts, largest first.
        // Discounts and returns are deductions from revenue, said apart (not a source).
        $all = $this->accountsOf($main, fn ($name) => preg_match('/إيراد|مبيعات|ايراد/u', $name) && ! preg_match('/أخرى|اخرى|تكلفة/u', $name));
        $contra = fn ($a) => (bool) preg_match('/خصم|خصميات|مردود|مسموحات/u', $a['name']);
        $revenue = array_values(array_filter($all, fn ($a) => ! $contra($a)));
        $deductions = array_values(array_filter($all, $contra));
        if ($revenue !== []) {
            $total = array_sum(array_column($revenue, 'amount'));
            $parts = array_map(fn ($a) => $a['name'].' ('.$n($a['amount']).($total > 0 ? '، '.round($a['amount'] * 100 / $total).'%' : '').')', array_slice($revenue, 0, 6));
            $text = 'مصادر الإيرادات حسب ميزان المراجعة: '.implode('، ', $parts).'.';
            if ($deductions !== []) {
                $text .= "\n".'وتُخصم منها: '.implode('، ', array_map(fn ($a) => $a['name'].' ('.$n($a['amount']).')', $deductions)).'.';
            }
            $out['revenue'] = ['text' => $text."\n".'يُعترف بالإيراد عند انتقال السيطرة على البضاعة أو أداء الخدمة للعميل.',
                'sources' => ['trial_balance']];
        }

        // Customers and suppliers: how many accounts, the largest balances. The customers' and suppliers' analyses the
        // client uploaded, once tied to the trial balance (2026-12-21, the full-cycle example: one control account read
        // «1 customer, the three largest 100%»): each party, the largest, and those on the other side.
        $cs = [];
        $sources = ['trial_balance'];
        $analyses = (array) (($m['report'] ?? null)?->party_analysis['kinds'] ?? []);
        foreach (['customers' => ['العملاء', 'receivables'], 'suppliers' => ['الموردين', 'payables']] as $kind => [$word, $analysisKind]) {
            $a = $analyses[$analysisKind] ?? null;
            if (($a['status'] ?? null) === 'reconciled' && ($a['parties'] ?? []) !== []) {
                $natural = $analysisKind === 'receivables' ? 'debit' : 'credit';
                $own = array_values(array_filter($a['parties'], fn ($x) => ($x['side'] ?? null) === $natural));
                usort($own, fn ($x, $y) => abs((float) $y['balance']) <=> abs((float) $x['balance']));
                $top = array_slice($own, 0, 3);
                $sum = array_sum(array_map(fn ($x) => abs((float) $x['balance']), $own));
                $topSum = array_sum(array_map(fn ($x) => abs((float) $x['balance']), $top));
                $other = count($a['parties']) - count($own);
                $cs[] = 'عدد '.$word.' بأرصدة في نهاية السنة حسب تحليل '.$word.' المطابق لميزان المراجعة '.count($a['parties'])
                    .'، أكبرها: '.implode('، ', array_map(fn ($x) => $x['name'].' ('.$n(abs((float) $x['balance'])).')', $top))
                    .($sum > 0 && count($own) > 3 ? '، وتمثل الثلاثة الأكبر '.round($topSum * 100 / $sum).'% من الأرصدة.' : '.')
                    .($other > 0 ? ' منهم '.$other.' برصيد بعكس طبيعته ('.(($a['accepted'] ?? false) ? 'أعيد تبويبه' : 'يحتاج إعادة تبويب').').' : '');
                $sources = ['party_analysis', 'trial_balance'];
                continue;
            }
            $parties = $facts->parties($kind);
            if ($parties !== []) {
                $top = array_slice($parties, 0, 3);
                $sum = array_sum(array_column($parties, 'amount'));
                $topSum = array_sum(array_column($top, 'amount'));
                $cs[] = 'عدد حسابات '.$word.' بأرصدة في نهاية السنة '.count($parties).'، أكبرها: '.implode('، ', array_map(fn ($x) => $x['name'].' ('.$x['balance'].')', $top))
                    .($sum > 0 ? '، وتمثل الثلاثة الأكبر '.round($topSum * 100 / $sum).'% من الرصيد.' : '.');
            }
        }
        if ($cs !== []) {
            $out['customers_suppliers'] = ['text' => implode("\n", $cs), 'sources' => $sources];
        }

        // The ownership: the articles' partners and capital.
        if ($p['partners'] !== []) {
            $own = array_map(fn ($x) => $x['name'].($x['nationality'] !== '' ? ' ('.$x['nationality'].')' : '').($x['percentage'] !== null ? ' بنسبة '.rtrim(rtrim(number_format($x['percentage'], 2), '0'), '.').'%' : ''), $p['partners']);
            $out['ownership'] = ['text' => 'الملاك حسب عقد التأسيس: '.implode('، ', $own).'.'.($p['capital'] ? "\n".'رأس المال '.$n($p['capital']).' ريال.' : ''), 'sources' => ['articles']];
        } elseif ($company->legal_form === 'sole_proprietorship') {
            $owner = trim((string) ($company->profile['registration']['owner_name'] ?? ''));
            $out['ownership'] = ['text' => 'مؤسسة فردية'.($owner !== '' ? ' مملوكة لـ '.$owner : '').'.', 'sources' => $owner !== '' ? ['registration'] : []];
        }

        // The governance: who manages it, as the form implies (the accountant names the managers).
        $out['governance'] = ['text' => $company->legal_form === 'sole_proprietorship'
            ? 'يدير المالك المنشأة ويعتمد معاملاتها، ولا يوجد مجلس إدارة؛ المالك هو المكلف بالحوكمة.'
            : 'تُدار الشركة بواسطة المدير (المديرين) المعيّنين وفق عقد التأسيس، والشركاء هم المكلفون بالحوكمة ويعتمدون القوائم المالية في اجتماع الشركاء.',
            'sources' => array_values(array_filter([$p['documents']['articles'] ? 'articles' : null]))];

        // The regulatory frame: the framework, the Companies Law, zakat or tax, VAT, labour.
        $zakatTax = $m['report']?->zakat_tax ?? [];
        $saudi = $zakatTax['inputs']['saudi_share'] ?? null;
        if ($saudi === null && $p['partners'] !== [] && array_filter($p['partners'], fn ($x) => $x['nationality'] === '') === []) {
            // The articles name every partner's nationality: all Saudi (or GCC) → zakat in full, none → income tax.
            $saudiOnes = array_filter($p['partners'], fn ($x) => preg_match('/سعود|خليج|كويت|إمارات|امارات|بحرين|قطر|عمان|عُمان/u', $x['nationality']));
            $saudi = count($saudiOnes) === count($p['partners']) ? 100 : ($saudiOnes === [] ? 0 : 50);
        }
        $frame = ['تُعد القوائم المالية وفق '.($p['framework'] === 'ifrs' ? 'المعايير الدولية للتقرير المالي المعتمدة في المملكة العربية السعودية' : 'المعيار الدولي للتقرير المالي للمنشآت الصغيرة والمتوسطة المعتمد في المملكة العربية السعودية').'.'];
        if ($company->legal_form !== 'sole_proprietorship') {
            $frame[] = 'تخضع الشركة لنظام الشركات وعقد تأسيسها.';
        }
        $frame[] = match (true) {
            $saudi !== null && (float) $saudi >= 100 => 'تخضع للزكاة بالكامل لدى هيئة الزكاة والضريبة والجمارك.',
            $saudi !== null && (float) $saudi <= 0 => 'تخضع لضريبة الدخل لدى هيئة الزكاة والضريبة والجمارك.',
            $saudi !== null => 'تخضع للزكاة عن حصة الشركاء السعوديين وضريبة الدخل عن حصة غير السعوديين.',
            default => 'تخضع للزكاة و/أو ضريبة الدخل لدى هيئة الزكاة والضريبة والجمارك حسب جنسية الملاك.',
        };
        $frame[] = 'تخضع لنظام ضريبة القيمة المضافة ونظام العمل ونظام التأمينات الاجتماعية.';
        $out['regulatory'] = ['text' => implode("\n", $frame), 'sources' => array_values(array_filter([$p['documents']['articles'] ? 'articles' : null, 'trial_balance']))];

        // Related parties: the trial balance's accounts.
        $rp = $facts->parties('related_parties');
        if ($rp !== []) {
            $out['related_parties'] = ['text' => 'أرصدة الأطراف ذات العلاقة في ميزان المراجعة: '.implode('، ', array_map(fn ($x) => $x['name'].' ('.$x['balance'].' '.$x['side'].')', array_slice($rp, 0, 8))).'.',
                'sources' => ['trial_balance']];
        }

        // The IT environment: what the trial balance's file says (the accountant names the system).
        $out['it_environment'] = ['text' => 'تُسجَّل المعاملات في نظام محاسبي آلي، وميزان المراجعة المستلم يحتوي '.count($this->flatAccounts($main)).' حسابًا بأرصدة أو حركة في السنة.',
            'sources' => ['trial_balance']];

        // Going concern: the statements' indicators.
        $gc = $facts->goingConcern();
        $ind = [];
        if ($gc['net_loss'] > 0) {
            $ind[] = 'صافي خسارة السنة '.$n($gc['net_loss']).' ريال';
        }
        if ($gc['accumulated_losses'] > 0) {
            $ind[] = 'خسائر متراكمة '.$n($gc['accumulated_losses']).' ريال'.($gc['losses_half_capital'] ? ' (تبلغ نصف رأس المال أو أكثر)' : '');
        }
        if ($gc['working_capital_deficit'] > 0) {
            $ind[] = 'عجز في رأس المال العامل '.$n($gc['working_capital_deficit']).' ريال';
        }
        $out['going_concern'] = ['text' => $ind === [] ? 'لا توجد مؤشرات من الأرقام على شك في قدرة المنشأة على الاستمرار (لا خسائر متراكمة ولا عجز في رأس المال العامل).'
            : 'مؤشرات تحتاج تقييمًا: '.implode('، ', $ind).'.', 'sources' => ['trial_balance']];

        // The figures in the company's currency (2026-12-08).
        return array_map(fn ($x) => ['text' => \App\Support\Currency::localize($x['text'], $company->currency)] + $x, $out);
    }

    /** The trial balance's accounts of the main classes a test picks, largest first: [name, amount]. */
    private function accountsOf(array $main, callable $classTest): array
    {
        $out = [];
        foreach ($main as $g) {
            if (! $classTest($g['name'])) {
                continue;
            }
            foreach ($g['accounts'] as $a) {
                $amount = abs((float) ($a['movement'] ?? $a['balance']));
                if ($amount > 0.005) {
                    $out[] = ['name' => $a['name'], 'amount' => $amount];
                }
            }
        }
        usort($out, fn ($x, $y) => $y['amount'] <=> $x['amount']);

        return $out;
    }

    private function flatAccounts(array $main): array
    {
        return array_merge([], ...array_map(fn ($g) => $g['accounts'], $main));
    }

    /** Last year's accounting policies as the policies note numbers them (3-1, 3-2…). */
    private function policies($report): array
    {
        if ($report === null) {
            return [];
        }
        try {
            $notes = app(\App\Services\Statements\ReportStatements::class)->build($report)['notes'] ?? [];
        } catch (\Throwable) {
            return [];
        }
        $note = collect($notes)->firstWhere('key', 'policies');
        $out = [];
        foreach ((array) ($note['blocks'] ?? []) as $b) {
            if (($b['style'] ?? null) === 'heading' && ! empty($b['number']) && trim((string) ($b['text_ar'] ?? '')) !== '') {
                $out[] = ['number' => (string) $b['number'], 'title' => trim((string) $b['text_ar'])];
            }
        }

        return $out;
    }

    /**
     * The preliminary analytical procedures (ISA 315.A27, ISA 520): every line of the statements against last year, the
     * changes at or above the performance materiality and 10% marked for an explanation, and the main ratios of both years.
     */
    public function analytics(array $m, ?MaterialityVersion $version, array $explanations = []): array
    {
        $threshold = $version?->performance ?? $m['performance'] ?? null;
        $rows = [];
        foreach ((array) ($m['lines'] ?? []) as $key => $l) {
            $cur = (float) $l['amount'];
            $pr = $l['prior'];
            if (abs($cur) < 0.005 && ($pr === null || abs((float) $pr) < 0.005)) {
                continue;
            }
            $change = $pr === null ? null : round($cur - (float) $pr, 2);
            $pct = $pr === null || abs((float) $pr) < 0.005 ? null : round($change * 100 / abs((float) $pr), 1);
            $significant = ! $l['total'] && $change !== null && $threshold !== null && abs($change) >= $threshold && ($pct === null || abs($pct) >= self::FLUCTUATION_PCT);
            $rows[] = ['key' => $key, 'label' => $l['label'], 'current' => round($cur, 2), 'prior' => $pr === null ? null : round((float) $pr, 2), 'change' => $change,
                'pct' => $pct, 'total' => (bool) $l['total'], 'significant' => $significant, 'explanation' => (string) ($explanations[$key] ?? '')];
        }

        $line = fn (string $k, string $which) => ($m['lines'][$k][$which === 'current' ? 'amount' : 'prior'] ?? null);
        $ratio = function (?float $a, ?float $b, bool $pct = true) {
            if ($a === null || $b === null || abs($b) < 0.005) {
                return null;
            }

            return round($a / $b * ($pct ? 100 : 1), $pct ? 1 : 2);
        };
        $ratios = [];
        foreach (['current', 'prior'] as $w) {
            $rev = $line('is.revenue', $w);
            $ratios['gross_margin'][$w] = $ratio($line('is.gross_profit', $w), $rev);
            $ratios['net_margin'][$w] = $ratio($line('is.net_profit', $w), $rev);
            $ratios['current_ratio'][$w] = $ratio($line('sofp.total_current_assets', $w), $line('sofp.total_current_liabilities', $w), false);
            $ratios['debt_to_equity'][$w] = $ratio($line('sofp.total_liabilities', $w), $line('sofp.total_equity', $w), false);
            $rec = $line('sofp.trade_receivables', $w);
            $ratios['receivable_days'][$w] = $rec !== null && $rev ? round($rec / $rev * 365) : null;
            $inv = $line('sofp.inventory', $w);
            $cogs = $line('is.cost_of_revenue', $w);
            $ratios['inventory_days'][$w] = $inv !== null && $cogs ? round($inv / abs($cogs) * 365) : null;
        }
        $units = ['gross_margin' => '%', 'net_margin' => '%', 'current_ratio' => 'x', 'debt_to_equity' => 'x', 'receivable_days' => 'days', 'inventory_days' => 'days'];
        $list = [];
        foreach ($ratios as $k => $v) {
            if ($v['current'] !== null || $v['prior'] !== null) {
                $list[] = ['key' => $k, 'current' => $v['current'], 'prior' => $v['prior'], 'unit' => $units[$k]];
            }
        }

        return ['threshold' => $threshold, 'threshold_basis' => $version ? 'approved_performance' : 'computed_performance', 'pct' => self::FLUCTUATION_PCT,
            'has_prior' => array_filter(array_column($rows, 'prior'), fn ($x) => $x !== null) !== [], 'rows' => $rows, 'ratios' => $list];
    }

    private function conclusionSuggestion(array $a): string
    {
        $sig = array_values(array_filter($a['rows'], fn ($r) => $r['significant']));
        if (! $a['has_prior']) {
            return 'لا توجد أرقام مقارنة للسنة السابقة، فاقتصرت الإجراءات التحليلية الأولية على فحص معقولية أرصدة السنة الحالية ونسبها.';
        }
        if ($sig === []) {
            return 'لم تظهر الإجراءات التحليلية الأولية تغيرات جوهرية غير متوقعة عن السنة السابقة تستدعي إجراءات إضافية.';
        }

        return 'أظهرت الإجراءات التحليلية الأولية '.count($sig).' تغيرًا جوهريًا عن السنة السابقة ('.implode('، ', array_map(fn ($r) => $r['label'], array_slice($sig, 0, 5)))
            .')، وتم الحصول على تفسيرات الإدارة لها، وأُخذت في الحسبان عند تقييم المخاطر وتصميم إجراءات المراجعة.';
    }

    /** The understanding as saved (a field left empty is cleared). */
    public static function understandingRules(): array
    {
        $rules = ['year' => ['required', 'integer', 'between:2000,2100'],
            'policies_assessment' => ['nullable', 'in:appropriate,changes_needed'], 'policies_comment' => ['nullable', 'string', 'max:5000'],
            'analytics_conclusion' => ['nullable', 'string', 'max:5000'],
            'explanations' => ['nullable', 'array', 'max:200'], 'explanations.*' => ['nullable', 'string', 'max:2000']];
        foreach (self::UNDERSTANDING_FIELDS as $f) {
            $rules[$f] = ['nullable', 'string', 'max:5000'];
        }

        return $rules;
    }

    /* ======================= internal control (ISA 315 / 265) ======================= */

    public function controls(Company $company, int $year): array
    {
        $plan = AuditPlan::of($company, $year);
        $saved = (array) ($plan->controls ?? []);
        $answers = (array) ($saved['answers'] ?? []);
        $components = [];
        $unanswered = 0;
        foreach ((array) config('internal_control.components') as $ck => $c) {
            $qs = [];
            $no = 0;
            $count = 0;
            foreach ($c['questions'] as $code => [$q, $weak, $rec]) {
                $a = $answers[$code] ?? [];
                $answer = in_array($a['answer'] ?? null, config('internal_control.answers'), true) ? $a['answer'] : null;
                $unanswered += $answer === null ? 1 : 0;
                $no += $answer === 'no' ? 1 : 0;
                $count += $answer !== null ? 1 : 0;
                $qs[] = ['code' => $code, 'text' => $q, 'answer' => $answer, 'how' => (string) ($a['how'] ?? ''), 'weakness' => $weak, 'recommendation' => $rec];
            }
            $components[] = ['key' => $ck, 'title' => $c['title'], 'hint' => $c['hint'], 'questions' => $qs,
                'conclusion' => $count < count($qs) ? null : ($no === 0 ? 'effective' : ($no * 2 >= count($qs) ? 'deficient' : 'partly'))];
        }

        $observations = $this->controlObservations($company, $year);
        $weaknesses = array_values((array) ($saved['weaknesses'] ?? []));
        $approach = in_array($saved['approach'] ?? null, config('internal_control.approaches'), true) ? $saved['approach'] : null;
        // A question answered «no» without its weakness recorded: suggested (by its code), not added for the accountant.
        $recorded = array_filter(array_column($weaknesses, 'source'));
        $suggest = [];
        foreach ($components as $c) {
            foreach ($c['questions'] as $q) {
                if ($q['answer'] === 'no' && ! in_array($q['code'], $recorded, true)) {
                    $suggest[] = ['source' => $q['code'], 'component' => $c['key'], 'text' => $q['weakness'], 'recommendation' => $q['recommendation'], 'severity' => 'other'];
                }
            }
        }
        foreach ($observations as $o) {
            if (! in_array($o['source'], $recorded, true)) {
                $suggest[] = ['source' => $o['source'], 'component' => $o['component'], 'text' => $o['weakness'], 'recommendation' => $o['recommendation'], 'severity' => $o['severity']];
            }
        }
        $done = self::controlsDone($saved);
        $missing = $done['missing'];

        return ['year' => $year, 'components' => $components, 'observations' => $observations, 'weaknesses' => $weaknesses, 'suggested_weaknesses' => $suggest,
            'approach' => $approach, 'reliance' => (string) ($saved['reliance'] ?? ''), 'conclusion' => (string) ($saved['conclusion'] ?? ''),
            'unanswered' => $unanswered, 'started' => $saved !== [], 'complete' => $missing === [], 'missing' => $missing,
            'in_letter' => count(array_filter($weaknesses, fn ($w) => ! empty($w['in_letter'])))];
    }

    /**
     * What the year's figures say of the controls, before any question: accounts with a balance against their nature (a
     * customer in credit, a supplier in debit, a cash account overdrawn), accounts left unclassified, last year's figures
     * restated, and the adjusting entries the audit proposed (the client's closing missed them).
     */
    public function controlObservations(Company $company, int $year): array
    {
        $m = $this->built($company, $year);
        $tb = RevenueSampling::trialBalanceAccounts($this->run($company, $m));
        $out = [];
        $against = array_values(array_filter($tb, fn ($a) => $a['sub_class'] !== null && $a['balance'] < -0.005));
        usort($against, fn ($x, $y) => $x['balance'] <=> $y['balance']);
        $listed = array_map(fn ($a) => $a['name'].' ('.number_format(abs($a['balance']), 0).')', $against);
        // A customer in credit or a supplier in debit inside one control account shows only in the customers' and suppliers'
        // analyses (2026-12-21, the full-cycle example: the bank overdraft was the only one named).
        foreach ((array) (($m['report'] ?? null)?->party_analysis['kinds'] ?? []) as $kind => $a) {
            if (($a['status'] ?? null) !== 'reconciled') {
                continue;
            }
            $natural = $kind === 'receivables' ? 'debit' : 'credit';
            foreach ($a['parties'] ?? [] as $x) {
                if (($x['side'] ?? $natural) !== $natural) {
                    $listed[] = $x['name'].' ('.($kind === 'receivables' ? 'عميل دائن' : 'مورد مدين').' '.number_format(abs((float) $x['balance']), 0).')';
                    $against[] = $x;
                }
            }
        }
        if ($against !== []) {
            $names = implode('، ', array_slice($listed, 0, 6));
            $out[] = ['source' => 'tb_reverse_balances', 'component' => 'information', 'severity' => count($against) >= 10 ? 'significant' : 'other', 'count' => count($against),
                'finding' => 'أرصدة عكس طبيعتها في ميزان المراجعة وتحليلات العملاء والموردين (العدد: '.count($against).')، منها: '.$names.'.',
                'weakness' => 'وجود أرصدة عكس طبيعتها (العدد: '.count($against).'، مثل عملاء دائنين أو موردين مدينين)، مما يدل على قصور في التسويات الدورية والتوجيه المحاسبي.',
                'recommendation' => 'مراجعة الحسابات ذات الأرصدة العكسية وتسويتها أو إعادة تبويبها، وإجراء تسويات شهرية لحسابات العملاء والموردين.'];
        }
        $unclassified = ($run = $this->run($company, $m)) ? count(array_filter((array) ($run->result['data'] ?? []), fn ($r) => ($r['row_type'] ?? 'account') === 'account' && ($r['sub_class'] ?? null) === null)) : 0;
        if ($unclassified > 0) {
            $out[] = ['source' => 'tb_unclassified', 'component' => 'information', 'severity' => 'other', 'count' => $unclassified,
                'finding' => $unclassified.' حساب في الميزان بلا تصنيف واضح.',
                'weakness' => 'دليل الحسابات يحتوي حسابات غير واضحة الطبيعة أو مسميات عامة يصعب تبويبها في القوائم المالية.',
                'recommendation' => 'مراجعة دليل الحسابات وتسمية الحسابات بما يعكس طبيعتها وربط كل حساب ببند القوائم المالية.'];
        }
        $entries = AdjustingEntry::withoutGlobalScopes()->where('company_id', $company->id)->where('year', $year)->count();
        if ($entries > 0) {
            $out[] = ['source' => 'audit_entries', 'component' => 'information', 'severity' => $entries >= 5 ? 'significant' : 'other', 'count' => $entries,
                'finding' => 'اقترحت المراجعة '.$entries.' قيد تسوية لم تسجلها المنشأة عند الإقفال.',
                'weakness' => 'عدم اكتمال قيود التسوية والإقفال في نهاية السنة، حيث اقترحت المراجعة '.$entries.' قيد تسوية.',
                'recommendation' => 'إعداد قائمة مراجعة لإقفال نهاية السنة (الاستحقاقات، الإهلاك، المخصصات، الزكاة) ومراجعتها قبل تسليم الميزان.'];
        }
        if (! empty($m['report']?->prior_figures['restated'])) {
            $out[] = ['source' => 'prior_restated', 'component' => 'monitoring', 'severity' => 'other', 'count' => 1,
                'finding' => 'أُعيد عرض أرقام السنة السابقة.',
                'weakness' => 'تطلب الأمر إعادة عرض أرقام السنة السابقة بسبب أخطاء في السجلات.',
                'recommendation' => 'تعزيز مراجعة الأرصدة الختامية قبل الإقفال لتفادي تكرار الأخطاء.'];
        }

        return $out;
    }

    public static function controlsRules(): array
    {
        return ['year' => ['required', 'integer', 'between:2000,2100'],
            'answers' => ['nullable', 'array'], 'answers.*.answer' => ['nullable', 'in:yes,no,na'], 'answers.*.how' => ['nullable', 'string', 'max:2000'],
            'approach' => ['nullable', 'in:'.implode(',', config('internal_control.approaches'))], 'reliance' => ['nullable', 'string', 'max:5000'],
            'conclusion' => ['nullable', 'string', 'max:5000'],
            'weaknesses' => ['nullable', 'array', 'max:100'], 'weaknesses.*.id' => ['nullable', 'string', 'regex:/^w[0-9]{1,4}$/'],
            'weaknesses.*.source' => ['nullable', 'string', 'max:40'], 'weaknesses.*.component' => ['nullable', 'in:'.implode(',', array_keys((array) config('internal_control.components')))],
            'weaknesses.*.text' => ['required', 'string', 'min:3', 'max:3000'], 'weaknesses.*.recommendation' => ['nullable', 'string', 'max:3000'],
            'weaknesses.*.severity' => ['required', 'in:'.implode(',', config('internal_control.severities'))],
            'weaknesses.*.response' => ['nullable', 'string', 'max:3000'], 'weaknesses.*.in_letter' => ['nullable', 'boolean']];
    }

    /** Only the known questions are kept; each weakness gets its id (w<n>) once. */
    public static function cleanControls(array $d): array
    {
        $known = [];
        foreach ((array) config('internal_control.components') as $c) {
            $known = array_merge($known, array_keys($c['questions']));
        }
        $answers = [];
        foreach ((array) ($d['answers'] ?? []) as $code => $a) {
            if (in_array((string) $code, $known, true) && (($a['answer'] ?? null) !== null || trim((string) ($a['how'] ?? '')) !== '')) {
                $answers[(string) $code] = array_filter(['answer' => $a['answer'] ?? null, 'how' => trim((string) ($a['how'] ?? ''))], fn ($v) => $v !== null && $v !== '');
            }
        }
        $used = array_map(fn ($w) => (int) substr((string) ($w['id'] ?? 'w0'), 1), (array) ($d['weaknesses'] ?? []));
        $next = max([0, ...$used]) + 1;
        $weaknesses = [];
        foreach ((array) ($d['weaknesses'] ?? []) as $w) {
            $weaknesses[] = array_filter(['id' => $w['id'] ?? 'w'.$next++, 'source' => $w['source'] ?? null, 'component' => $w['component'] ?? null,
                'text' => trim((string) $w['text']), 'recommendation' => trim((string) ($w['recommendation'] ?? '')), 'severity' => $w['severity'],
                'response' => trim((string) ($w['response'] ?? '')), 'in_letter' => (bool) ($w['in_letter'] ?? true)], fn ($v) => $v !== null && $v !== '');
        }

        return array_filter(['answers' => $answers, 'approach' => $d['approach'] ?? null, 'reliance' => trim((string) ($d['reliance'] ?? '')),
            'conclusion' => trim((string) ($d['conclusion'] ?? '')), 'weaknesses' => $weaknesses], fn ($v) => $v !== null && $v !== '' && $v !== []);
    }

    /* ======================= the planning memo (ISA 300) ======================= */

    public function memo(Company $company, int $year): array
    {
        $plan = AuditPlan::of($company, $year);
        $saved = (array) ($plan->memo ?? []);
        $understanding = $this->understanding($company, $year);
        $controls = $this->controls($company, $year);
        $version = MaterialityVersion::current($company, $year);
        $risks = AuditRisk::withoutGlobalScopes()->where('company_id', $company->id)->where('year', $year)->where('status', AuditRisk::ACCEPTED)->orderByDesc('is_significant')->get();
        $areas = [];
        foreach (AuditProcedures::catalogue() as $key => $a) {
            $s = $plan->procedures['areas'][$key] ?? [];
            if (! empty($s['na'])) {
                continue;
            }
            $areas[] = ['key' => $key, 'code' => $a['code'], 'title' => $a['title'], 'prepared' => ! empty($s['prepared']),
                'risks' => $risks->where('area', $key)->count(), 'significant' => $risks->where('area', $key)->where('is_significant', true)->count()];
        }
        $team = app(Team::class)->present($company);
        $period = Workspace::periodOf($company, $year);
        $dates = [];
        $suggestedDates = [
            'report_deadline' => CarbonImmutable::instance($period['end'])->addMonthsNoOverflow(4)->format('Y-m-d'),
            'filing_deadline' => CarbonImmutable::instance($period['end'])->addMonthsNoOverflow(6)->format('Y-m-d'),
        ];
        foreach (self::MEMO_DATES as $d) {
            $v = $saved['dates'][$d] ?? null;
            $dates[$d] = ['value' => $v, 'suggested' => $suggestedDates[$d] ?? null, 'required' => in_array($d, self::MEMO_DATES_REQUIRED, true)];
        }
        $approach = $controls['approach'];
        $strategy = \App\Support\Currency::localize($this->strategySuggestion($understanding, $controls, $version, $risks->where('is_significant', true)->count(), count($areas)), $company->currency);
        $texts = [];
        foreach (self::MEMO_TEXTS as $t) {
            $v = trim((string) ($saved[$t] ?? ''));
            $texts[$t] = ['value' => $v !== '' ? $v : ($t === 'strategy' ? $strategy : ''), 'saved' => $v !== '', 'suggested' => $t === 'strategy' ? $strategy : ''];
        }
        $missing = self::memoDone($saved, $version !== null)['missing'];

        return ['year' => $year, 'dates' => $dates, 'texts' => $texts,
            'entity' => ['name' => $company->name_ar, 'legal_form' => $company->legalFormText(), 'period_start' => $period['start']->format('Y-m-d'), 'period_end' => $period['end']->format('Y-m-d'),
                'activity' => $understanding['profile']['activity'], 'framework' => $understanding['profile']['framework'], 'first_year' => $understanding['profile']['first_year']],
            'materiality' => $version ? ['version' => $version->version, 'benchmark' => $version->benchmark, 'benchmark_amount' => $version->benchmark_amount, 'pct' => $version->pct,
                'overall' => $version->overall, 'performance' => $version->performance, 'performance_pct' => $version->performance_pct, 'trivial' => $version->trivial,
                'rationale' => $version->rationale] : null,
            'risks' => $risks->map(fn (AuditRisk $r) => ['id' => $r->id, 'area' => $r->area, 'description' => $r->description, 'rating' => $r->inherent_rating,
                'significant' => (bool) $r->is_significant, 'fraud' => (bool) $r->is_fraud, 'response' => $r->response])->values()->all(),
            'areas' => $areas, 'team' => $team, 'approach' => $approach,
            'controls' => ['complete' => $controls['complete'], 'weaknesses' => count($controls['weaknesses']), 'approach' => $approach],
            'understanding' => ['complete' => $understanding['complete'], 'significant_changes' => count(array_filter($understanding['analytics']['rows'], fn ($r) => $r['significant']))],
            'started' => $saved !== [], 'complete' => $missing === [], 'missing' => $missing,
            'updated_at' => $saved === [] ? null : $plan->updated_at?->toIso8601String()];
    }

    private function strategySuggestion(array $u, array $c, ?MaterialityVersion $v, int $significant, int $areas): string
    {
        $p = $u['profile'];
        $lines = [];
        $lines[] = 'نطاق الارتباط: مراجعة القوائم المالية لـ'.$p['name'].' للسنة المنتهية في '.$p['period_end'].' وإصدار تقرير المراجع المستقل وفق المعايير الدولية للمراجعة المعتمدة في المملكة العربية السعودية'
            .($p['first_year'] ? '، وهو أول ارتباط (يتطلب إجراءات الأرصدة الافتتاحية وفق معيار المراجعة 510).' : '.');
        $lines[] = $c['approach'] === 'combined'
            ? 'المنهج: منهج مختلط، نعتمد فيه على ضوابط مختارة بعد اختبار فاعليتها، مع إجراءات تفصيلية للأرصدة والمعاملات الجوهرية.'
            : 'المنهج: منهج أساسي (اختبارات تفصيلية وإجراءات تحليلية أساسية) دون الاعتماد على الضوابط، لملاءمته لحجم المنشأة وطبيعة ضوابطها.';
        if ($v) {
            $lines[] = 'الأهمية النسبية الكلية '.number_format((float) $v->overall, 0).' ريال، وأهمية التنفيذ '.number_format((float) $v->performance, 0).' ريال.';
        }
        $lines[] = 'عدد المخاطر الهامة المحددة: '.$significant.'، وعدد مجالات المراجعة المطبقة: '.$areas.'. يُركز العمل على المخاطر الهامة ومخاطر الغش المفترضة (إثبات الإيراد وتجاوز الإدارة للضوابط).';
        $sig = array_values(array_filter($u['analytics']['rows'], fn ($r) => $r['significant']));
        if ($sig !== []) {
            $lines[] = 'التغيرات الجوهرية عن السنة السابقة التي تحتاج تركيزًا: '.implode('، ', array_map(fn ($r) => $r['label'], array_slice($sig, 0, 6))).'.';
        }

        return implode("\n", $lines);
    }

    public static function memoRules(): array
    {
        $rules = ['year' => ['required', 'integer', 'between:2000,2100'], 'dates' => ['nullable', 'array']];
        foreach (self::MEMO_DATES as $d) {
            $rules["dates.{$d}"] = ['nullable', 'date_format:Y-m-d'];
        }
        foreach (self::MEMO_TEXTS as $t) {
            $rules[$t] = ['nullable', 'string', 'max:8000'];
        }

        return $rules;
    }

    public static function cleanMemo(array $d): array
    {
        $dates = array_filter(array_intersect_key((array) ($d['dates'] ?? []), array_flip(self::MEMO_DATES)), fn ($v) => $v !== null && $v !== '');
        $out = ['dates' => $dates];
        foreach (self::MEMO_TEXTS as $t) {
            $out[$t] = trim((string) ($d[$t] ?? ''));
        }

        return array_filter($out, fn ($v) => $v !== '' && $v !== []);
    }
}
