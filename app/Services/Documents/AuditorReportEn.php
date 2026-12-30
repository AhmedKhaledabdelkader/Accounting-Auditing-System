<?php

namespace App\Services\Documents;

use App\Models\AuditPlan;
use Carbon\CarbonImmutable;

/**
 * The independent auditor's report in English (2026-12-27): the same report as AuditorReport (the opinion, its basis, going
 * concern, emphasis, other matter, the responsibilities and the Article 20 section for a company), built from
 * config/auditor_report_en.php and the auditor's own paragraphs in English (document_texts: auditor_report/en), which the
 * report documents page holds: typed, or translated by the AI and reviewed. Nothing is invented: a paragraph the Arabic report
 * has and the English one lacks is printed as «[English text required]» and listed as missing.
 */
final class AuditorReportEn
{
    public const MISSING = '[English text required]';

    /** The auditor's paragraphs the English report needs: Arabic field (release) => English key (texts). */
    public const FIELDS = ['basis' => 'basis', 'emphasis' => 'emphasis', 'other_matter' => 'other_matter', 'gc_text' => 'gc_text', 'violations_other' => 'violations_other'];

    private array $vars = [];

    /**
     * @param array $texts the English texts saved for the year (company_name, basis, emphasis, other_matter, gc_text, violations_other)
     * @return list<string> what the English report lacks (the release fields with Arabic text and no English)
     */
    public static function missing(EngagementFacts $facts, array $texts): array
    {
        $plan = AuditPlan::of($facts->company, $facts->year);
        $o = AuditorReport::options($facts, (array) ($plan->release ?? []), (array) ($plan->completion ?? []));
        $out = [];
        foreach (self::FIELDS as $ar => $en) {
            $needed = trim((string) ($o[$ar] ?? '')) !== '' && ! ($ar === 'basis' && $o['opinion'] === 'unmodified')
                && ! (in_array($ar, ['emphasis', 'gc_text'], true) && $o['opinion'] === 'disclaimer');
            if ($needed && trim((string) ($texts[$en] ?? '')) === '') {
                $out[] = $en;
            }
        }
        if (trim((string) ($texts['company_name'] ?? $facts->company->name_en ?? '')) === '') {
            $out[] = 'company_name';
        }

        return $out;
    }

    public function build(EngagementFacts $facts, array $texts): string
    {
        $plan = AuditPlan::of($facts->company, $facts->year);
        $o = AuditorReport::options($facts, (array) ($plan->release ?? []), (array) ($plan->completion ?? []));
        $cfg = config('auditor_report_en');
        $llc = $facts->isLlc();
        $kind = $llc ? 'llc' : 'sole_proprietorship';
        $c = $facts->company;
        $period = \App\Services\Portal\Workspace::periodOf($c, $facts->year);
        $end = CarbonImmutable::parse($period['end']->format('Y-m-d'));
        $gc = $facts->goingConcern();
        $money = fn (?float $v) => $v === null || abs($v) < 0.005 ? 'xxx' : number_format($v, 0);
        $note = fn (?int $n) => $n === null ? '...' : (string) $n;
        $name = trim((string) ($texts['company_name'] ?? '')) ?: trim((string) ($c->name_en ?? '')) ?: self::MISSING;
        $entity = $cfg['entity'][$kind];
        $opinion = $o['opinion'];
        $op = $cfg['opinion'][$opinion];
        $basis = AuditorReport::paragraphs($this->text($texts, 'basis', $o));
        $governance = AuditorReport::hasGovernance($facts, $o);
        $this->vars = [
            ':company' => $name, ':Entity' => ucfirst($entity), ':entity' => $entity, ':short' => ucfirst(substr($entity, 4)),
            ':period_end' => $end->format('j F Y'), ':filing_end' => $end->format('j F Y'), ':prior_end' => CarbonImmutable::parse($period['start']->format('Y-m-d'))->subDay()->format('j F Y'),
            ':framework' => $cfg['frameworks'][$o['framework']], ':last_note' => $note($facts->lastNote()), ':gc_note' => $note($facts->noteNumber('going_concern')),
            ':losses' => $money($gc['accumulated_losses']), ':wc_deficit' => $money($gc['working_capital_deficit']), ':net_loss' => $money($gc['net_loss']),
            ':governance_body' => $cfg['management']['governance_bodies'][$o['governance_body']] ?? $cfg['management']['governance_bodies']['board'],
            ':meeting_date' => trim($o['meeting_date']) !== '' ? trim($o['meeting_date']) : '............',
            ':matter' => count($basis) > 1 ? $cfg['matter']['many'] : $cfg['matter']['one'], ':opinion_word' => $op['opinion_word'] ?? '',
        ];

        $d = new SimpleDocx(false, 'Times New Roman', 11);
        $d->title($cfg['title']);
        $this->addressee($d, $cfg, $kind);
        $d->blank();
        $d->para($cfg['report_heading'], ['bold' => true, 'underline' => true]);

        $d->heading($op['heading']);
        $d->para($this->fill($op['intro']));
        $d->para($this->fill($op['opinion']));
        $d->heading($op['basis_heading']);
        if ($opinion !== 'unmodified') {
            foreach ($basis as $p) {
                count($basis) > 1 ? $d->bullet($this->fill($p)) : $d->para($this->fill($p));
            }
        }
        $d->para($this->fill(match ($opinion) {
            'unmodified' => $cfg['basis']['unmodified'],
            'disclaimer' => $op['closing'],
            default => $cfg['basis']['modified'],
        }));

        $gcText = $this->text($texts, 'gc_text', $o);
        if ($opinion !== 'disclaimer' && ($o['going_concern'] === 'uncertainty_disclosed' || trim($o['gc_text']) !== '')) {
            $d->heading($cfg['going_concern']['heading']);
            foreach (trim($o['gc_text']) !== '' ? AuditorReport::paragraphs($gcText) : [$this->goingConcern($facts, $cfg), $cfg['going_concern']['conclusion']] as $p) {
                $d->para($this->fill($p));
            }
        }
        if ($opinion !== 'disclaimer' && trim($o['emphasis']) !== '') {
            $d->heading($cfg['emphasis']['heading']);
            foreach (AuditorReport::paragraphs($this->text($texts, 'emphasis', $o)) as $p) {
                $d->para($this->fill(self::tail($p, $cfg['emphasis']['tail'])));
            }
        }
        if (trim($o['other_matter']) !== '') {
            $d->heading($cfg['other_matter']['heading']);
            foreach (AuditorReport::paragraphs($this->text($texts, 'other_matter', $o)) as $p) {
                $d->para($this->fill(self::tail($p, $cfg['emphasis']['tail'])));
            }
        }

        $d->pageBreak();
        $this->addressee($d, $cfg, $kind);
        $d->blank();
        $m = $cfg['management'];
        $d->heading($governance ? $m['heading_governance'] : $m['heading']);
        $d->para($this->fill(strtr($m['p1'], [':law' => $llc ? $m['law'] : ''])));
        $d->para($this->fill($m['p2']));
        if ($governance) {
            $d->para($this->fill($m['governance']));
        }
        $a = $cfg['auditor'];
        $d->heading($a['heading']);
        if ($opinion === 'disclaimer') {
            foreach ($a['disclaimer'] as $p) {
                $d->para($this->fill($p));
            }
        } else {
            $d->para($this->fill($a['p1']));
            $d->para($this->fill($a['p2']));
            foreach ($a['bullets'] as $b) {
                $d->bullet($this->fill($b));
            }
            if ($governance) {
                $d->para($this->fill($a['communication']));
            }
        }

        if ($llc) {
            $l = $cfg['legal'];
            $items = array_map(fn ($k) => $l['violations'][$k] ?? '', $o['violations']);
            if (trim($o['violations_other']) !== '') {
                $items = [...$items, ...AuditorReport::paragraphs($this->text($texts, 'violations_other', $o))];
            }
            $items = array_values(array_filter($items));
            $d->pageBreak();
            $this->addressee($d, $cfg, $kind);
            $d->blank();
            $d->heading($l['heading']);
            $this->vars[':besides'] = $opinion === 'adverse' ? $l['besides'] : '';
            $d->para($this->fill($items === [] ? $l['none'] : $l['some']));
            foreach ($items as $i) {
                $d->bullet($this->fill($i));
            }
        }

        $this->signature($d, $facts, $o, $cfg);

        return $d->bytes();
    }

