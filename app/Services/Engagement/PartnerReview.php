<?php

namespace App\Services\Engagement;

use App\Models\AuditPlan;
use App\Models\AuditRisk;
use App\Models\Company;
use App\Models\MaterialityVersion;
use App\Models\ReviewNote;
use App\Models\User;
use App\Services\Access\Team;

/**
 * The partner's final review (ISA 220.32–33, ISQM 2; 2026-12-08: «مراجعة الشريك النهائية»).
 *
 * The matters come from the file itself, each with what it says and a link to its evidence: the acceptance and the team's
 * independence, the significant risks and how each was answered, the materiality approved, the internal control's
 * significant weaknesses, the journal entries' exceptions, the misstatements against the materiality, the going concern,
 * the subsequent events, the representations, the opinion proposed. The partner marks each one seen (a comment where
 * needed), asks the team questions (each answered by the team and closed by the partner), and concludes; where the
 * acceptance asked for an engagement quality review, the quality reviewer clears it first. Saved on the plan's
 * `partner_review`: {matters: {key: {seen, comment, by, at}}, questions: [{id, text, step_key, asked_by, asked_at, answer,
 * answered_by, answered_at, status}], eqr: {cleared, comment, by, at}, concluded: {by, at, comment, matters}}.
 */
final class PartnerReview
{
    public function __construct(private readonly Engagement $engagement, private readonly Team $team) {}

    public function state(Company $company, int $year, User $user): array
    {
        $plan = AuditPlan::of($company, $year);
        $saved = (array) ($plan->partner_review ?? []);
        $matters = $this->matters($company, $year, $plan);
        foreach ($matters as &$m) {
            $s = (array) ($saved['matters'][$m['key']] ?? []);
            $m += ['seen' => (bool) ($s['seen'] ?? false), 'comment' => (string) ($s['comment'] ?? ''), 'seen_by' => $s['by'] ?? null, 'seen_at' => $s['at'] ?? null];
        }
        unset($m);
        $acceptance = AcceptanceReview::done((array) ($plan->acceptance_review ?? []), $this->team->present($company));
        $eqrUser = $acceptance['eqr_user'];

        return [
            'year' => $year,
            'matters' => $matters,
            'questions' => array_values((array) ($saved['questions'] ?? [])),
            'eqr' => ['required' => $eqrUser !== null, 'user_id' => $eqrUser, 'user_name' => $plan->acceptance_review['eqr']['user_name'] ?? null,
                'cleared' => $saved['eqr'] ?? null, 'can_clear' => $eqrUser !== null && ((int) $eqrUser === (int) $user->id || $user->isAdmin())],
            'concluded' => $saved['concluded'] ?? null,
            'can_conclude' => $this->team->refusal($company, 'approved', $user) === null,
            'status' => self::done($saved, $eqrUser, array_column($matters, 'key')),
        ];
    }

