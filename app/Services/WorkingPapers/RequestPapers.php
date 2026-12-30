<?php

namespace App\Services\WorkingPapers;

use App\Models\DocumentRequest;

/**
 * Which working papers and recalculations («paper.loans», «recalc.eosb») a document request's files serve (2026-12-30): the
 * ones the accountant linked it to; else, for a request in their own words (not a line of the checklist, which has its number,
 * nor a letter), the ones its title speaks of (config paper_sources.titles). The checklist's own lines keep their sections.
 */
final class RequestPapers
{
    /** Whether the request serves the paper; `sections`: words of the sections whose requests serve it too. */
    public static function serves(DocumentRequest $r, string $paper, array $sections = []): bool
    {
        $linked = (array) ($r->papers ?? []);
        if ($linked !== []) {
            return in_array($paper, $linked, true);
        }
        $title = RecalcGuide::plain((string) $r->title);
        // The keys have dots: not a dot path.
        $not = ((array) config('paper_sources.not_titles'))[$paper] ?? null;
        if ($not !== null && preg_match($not, $title) === 1) {
            return false;
        }
        foreach ($sections as $w) {
            if (mb_stripos((string) $r->section, $w) !== false) {
                return true;
            }
        }
        $pattern = ((array) config('paper_sources.titles'))[$paper] ?? null;

        return $r->number === null && $r->letter === null && $r->paper === null && $pattern !== null && preg_match($pattern, $title) === 1;
    }

    /** @return list<string> the papers a request is linked to: by hand, else by its title */
    public static function of(DocumentRequest $r): array
    {
        return array_values(array_filter(array_keys((array) config('paper_sources.sources')), fn ($p) => self::serves($r, $p)));
    }
}