    /** The English of an auditor's paragraph, or the mark that it is missing (the Arabic is never printed in the English report). */
    private function text(array $texts, string $key, array $o): string
    {
        $en = trim((string) ($texts[$key] ?? ''));

        return $en !== '' ? $en : (trim((string) ($o[$key] ?? '')) !== '' ? self::MISSING : '');
    }

    private function addressee(SimpleDocx $d, array $cfg, string $kind): void
    {
        foreach ($cfg['addressee'][$kind] as $i => $line) {
            $d->para($this->fill($line), ['bold' => true, 'align' => 'start', 'after' => 0]);
        }
        $d->para($cfg['form'][$kind], ['align' => 'start', 'after' => 0]);
        $d->para('Kingdom of Saudi Arabia', ['align' => 'start']);
    }

    private function goingConcern(EngagementFacts $facts, array $cfg): string
    {
        $g = $cfg['going_concern'];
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

        return $events === [] ? $g['generic'] : strtr($g['events'], [':events' => implode($g['joiner'], $events)]);
    }

    private function signature(SimpleDocx $d, EngagementFacts $facts, array $o, array $cfg): void
    {
        $profile = $facts->company->office?->documentProfile() ?? ['firm_name' => '', 'firm_title' => '', 'city' => '', 'partners' => []];
        $partner = $profile['partners'][$o['partner']] ?? ['name' => '', 'license' => ''];
        $date = preg_match('/^\d{4}-\d{2}-\d{2}$/', $o['report_date']) ? CarbonImmutable::createFromFormat('!Y-m-d', $o['report_date']) : null;
        $s = $cfg['signature'];
        $blank = '............';
        $d->blank();
        $d->table([
            [$s['for'].' '.(trim($profile['firm_name']) ?: $blank), ''],
            [trim($profile['firm_title']) !== '' ? 'Certified Public Accountants' : '', ''],
            ['', ''],
            [$partner['name'] ?: $blank, $s['date'].': '.($date ? $date->format('j F Y') : $blank)],
            [$s['partner'].' - '.$s['license'].' '.($partner['license'] ?: $blank), $s['city'].': '.(trim($profile['city']) ?: ((string) $facts->company->city ?: $blank))],
        ], [5400, 3900], ['align' => ['start', 'end']]);
    }

    private function fill(string $t): string
    {
        $t = strtr(strtr($t, $this->vars), $this->vars);

        // «the Company» at a sentence start.
        return preg_replace_callback('/(^|\.\s+)(the (Company|Establishment))/', fn ($m) => $m[1].ucfirst($m[2]), $t);
    }

    private static function tail(string $p, string $tail): string
    {
        return stripos($p, 'not modified') !== false ? $p : rtrim($p, ' .').'. '.$tail;
    }
}
