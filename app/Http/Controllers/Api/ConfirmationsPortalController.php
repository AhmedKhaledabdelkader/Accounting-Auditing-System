<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Office;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * 2026-12-26: the client approves (or rejects, with a reason) the confirmation letters their auditor prepared, in their own
 * portal. Always the signed-in client's own company; the letter's fingerprint is kept with the approval.
 * Letters the auditor handed to the client to send (sent_by client): the client prints them, says when they were sent, and
 * uploads the party's reply; the AI reads it for the auditor (the client sees only that it was received).
 */
class ConfirmationsPortalController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $company = $this->own($request);
        $rows = DB::table('confirmations')->where('company_id', $company->id)
            ->where(fn ($q) => $q->where('approval_status', '!=', 'none')->orWhere('sent_by', 'client'))
            ->where('status', '!=', 'cancelled')->orderByRaw("approval_status = 'pending' desc")->orderByDesc('year')->orderBy('id')->limit(300)->get();

        return response()->json([
            'company' => ['name_ar' => $company->name_ar, 'name_en' => $company->name_en],
            'office' => ($office = Office::find($company->office_id))?->name(),
            'office_profile' => $office ? array_intersect_key($office->documentProfile(), array_flip(['firm_name', 'firm_title', 'city', 'address', 'email', 'phone'])) : null,
            'letters' => $rows->map(fn ($r) => [
                'id' => $r->id, 'year' => (int) $r->year, 'party_type' => $r->party_type, 'party_name' => $r->party_name,
                'party_address' => $r->party_address, 'account_ref' => $r->account_ref, 'form' => $r->form,
                'book_balance' => $r->book_balance === null ? null : (float) $r->book_balance, 'currency' => $r->currency, 'as_of' => $r->as_of,
                'approval_status' => ConfirmationsController::present($r)['approval_status'], 'approved_at' => $r->approved_at,
                'approved_name' => $r->approved_name, 'approval_note' => $r->approval_note,
                'letter_hash' => ConfirmationsController::present($r)['letter_hash'],
                'sent_by' => $r->sent_by ?? 'auditor', 'status' => $r->status, 'client_sent_at' => $r->client_sent_at ?? null,
                'has_reply' => (bool) $r->reply_path, 'reply_name' => $r->reply_name,
            ])->values(),
        ]);
    }

    public function approve(Request $request, int $id): JsonResponse
    {
        $row = $this->letter($request, $id);
        DB::table('confirmations')->where('id', $row->id)->update(ConfirmationsController::approval($row, $request->user()->name, 'portal', null) + ['updated_at' => now()]);

        return response()->json(['approved' => true]);
    }

    public function reject(Request $request, int $id): JsonResponse
    {
        $row = $this->letter($request, $id);
        $data = $request->validate(['note' => ['required', 'string', 'max:1000']]);
        DB::table('confirmations')->where('id', $row->id)->update(['approval_status' => 'rejected', 'approval_note' => $data['note'],
            'approved_at' => null, 'approved_name' => $request->user()->name, 'approval_via' => 'portal', 'letter_hash' => null,
            'token_hash' => null, 'token_expires_at' => null, 'updated_at' => now()]);

        return response()->json(['rejected' => true]);
    }

    /** The client sent a letter they were handed (after approving it). */
    public function sent(Request $request, int $id): JsonResponse
    {
        $row = $this->handed($request, $id);
        DB::table('confirmations')->where('id', $row->id)->update(['client_sent_at' => now()->toDateString(), 'updated_at' => now()]
            + ($row->status === 'draft' ? ['status' => 'sent', 'sent_at' => now()->toDateString(), 'method' => 'hand'] : []));

        return response()->json(['sent' => true]);
    }

    /** The party's reply the client received, uploaded: kept on the confirmation and read by the AI for the auditor. */
    public function reply(Request $request, int $id): JsonResponse
    {
        $row = $this->handed($request, $id);
        $request->validate(['file' => \App\Services\Portal\Workspace::uploadRules()]);
        $update = ConfirmationsController::storeReply($row, $request->file('file')) + ['replied_via' => 'client', 'updated_at' => now(), 'ai_read_at' => null];
        if (in_array($row->status, ['draft', 'sent', 'reminded'], true)) {
            $update += ['status' => 'received', 'received_at' => now()->toDateString()];
        }
        DB::table('confirmations')->where('id', $row->id)->update($update);
        ConfirmationsController::readSafely(DB::table('confirmations')->find($row->id));

        return response()->json(['received' => true]);
    }

    private function handed(Request $request, int $id): object
    {
        $row = DB::table('confirmations')->where('company_id', $this->own($request)->id)->where('id', $id)->first();
        if ($row === null || ($row->sent_by ?? 'auditor') !== 'client' || $row->status === 'cancelled' || ConfirmationsController::present($row)['approval_status'] !== 'approved') {
            throw new \Illuminate\Http\Exceptions\HttpResponseException(response()->json(['message' => __('api_engagement.not_found.request')], 404));
        }

        return $row;
    }

    private function letter(Request $request, int $id): object
    {
        $row = DB::table('confirmations')->where('company_id', $this->own($request)->id)->where('id', $id)->first();
        if ($row === null || $row->approval_status !== 'pending') {
            throw new \Illuminate\Http\Exceptions\HttpResponseException(response()->json(['message' => __('api_engagement.not_found.request')], 404));
        }

        return $row;
    }

    private function own(Request $request): \App\Models\Company
    {
        $user = $request->user();
        $company = $user->isClient() ? $user->company : null;
        if ($company === null) {
            throw new \Illuminate\Http\Exceptions\HttpResponseException(response()->json(['message' => __('portal.clients_only')], 403));
        }

        return $company;
    }
}
