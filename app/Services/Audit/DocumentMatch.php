<?php

namespace App\Services\Audit;

/**
 * A document's balances (as the AI copied them: a bank statement's closing balance, a customer's confirmation, a loan statement…)
 * against the year's trial balance. Pure: the same balances and book always give the same result. Never sent to the client: a
 * difference is the accountant's finding (Findings), not a fault of the document.
 *
 * Each result: `kind`, `label`, `reference`, `counterparty`, `as_of`, `document` (the amount, on the account's natural side),
 * `account` ({number, name} or null), `by` (reference | name | only | amount | total | none), `book` (the account's closing balance, natural side),
 * `difference` (document − book), `status`:
 *   matched     the same within the tolerance (under 2 riyals)
 *   differs     a difference
 *   other_date  the document is at another date than the period's end: shown, not compared
 *   not_found   no account of the trial balance could be told to be this one
 *   no_tb       no trial balance yet
 */
final class DocumentMatch
{
    public static function compare(?TrialBalanceBook $book, array $balances, string $periodEnd): array
    {
        $kinds = (array) config('tb_matching.documents');
        $tolerance = (float) config('tb_matching.tolerance', 2) - 0.005;
        $out = [];
        // A balance of no known kind whose label says its kind (a partner's «رأس المال - أحمد»: the capital, not his current account).
        foreach ($balances as &$b) {
            if (! isset($kinds[$b['kind']]) || $b['kind'] === 'other') {
                $b['kind'] = collect($kinds)->search(fn ($k) => isset($k['pattern']) && preg_match($k['pattern'], (string) $b['label']) === 1) ?: 'other';
            }
        }
        unset($b);
        $perKind = array_count_values(array_column($balances, 'kind'));
        foreach ($balances as $b) {
            $kind = isset($kinds[$b['kind']]) ? $b['kind'] : 'other';
            $spec = $kinds[$kind];
            // The amount as the AI gives it: positive the usual way (money in the bank, a customer owing the client, the client owing a
            // supplier or a lender), negative the other way (an overdraft, a customer in credit). A kind with no usual side (a
            // related party, VAT) takes the side the document shows: debit owed to the client, credit owed by it.
            $side = $spec['side'] ?? ($b['side'] ?? 'debit');
            $amount = $spec['side'] === null ? abs($b['amount']) : $b['amount'];
            $row = ['kind' => $kind, 'label' => $b['label'] !== '' ? $b['label'] : $spec['label'], 'reference' => $b['reference'], 'counterparty' => $b['counterparty'],
                'as_of' => $b['as_of'], 'document' => round($amount, 2), 'side' => $side, 'account' => null, 'by' => 'none', 'book' => null, 'difference' => null];
            if ($book === null) {
                $out[] = $row + ['status' => 'no_tb'];
                continue;
            }
            $candidates = $book->in($spec['classes'] ?? []);
            if ($candidates === [] && $kind === 'other') {
                $candidates = $book->accounts;   // a balance of no known kind: any account its reference or name points to
            }
            $pick = TrialBalanceBook::pick($candidates, $b['reference'], $b['counterparty'] ?? $b['label'], in_array($kind, ['bank', 'cash', 'loan', 'zakat', 'vat', 'gosi', 'inventory'], true));
            if ($pick['account'] === null && ($kind === 'other' || ($perKind[$kind] ?? 0) === 1)) {
                // Neither its reference nor its name: the one account whose balance, on its side, is the document's, said as matched by
                // the amount — of the kind, when the document has no other balance of it (a confirmation of «رصيد حسابكم معنا» 820,000
                // and the customers' account at 820,000: never one customer of a list); of no known kind, when the account's name shares
                // a word with the label too («إيجار المعرض» 66,000 and «إيجار مدفوع مقدماً» 66,000).
                $words = array_filter(explode(' ', \App\Support\ImportNormalizer::text($b['label'])), fn ($w) => mb_strlen($w) > 2);
                $same = array_values(array_filter($candidates, fn ($a) => abs(abs($a['balance']) - abs($amount)) <= $tolerance
                    && ($spec['side'] === null || ($a['balance'] < 0) === ($side === 'credit'))
                    && ($kind !== 'other' || array_intersect($words, explode(' ', \App\Support\ImportNormalizer::text($a['name']))) !== [])));
                count($same) === 1 && $pick = ['account' => $same[0], 'by' => 'amount'];
            }
            if ($pick['account'] === null) {
                $out[] = $row + ['status' => 'not_found', 'candidates' => count($candidates)];
                continue;
            }
            $a = $pick['account'];
            // A kind with no usual side and a document that doesn't say it (a partner's current account, a related party's balance):
            // the account's own side, so a credit balance of 70,000 is 70,000 against the document's, not −70,000.
            if ($spec['side'] === null && ($b['side'] ?? null) === null) {
                $side = $a['balance'] < 0 ? 'credit' : 'debit';
                $row['side'] = $side;
            }
            $natural = TrialBalanceBook::natural($a['balance'], $side);
            $row = array_merge($row, ['account' => ['number' => $a['number'], 'name' => $a['name'], 'row' => $a['row']], 'by' => $pick['by'], 'book' => $natural,
                'difference' => round($row['document'] - $natural, 2)]);
            if ($b['as_of'] !== null && $b['as_of'] !== $periodEnd) {
                $out[] = $row + ['status' => 'other_date'];
                continue;
            }
            $out[] = $row + ['status' => abs($row['difference']) > $tolerance ? 'differs' : 'matched'];
        }

        return $book === null ? $out : self::byTotal($out, $book, $kinds, $tolerance, $periodEnd);
    }

