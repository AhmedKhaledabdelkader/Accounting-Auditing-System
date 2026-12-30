<?php

namespace App\Services\Documents;

use App\Models\AuditPlan;
use Carbon\CarbonImmutable;
use DOMElement;

/**
 * The independent auditor's report (تقرير المراجع المستقل) of a client's year as a Word file: the opinion the release step
 * holds (unmodified, qualified, adverse, disclaimer) with its basis, the going-concern section the completion memo calls for
 * (with the statements' own figures and note number), emphasis of matter, other matter, the responsibilities sections (a
 * sole proprietorship has no companies-law clause and no governance paragraph), the Article 20 section for a company, and
 * the office's signature (its partner, licence, city and the date in Hijri and Gregorian). Texts: config/auditor_report.php.
 */
final class AuditorReport
{
    private Docx $doc;
    /** @var array<string, DOMElement> */
    private array $proto = [];
    private DOMElement $anchor;
    private array $vars = [];

    /** What the release step keeps that the report reads, with the defaults the page shows. */
    public static function options(EngagementFacts $facts, array $release, array $completion = []): array
    {
        // 2026-12-27: the office's own wording of the report, over the platform's (every document reads the options first).
        OfficeTemplates::applyTexts($facts->company->office_id);
        $partners = $facts->company->office?->documentProfile()['partners'] ?? [];
        $template = (string) ($facts->report()?->template_version ?? config('financial_statements.template_version', 'sa-ifrs-smes-3'));

        return [
            'opinion' => in_array($release['opinion'] ?? null, config('engagement.opinions'), true) ? $release['opinion'] : 'unmodified',
            'basis' => (string) ($release['basis'] ?? ''),
            'emphasis' => (string) ($release['emphasis'] ?? ''),
            'other_matter' => (string) ($release['other_matter'] ?? ''),
            'going_concern' => $completion['going_concern'] ?? null,
            'gc_text' => (string) ($release['gc_text'] ?? ''),
            'violations' => array_values(array_intersect((array) ($release['violations'] ?? []), array_keys(config('auditor_report.legal.violations')))),
            'violations_other' => (string) ($release['violations_other'] ?? ''),
            'meeting_date' => (string) ($release['meeting_date'] ?? ''),
            'framework' => in_array($release['framework'] ?? null, ['smes', 'full'], true) ? $release['framework'] : (str_contains($template, 'smes') ? 'smes' : 'full'),
            'governance' => in_array($release['governance'] ?? null, ['yes', 'no'], true) ? $release['governance'] : 'auto',
            'governance_body' => array_key_exists($release['governance_body'] ?? '', config('auditor_report.management.governance_bodies')) ? $release['governance_body'] : 'board',
            'partner' => min(max(0, (int) ($release['partner'] ?? 0)), max(0, count($partners) - 1)),
            'report_date' => (string) ($release['report_date'] ?? ''),
            'report_date_hijri' => (string) ($release['report_date_hijri'] ?? ''),
        ];
    }

    /** Whether the report carries the governance paragraphs: a company of more than one partner (the office's rule). */
    public static function hasGovernance(EngagementFacts $facts, array $o): bool
    {
        return match ($o['governance']) {
            'yes' => true,
            'no' => false,
            default => $facts->isLlc() && count($facts->partners()) !== 1,
        };
    }

    /** The values the texts are filled with. */
    public static function variables(EngagementFacts $facts, array $o): array
    {
        $llc = $facts->isLlc();
        $c = $facts->company;
        $period = \App\Services\Portal\Workspace::periodOf($c, $facts->year);
        $gc = $facts->goingConcern();
        $money = fn (?float $v) => $v === null || abs($v) < 0.005 ? 'xxx' : number_format($v, 0);
        $note = fn (?int $n) => $n === null ? '...' : (string) $n;
        [$name, $form] = self::names($c->name_ar, $llc);

        return [
            ':entity' => $llc ? 'الشركة' : 'المؤسسة', ':of_entity' => $llc ? 'للشركة' : 'للمؤسسة', ':from_entity' => $llc ? 'عن الشركة' : 'عن المؤسسة',
            ':company' => $form !== '' ? $name.' - '.$form : $name, ':name' => $name, ':form' => $llc ? $form : 'مؤسسة فردية',
            ':period_end' => \App\Support\Hijri::gregorian($period['end']), ':filing_end' => \App\Support\Hijri::gregorian($period['end']),
            ':prior_end' => \App\Support\Hijri::gregorian(CarbonImmutable::parse($period['start']->format('Y-m-d'))->subDay()),
            ':framework' => config("auditor_report.frameworks.{$o['framework']}"),
            ':framework_short' => $o['framework'] === 'smes' ? 'المعيار الدولي للتقرير المالي للمنشآت الصغيرة والمتوسطة' : 'المعايير الدولية للتقرير المالي',
            ':last_note' => $note($facts->lastNote()), ':gc_note' => $note($facts->noteNumber('going_concern')),
            ':ppe_note' => $note($facts->noteNumber('ppe')), ':contingencies_note' => $note($facts->noteNumber('policies')),
            ':inventory' => $money($facts->line('sofp.inventory')),
            ':losses' => $money($gc['accumulated_losses']), ':wc_deficit' => $money($gc['working_capital_deficit']), ':net_loss' => $money($gc['net_loss']),
            ':meeting_date' => trim($o['meeting_date']) !== '' ? trim($o['meeting_date']) : '............',
            ':gc_reason' => '............',
            ':governance_body' => config('auditor_report.management.governance_bodies.'.$o['governance_body']),
        ];
    }

