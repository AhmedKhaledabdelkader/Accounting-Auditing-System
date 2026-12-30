<?php

namespace App\Services\Statements\PriorPdf;

use App\Services\AmountParser;
use App\Services\Statements\StatementSynonyms;

/**
 * The notes as printed (brief §8.4–8.5): numbered notes and sub-notes in order across the notes pages, each with its
 * paragraphs and tables, an unnumbered heading inside a note kept as a nested part (a note's sub-table «مصاريف
 * تشغيلية*»). A number out of sequence inside a note («5 النقد وما في حكمه» between 4.5 and 4.6) is a slip: the part
 * stays in that note, flagged, and is never taken for note 5. A number with a slash is read the way that puts it in the
 * note it sits in («4/1» in note 4 is 4.1, «1/16» in note 16 is 16.1).
 *
 * A statement line is linked to its note by the note number, the title and the amount together; a line without a note
 * number by its title and amount.
 */
final class Sections
{
    /**
     * @param array<int, array> $pages extracted notes pages by page (blocks with tables marked, `table` ids)
     * @return array{sections: list<array>, flags: list<array>}
     */
    public static function build(array $pages): array
    {
        $sections = [];
        $flags = [];
        $current = null;   // the section blocks go to
        $furniture = self::furniture($pages);
        foreach ($pages as $page) {
            $started = false;   // a block of the page's own content seen (its header lines come first)
            foreach ($page['blocks'] as $b) {
                // The page's header: company, legal form, the notes' title, the period, the currency. Its lines come
                // first, as headings or (some of them) as paragraphs; a line printed atop several notes pages is one
                // wherever it sits (the header printed again mid-page).
                if ($b['type'] !== 'table' && $b['number'] === null && ((! $started && $b['type'] === 'heading') || isset($furniture[self::plain($b['text'])]))) {
                    continue;
                }
                // The page's number, wherever it sits («١٨», «صفحة 7»): never a note's text.
                if ($b['type'] !== 'table' && $b['number'] === null && self::isPageNumber($b['text'])) {
                    continue;
                }
                $started = true;
                if ($b['type'] === 'heading' && $b['number'] !== null) {
                    $number = self::number($b['number']);
                    // A note continued on a later page under its heading again («٥- السياسات المحاسبية الهامة (تتمة)»):
                    // the same note goes on, never a note of its own nor a slip.
                    if (($continued = self::continued($sections, $number, $b['number'], (string) $b['text'])) !== null) {
                        $current = $continued;
                        continue;
                    }
                    $sections[] = ['id' => count($sections), 'number' => $number, 'printed' => $b['number'], 'title' => self::title($b['text']),
                        'page' => $page['page'], 'parent' => null, 'paragraphs' => [], 'tables' => [], 'slip' => false];
                    $current = count($sections) - 1;
                    continue;
                }
                if ($current === null) {
                    continue;   // before the first note
                }
                if ($b['type'] === 'heading') {
                    // An unnumbered part of the note (a sub-table's title, «التكلفة»): nested under the note.
                    $parent = $sections[$current]['parent'] ?? $current;
                    $sections[] = ['id' => count($sections), 'number' => null, 'printed' => null, 'title' => self::title($b['text']), 'page' => $page['page'],
                        'parent' => $parent, 'paragraphs' => [], 'tables' => [], 'slip' => false];
                    $current = count($sections) - 1;
                } elseif ($b['type'] === 'paragraph') {
                    $sections[$current]['paragraphs'][] = $b['text'];
                } else {
                    $sections[$current]['tables'][] = $b['table'];
                }
            }
        }

        // Numbered parents: «4.1» under «4»; a number out of sequence inside a note stays in it, flagged.
        $main = null;   // the last top-level note
        foreach ($sections as $i => $s) {
            if ($s['number'] === null) {
                continue;
            }
            // «4/1» is part 1 of note 4 in one file and part 4 of note 1 in another: the note it sits in decides.
            $other = self::swapped($s['printed']);
            $mainNumber = $main === null ? null : self::parts($sections[$main]['number'])[0];
            if ($other !== null && $mainNumber !== null && self::parts($s['number'])[0] !== $mainNumber && self::parts($other)[0] === $mainNumber) {
                $sections[$i]['number'] = $s['number'] = $other;
            }
            $parts = self::parts($s['number']);
            if (count($parts) > 1) {
                $sections[$i]['parent'] = self::find($sections, implode('.', array_slice($parts, 0, -1)), $i) ?? $main;
                continue;
            }
            $next = self::nextNumbered($sections, $i);
            $mainNumber = $main === null ? null : self::parts($sections[$main]['number'])[0];
            // Still inside note N (its number again, or its sub-notes going on after it): a slip of a sub-note of N.
            $nextParts = $next === null ? [] : self::parts($next);
            if ($main !== null && ($parts[0] === $mainNumber || (count($nextParts) > 1 && $nextParts[0] === $mainNumber))) {
                $sections[$i]['parent'] = $main;
                $sections[$i]['slip'] = true;
                $flags[] = ['code' => 'note_number_slip', 'page' => $s['page'], 'printed' => $s['printed'], 'title' => $s['title'], 'in' => $sections[$main]['number']];
                continue;
            }
            $main = $i;
        }

        return ['sections' => self::nestLetters($sections), 'flags' => $flags];
    }