    /**
     * The parties a control account holds (2026-12-21, the demo's full cycle: an ageing of nine customers, each «not found» in a
     * trial balance with one «العملاء» account, four documents over): when none of a document's customers (or suppliers) is an
     * account of its own, they are one comparison, their total against the accounts of the kind on their side (the allowance,
     * a credit under the same class, left out), `by` total and `parties` their count.
     */
    private static function byTotal(array $out, TrialBalanceBook $book, array $kinds, float $tolerance, string $periodEnd): array
    {
        foreach ($kinds as $kind => $spec) {
            $at = array_keys(array_filter($out, fn ($r) => $r['kind'] === $kind));
            if (! isset($spec['total_label']) || count($at) < 2 || array_filter($at, fn ($i) => $out[$i]['status'] !== 'not_found') !== []) {
                continue;
            }
            $accounts = array_values(array_filter($book->in($spec['classes']), fn ($a) => TrialBalanceBook::natural($a['balance'], $spec['side']) > 0));
            if ($accounts === []) {
                continue;
            }
            $document = round(array_sum(array_map(fn ($i) => $out[$i]['document'], $at)), 2);
            $books = round(array_sum(array_map(fn ($a) => TrialBalanceBook::natural($a['balance'], $spec['side']), $accounts)), 2);
            $asOf = $out[$at[0]]['as_of'];
            $row = ['kind' => $kind, 'label' => $spec['total_label'], 'reference' => null, 'counterparty' => null, 'as_of' => $asOf, 'document' => $document,
                'side' => $spec['side'], 'account' => ['number' => implode('، ', array_column($accounts, 'number')), 'name' => implode('، ', array_column($accounts, 'name')),
                    'row' => $accounts[0]['row']], 'by' => 'total', 'parties' => count($at), 'book' => $books, 'difference' => round($document - $books, 2)];
            $row['status'] = $asOf !== null && $asOf !== $periodEnd ? 'other_date' : (abs($row['difference']) > $tolerance ? 'differs' : 'matched');
            foreach ($at as $i) {
                unset($out[$i]);
            }
            $out[] = $row;
        }

        return array_values($out);
    }
}