    /** The texts of the basis library, filled for the client, for the release page to insert. */
    public static function library(EngagementFacts $facts, array $o): array
    {
        $vars = self::variables($facts, $o);
        $out = [];
        foreach (['basis' => config('auditor_report.basis_library'), 'emphasis' => config('auditor_report.emphasis.library'), 'other_matter' => config('auditor_report.other_matter.library')] as $field => $items) {
            foreach ($items as $key => $i) {
                $out[$field][$key] = ['label' => $i['label'], 'for' => $i['for'] ?? null, 'text' => strtr($i['text'], $vars)];
            }
        }

        return $out;
    }

    /** The report as a Word file. */
    public function build(EngagementFacts $facts, ?array $release = null, ?array $completion = null): string
    {
        $plan = AuditPlan::of($facts->company, $facts->year);
        $o = self::options($facts, $release ?? (array) ($plan->release ?? []), $completion ?? (array) ($plan->completion ?? []));
        $this->vars = self::variables($facts, $o);
        $this->open($facts->company->office_id);
        $cfg = config('auditor_report');
        $opinion = $o['opinion'];
        $op = $cfg['opinion'][$opinion];
        $llc = $facts->isLlc();
        $governance = self::hasGovernance($facts, $o);
        $basis = self::paragraphs($o['basis']);
        $this->vars[':matter'] = count($basis) > 1 ? $cfg['matter']['many'] : $cfg['matter']['one'];
        $this->vars[':opinion_word'] = $op['opinion_word'] ?? '';

        $this->add('title', $cfg['title']);
        $this->addressee($llc);
        $this->add('empty', '');

        // The opinion and its basis.
        $this->add('heading', $op['heading']);
        $this->add('body', $op['intro']);
        $this->add('body', $op['opinion']);
        $this->add('heading', $op['basis_heading']);
        if ($opinion !== 'unmodified') {
            $this->list($basis);
        }
        $this->add('body', match ($opinion) {
            'unmodified' => $cfg['basis']['unmodified'],
            'disclaimer' => $op['closing'],
            default => $cfg['basis']['modified'],
        });

        // Going concern (ISA 570): a material uncertainty the statements disclose; not with a disclaimer.
        if ($opinion !== 'disclaimer' && ($o['going_concern'] === 'uncertainty_disclosed' || trim($o['gc_text']) !== '')) {
            $this->add('heading', $cfg['going_concern']['heading']);
            foreach (trim($o['gc_text']) !== '' ? self::paragraphs($o['gc_text']) : [$this->goingConcern($facts), $cfg['going_concern']['conclusion']] as $p) {
                $this->add('body', $p);
            }
        }
        if ($opinion !== 'disclaimer' && ($emphasis = self::paragraphs($o['emphasis'])) !== []) {
            $this->add('heading', $cfg['emphasis']['heading']);
            foreach ($emphasis as $p) {
                $this->add('body', self::tail($p, $cfg['emphasis']['tail']));
            }
        }
        if (($other = self::paragraphs($o['other_matter'])) !== []) {
            $this->add('heading', $cfg['other_matter']['heading']);
            foreach ($other as $p) {
                $this->add('body', self::tail($p, $cfg['emphasis']['tail']));
            }
        }

        // The responsibilities, on the next page under the addressee again (the office's layout).
        $this->pageBreak();
        $this->addressee($llc);
        $this->add('empty', '');
        $m = $cfg['management'];
        $this->add('heading', $governance ? $m['heading_governance'] : $m['heading']);
        $this->add('body', strtr($m['p1'], [':law' => $llc ? $m['law'] : '']));
        $this->add('body', $m['p2']);
        if ($governance) {
            $this->add('body', $m['governance']);
        }
        $a = $cfg['auditor'];
        $this->add('heading', $a['heading']);
        if ($opinion === 'disclaimer') {
            foreach ($a['disclaimer'] as $p) {
                $this->add('body', $p);
            }
        } else {
            $this->add('body', $a['p1']);
            $this->add('body', $a['p2']);
            foreach ($a['bullets'] as $b) {
                $this->add('bullet', $b);
            }
            if ($governance) {
                $this->add('body', $a['communication']);
            }
        }

        // Article 20 of the Companies Law: a company only.
        if ($llc) {
            $l = $cfg['legal'];
            $items = array_merge(array_map(fn ($k) => $l['violations'][$k]['text'], $o['violations']), self::paragraphs($o['violations_other']));
            $this->pageBreak();
            $this->addressee($llc);
            $this->add('empty', '');
            $this->add('heading', $l['heading']);
            $this->vars[':besides'] = $opinion === 'adverse' ? $l['besides'] : '';
            $this->add('body', preg_replace('/ {2,}/u', ' ', $this->fill($items === [] ? $l['none'] : $l['some'])));
            $this->list($items, 'bullet');
        }
        $this->add('empty', '');

        $this->finish($facts, $o);

        return $this->doc->bytes();
    }

