<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\Office;
use App\Services\Portal\Workspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * 2026-12-26: the confirming party (a bank, a customer, a supplier) replies through the one-time link the auditor sent,
 * without an account: agrees with the balance or gives theirs, a note, who they are, and the statement if they like.
 * Shows only what the letter itself says. The link works once; the reply goes to the auditor, not to the client (ISA 505).
 */
class ConfirmationReplyController extends Controller
{
    public function show(string $token): JsonResponse
    {
        $row = $this->row($token);
        $company = Company::find($row->company_id);

        return response()->json([
            'office' => Office::find($row->office_id ?? $company?->office_id)?->name(),
            'client' => ['name_ar' => $company?->name_ar, 'name_en' => $company?->name_en],
            'party_name' => $row->party_name, 'party_type' => $row->party_type, 'account_ref' => $row->account_ref,
            'form' => $row->form, 'as_of' => $row->as_of ?? ($row->year.'-12-31'),
            'book_balance' => $row->form === 'blank' || $row->book_balance === null ? null : (float) $row->book_balance,
            'currency' => $row->currency, 'fingerprint' => $row->letter_hash ? substr($row->letter_hash, 0, 12) : null,
            'expires_at' => $row->token_expires_at,
        ]);
    }

    public function reply(Request $request, string $token): JsonResponse
    {
        $row = $this->row($token);
        $blank = $row->form === 'blank' || $row->book_balance === null;
        $rules = Workspace::uploadRules();
        $rules[0] = 'nullable';
        $data = $request->validate([
            'agrees' => [$blank ? 'nullable' : 'required', 'boolean'],
            'balance' => [$blank || ! $request->boolean('agrees') ? 'required' : 'nullable', 'numeric', 'between:-999999999999999,999999999999999'],
            'note' => ['nullable', 'string', 'max:3000'],
            'name' => ['required', 'string', 'max:200'],
            'email' => ['required', 'email', 'max:255'],
            'file' => $rules,
        ]);
        $agrees = $blank ? null : (bool) $data['agrees'];
        $confirmed = $agrees ? (float) $row->book_balance : (float) $data['balance'];
        $domain = fn (?string $e) => $e && str_contains($e, '@') ? strtolower(substr(strrchr($e, '@'), 1)) : null;
        $update = [
            'confirmed_balance' => $confirmed, 'reply_agrees' => $agrees, 'reply_note' => $data['note'] ?? null,
            'reply_by_name' => $data['name'], 'reply_by_email' => $data['email'], 'reply_ip' => $request->ip(), 'replied_at' => now(),
            'replied_via' => 'link', 'status' => 'received', 'received_at' => now()->toDateString(),
            'email_mismatch' => $row->party_email && $domain($row->party_email) !== $domain($data['email']),
            'token_hash' => null, 'token_expires_at' => null, 'updated_at' => now(), 'updated_name' => $data['name'],
        ];
        if ($request->hasFile('file')) {
            $update += ConfirmationsController::storeReply($row, $request->file('file'));
        }
        DB::table('confirmations')->where('id', $row->id)->update($update);

        return response()->json(['received' => true]);
    }

    private function row(string $token): object
    {
        $row = strlen($token) >= 32 && strlen($token) <= 80
            ? DB::table('confirmations')->where('token_hash', hash('sha256', $token))->first()
            : null;
        if ($row === null || $row->token_expires_at === null || now()->gte($row->token_expires_at) || in_array($row->status, ['received', 'cancelled'], true)) {
            throw new \Illuminate\Http\Exceptions\HttpResponseException(response()->json(['message' => 'This link is no longer valid.', 'code' => 'invalid_link'], 410));
        }

        return $row;
    }
}
