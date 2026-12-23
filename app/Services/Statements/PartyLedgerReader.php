<?php

namespace App\Services\Statements;

use App\Services\AmountParser;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\IOFactory;

/**
 * A customers' or suppliers' analysis as the client's system exports it (Excel or CSV), read without guessing: on each
 * sheet, the header row that names a party column and either a debit and a credit column or a balance column; then a party
 * per row, totals and blank rows left out. Where the sheet carries several debit/credit pairs (opening, movement, closing),
 * the closing pair is read: the one its header (or the merged header above it) calls the balance or the closing, else the
 * last. A balance column's sign is kept as printed; which side it means is decided against the trial balance
 * (PartyBalances), never assumed.
 */
final class PartyLedgerReader
{
    private const NAME = '/اسم|العميل|المورد|الحساب|البيان|الطرف|الجهة|name|customer|supplier|vendor|party|description|account/iu';

    private const CODE = '/^(رقم|الرقم|كود|الكود|code|no\.?|number|#)|رقم\s*(ال)?(حساب|عميل|مورد)|account\s*(no|number|code)|customer\s*(no|code)|vendor\s*(no|code)/iu';

    private const DEBIT = '/مدين|debit|(^|\s)dr\.?($|\s)/iu';

    private const CREDIT = '/دائن|credit|(^|\s)cr\.?($|\s)/iu';

    private const BALANCE = '/الرصيد|رصيد|balance|net|صافي|المبلغ|amount|الإجمالي|اجمالي|الاجمالي|total/iu';

    private const CLOSING = '/ختام|آخر|اخر|نهاي|الرصيد|رصيد|closing|ending|balance/iu';

    private const TOTAL_ROW = '/^(ال)?(إجمالي|اجمالي|الإجمالي|مجموع|المجموع|الاجمالي)(\s|$)|^(grand\s*)?(sub\s*-?)?total(\s|$)/iu';

    /**
     * @return list<array{sheet: string, header_row: int, kind: 'pair'|'balance', columns: array<string, string>, parties: list<array{name: string, code: ?string, amount: float, row: int}>}>
     *         amount: debit − credit for a pair; the balance as printed for a balance column (its side decided later)
     */
    public static function read(string $path): array
    {
        try {
            $book = IOFactory::load($path);
        } catch (\Throwable) {
            return [];
        }
        $out = [];
        foreach ($book->getWorksheetIterator() as $sheet) {
            $rows = $sheet->toArray(null, true, false, false);
            // A merged header («الرصيد الختامي» over its debit and credit) gives its words to every column under it.
            foreach ($sheet->getMergeCells() as $range) {
                [[$c1, $r1], [$c2, $r2]] = Coordinate::rangeBoundaries($range);
                $value = $rows[$r1 - 1][$c1 - 1] ?? null;
                for ($r = $r1; $r <= $r2; $r++) {
                    for ($c = $c1; $c <= $c2; $c++) {
                        $rows[$r - 1][$c - 1] = $value;
                    }
                }
            }
            if (($found = self::sheet(array_values($rows), $sheet->getTitle())) !== null) {
                $out[] = $found;
            }
        }

        return $out;
    }

    /** One sheet's parties, or null when no header row names a party and its amounts. */
    public static function sheet(array $rows, string $title = ''): ?array
    {
        foreach (array_slice($rows, 0, 30, true) as $i => $row) {
            $cols = self::columns((array) $row, (array) ($rows[$i - 1] ?? []));
            if ($cols === null) {
                continue;
            }
            $parties = [];
            foreach (array_slice($rows, $i + 1, null, true) as $j => $r) {
                $name = trim(preg_replace('/\s+/u', ' ', (string) ($r[$cols['name']] ?? '')));
                $code = isset($cols['code']) ? trim((string) ($r[$cols['code']] ?? '')) : '';
                if ($name === '' && $code === '') {
                    continue;
                }
                if (preg_match(self::TOTAL_ROW, $name) || ($name === '' && preg_match(self::TOTAL_ROW, $code))) {
                    continue;
                }
                $amount = $cols['kind'] === 'pair'
                    ? (AmountParser::parse($r[$cols['debit']] ?? null) ?? 0.0) - (AmountParser::parse($r[$cols['credit']] ?? null) ?? 0.0)
                    : (AmountParser::parse($r[$cols['balance']] ?? null) ?? 0.0);
                if (abs($amount) < 0.005) {
                    continue;
                }
                $parties[] = ['name' => $name !== '' ? $name : $code, 'code' => $code !== '' ? $code : null, 'amount' => round($amount, 2), 'row' => $j + 1];
            }
            if ($parties !== []) {
                $words = fn (string $k) => trim((string) ($rows[$i - 1][$cols[$k]] ?? '').' '.(string) ($row[$cols[$k]] ?? ''));
                $named = ['name' => $words('name')];
                foreach (['code', 'debit', 'credit', 'balance'] as $k) {
                    if (isset($cols[$k])) {
                        $named[$k] = $words($k);
                    }
                }

                return ['sheet' => $title, 'header_row' => $i + 1, 'kind' => $cols['kind'], 'columns' => $named, 'parties' => $parties];
            }
        }

        return null;
    }

    /** A header row's columns: name (+ code) and a closing debit/credit pair or a balance; null when it isn't one. */
    private static function columns(array $row, array $above): ?array
    {
        $name = $code = null;
        $debits = $credits = $balances = [];
        $closing = [];
        foreach ($row as $c => $v) {
            $text = trim(is_scalar($v) ? (string) $v : '');
            if ($text === '' || is_numeric($text)) {
                continue;
            }
            $full = trim((is_scalar($above[$c] ?? null) ? (string) $above[$c] : '').' '.$text);
            $closing[$c] = preg_match(self::CLOSING, $full) === 1;
            if (preg_match(self::DEBIT, $text)) {
                $debits[] = $c;
            } elseif (preg_match(self::CREDIT, $text)) {
                $credits[] = $c;
            } elseif ($code === null && preg_match(self::CODE, $text)) {
                $code = $c;
            } elseif ($name === null && preg_match('/اسم|name/iu', $text)) {
                $name = $c;
            } elseif (preg_match(self::BALANCE, $text)) {
                $balances[] = $c;   // «رصيد العميل» is a balance, not the customer
            } elseif ($name === null && preg_match(self::NAME, $text)) {
                $name = $c;
            }
        }
        if ($name === null && $code !== null) {
            [$name, $code] = [$code, null];   // a list by account number only
        }
        if ($name === null) {
            return null;
        }
        // Pairs: each debit with the credit next to it.
        $pairs = [];
        foreach ($debits as $d) {
            foreach ($credits as $cr) {
                if (abs($d - $cr) === 1) {
                    $pairs[] = [$d, $cr];
                }
            }
        }
        if ($pairs === [] && count($debits) === 1 && count($credits) === 1) {
            $pairs[] = [$debits[0], $credits[0]];
        }
        $closingPairs = array_values(array_filter($pairs, fn ($p) => ($closing[$p[0]] ?? false) && ($closing[$p[1]] ?? false)));
        $base = ['name' => $name] + ($code !== null ? ['code' => $code] : []);
        if ($closingPairs !== []) {
            $p = end($closingPairs);

            return $base + ['kind' => 'pair', 'debit' => $p[0], 'credit' => $p[1]];
        }
        if ($balances !== []) {
            return $base + ['kind' => 'balance', 'balance' => end($balances)];
        }
        if ($pairs !== []) {
            $p = end($pairs);

            return $base + ['kind' => 'pair', 'debit' => $p[0], 'credit' => $p[1]];
        }

        return null;
    }
}
