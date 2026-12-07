<?php

namespace App\Services\Statements;

use App\Services\AmountParser;

/**
 * A useful life as the policies note prints it (2026-12-08, «جدول الأعمار الإنتاجية فيه أرقام غير منطقية»):
 *  - always in years, with its unit («4 سنوات»), one figure or a range («3 - 5 سنوات»);
 *  - a depreciation rate written instead («25%», «نسبة 25») is converted (100 / rate: straight-line);
 *  - land is never depreciated: no life, not in the table;
 *  - a life outside what is usual for its kind (config financial_statements.useful_life_bounds) is said to the auditor,
 *    with the life it would be had a rate been written as years (40 «years» for computers: 2.5% → 40, or 40% → 2.5).
 */
final class UsefulLife
{
    private const LAND = '/(^|\s|ال)(أراض|اراض|أرض|ارض)(ي|ى)?(\s|$)/u';

    /** Land (أراضي، الأرض): no useful life. */
    public static function isLand(string $label): bool
    {
        return preg_match(self::LAND, trim($label)) === 1 && preg_match('/مبان|مباني|تحسين|أرضيات|ارضيات/u', $label) !== 1;
    }

    /**
     * A life as written (years, a range, or a rate) read: its years, low and high. Null when it holds no figure, or a figure
     * no life can be (zero, a rate above 100%).
     *
     * @return ?array{low: float, high: float, from_rate: bool}
     */
    public static function read(?string $raw): ?array
    {
        if ($raw === null || trim($raw) === '') {
            return null;
        }
        $s = AmountParser::asciiDigits(str_replace(['٫', ','], '.', trim($raw)));
        preg_match_all('/\d+(?:\.\d+)?/', $s, $m);
        $n = array_map('floatval', array_slice($m[0], 0, 2));
        if ($n === [] || min($n) <= 0) {
            return null;
        }
        $rate = str_contains($s, '%') || str_contains($s, '٪') || preg_match('/نسب|معدل|rate/iu', $s) === 1;
        if ($rate) {
            if (max($n) > 100) {
                return null;
            }
            $years = array_map(fn ($r) => round(100 / $r, 2), $n);

            return ['low' => min($years), 'high' => max($years), 'from_rate' => true];
        }

        return ['low' => min($n), 'high' => max($n), 'from_rate' => false];
    }

    /** The life as printed: «4 سنوات», «20 سنة», «3 - 5 سنوات», «2.5 سنة». Null for what doesn't read as one. */
    public static function text(?string $raw): ?string
    {
        $r = self::read($raw);
        if ($r === null) {
            return $raw === null || trim($raw) === '' ? null : trim($raw);
        }
        $n = fn (float $x) => rtrim(rtrim(number_format($x, 2, '.', ''), '0'), '.');
        $figure = $r['low'] === $r['high'] ? $n($r['low']) : $n($r['low']).' - '.$n($r['high']);

        return $figure.' '.self::unit($r['high']);
    }

    /** The Arabic unit after a number: 1 سنة، 2 سنتان، 3–10 سنوات، 11 فأكثر (وأي كسر) سنة. */
    public static function unit(float $years): string
    {
        if (floor($years) !== $years) {
            return 'سنة';
        }

        return match (true) {
            $years === 2.0 => 'سنتان',
            $years >= 3 && $years <= 10 => 'سنوات',
            default => 'سنة',
        };
    }

    /**
     * What is usual for the asset's kind (by the note's category, else the words of its name): [min, max] years.
     *
     * @return array{0: float, 1: float}
     */
    public static function bounds(?string $own, string $label): array
    {
        $b = (array) config('financial_statements.useful_life_bounds', []);
        if ($own !== null && isset($b['categories'][$own])) {
            return $b['categories'][$own];
        }
        foreach ((array) ($b['words'] ?? []) as $pattern => $range) {
            if (preg_match($pattern, $label) === 1) {
                return $range;
            }
        }

        return $b['other'] ?? [1, 50];
    }

    /**
     * Why a life is not reasonable for its kind, or null: the years, the usual range, and (when it fits) the reading as a
     * rate written as years.
     *
     * @return ?array{years: string, min: float, max: float, as_rate: ?string}
     */
    public static function unreasonable(?string $raw, ?string $own, string $label): ?array
    {
        $r = self::read($raw);
        if ($r === null) {
            return null;
        }
        [$min, $max] = self::bounds($own, $label);
        if ($r['low'] >= $min && $r['high'] <= $max) {
            return null;
        }
        // Had the figure been a rate: 100 / it, when that falls in the usual range.
        $asRate = null;
        if (! $r['from_rate'] && $r['low'] === $r['high'] && $r['high'] <= 100) {
            $y = round(100 / $r['high'], 2);
            if ($y >= $min && $y <= $max) {
                $asRate = self::text((string) $y);
            }
        }

        return ['years' => (string) self::text($raw), 'min' => $min, 'max' => $max, 'as_rate' => $asRate];
    }
}
