<?php

namespace App\Services\Documents;

use App\Models\AuditPlan;
use App\Models\MaterialityVersion;
use App\Services\Engagement\Misstatements;
use Carbon\CarbonImmutable;
use Throwable;

/**
 * Management's representation letter (ISA 580), 2026-12-27, as Word in Arabic or English, filled for the client and year
 * from config/representation_letter.php: the framework, the period, the going-concern representation that fits the completion
 * memo, the uncorrected misstatements (ISA 450) in an appendix, the Companies Law for a company, the representations the
 * auditor adds, and the signatories (document_texts: representation). Dated the auditor's report's date (ISA 580.20).
 */
final class RepresentationLetter
{
    private array $vars = [];

    /**
     * @param array{signatories?: list<array{name?: string, title_ar?: string, title_en?: string}>, extra_ar?: string, extra_en?: string, date?: string, office_en?: string, company_en?: string} $settings
     */
    public function build(EngagementFacts $facts, string $lang, array $settings = []): string
    {
        OfficeTemplates::applyTexts($facts->company->office_id);
        $en = $lang === 'en';
        $i = $en ? 1 : 0;
        $cfg = config('representation_letter');
        $c = $facts->company;
        $plan = AuditPlan::of($c, $facts->year);
        $release = (array) ($plan->release ?? []);
        $completion = (array) ($plan->completion ?? []);
        $o = AuditorReport::options($facts, $release, $completion);
        $llc = $facts->isLlc();
        $kind = $llc ? 'llc' : 'sole_proprietorship';
        $period = \App\Services\Portal\Workspace::periodOf($c, $facts->year);
        $end = CarbonImmutable::parse($period['end']->format('Y-m-d'));
        $values = $facts->values();
        $office = $en ? (trim((string) ($settings['office_en'] ?? '')) ?: $values['office_name']) : $values['office_name'];
        $company = $en ? (trim((string) ($settings['company_en'] ?? '')) ?: trim((string) ($c->name_en ?? '')) ?: (string) $c->name_ar) : implode(' - ', array_filter(AuditorReport::names((string) $c->name_ar, $llc)));
        $entity = $cfg['entity'][$kind][$i];
        $this->vars = [
            ':company' => $company, ':office' => $office ?: '............', ':framework' => $cfg['frameworks'][$o['framework']][$i],
            ':period_end' => $en ? $end->format('j F Y') : \App\Support\Hijri::gregorian($end),
            ':Entity' => ucfirst($entity), ':entity' => $entity, ':of_entity' => $llc ? 'للشركة' : 'للمؤسسة',
        ];
        $date = trim((string) ($settings['date'] ?? '')) ?: (string) ($release['report_date'] ?? '');
        $dateText = preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) ? ($en ? CarbonImmutable::parse($date)->format('j F Y') : \App\Support\Hijri::gregorian(CarbonImmutable::parse($date))) : '..../..../........';

        // Uncorrected misstatements (ISA 450): the appendix, or none.
        $rows = [];
        try {
            $rows = array_values(array_filter(Misstatements::rows($c, $facts->year, $plan, MaterialityVersion::current($c, $facts->year)), fn ($r) => ! $r['corrected']));
        } catch (Throwable) {
        }
        $gcUncertain = in_array($completion['going_concern'] ?? null, ['uncertainty_disclosed', 'uncertainty'], true) || trim((string) ($release['gc_text'] ?? '')) !== '';
        $when = ['always' => true, 'llc' => $llc, 'misstatements' => $rows !== [], 'no_misstatements' => $rows === [], 'gc_uncertainty' => $gcUncertain, 'gc_ok' => ! $gcUncertain];

        $d = new SimpleDocx(! $en, $en ? 'Times New Roman' : 'Arial', $en ? 11 : 12);
        $d->para($cfg['letterhead'][$i], ['align' => 'center', 'italic' => true, 'size' => $en ? 9 : 10]);
        $d->para(($en ? 'Date: ' : 'التاريخ: ').$dateText, ['align' => 'end']);
        $d->para($this->fill($cfg['to'][$i]).($cfg['to_tail'][$i] !== '' ? '    '.$cfg['to_tail'][$i] : ''), ['bold' => true, 'align' => 'start', 'after' => 0]);
        $d->para($en ? 'Kingdom of Saudi Arabia' : 'المملكة العربية السعودية', ['align' => 'start']);
        $d->para($this->fill($cfg['subject'][$i]), ['bold' => true, 'underline' => true, 'align' => 'start', 'before' => 120]);
        $d->para($cfg['greeting'][$i]);
        $d->para($this->fill($cfg['intro'][$i]));
        $d->para($this->fill($cfg['confirm'][$i]));

        $n = 0;
        foreach ($cfg['sections'] as $s) {
            $d->heading($s['title'][$i]);
            foreach ($s['items'] as $it) {
                if ($when[$it['when'] ?? 'always'] ?? false) {
                    $d->numbered(++$n, $this->fill($it[$en ? 'en' : 'ar']));
                }
            }
        }
        $extra = AuditorReport::paragraphs((string) ($settings[$en ? 'extra_en' : 'extra_ar'] ?? ''));
        if ($extra !== []) {
            $d->heading($cfg['extra_title'][$i]);
            foreach ($extra as $p) {
                $d->numbered(++$n, $p);
            }
        }

        $d->blank();
        $d->para($cfg['closing'][$i]);
        $d->para($this->fill($cfg['for'][$i]), ['bold' => true]);
        $signatories = array_values(array_filter((array) ($settings['signatories'] ?? []), fn ($s) => is_array($s)));
        if ($signatories === []) {
            $signatories = array_map(fn ($t) => ['name' => '', 'title_ar' => $t[0], 'title_en' => $t[1]], $cfg['signatories'][$kind]);
        }
        $sg = $cfg['signature'];
        $tableRows = [];
        foreach ($signatories as $s) {
            $tableRows[] = [$sg[$i] /* name */.': '.(trim((string) ($s['name'] ?? '')) ?: '............................'), $sg[2 + $i].': '.(trim((string) ($s[$en ? 'title_en' : 'title_ar'] ?? '')) ?: '..............')];
            $tableRows[] = [$sg[4 + $i].': ............................', $sg[6 + $i].': ..............'];
            $tableRows[] = ['', ''];
        }
        $tableRows[] = [$cfg['stamp'][$i].':', ''];
        $d->blank();
        $d->table($tableRows, [5000, 4300]);

        if ($rows !== []) {
            $a = $cfg['appendix'];
            $d->pageBreak();
            $d->para($a['title'][$i], ['bold' => true, 'align' => 'center', 'after' => 200]);
            $table = [array_map(fn ($col) => $col[$i], $a['columns'])];
            $total = $pl = 0.0;
            foreach ($rows as $r) {
                $table[] = [(string) $r['description'], number_format((float) $r['amount'], 0), number_format((float) $r['effect_pl'], 0)];
                $total += abs((float) $r['amount']);
                $pl += (float) $r['effect_pl'];
            }
            $table[] = [$a['total'][$i], number_format($total, 0), number_format($pl, 0)];
            $d->table($table, [5300, 2000, 2000], ['borders' => true, 'bold_first_row' => true, 'align' => ['start', 'end', 'end']]);
        }

        return $d->bytes();
    }

    private function fill(string $t): string
    {
        return strtr($t, $this->vars);
    }
}
