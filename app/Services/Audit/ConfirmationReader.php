<?php

namespace App\Services\Audit;

use App\Services\Statements\PartyLedgerReader;
use App\Services\Statements\PriorPdf\Llm;
use App\Support\Llm\ToolCall;
use Illuminate\Support\Facades\DB;

/**
 * 2026-12-26: the AI's part in the external confirmations (ISA 505).
 * - A party's reply (a PDF, a scan or a photo): it copies what the reply says (who replies, the balance, its date and side,
 *   whether it agrees, signed and stamped) and never decides; PHP compares the balance with the books.
 * - A customers' or suppliers' analysis in PDF: the parties and their balances as printed (an Excel one is read by
 *   PartyLedgerReader, without the AI).
 */
final class ConfirmationReader
{
    public function __construct(private Llm $llm) {}

    /** Reads the reply file of a confirmation and keeps what was read on it; returns the update made. */
    public function readReply(object $row, string $path): array
    {
        $ext = strtolower(pathinfo($row->reply_name ?: $path, PATHINFO_EXTENSION));
        if (! in_array($ext, ['pdf', 'png', 'jpg', 'jpeg'], true)) {
            return self::keep($row, ['ai_status' => 'unreadable', 'ai_read' => json_encode(['reason' => 'type'])]);
        }
        $mime = match ($ext) { 'png' => 'image/png', 'jpg', 'jpeg' => 'image/jpeg', default => null };
        try {
            $answer = $this->llm->ask($path, 'confirmation-reply-1', 0, 0, fn () => new ToolCall([['text' => self::REPLY_RULES]], self::REPLY_TOOL,
                'Read this confirmation reply. The party we asked: '.$row->party_name.'.', 1500, false, (string) file_get_contents($path), $mime));
        } catch (\Throwable $e) {
            report($e);

            return self::keep($row, ['ai_status' => 'failed']);
        }
        $in = $answer->input;
        $balance = self::number($in['balance'] ?? null);
        $book = $row->book_balance !== null ? abs((float) $row->book_balance) : null;
        $status = match (true) {
            ! ($in['readable'] ?? false) => 'unreadable',
            ! ($in['is_confirmation_reply'] ?? false) => 'not_reply',
            $balance === null && ($in['agrees'] ?? null) === true && $book !== null => 'matched',
            $balance === null => 'no_balance',
            $book !== null && abs(abs($balance) - $book) < 1 => 'matched',
            default => 'difference',
        };
        $confirmed = $balance !== null ? abs($balance) : ($status === 'matched' ? $book : null);
        $update = [
            'ai_status' => $status, 'ai_balance' => $confirmed,
            'ai_read' => json_encode(array_intersect_key($in, array_flip(['party_name', 'balance', 'currency', 'as_of', 'side', 'agrees', 'signed', 'stamped', 'notes'])), JSON_UNESCAPED_UNICODE),
        ];
        // What the auditor typed is never replaced; an empty confirmed balance takes the one read.
        if ($row->confirmed_balance === null && $confirmed !== null) {
            $update['confirmed_balance'] = $confirmed;
        }

        return self::keep($row, $update);
    }

    /**
     * The parties of a customers' or suppliers' analysis: Excel or CSV by PartyLedgerReader, a PDF by the AI.
     *
     * @return array{kind: 'pair'|'balance', parties: list<array{name: string, code: ?string, amount: float}>, source: string}
     */
    public function readLedger(string $path, string $ext): array
    {
        $ext = strtolower($ext);
        if (in_array($ext, ['xlsx', 'xls', 'csv'], true)) {
            $sheets = PartyLedgerReader::read($path);
            usort($sheets, fn ($a, $b) => count($b['parties']) <=> count($a['parties']));
            $best = $sheets[0] ?? null;

            return ['kind' => $best['kind'] ?? 'balance', 'source' => 'sheet',
                'parties' => array_map(fn ($p) => ['name' => $p['name'], 'code' => $p['code'], 'amount' => (float) $p['amount']], $best['parties'] ?? [])];
        }
        $mime = match ($ext) { 'png' => 'image/png', 'jpg', 'jpeg' => 'image/jpeg', default => null };
        $answer = $this->llm->ask($path, 'party-ledger-1', 0, 0, fn () => new ToolCall([['text' => self::LEDGER_RULES]], self::LEDGER_TOOL,
            'List every party in this analysis.', 16000, false, (string) file_get_contents($path), $mime));
        $parties = [];
        foreach ((array) ($answer->input['parties'] ?? []) as $p) {
            $name = trim((string) ($p['name'] ?? ''));
            $debit = self::number($p['debit'] ?? null) ?? 0.0;
            $credit = self::number($p['credit'] ?? null) ?? 0.0;
            $bal = self::number($p['balance'] ?? null);
            $amount = ($debit !== 0.0 || $credit !== 0.0) ? $debit - $credit : ($bal ?? 0.0);
            if ($name === '' || abs($amount) < 0.005 || preg_match('/^(ال)?(إجمالي|اجمالي|مجموع)|^total/iu', $name)) {
                continue;
            }
            $parties[] = ['name' => $name, 'code' => ($c = trim((string) ($p['code'] ?? ''))) !== '' ? $c : null, 'amount' => round($amount, 2)];
        }
        $pair = collect((array) ($answer->input['parties'] ?? []))->contains(fn ($p) => self::number($p['debit'] ?? null) !== null || self::number($p['credit'] ?? null) !== null);

        return ['kind' => $pair ? 'pair' : 'balance', 'source' => 'ai', 'parties' => $parties];
    }

