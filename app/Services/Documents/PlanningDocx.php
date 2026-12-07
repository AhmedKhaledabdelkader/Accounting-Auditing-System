<?php

namespace App\Services\Documents;

use Carbon\CarbonImmutable;

/**
 * The planning papers as Word (2026-12-07), on the auditor's report's template (its letterhead, fonts and paragraph kinds:
 * title, addressee, heading, body, bullet; the office's signature last): the management letter of the internal control's
 * weaknesses (ISA 265) and the planning memo (ISA 300).
 */
final class PlanningDocx
{
    private Docx $doc;

    /** @var array<string, \DOMElement> the template's paragraph kinds */
    private array $proto = [];

    private \DOMElement $anchor;

    /** The company's currency: the figures' «ريال» in it (2026-12-08). */
    private ?string $currency = null;

    /** The management letter: the weaknesses marked for it, each with its recommendation and the management's response. */
    public function managementLetter(EngagementFacts $facts, array $controls): string
    {
        $this->open();
        $this->currency = $facts->company->currency;
        $v = $facts->values();
        $llc = $facts->isLlc();
        $this->add('addressee', $llc ? 'السادة / الشركاء المحترمين' : 'السيد / المالك المحترم');
        $this->add('addressee_company', $v['company_name']);
        $this->add('empty', '');
        $this->add('title', 'خطاب الإدارة: أوجه القصور في الرقابة الداخلية');
        $this->add('body', 'في إطار مراجعتنا للقوائم المالية لـ'.$v['company_name'].' للسنة المنتهية في '.$v['period_end_text'].'، نظرنا في الرقابة الداخلية ذات الصلة بإعداد القوائم المالية بغرض تصميم إجراءات مراجعة مناسبة للظروف، وليس بغرض إبداء رأي في فاعلية الرقابة الداخلية.');
        $this->add('body', 'ونبلغكم فيما يلي بأوجه القصور التي لفتت انتباهنا خلال المراجعة وتوصياتنا بشأنها، وفقًا لمعيار المراجعة الدولي (265) «إبلاغ المكلفين بالحوكمة والإدارة بأوجه القصور في الرقابة الداخلية».');
        $list = array_values(array_filter((array) $controls['weaknesses'], fn ($w) => ! empty($w['in_letter'])));
        usort($list, fn ($a, $b) => ($a['severity'] === 'significant' ? 0 : 1) <=> ($b['severity'] === 'significant' ? 0 : 1));
        if ($list === []) {
            $this->add('body', 'لم يلفت انتباهنا خلال المراجعة أوجه قصور في الرقابة الداخلية نرى أهمية إبلاغكم بها.');
        }
        foreach ($list as $i => $w) {
            $this->add('heading', ($i + 1).'. '.($w['severity'] === 'significant' ? 'قصور هام: ' : '').self::firstSentence($w['text']));
            $this->add('body', 'الملاحظة: '.$w['text']);
            if (trim((string) ($w['recommendation'] ?? '')) !== '') {
                $this->add('body', 'التوصية: '.$w['recommendation']);
            }
            $this->add('body', 'رد الإدارة: '.(trim((string) ($w['response'] ?? '')) !== '' ? $w['response'] : '..............................................'));
        }
        $this->add('empty', '');
        $this->add('body', 'أُعدّ هذا الخطاب لاستخدام الإدارة والمكلفين بالحوكمة فقط. وأوجه القصور الواردة فيه هي تلك التي لفتت انتباهنا خلال المراجعة، ولا تشمل بالضرورة كل أوجه القصور التي قد توجد. ونشكركم على تعاونكم.');
        $this->finish($facts);

        return $this->doc->bytes();
    }