    /**
     * A note's lettered parts («أ- احتساب المخصص», «ب- حركة مخصص الزكاة», «a)») read as notes of their own: put inside the
     * last numbered note before them, with the unnumbered parts nested under them. Idempotent: a reading made before this
     * rule is fixed where it is used (App\Casts\PriorFile).
     *
     * @param list<array> $sections
     * @return list<array>
     */
    public static function nestLetters(array $sections): array
    {
        // A reading made before commas counted as dots («٣,٢ الزكاة» taken for a note of its own): numbered again from
        // what was printed, and put inside its note.
        foreach ($sections as $i => $s) {
            if ($s['printed'] === null || $s['number'] === null || $s['parent'] !== null) {
                continue;
            }
            $number = self::number($s['printed']);
            $parts = explode('.', (string) $number);
            if ($number !== $s['number'] && count($parts) > 1 && ctype_digit($parts[0])) {
                $sections[$i]['number'] = $number;
                $sections[$i]['parent'] = self::find($sections, implode('.', array_slice($parts, 0, -1)), $i) ?? self::find($sections, $parts[0], $i);
            }
        }
        $main = null;
        foreach ($sections as $i => $s) {
            if ($s['number'] === null) {
                continue;
            }
            if (self::isLetter($s['number'])) {
                if ($s['parent'] === null && $main !== null) {
                    $sections[$i]['parent'] = $main;
                }
                continue;
            }
            if ($s['parent'] === null) {
                $main = $i;
            }
        }

        return $sections;
    }

    /** A part's letter, not a note's number: one Arabic letter («أ», «ب», «ج», «هـ»), or a Latin one. */
    public static function isLetter(string $number): bool
    {
        return preg_match('/^(\p{Arabic}ـ?|[a-zA-Z])$/u', trim($number, " ()-–:.\u{0640}")) === 1 && preg_match('/^\d/u', $number) !== 1;
    }

    /**
     * The note of each statement line: by number, title and amount together. A candidate scores 1 for the number, the
     * share of words in common with the line, and 2 for an amount of its tables equal to the line's in either year.
     *
     * @param list<array{statement: string, row: int, label: string, note: ?string, amounts: list<float>}> $lines
     * @param list<array> $sections Sections::build()
     * @param array<int, array> $tables by id
     * @return list<array{statement: string, row: int, section: ?int, by: list<string>, certain: bool}>
     */
    public static function link(array $lines, array $sections, array $tables): array
    {
        $out = [];
        foreach ($lines as $line) {
            $best = null;
            foreach ($sections as $s) {
                if ($s['parent'] !== null) {
                    continue;   // a note itself, not a part of one
                }
                $by = [];
                $score = 0.0;
                if ($line['note'] !== null && $s['number'] === self::number($line['note'])) {
                    $by[] = 'number';
                    $score += 1;
                }
                $words = self::overlap($line['label'], $s['title']);
                if ($words > 0.0) {
                    $by[] = 'title';
                    $score += $words;
                }
                if ($line['amounts'] && self::hasAmount(self::tablesOf($s['id'], $sections, $tables), $line['amounts'])) {
                    $by[] = 'amount';
                    $score += 2;
                }
                // A line with a note number links only to that number; a line without one needs its title and an amount.
                $ok = $line['note'] !== null ? in_array('number', $by, true) : in_array('amount', $by, true) && in_array('title', $by, true);
                if ($ok && ($best === null || $score > $best['score'])) {
                    $best = ['section' => $s['id'], 'by' => $by, 'score' => $score];
                }
            }
            $out[] = ['statement' => $line['statement'], 'row' => $line['row'], 'section' => $best['section'] ?? null, 'by' => $best['by'] ?? [],
                'certain' => $best !== null && in_array('amount', $best['by'], true)];
        }
        // A note a line names by its number is that line's: another line without a number isn't linked to it by its
        // words and an amount alone, unless it prints the same figures (the line printed again).
        $claimed = [];
        foreach ($out as $k => $l) {
            if (in_array('number', $l['by'], true)) {
                $claimed[$l['section']] = $lines[$k]['amounts'];
            }
        }
        foreach ($out as $k => $l) {
            if ($l['section'] !== null && isset($claimed[$l['section']]) && ! in_array('number', $l['by'], true) && $lines[$k]['amounts'] != $claimed[$l['section']]) {
                $out[$k] = ['section' => null, 'by' => [], 'certain' => false] + $l;
            }
        }

        return $out;
    }