    /** The going-concern paragraph from the statements: the accumulated losses (and half the capital), the working-capital deficit. */
    private function goingConcern(EngagementFacts $facts): string
    {
        $g = config('auditor_report.going_concern');
        $gc = $facts->goingConcern();
        $events = [];
        if ($gc['accumulated_losses'] > 0) {
            $events[] = strtr($g['losses'], [':half' => $gc['losses_half_capital'] ? $g['half'] : '']);
        } elseif ($gc['net_loss'] > 0) {
            $events[] = $g['net_loss'];
        }
        if ($gc['working_capital_deficit'] > 0) {
            $events[] = $g['wc'];
        }

        return $events === [] ? $g['generic'] : strtr($g['events'], [':events' => implode('، كما ', $events)]);
    }

    /* ---------- the Word file ---------- */

    private function open(?int $officeId = null): void
    {
        // 2026-12-27: the office's own template (its letterhead, fonts, signature table), when it has one.
        $this->doc = Docx::open(OfficeTemplates::path('auditor-report', resource_path('templates/documents/auditor-report/base.docx'), $officeId));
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
        $this->doc->setText($p, $this->fill($text));
        $this->anchor->parentNode->insertBefore($p, $this->anchor);
    }

    /** Several matters as bullets, one as a paragraph. */
    private function list(array $items, ?string $kind = null): void
    {
        foreach ($items as $i) {
            $this->add($kind ?? (count($items) > 1 ? 'bullet' : 'body'), $i);
        }
    }

    private function pageBreak(): void
    {
        $this->anchor->parentNode->insertBefore($this->doc->pageBreak(), $this->anchor);
    }

    private function addressee(bool $llc): void
    {
        $lines = config('auditor_report.addressee.'.($llc ? 'llc' : 'sole_proprietorship'));
        foreach ($lines as $i => $line) {
            if ($i === 2 && $this->vars[':form'] === '') {
                continue;
            }
            $this->add($i === 0 ? 'addressee' : 'addressee_company', $line);
        }
    }

    /** The signature: the office, its partner and licence, the city and the date (Hijri as typed, else computed). */
    private function finish(EngagementFacts $facts, array $o): void
    {
        $profile = $facts->company->office?->documentProfile() ?? ['firm_name' => '', 'firm_title' => '', 'city' => '', 'partners' => []];
        $partner = $profile['partners'][$o['partner']] ?? ['name' => '', 'license' => ''];
        $date = preg_match('/^\d{4}-\d{2}-\d{2}$/', $o['report_date']) ? CarbonImmutable::createFromFormat('!Y-m-d', $o['report_date']) : CarbonImmutable::today();
        $blank = '............';
        $this->doc->fill([
            'office_name_line1' => $profile['firm_name'] ?: $blank, 'office_name_line2' => $profile['firm_title'],
            'partner_name' => $partner['name'] ?: $blank, 'partner_license' => $partner['license'] ?: $blank,
            'city' => $profile['city'] ?: ((string) $facts->company->city ?: $blank),
            'date_hijri' => trim($o['report_date_hijri']) !== '' ? trim($o['report_date_hijri']) : \App\Support\Hijri::text($date),
            'date_text' => \App\Support\Hijri::gregorian($date),
        ]);
        foreach (['signature', '/signature'] as $k) {
            $this->proto[$k]->parentNode->removeChild($this->proto[$k]);
        }
    }

    private function fill(string $text): string
    {
        // Twice: a value may itself hold a placeholder (:company inside a library text).
        return strtr(strtr($text, $this->vars), $this->vars);
    }

    /* ---------- texts ---------- */

    /** The entity's name as the report prints it, with its legal form («شركة النور» + «ذات مسؤولية محدودة»). */
    public static function names(string $name, bool $llc): array
    {
        $name = trim($name);
        if ($llc) {
            $name = preg_match('/^شركة\s/u', $name) ? $name : 'شركة '.$name;

            return [$name, preg_match('/مسؤولية\s+محدودة/u', $name) ? '' : 'ذات مسؤولية محدودة'];
        }

        return [preg_match('/^مؤسسة\s/u', $name) ? $name : 'مؤسسة '.$name, ''];
    }

    /** A box's text as paragraphs (one per line, blank lines dropped). */
    public static function paragraphs(string $text): array
    {
        return array_values(array_filter(array_map('trim', preg_split('/\R/u', $text)), fn ($l) => $l !== ''));
    }

    /** «ولم يتم تعديل رأينا…» at the end of an emphasis or other-matter paragraph that doesn't say it. */
    private static function tail(string $p, string $tail): string
    {
        return str_contains($p, 'لم يتم تعديل رأينا') ? $p : rtrim($p, ' .').'. '.$tail;
    }
}
