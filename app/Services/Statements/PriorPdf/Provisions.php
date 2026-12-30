<?php

namespace App\Services\Statements\PriorPdf;

use App\Services\Statements\PriorNoteItems;

/**
 * Last year's movement of each provision (end of service, zakat, other provisions, impairment) as its note in last year's
 * statements prints it: the note explaining the provision's line, its movement table (the opening and closing balances
 * by their words), each row placed on the schedule's row by its words (formed / charged, paid / used, reversed, prior
 * years' differences). The comparative of the note's movement table, where the accountant typed nothing: the notes are
 * last year's statements', never the trial balance's (the accountant's rule).
 */
final class Provisions
{
    /** Row words → the schedule's row (`increase` / `decrease` are the schedule's own rows). Checked in this order. */
    private const ROWS = [
        'closing'                => '/(نهاية|آخر|اخر|ختامي|الختامي)/u',
        'opening'                => '/(بداية|بدايه|أول|اول|افتتاحي|الافتتاحي)/u',
        'prior_year_adjustments' => '/(فروق|سنوات\s+سابق|الربط|ربط\s+نهائي)/u',
        'reversal'               => '/(\bرد\b|ردّ|انتفى|انتفي|عكس|إلغاء|الغاء)/u',
        'increase'               => '/(المكون|مكون|المحمل|محمل|المضاف|إضاف|اضاف|المكونة|تكوين)/u',
        'decrease'               => '/(المسدد|مسدد|المدفوع|مدفوع|المستخدم|مستخدم|المستبعد|مشطوب|شطب|سداد|المسدده)/u',
    ];

    /**
     * @param array $file the confirmed file of last year's statements (with its document)
     * @param array $fileRows the accountant's choices on its rows
     * @param array<string, array> $schedules the provision schedules' config (key → kind, line, increase, decrease)
     * @return array<string, float> `<schedule>.<row>` → last year's amount (positive), for the schedules last year's notes print
     */
    public static function comparative(array $file, array $fileRows, array $schedules): array
    {
        $doc = $file['document'] ?? null;
        if ($doc === null) {
            return [];
        }
        $out = [];
        foreach ($schedules as $key => $cfg) {
            // A provision with no line of its own (the receivables' impairment, netted on them): the note of the line it is
            // netted on, whose movement table is the one that rolls (the note's first table is the receivables' net).
            $line = $cfg['line'] ?? $cfg['note_line'] ?? null;
            if (($cfg['kind'] ?? null) !== 'provision' || $line === null) {
                continue;
            }
            $section = PriorNoteItems::section($doc, $file, $fileRows, [$line]) ?? self::titled($doc, $file, $fileRows, $line);
            if ($section === null) {
                continue;
            }
            $tables = Sections::tablesOf($section, $doc['sections'], $doc['tables']);
            // Zakat and income tax in one note (2026-12-20): the zakat provision's movement is the table after the zakat
            // base, not the income tax's before it; the tables before it are read only when none after it rolls.
            if ($key === 'zakat' && ($base = \App\Services\Statements\ZakatBase::zakatTable(array_values(array_filter($tables, fn ($t) => ! ($t['movement'] ?? false))))) !== null) {
                $at = array_search($base, $tables, true);
                $tables = [...array_slice($tables, $at + 1), ...array_slice($tables, 0, $at)];
            }
            foreach ($tables as $t) {
                $rows = self::read($t, $cfg);
                if ($rows !== null) {
                    foreach ($rows as $row => $amount) {
                        $out["{$key}.{$row}"] = $amount;
                    }
                    break;
                }
            }
        }

        return $out;
    }

    /**
     * The note of a line printed without its note's number (2026-12-06, مصنع الجزيرة: «مخصص الزكاة» with no number, its
     * note 16 «مخصص الزكاة»): the one top note titled as the file's row placed on the line, else none.
     */
    private static function titled(array $doc, array $file, array $fileRows, string $line): ?int
    {
        $wordings = [];
        foreach ($file['blocks'] ?? [] as $b => $block) {
            foreach ($block['rows'] as $r) {
                if (\App\Services\Statements\PriorYearResolver::rowLine(['rows' => $fileRows], $b, $r) === $line && trim((string) $r['label']) !== '') {
                    $wordings[\App\Services\Statements\StatementSynonyms::wording((string) $r['label'])] = true;
                }
            }
        }
        $found = array_values(array_filter($doc['sections'] ?? [], fn ($s) => $s['parent'] === null && ! ($s['slip'] ?? false)
            && isset($wordings[\App\Services\Statements\StatementSynonyms::wording((string) $s['title'])])));

        return count($found) === 1 ? $found[0]['id'] : null;
    }

    /** A movement table's rows on the schedule's rows; null when it is no movement table (no opening and closing rows). */
    private static function read(array $t, array $cfg): ?array
    {
        $at = array_search('current', $t['roles']['roles'] ?? [], true);
        if ($at === false) {
            $at = count($t['columns']) === 1 ? 0 : null;
        }
        if ($at === null) {
            return null;
        }
        $out = [];
        foreach ($t['rows'] as $r) {
            if (($r['kind'] ?? 'line') === 'heading' || ($amount = $r['cells'][$at]['amount'] ?? null) === null) {
                continue;
            }
            foreach (self::ROWS as $row => $pattern) {
                if (preg_match($pattern, (string) $r['label']) === 1) {
                    $row = match ($row) {
                        'increase' => $cfg['increase'] ?? 'charge',
                        'decrease' => $cfg['decrease'] ?? 'paid',
                        default    => $row,
                    };
                    if (! isset($out[$row])) {
                        $out[$row] = abs((float) $amount);
                    }
                    break;
                }
            }
        }
        if (! isset($out['opening'], $out['closing'])) {
            return null;
        }
        // The movement must roll: opening + formed − used − reversed (± prior years' differences) = closing, a riyal or two aside.
        $increase = $out[$cfg['increase'] ?? 'charge'] ?? 0.0;
        $decrease = $out[$cfg['decrease'] ?? 'paid'] ?? 0.0;
        $rolled = $out['opening'] + $increase - $decrease - ($out['reversal'] ?? 0.0);
        if (abs($rolled - $out['closing']) > Tables::TOLERANCE && isset($out['prior_year_adjustments'])) {
            $rolled += $out['prior_year_adjustments'];
        }
        if (abs($rolled - $out['closing']) > Tables::TOLERANCE * 2) {
            return null;   // not read clearly enough to use: left to the accountant
        }
        unset($out['closing']);   // the closing row is last year's approved line already

        return $out;
    }
}