    /**
     * The statement line a note explains (its link), by year: [year => amount]; null without a link.
     *
     * @param int $section the note, or a part of it
     */
    public static function lineOf(array $doc, int $section): ?array
    {
        for ($top = $doc['sections'][$section]; $top['parent'] !== null; $top = $doc['sections'][$top['parent']]);
        $link = collect($doc['links'] ?? [])->first(fn ($l) => $l['section'] === $top['id']);
        if ($link === null) {
            return null;
        }
        $st = $doc['statements'][$link['statement']];
        $out = [];
        foreach ($st['rows'][$link['row']]['cells'] as $i => $c) {
            $role = $st['roles']['roles'][$i] ?? null;
            if ($role !== null && $c['amount'] !== null && ($year = $doc['years'][$role] ?? null) !== null) {
                $out[$year] = $c['amount'];
            }
        }

        return $out;
    }

    /** The tables of a note and of its parts. */
    public static function tablesOf(int $id, array $sections, array $tables): array
    {
        return array_values(array_intersect_key($tables, array_flip(self::tableIds($id, $sections))));
    }

    private static function tableIds(int $id, array $sections): array
    {
        $ids = $sections[$id]['tables'];
        foreach ($sections as $s) {
            if ($s['parent'] === $id) {
                $ids = [...$ids, ...self::tableIds($s['id'], $sections)];
            }
        }

        return $ids;
    }

    /**
     * A note number as compared: Western digits, «1/16» and «16.1» alike as 16.1, a part printed with a dash («٥-١»,
     * «5-4-1») with dots, without brackets or dashes around it.
     */
    public static function number(?string $printed): ?string
    {
        if ($printed === null) {
            return null;
        }
        $n = str_replace(' ', '', AmountParser::asciiDigits(trim($printed)));
        $n = trim($n, "()[]-–—ـ:.");
        // «٤,١» / «4،1» / «4٫1»: a part of note 4 printed with a comma, as «4.1»; «٥-١» / «5–4–1» with a dash, the same.
        $n = (string) preg_replace('/(?<=\d)[,،٫\-–—ـ](?=\d)/u', '.', $n);
        if (preg_match('/^(\d+)\/(\d+)$/u', $n, $m)) {
            return "{$m[2]}.{$m[1]}";   // «1/16»: the first part of note 16
        }
        if (preg_match('/^(\d+)\/(.+)$/u', $n, $m)) {
            return "{$m[1]}.{$m[2]}";   // «15/أ»
        }

        return $n;
    }

    /**
     * A number printed as numbers with a slash or a dash between them, read the other way round («1/16» as 1.16,
     * «1-5» as 5.1): a right-to-left page prints them either way, so the note it sits in decides; else null.
     */
    private static function swapped(?string $printed): ?string
    {
        $n = self::number($printed);

        return $n !== null && preg_match('/^\d+(?:[\/\-–—ـ]\d+)+$/u', trim(str_replace(' ', '', AmountParser::asciiDigits(trim((string) $printed))), "()[]-–—ـ:."))
            ? implode('.', array_reverse(explode('.', $n))) : null;
    }

    /**
     * The note a numbered heading continues, when it prints an earlier note's number again (either way round) with
     * «(تتمة)» or the same title: the latest such note; else null.
     */
    private static function continued(array $sections, string $number, string $printed, string $text): ?int
    {
        $marked = preg_match('/تتمة|تابع|متابعة|continued|cont\.?\)/iu', $text) === 1;
        $title = self::plain(self::title($text));
        $mine = array_filter([$number, self::swapped($printed)]);
        for ($i = count($sections) - 1; $i >= 0; $i--) {
            $s = $sections[$i];
            if ($s['number'] === null || array_intersect($mine, array_filter([$s['number'], self::swapped($s['printed'])])) === []) {
                continue;
            }

            return $marked || ($title !== '' && $title === self::plain($s['title'])) ? $i : null;
        }

        return null;
    }