    private static function keep(object $row, array $update): array
    {
        $update += ['ai_read_at' => now()];
        DB::table('confirmations')->where('id', $row->id)->update($update);

        return $update;
    }

    private static function number(mixed $v): ?float
    {
        if ($v === null || $v === '') {
            return null;
        }
        if (is_numeric($v)) {
            return (float) $v;
        }
        $s = strtr((string) $v, ['٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9', '٫' => '.', '٬' => '', ',' => '']);
        $neg = preg_match('/^\s*\(.*\)\s*$|-/', $s) === 1;
        $s = preg_replace('/[^0-9.]/', '', $s);

        return is_numeric($s) ? ($neg ? -1 : 1) * (float) $s : null;
    }

    private const REPLY_TOOL = [
        'name' => 'submit_reply', 'description' => 'What a balance confirmation reply says.', 'strict' => true,
        'schema' => ['type' => 'object', 'additionalProperties' => false,
            'required' => ['readable', 'is_confirmation_reply', 'party_name', 'balance', 'currency', 'as_of', 'side', 'agrees', 'signed', 'stamped', 'notes'],
            'properties' => [
                'readable' => ['type' => 'boolean'],
                'is_confirmation_reply' => ['type' => 'boolean'],
                'party_name' => ['type' => ['string', 'null']],
                'balance' => ['type' => ['string', 'null']],
                'currency' => ['type' => ['string', 'null']],
                'as_of' => ['type' => ['string', 'null']],
                'side' => ['type' => ['string', 'null'], 'enum' => ['debit', 'credit', null]],
                'agrees' => ['type' => ['boolean', 'null']],
                'signed' => ['type' => 'boolean'],
                'stamped' => ['type' => 'boolean'],
                'notes' => ['type' => ['string', 'null']],
            ]],
    ];

    private const REPLY_RULES = <<<'TXT'
        You are given a reply to an auditor's balance confirmation request (مصادقة رصيد), usually Arabic and Saudi, often a scan, a
        photo, a filled-in form or a bank's letter or statement. Copy what it says, exactly as printed, never corrected or guessed:
        - readable: false when the text cannot be read.
        - is_confirmation_reply: true for a reply or statement confirming or stating a balance (a signed confirmation form, a bank
          confirmation letter, a statement of account the party sent); false for anything else.
        - party_name: who replies (the bank, customer or supplier), as printed.
        - balance: the balance the party confirms or states, digits as printed with its sign or brackets; for a bank, the total of
          the accounts' balances if one total is printed, else the first account's balance. null if none is stated.
        - currency: as printed (SAR, ر.س, ريال…). as_of: the date of the balance, YYYY-MM-DD if Gregorian, else as printed.
        - side: debit or credit when the reply says (مدين / دائن / لنا / لكم / Dr / Cr), else null.
        - agrees: true when the party ticks or writes that the balance is correct (صحيح، موافق، نؤكد), false when it says it is not
          correct, null when it doesn't say.
        - signed / stamped: whether a signature / a stamp (ختم) is visible.
        - notes: any difference, reservation or explanation the party writes, in a short line; null if none.
        TXT;

    private const LEDGER_TOOL = [
        'name' => 'submit_parties', 'description' => 'The parties of a customers or suppliers analysis and their closing balances.', 'strict' => true,
        'schema' => ['type' => 'object', 'additionalProperties' => false, 'required' => ['parties'],
            'properties' => ['parties' => ['type' => 'array', 'items' => ['type' => 'object', 'additionalProperties' => false,
                'required' => ['name', 'code', 'debit', 'credit', 'balance'],
                'properties' => [
                    'name' => ['type' => 'string'], 'code' => ['type' => ['string', 'null']],
                    'debit' => ['type' => ['string', 'null']], 'credit' => ['type' => ['string', 'null']], 'balance' => ['type' => ['string', 'null']],
                ]]]]],
    ];

    private const LEDGER_RULES = <<<'TXT'
        You are given a customers' or suppliers' analysis (تحليل / كشف أرصدة العملاء أو الموردين) exported from an accounting system,
        Arabic or English. List every party row, in order, with its CLOSING balance, exactly as printed:
        - name: the party's name; code: its account number or code if printed, else null.
        - debit / credit: the closing debit and credit amounts when the analysis has debit and credit columns (when it has opening,
          movement and closing columns, take the closing ones); null otherwise.
        - balance: the closing balance as printed (with its sign or brackets) when there is one balance column; null otherwise.
        Leave out headers, totals and sub-totals. Copy digits as printed; never compute or guess.
        TXT;
}