    /**
     * The file's matters for the partner, each: key, area, title, what the file says, whether it needs attention, the step
     * of its evidence (and its link).
     */
    public function matters(Company $company, int $year, ?AuditPlan $plan = null): array
    {
        $plan ??= AuditPlan::of($company, $year);
        $s = $this->engagement->status($company, $year);
        $steps = collect($s['steps'])->keyBy('step_key');
        $n = fn ($v) => number_format((float) $v, 0);
        $out = [];
        $add = function (string $key, string $area, string $title, string $text, bool $attention, string $step) use (&$out, $steps) {
            $out[] = ['key' => $key, 'area' => $area, 'title' => $title, 'text' => $text, 'attention' => $attention, 'step_key' => $step, 'link' => $steps[$step]['link'] ?? null];
        };

        // The acceptance and independence.
        $acc = (array) ($plan->acceptance_review ?? []);
        $accDone = AcceptanceReview::done($acc, $this->team->present($company));
        $risk = AcceptanceReview::risk((array) ($acc['answers'] ?? []));
        $add('acceptance', 'acceptance', 'قبول العميل والاستقلالية',
            ($risk ? 'تقييم خطر الارتباط: '.__("planning.acceptance.risks.{$risk}", [], 'ar').'. ' : 'لم يُستكمل تقييم القبول. ')
            .($accDone['not_independent'] !== [] ? 'أعضاء أقروا بعدم الاستقلال: '.implode('، ', $accDone['not_independent']).'. ' : '')
            .(in_array('team', $accDone['missing'], true) ? 'لم يُحدَّد فريق الملف. ' : (in_array('declarations', $accDone['missing'], true) ? 'إقرارات استقلال لم تكتمل. ' : 'إقرارات الاستقلال مكتملة. '))
            .($accDone['eqr_user'] ? 'الملف يخضع لمراجعة جودة الارتباط.' : ''),
            $risk === 'high' || ! $accDone['complete'], 'independence');

        // The materiality.
        $version = MaterialityVersion::current($company, $year);
        $add('materiality', 'planning', 'الأهمية النسبية', $version
            ? 'الإصدار '.$version->version.' المعتمد: الأهمية النسبية الكلية '.$n($version->overall).'، أهمية التنفيذ '.$n($version->performance).'.'
            : 'لم تُعتمد الأهمية النسبية.', $version === null, 'materiality');

        // The significant risks, each with its response.
        $risks = AuditRisk::withoutGlobalScopes()->where('company_id', $company->id)->where('year', $year)->where('status', AuditRisk::ACCEPTED)
            ->where('is_significant', true)->orderBy('id')->get();
        $unanswered = collect(RiskRegister::unanswered($risks, $plan))->pluck('id')->all();
        foreach ($risks as $r) {
            $add('risk:'.$r->id, 'risks', 'خطر جوهري'.($r->is_fraud ? ' (غش)' : '').': '.mb_substr((string) $r->description, 0, 120),
                in_array($r->id, $unanswered, true) ? 'لم يُربط بإجراء تفصيلي يستجيب له.' : 'الاستجابة: '.mb_substr(trim((string) ($r->response ?: 'إجراءات تفصيلية في برنامج المراجعة')), 0, 300),
                in_array($r->id, $unanswered, true), 'procedures');
        }
        if ($risks->isEmpty()) {
            $add('risks', 'risks', 'المخاطر الجوهرية', 'لا توجد مخاطر جوهرية مقبولة في السجل. تحقق أن مخاطر الغش في الإيراد وتجاوز الإدارة للرقابة (ISA 240) قد قُيِّمت.', true, 'risks');
        }

        // The internal control's significant weaknesses.
        $weak = array_filter((array) ($plan->controls['weaknesses'] ?? []), fn ($w) => ($w['severity'] ?? null) === 'significant');
        $add('controls', 'planning', 'نقاط الضعف الجوهرية في الرقابة الداخلية', $weak === [] ? 'لا توجد نقاط ضعف جوهرية مسجلة.'
            : count($weak).' نقطة ضعف جوهرية، يجب إبلاغها كتابيًا للمكلفين بالحوكمة (ISA 265).', $weak !== [], 'controls');

        // The journal entries.
        $jd = JournalTesting::done((array) ($plan->journals ?? []));
        $add('journals', 'fieldwork', 'اختبار قيود اليومية', ! $jd['started'] ? 'لم يُنفذ اختبار قيود اليومية بعد.'
            : count((array) ($plan->journals['selected'] ?? [])).' قيدًا مختارًا، '.$jd['exceptions'].' استثناء، '.$jd['untested'].' لم يُفحص بعد.',
            ! $jd['complete'] || $jd['exceptions'] > 0, 'journals');

        // The misstatements.
        $t = $s['facts']['misstatements'];
        $add('misstatements', 'completion', 'التحريفات غير المصححة', 'إجمالي غير المصحح '.$n($t['uncorrected'])
            .($t['overall'] !== null ? ' مقابل الأهمية النسبية الكلية '.$n((float) $t['overall']) : ' (لم تُعتمد الأهمية النسبية للمقارنة)')
            .'، والمصحح '.$n($t['corrected']).'.', (bool) $t['above_materiality'] || $t['overall'] === null, 'adjustments');

        // The completion's answers.
        $c = (array) ($plan->completion ?? []);
        $gc = $c['going_concern'] ?? null;
        $add('going_concern', 'completion', 'الاستمرارية', $gc ? __("engagement.completion.going_concern.options.{$gc}", [], 'ar') : 'لم يُجب عن الاستمرارية في قائمة الإكمال.',
            $gc === null || $gc !== 'no_doubt', 'completion');
        $se = $c['subsequent_events'] ?? null;
        $add('subsequent_events', 'completion', 'الأحداث اللاحقة', $se ? __("engagement.completion.subsequent_events.options.{$se}", [], 'ar') : 'لم يُجب عن الأحداث اللاحقة.',
            $se === null || $se !== 'none', 'completion');
        $rep = $c['representations'] ?? null;
        $add('representations', 'completion', 'خطاب التمثيل', $rep ? __("engagement.completion.representations.options.{$rep}", [], 'ar') : 'لم يُستلم خطاب التمثيل بعد.',
            $rep === null || $rep !== 'received', 'completion');

        // The opinion proposed, and what is still open.
        $opinion = $plan->release['opinion'] ?? null;
        $notes = ReviewNote::withoutGlobalScopes()->where('company_id', $company->id)->where('year', $year)->where('status', '!=', ReviewNote::CLOSED)->count();
        $hard = array_filter($s['blockers'], fn ($b) => $b['step_key'] === 'release' && ! $b['soft'] && $b['code'] !== 'RELEASE_NEEDS_STEP');
        $add('opinion', 'reporting', 'الرأي المقترح', ($opinion ? 'الرأي المقترح: '.__("engagement.release.opinions.{$opinion}", [], 'ar').'.' : 'لم يُحدد نوع الرأي بعد.')
            .($notes > 0 ? ' ملاحظات مراجعة مفتوحة: '.$notes.'.' : '').($hard !== [] ? ' موانع إصدار: '.implode('، ', array_column($hard, 'message_ar')) : ''),
            $opinion === null || $notes > 0 || $hard !== [], 'release');

        return $out;
    }

    /**
     * What the review still needs (cheap, from the plan only): every matter seen, every question closed, the quality review
     * cleared where required, the conclusion.
     *
     * @return array{started: bool, complete: bool, missing: list<string>, open_questions: int}
     */
    public static function done(array $saved, ?int $eqrUser, ?array $matterKeys = null): array
    {
        $missing = [];
        $matterKeys ??= (array) ($saved['concluded']['matters'] ?? []);
        $unseen = array_filter($matterKeys, fn ($k) => empty($saved['matters'][$k]['seen']));
        if ($unseen !== [] || $matterKeys === []) {
            $missing[] = 'matters';
        }
        $open = count(array_filter((array) ($saved['questions'] ?? []), fn ($q) => ($q['status'] ?? 'open') !== 'closed'));
        if ($open > 0) {
            $missing[] = 'questions';
        }
        if ($eqrUser !== null && empty($saved['eqr']['cleared'])) {
            $missing[] = 'eqr';
        }
        if (empty($saved['concluded'])) {
            $missing[] = 'conclusion';
        }

        return ['started' => $saved !== [], 'complete' => $missing === [], 'missing' => $missing, 'open_questions' => $open];
    }
}