    /**
     * The lines printed atop several notes pages (the company, its legal form, the period, «جميع المبالغ…»): the text
     * of every heading or paragraph before a page's first note number or table, found so on two pages or more, as
     * self::plain() makes it. A note's own heading repeated in two notes («حركة المخصص») follows a number: never one.
     *
     * @return array<string, true>
     */
    private static function furniture(array $pages): array
    {
        $seen = [];
        foreach ($pages as $page) {
            $top = [];
            foreach ($page['blocks'] as $b) {
                if ($b['type'] === 'table' || $b['number'] !== null) {
                    break;
                }
                $top[] = self::plain($b['text']);
            }
            foreach (array_unique($top) as $text) {
                if ($text !== '') {
                    $seen[$text] = ($seen[$text] ?? 0) + 1;
                }
            }
        }

        return array_fill_keys(array_keys(array_filter($seen, fn ($n) => $n >= 2)), true);
    }

    /** Text compared as words: «(تتمة)» and the like dropped, no punctuation, Western digits, spaces squeezed. */
    private static function plain(?string $text): string
    {
        $t = AmountParser::asciiDigits((string) $text);
        $t = (string) preg_replace('/\(?\s*(?:تتمة|تابع|متابعة|continued)\s*\)?/iu', ' ', $t);
        $t = (string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', $t);

        return trim((string) preg_replace('/\s+/u', ' ', $t));
    }

    /** A line that is only the page's number («١٨», «- 7 -», «صفحة 7»). */
    private static function isPageNumber(?string $text): bool
    {
        return preg_match('/^[\s\-–—(]*(?:صفحة|الصفحة|page)?\s*[0-9٠-٩۰-۹]{1,3}[\s\-–—)]*$/iu', trim((string) $text)) === 1;
    }

    private static function parts(string $number): array
    {
        return explode('.', $number);
    }

    private static function find(array $sections, string $number, int $before): ?int
    {
        for ($i = $before - 1; $i >= 0; $i--) {
            // A number printed by mistake («4» for 4.4) is never the note others hang from: the real one before it is.
            if ($sections[$i]['number'] === $number && ! $sections[$i]['slip']) {
                return $i;
            }
        }

        return null;
    }

    private static function nextNumbered(array $sections, int $i): ?string
    {
        for ($j = $i + 1; $j < count($sections); $j++) {
            if ($sections[$j]['number'] !== null) {
                return $sections[$j]['number'];
            }
        }

        return null;
    }

    /** A note's title without its number copied into it («١٦ - الإيرادات», «٥-٥ المخزون», «-١٠ ممتلكات») nor a colon after it. */
    private static function title(?string $text): string
    {
        $t = trim((string) preg_replace('/[\s:：\-ـ]+$/u', '', (string) $text));
        $t = (string) preg_replace('/^[\s\-–—ـ(]*[0-9٠-٩۰-۹]{1,2}(?:\s*[\/.,،٫\-–—ـ]\s*[0-9٠-٩۰-۹]{1,2})*\s*[\-–—ـ:.)]*\s+(?=\p{L})/u', '', $t);

        return trim($t);
    }

    /** The share of the line's words found in the title (normalised words; «الموجودات» = «الأصول» …). */
    private static function overlap(string $label, string $title): float
    {
        $a = array_filter(explode(' ', StatementSynonyms::wording($label)), fn ($w) => mb_strlen($w) > 2);
        $b = explode(' ', StatementSynonyms::wording($title));

        return $a === [] ? 0.0 : count(array_intersect($a, $b)) / count($a);
    }

    private static function hasAmount(array $tables, array $amounts): bool
    {
        foreach ($tables as $t) {
            foreach ($t['rows'] as $r) {
                foreach ($r['cells'] as $c) {
                    foreach ($amounts as $a) {
                        if ($c['amount'] !== null && abs($a) > Tables::TOLERANCE && abs(abs($c['amount']) - abs($a)) <= Tables::TOLERANCE) {
                            return true;
                        }
                    }
                }
            }
        }

        return false;
    }
}