    /** The planning memo: the entity, the scope and approach, the materiality, the risks, the areas, the team and the dates. */
    public function planningMemo(EngagementFacts $facts, array $memo): string
    {
        $this->open();
        $this->currency = $facts->company->currency;
        $n = fn ($x) => $x === null ? '—' : number_format((float) $x, 0);
        $e = $memo['entity'];
        $this->add('title', 'مذكرة تخطيط المراجعة (الاستراتيجية العامة)');
        $this->add('addressee_company', $e['name'].' — السنة المنتهية في '.$e['period_end']);
        $this->add('empty', '');

        $this->add('heading', '1. المنشأة');
        $this->add('body', 'الشكل النظامي: '.$e['legal_form'].($e['activity'] ? '. النشاط: '.$e['activity'] : '').'.');
        $this->add('body', 'الفترة: من '.$e['period_start'].' إلى '.$e['period_end'].($e['first_year'] ? ' (ارتباط أول).' : '.'));

        $this->add('heading', '2. الاستراتيجية العامة للمراجعة ونطاقها');
        foreach (AuditorReport::paragraphs((string) $memo['texts']['strategy']['value']) as $p) {
            $this->add('body', $p);
        }

        $this->add('heading', '3. الأهمية النسبية');
        if ($m = $memo['materiality']) {
            $this->add('bullet', 'الأهمية النسبية الكلية: '.$n($m['overall']).' ريال ('.rtrim(rtrim(number_format((float) $m['pct'], 2), '0'), '.').'% من '.__("audit_plan.benchmarks.{$m['benchmark']}", [], 'ar').' البالغ '.$n($m['benchmark_amount']).' ريال).');
            $this->add('bullet', 'أهمية التنفيذ: '.$n($m['performance']).' ريال.');
            if ((float) $m['trivial'] > 0) {
                $this->add('bullet', 'حد التحريفات الضئيلة بوضوح: '.$n($m['trivial']).' ريال.');
            }
            if (trim((string) $m['rationale']) !== '') {
                $this->add('body', 'المبرر: '.$m['rationale']);
            }
        } else {
            $this->add('body', 'لم تُعتمد الأهمية النسبية بعد.');
        }

        $this->add('heading', '4. المخاطر الهامة والاستجابة لها');
        $sig = array_values(array_filter($memo['risks'], fn ($r) => $r['significant']));
        if ($sig === []) {
            $this->add('body', 'لم تُحدد مخاطر هامة بخلاف مخاطر الغش المفترضة.');
        }
        foreach ($sig as $r) {
            $this->add('bullet', $r['description'].($r['fraud'] ? ' (خطر غش)' : '').(trim((string) $r['response']) !== '' ? ' — الاستجابة: '.$r['response'] : ''));
        }

        $this->add('heading', '5. الرقابة الداخلية');
        $this->add('body', $memo['approach'] === 'combined' ? 'منهج مختلط: الاعتماد على ضوابط مختارة بعد اختبار فاعليتها.' : 'منهج أساسي: لا اعتماد على الضوابط، والاعتماد على الاختبارات التفصيلية والإجراءات التحليلية.');
        if ($memo['controls']['weaknesses'] > 0) {
            $this->add('body', 'أوجه القصور المحددة: '.$memo['controls']['weaknesses'].' (تُبلغ في خطاب الإدارة).');
        }

        $this->add('heading', '6. مجالات المراجعة');
        foreach ($memo['areas'] as $a) {
            $this->add('bullet', $a['code'].' '.$a['title'].($a['significant'] > 0 ? ' — مخاطر هامة: '.$a['significant'] : ''));
        }

        $this->add('heading', '7. فريق المراجعة');
        if ($memo['team'] === []) {
            $this->add('body', 'لم يُحدد فريق للملف.');
        }
        foreach ($memo['team'] as $t) {
            $this->add('bullet', $t['team_role_name'].': '.$t['name']);
        }

        $this->add('heading', '8. الجدول الزمني');
        foreach ($memo['dates'] as $k => $d) {
            if (! empty($d['value'])) {
                $this->add('bullet', __("planning.dates.{$k}", [], 'ar').': '.$d['value']);
            }
        }
        foreach (['experts' => '9. الاستعانة بخبراء أو بعمل آخرين', 'communications' => '10. التواصل مع الإدارة والمكلفين بالحوكمة', 'other' => '11. أمور أخرى'] as $k => $title) {
            if (trim((string) $memo['texts'][$k]['value']) !== '') {
                $this->add('heading', $title);
                foreach (AuditorReport::paragraphs((string) $memo['texts'][$k]['value']) as $p) {
                    $this->add('body', $p);
                }
            }
        }
        $this->finish($facts);

        return $this->doc->bytes();
    }

    private static function firstSentence(string $text): string
    {
        $s = preg_split('/[.،:]/u', $text)[0] ?? $text;

        return mb_strlen($s) > 90 ? mb_substr($s, 0, 88).'…' : $s;
    }

    private function open(): void
    {
        $this->doc = Docx::open(resource_path('templates/documents/auditor-report/base.docx'));
        $xp = $this->doc->xp;
        foreach (iterator_to_array($xp->query('./w:p', $this->doc->body())) as $p) {
            if (preg_match('/^\[\[(\/?\w+)\]\]$/u', trim(Docx::text($p, $xp)), $m)) {
                $this->proto[$m[1]] = $p;
            }
        }
        $this->anchor = $this->proto['signature'];
        foreach ($this->proto as $key => $p) {
            if (! in_array($key, ['signature', '/signature'], true)) {
                $p->parentNode->removeChild($p);
            }
        }
    }

    private function add(string $kind, string $text): void
    {
        $p = $this->proto[$kind]->cloneNode(true);
        $this->doc->setText($p, \App\Support\Currency::localize($text, $this->currency));
        $this->anchor->parentNode->insertBefore($p, $this->anchor);
    }

    /** The office's signature (its first partner), the city and today. */
    private function finish(EngagementFacts $facts): void
    {
        $profile = $facts->company->office?->documentProfile() ?? ['firm_name' => '', 'firm_title' => '', 'city' => '', 'partners' => []];
        $partner = $profile['partners'][0] ?? ['name' => '', 'license' => ''];
        $date = CarbonImmutable::today();
        $blank = '............';
        $this->doc->fill([
            'office_name_line1' => $profile['firm_name'] ?: $blank, 'office_name_line2' => $profile['firm_title'],
            'partner_name' => $partner['name'] ?: $blank, 'partner_license' => $partner['license'] ?: $blank,
            'city' => $profile['city'] ?: ((string) $facts->company->city ?: $blank),
            'date_hijri' => \App\Support\Hijri::text($date), 'date_text' => \App\Support\Hijri::gregorian($date),
        ]);
        foreach (['signature', '/signature'] as $k) {
            $this->proto[$k]->parentNode->removeChild($this->proto[$k]);
        }
    }
}
