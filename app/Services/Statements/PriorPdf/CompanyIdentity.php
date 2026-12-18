<?php

namespace App\Services\Statements\PriorPdf;

use App\Models\Company;
use App\Services\AmountParser;
use App\Support\ImportNormalizer;

/**
 * Whether last year's statements are the report's company's: its name and commercial registration as the notes print them
 * against the company's profile, and the other companies of the app that last year's file names (the same registration
 * number, or the same name). Only said, never acted on: which company a report is for is the user's choice.
 */
final class CompanyIdentity
{
    /**
     * @param array<string, array{value: string, page: int}> $facts CompanyFacts::of()
     * @return array{differs: list<array{field: string, file: string, company: string, page: int}>, matches: list<array{id: string, name_ar: string, by: string}>}
     */
    public static function of(?Company $company, array $facts): array
    {
        $name = fn (?string $s) => ImportNormalizer::text($s);
        $cr = fn (?string $s) => preg_replace('/\D+/', '', AmountParser::asciiDigits((string) $s));
        $differs = [];
        foreach (['name_ar' => $name, 'cr_number' => $cr] as $field => $norm) {
            $file = $facts[$field]['value'] ?? null;
            $own = $company?->{$field};
            if ($file === null || $own === null || trim((string) $own) === '' || $norm($file) === $norm($own)) {
                continue;
            }
            // 2026-12-13 (تقرير الفحص #8، لولوه والجزيرة): a difference that isn't one was leaving the notes «[ناقص]»:
            // - the registration: since the 2025 reform the company's number is the unified «700…» one, while last year's
            //   notes print the old registration (1010…): either of the company's numbers matching is the same company, and
            //   an old number against a unified one can't be compared at all (not a difference);
            // - the name: «شركة لولوه ميديسن» is «شركة لولوه ميدسين التجارية»: the legal-form words aside, the same words
            //   with a letter swapped or dropped.
            if ($field === 'cr_number' && (in_array($cr($file), array_filter([$cr($company?->cr_number), $cr($company?->unified_number ?? null)]), true)
                || (str_starts_with($cr($own), '7') !== str_starts_with($cr($file), '7')))) {
                continue;
            }
            if ($field === 'name_ar' && self::sameName((string) $file, (string) $own)) {
                continue;
            }
            $differs[] = ['field' => $field, 'file' => $file, 'company' => (string) $own, 'page' => $facts[$field]['page']];
        }
        $matches = [];
        if (isset($facts['name_ar']) || isset($facts['cr_number'])) {
            foreach (Company::query()->when($company, fn ($q) => $q->whereKeyNot($company->id))->get(['id', 'name_ar', 'cr_number']) as $other) {
                $by = match (true) {
                    isset($facts['cr_number']) && $cr($other->cr_number) !== '' && $cr($other->cr_number) === $cr($facts['cr_number']['value']) => 'cr_number',
                    isset($facts['name_ar']) && $name($other->name_ar) === $name($facts['name_ar']['value']) => 'name_ar',
                    default => null,
                };
                if ($by !== null) {
                    $matches[] = ['id' => $other->id, 'name_ar' => $other->name_ar, 'by' => $by];
                }
            }
        }

        return ['differs' => $differs, 'matches' => $matches];
    }

    /** Two spellings of one company's name: the legal-form words left out, the same words up to a swapped or missing letter. */
    public static function sameName(string $a, string $b): bool
    {
        $legal = ['شركه', 'شركة', 'مؤسسه', 'مؤسسة', 'موسسه', 'التجاريه', 'التجارية', 'تجاريه', 'المحدوده', 'المحدودة', 'ذات', 'مسؤوليه', 'مسؤولية', 'مسوليه', 'محدوده', 'محدودة', 'للتجاره', 'للتجارة'];
        $words = function (string $s) use ($legal) {
            $t = ImportNormalizer::text($s);
            return array_values(array_filter(explode(' ', $t), fn ($w) => $w !== '' && ! in_array($w, array_map(ImportNormalizer::text(...), $legal), true)));
        };
        $x = $words($a);
        $y = $words($b);
        if ($x === [] || count($x) !== count($y)) {
            return false;
        }
        foreach ($x as $i => $w) {
            $v = $y[$i];
            if ($w === $v) {
                continue;
            }
            $cx = mb_str_split($w);
            $cy = mb_str_split($v);
            $sx = $cx; sort($sx);
            $sy = $cy; sort($sy);
            // a swapped pair of letters, or one letter more or less, in a word of four letters or more
            $close = min(count($cx), count($cy)) >= 4 && ($sx === $sy || abs(count($cx) - count($cy)) === 1 && self::oneDropped($cx, $cy));
            if (! $close) {
                return false;
            }
        }

        return true;
    }

    /** One list is the other with exactly one letter dropped. */
    private static function oneDropped(array $a, array $b): bool
    {
        [$long, $short] = count($a) > count($b) ? [$a, $b] : [$b, $a];
        for ($i = 0; $i < count($long); $i++) {
            $try = $long;
            array_splice($try, $i, 1);
            if ($try === $short) {
                return true;
            }
        }

        return false;
    }
}
