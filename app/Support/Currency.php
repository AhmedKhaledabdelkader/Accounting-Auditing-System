<?php

namespace App\Support;

/**
 * The company's presentation currency (2026-12-08: SAR, USD, AED, EGP). The template's wording is in Saudi riyals; for
 * another currency its words are put in place of the riyal's, form for form (the noun, its adjective, with the article,
 * with «ب»), so «بالريال السعودي» reads «بالدولار الأمريكي» and «(5,000) ريال سعودي» «(5,000) دولار أمريكي». A bare
 * «ريال» after a figure (the working papers' «… ريال») takes the currency's noun. Nothing changes for SAR.
 */
final class Currency
{
    public const CODES = ['SAR', 'USD', 'AED', 'EGP'];

    /** code → [noun, adjective, plural (3–10)] */
    private const WORDS = [
        'SAR' => ['ريال', 'سعودي', 'ريالات'],
        'USD' => ['دولار', 'أمريكي', 'دولارات'],
        'AED' => ['درهم', 'إماراتي', 'دراهم'],
        'EGP' => ['جنيه', 'مصري', 'جنيهات'],
    ];

    public static function normalize(?string $code): string
    {
        $code = strtoupper(trim((string) $code));

        return in_array($code, self::CODES, true) ? $code : 'SAR';
    }

    /** The currency's full name: «الدولار الأمريكي». */
    public static function name(?string $code): string
    {
        [$noun, $adj] = self::WORDS[self::normalize($code)];

        return "ال{$noun} ال{$adj}";
    }

    /** The unit under an amount column: «ريال سعودي», «دولار أمريكي». */
    public static function unit(?string $code): string
    {
        [$noun, $adj] = self::WORDS[self::normalize($code)];

        return "{$noun} {$adj}";
    }

    /** A text in riyals put in the currency. */
    public static function localize(string $text, ?string $code): string
    {
        $code = self::normalize($code);
        if ($code === 'SAR' || ! str_contains($text, 'ريال') && ! str_contains($text, 'سعودي')) {
            return $text;
        }
        [$noun, $adj, $plural] = self::WORDS[$code];
        $map = [
            'بالريال السعودي' => "بال{$noun} ال{$adj}",
            'الريال السعودي'  => "ال{$noun} ال{$adj}",
            'ريال سعودي'      => "{$noun} {$adj}",
            'ريالات'          => $plural,
            'بالريال'         => "بال{$noun}",
            'الريال'          => "ال{$noun}",
        ];
        $text = strtr($text, $map);

        // A bare «ريال» (after a figure): the noun; whole words only («ريالين» and the like stay as they are rare).
        return (string) preg_replace('/(?<![\p{L}])ريال(?![\p{L}])/u', $noun, $text);
    }

    /**
     * The template's runs, in order (Word splits «(الريال» «السعودي)» across runs): each run localized, and a run that
     * starts with «السعودي» right after one ending with «الريال» takes the adjective.
     *
     * @param list<string> $runs
     * @return list<string>
     */
    public static function localizeRuns(array $runs, ?string $code): array
    {
        $code = self::normalize($code);
        if ($code === 'SAR') {
            return $runs;
        }
        [, $adj] = self::WORDS[$code];
        $out = [];
        $afterRiyal = false;
        foreach ($runs as $run) {
            $trimmed = ltrim($run);
            if ($afterRiyal && $trimmed !== '' && preg_match('/^السعودي(?![\p{L}])/u', $trimmed) === 1) {
                $run = (string) preg_replace('/السعودي(?![\p{L}])/u', "ال{$adj}", $run, 1);
            }
            if (trim($run) !== '') {
                $afterRiyal = preg_match('/(?:ال)?ريال\s*$/u', $run) === 1;
            }
            $out[] = self::localize($run, $code);
        }

        return $out;
    }
}
