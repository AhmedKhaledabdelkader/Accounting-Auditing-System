<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\ClientYear;
use App\Http\Controllers\Controller;
use App\Services\Audit\ConfirmationReader;
use App\Services\Portal\Workspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * 2026-12-26: a client year's external confirmations (ISA 505). The front end picks the parties from the trial balance,
 * prints the letters and computes the coverage; this keeps each request, its progress, the reply and who did what.
 * The client is resolved through the Company model (the office's own clients only); every query is by its id.
 *
 * The client approves each letter (in their portal, ConfirmationsPortalController, or the auditor records an approval
 * received outside the system), and a SHA-256 fingerprint of the letter is kept: changing the letter takes it back.
 * Once approved, the auditor makes a one-time link for the party to reply without an account (ConfirmationReplyController),
 * or hands the letters to the client to send (sent_by client: flagged, ISA 505 wants the auditor in control) who uploads the
 * replies in the portal. The AI reads each reply file (ConfirmationReader) and the balance is compared with the books.
 * The customers' and suppliers' analysis (Excel or PDF) is read here for the sample; nothing of it is stored.
 */
class ConfirmationsController extends Controller
{
    use ClientYear;

    public const TYPES = ['bank', 'customer', 'customer_advance', 'supplier', 'supplier_advance', 'related', 'lawyer', 'other'];

    public const STATUSES = ['draft', 'sent', 'reminded', 'received', 'alternative', 'cancelled'];

    public const DIFFERENCE_TYPES = ['timing', 'misstatement', 'resolved'];

    /** What the letter says: changing any of these after the client approved it takes the approval (and the link) back. */
    public const LETTER_FIELDS = ['party_type', 'party_name', 'party_address', 'account_ref', 'form', 'book_balance', 'currency', 'as_of'];

    private const FIELDS = ['party_type', 'party_name', 'party_email', 'party_address', 'account_ref', 'form', 'book_balance', 'currency',
        'status', 'method', 'sent_at', 'reminded_at', 'received_at', 'confirmed_balance', 'explanation', 'alternative', 'notes',
        'difference_type', 'alt_steps', 'as_of', 'selection'];

    public function index(Request $request, string $id): JsonResponse
    {
        if (($company = $this->company($id)) === null) {
            return $this->notFound();
        }
        $year = $this->yearOf($request, $company);
        $rows = DB::table('confirmations')->where('company_id', $company->id)->where('year', $year)->orderBy('party_type')->orderBy('id')->get();

        return response()->json(['year' => $year, 'confirmations' => $rows->map(fn ($r) => self::present($r))->values()]);
    }

    /** Adds one confirmation, or several at once (items: [...]) when the auditor picks parties from the trial balance. */
    public function store(Request $request, string $id): JsonResponse
    {
        if (($company = $this->company($id)) === null) {
            return $this->notFound();
        }
        $year = $this->yearOf($request, $company, true);
        $items = $request->has('items') ? $request->input('items') : [$request->except('year')];
        if (! is_array($items) || count($items) === 0 || count($items) > 200) {
            $this->refuse('items', 'Between 1 and 200 confirmations at a time.');
        }
        $made = [];
        foreach ($items as $item) {
            $data = validator(is_array($item) ? $item : [], $this->rules(true))->validate();
            $made[] = DB::table('confirmations')->insertGetId($this->clean($data) + [
                'office_id' => $request->user()->office_id, 'company_id' => $company->id, 'year' => $year,
                'status' => $data['status'] ?? 'draft', 'form' => $data['form'] ?? 'positive', 'currency' => strtoupper($data['currency'] ?? 'SAR'),
                'created_by' => $request->user()->id, 'created_name' => $request->user()->name,
                'updated_by' => $request->user()->id, 'updated_name' => $request->user()->name, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        $rows = DB::table('confirmations')->whereIn('id', $made)->get();

        return response()->json(['confirmations' => $rows->map(fn ($r) => self::present($r))->values()], 201);
    }

    public function update(Request $request, string $id, int $confirmation): JsonResponse
    {
        if (($company = $this->company($id)) === null) {
            return $this->notFound();
        }
        if (($row = $this->own($company->id, $confirmation)) === null) {
            return $this->notFound();
        }
        $data = $this->clean($request->validate($this->rules(false)));
        $before = self::letterHash($row);
        $after = self::letterHash((object) array_merge((array) $row, $data));
        if ($before !== $after && $row->approval_status !== 'none') {
            // The letter changed after the client saw it: the approval and any reply link no longer stand.
            $data += ['approval_status' => 'none', 'approved_at' => null, 'approved_name' => null, 'approval_via' => null,
                'letter_hash' => null, 'token_hash' => null, 'token_expires_at' => null];
        }
        DB::table('confirmations')->where('id', $row->id)->update($data + [
            'updated_by' => $request->user()->id, 'updated_name' => $request->user()->name, 'updated_at' => now(),
        ]);

        return response()->json(['confirmation' => self::present(DB::table('confirmations')->find($row->id))]);
    }

    public function destroy(string $id, int $confirmation): JsonResponse
    {
        if (($company = $this->company($id)) === null) {
            return $this->notFound();
        }
        if (($row = $this->own($company->id, $confirmation)) === null) {
            return $this->notFound();
        }
        if ($row->reply_path) {
            Storage::disk('local')->delete($row->reply_path);
        }
        DB::table('confirmations')->where('id', $row->id)->delete();

        return response()->json(['deleted' => true]);
    }

    /** Sends letters to the client's portal for approval (ids: [...]). Letters already approved are left as they are. */
    public function requestApproval(Request $request, string $id): JsonResponse
    {
        if (($company = $this->company($id)) === null) {
            return $this->notFound();
        }
        $data = $request->validate(['ids' => ['required', 'array', 'min:1', 'max:200'], 'ids.*' => ['integer']]);
        $n = DB::table('confirmations')->where('company_id', $company->id)->whereIn('id', $data['ids'])
            ->whereIn('approval_status', ['none', 'rejected'])->where('status', '!=', 'cancelled')
            ->update(['approval_status' => 'pending', 'approval_requested_at' => now(), 'approval_note' => null,
                'updated_by' => $request->user()->id, 'updated_name' => $request->user()->name, 'updated_at' => now()]);

        return response()->json(['requested' => $n]);
    }

    /** The auditor records an approval the client gave outside the system (a signed letter, an email): the note says how. */
    public function approveManually(Request $request, string $id, int $confirmation): JsonResponse
    {
        if (($company = $this->company($id)) === null) {
            return $this->notFound();
        }
        if (($row = $this->own($company->id, $confirmation)) === null) {
            return $this->notFound();
        }
        $data = $request->validate(['note' => ['required', 'string', 'max:1000']]);
        DB::table('confirmations')->where('id', $row->id)->update(self::approval($row, $request->user()->name, 'auditor', $data['note']) + [
            'updated_by' => $request->user()->id, 'updated_name' => $request->user()->name, 'updated_at' => now(),
        ]);

        return response()->json(['confirmation' => self::present(DB::table('confirmations')->find($row->id))]);
    }

    /**
     * A one-time link for the party to reply without an account (valid 60 days, a new one replaces the old). Only for a
     * letter the client approved. The token is returned once; only its hash is kept. The auditor sends it himself (ISA 505:
     * the auditor keeps control of the request), the front end builds the address.
     */
    public function makeLink(Request $request, string $id, int $confirmation): JsonResponse
    {
        if (($company = $this->company($id)) === null) {
            return $this->notFound();
        }
        if (($row = $this->own($company->id, $confirmation)) === null) {
            return $this->notFound();
        }
        if ($row->approval_status !== 'approved' || $row->letter_hash !== self::letterHash($row)) {
            $this->refuse('approval', 'The client has not approved this letter yet.');
        }
        if (in_array($row->status, ['received', 'cancelled'], true)) {
            $this->refuse('status', 'This confirmation is closed.');
        }
        $token = Str::random(48);
        $update = ['token_hash' => hash('sha256', $token), 'token_expires_at' => now()->addDays(60), 'method' => 'portal',
            'updated_by' => $request->user()->id, 'updated_name' => $request->user()->name, 'updated_at' => now()];
        if ($row->status === 'draft') {
            $update += ['status' => 'sent', 'sent_at' => now()->toDateString()];
        }
        DB::table('confirmations')->where('id', $row->id)->update($update);

        return response()->json(['token' => $token, 'expires_at' => (string) $update['token_expires_at'],
            'confirmation' => self::present(DB::table('confirmations')->find($row->id))]);
    }

    /** The party's reply (a scan, a PDF or an email saved as a file). Marks the request received if it was still out. */
    public function uploadReply(Request $request, string $id, int $confirmation): JsonResponse
    {
        if (($company = $this->company($id)) === null) {
            return $this->notFound();
        }
        if (($row = $this->own($company->id, $confirmation)) === null) {
            return $this->notFound();
        }
        $request->validate(['file' => Workspace::uploadRules()]);
        $update = self::storeReply($row, $request->file('file')) + [
            'updated_by' => $request->user()->id, 'updated_name' => $request->user()->name, 'updated_at' => now(),
        ];
        if (in_array($row->status, ['draft', 'sent', 'reminded'], true)) {
            $update += ['status' => 'received', 'received_at' => $row->received_at ?? now()->toDateString(), 'replied_via' => 'upload'];
        }
        DB::table('confirmations')->where('id', $row->id)->update($update);
        self::readSafely(DB::table('confirmations')->find($row->id));

        return response()->json(['confirmation' => self::present(DB::table('confirmations')->find($row->id))]);
    }

    /** Reads (again) the reply file with the AI: for a reply that came through the link, or to read it once more. */
    public function readReply(string $id, int $confirmation): JsonResponse
    {
        if (($company = $this->company($id)) === null) {
            return $this->notFound();
        }
        $row = $this->own($company->id, $confirmation);
        if ($row === null || ! $row->reply_path) {
            return $this->notFound(__('api_engagement.not_found.file'));
        }
        DB::table('confirmations')->where('id', $row->id)->update(['ai_read_at' => null]);
        self::readSafely($row, true);

        return response()->json(['confirmation' => self::present(DB::table('confirmations')->find($row->id))]);
    }

    /** Hands letters to the client to send themselves (ids: [...]): they approve, print, send and upload the replies in the portal. */
    public function sendViaClient(Request $request, string $id): JsonResponse
    {
        if (($company = $this->company($id)) === null) {
            return $this->notFound();
        }
        $data = $request->validate(['ids' => ['required', 'array', 'min:1', 'max:200'], 'ids.*' => ['integer']]);
        $rows = DB::table('confirmations')->where('company_id', $company->id)->whereIn('id', $data['ids'])->whereIn('status', ['draft', 'sent', 'reminded']);
        $n = (clone $rows)->update(['sent_by' => 'client', 'updated_by' => $request->user()->id, 'updated_name' => $request->user()->name, 'updated_at' => now()]);
        (clone $rows)->whereIn('approval_status', ['none', 'rejected'])->update(['approval_status' => 'pending', 'approval_requested_at' => now(), 'approval_note' => null]);

        return response()->json(['handed' => $n]);
    }

    /** A customers' or suppliers' analysis (Excel, CSV or PDF), read for the sample: its parties and balances, not stored. */
    public function ledger(Request $request, string $id, ConfirmationReader $reader): JsonResponse
    {
        if (($company = $this->company($id)) === null) {
            return $this->notFound();
        }
        $request->validate(['file' => ['required', 'file', 'max:20480', 'extensions:xlsx,xls,csv,pdf,png,jpg,jpeg']]);
        $file = $request->file('file');
        set_time_limit(300);
        try {
            $read = $reader->readLedger($file->getRealPath(), $file->getClientOriginalExtension());
        } catch (\Throwable $e) {
            report($e);
            $this->refuse('file', 'The file could not be read.');
        }
        if ($read['parties'] === []) {
            $this->refuse('file', 'No parties with balances were found in this file.');
        }

        return response()->json($read + ['name' => $file->getClientOriginalName()]);
    }

    /** The AI reading of a reply, never in the way: a failure is kept as «failed» and the reply stays. */
    public static function readSafely(?object $row, bool $force = false): void
    {
        if ($row === null || ! $row->reply_path || (! $force && ($row->ai_read_at ?? null))) {
            return;
        }
        $path = Storage::disk('local')->path($row->reply_path);
        if (! is_file($path)) {
            return;
        }
        set_time_limit(300);
        try {
            app(ConfirmationReader::class)->readReply($row, $path);
        } catch (\Throwable $e) {
            report($e);
            DB::table('confirmations')->where('id', $row->id)->update(['ai_status' => 'failed', 'ai_read_at' => now()]);
        }
    }

    public function downloadReply(string $id, int $confirmation): StreamedResponse|JsonResponse
    {
        if (($company = $this->company($id)) === null) {
            return $this->notFound();
        }
        $row = $this->own($company->id, $confirmation);
        if ($row === null || ! $row->reply_path || ! Storage::disk('local')->exists($row->reply_path)) {
            return $this->notFound(__('api_engagement.not_found.file'));
        }

        return Storage::disk('local')->download($row->reply_path, $row->reply_name ?: basename($row->reply_path));
    }

    // ───────────── shared with the portal and the public reply ─────────────

    /** The letter's fingerprint: what it says, in a fixed order and format. */
    public static function letterHash(object $r): string
    {
        $parts = [];
        foreach (self::LETTER_FIELDS as $f) {
            $v = $r->{$f} ?? null;
            $parts[$f] = $f === 'book_balance' ? ($v === null || $v === '' ? null : number_format((float) $v, 2, '.', '')) : ($v === null ? null : trim((string) $v));
        }

        return hash('sha256', $r->company_id.'|'.$r->year.'|'.json_encode($parts, JSON_UNESCAPED_UNICODE));
    }

    public static function approval(object $row, string $by, string $via, ?string $note): array
    {
        return ['approval_status' => 'approved', 'approved_at' => now(), 'approved_name' => Str::limit($by, 250, ''), 'approval_via' => $via,
            'approval_note' => $note, 'letter_hash' => self::letterHash($row)];
    }

    /** Stores a reply file beside the confirmation; the old one goes. */
    public static function storeReply(object $row, $file): array
    {
        $name = Str::limit((string) $file->getClientOriginalName(), 200, '');
        $path = $file->storeAs("confirmations/{$row->company_id}/{$row->id}", Str::random(8).'-'.preg_replace('/[^\pL\pN._-]+/u', '_', $name), 'local');
        if ($row->reply_path && $row->reply_path !== $path) {
            Storage::disk('local')->delete($row->reply_path);
        }

        return ['reply_path' => $path, 'reply_name' => $name];
    }

    public static function present(object $r): array
    {
        $book = $r->book_balance !== null ? (float) $r->book_balance : null;
        $confirmed = $r->confirmed_balance !== null ? (float) $r->confirmed_balance : null;
        $approved = $r->approval_status === 'approved' && $r->letter_hash !== null && hash_equals($r->letter_hash, self::letterHash($r));

        return [
            'id' => $r->id, 'year' => (int) $r->year, 'party_type' => $r->party_type, 'party_name' => $r->party_name,
            'party_email' => $r->party_email, 'party_address' => $r->party_address, 'account_ref' => $r->account_ref,
            'form' => $r->form, 'book_balance' => $book, 'currency' => $r->currency, 'as_of' => $r->as_of, 'status' => $r->status, 'method' => $r->method,
            'sent_at' => $r->sent_at, 'reminded_at' => $r->reminded_at, 'received_at' => $r->received_at,
            'confirmed_balance' => $confirmed, 'difference' => $book !== null && $confirmed !== null ? round($confirmed - $book, 2) : null,
            'difference_type' => $r->difference_type, 'alt_steps' => $r->alt_steps ? (json_decode($r->alt_steps, true) ?: []) : [],
            'explanation' => $r->explanation, 'alternative' => $r->alternative, 'notes' => $r->notes,
            'approval_status' => $approved || $r->approval_status !== 'approved' ? $r->approval_status : 'none',
            'approval_requested_at' => $r->approval_requested_at, 'approved_at' => $r->approved_at, 'approved_name' => $r->approved_name,
            'approval_via' => $r->approval_via, 'approval_note' => $r->approval_note, 'letter_hash' => $approved ? $r->letter_hash : null,
            'link_active' => $r->token_hash !== null && $r->token_expires_at !== null && now()->lt($r->token_expires_at),
            'link_expires_at' => $r->token_expires_at,
            'replied_via' => $r->replied_via, 'reply_agrees' => $r->reply_agrees === null ? null : (bool) $r->reply_agrees,
            'reply_by_name' => $r->reply_by_name, 'reply_by_email' => $r->reply_by_email, 'replied_at' => $r->replied_at,
            'reply_note' => $r->reply_note, 'email_mismatch' => (bool) $r->email_mismatch,
            'reply_name' => $r->reply_name, 'has_reply' => (bool) $r->reply_path,
            'selection' => $r->selection ?? null, 'sent_by' => $r->sent_by ?? 'auditor', 'client_sent_at' => $r->client_sent_at ?? null,
            'ai_status' => $r->ai_status ?? null, 'ai_balance' => isset($r->ai_balance) ? (float) $r->ai_balance : null,
            'ai_read' => isset($r->ai_read) && $r->ai_read ? (json_decode($r->ai_read, true) ?: null) : null, 'ai_read_at' => $r->ai_read_at ?? null,
            'created_name' => $r->created_name, 'updated_name' => $r->updated_name, 'updated_at' => (string) $r->updated_at,
        ];
    }

    private function own(string $companyId, int $id): ?object
    {
        return DB::table('confirmations')->where('company_id', $companyId)->where('id', $id)->first();
    }

    private function rules(bool $creating): array
    {
        $req = $creating ? 'required' : 'sometimes';

        return [
            'party_type' => [$req, Rule::in(self::TYPES)],
            'party_name' => [$req, 'string', 'max:255'],
            'party_email' => ['nullable', 'email', 'max:255'],
            'party_address' => ['nullable', 'string', 'max:500'],
            'account_ref' => ['nullable', 'string', 'max:255'],
            'form' => ['sometimes', Rule::in(['positive', 'negative', 'blank'])],
            'book_balance' => ['nullable', 'numeric', 'between:-999999999999999,999999999999999'],
            'currency' => ['sometimes', 'string', 'size:3'],
            'as_of' => ['nullable', 'date_format:Y-m-d'],
            'status' => ['sometimes', Rule::in(self::STATUSES)],
            'method' => ['nullable', Rule::in(['email', 'post', 'hand', 'portal'])],
            'sent_at' => ['nullable', 'date_format:Y-m-d'],
            'reminded_at' => ['nullable', 'date_format:Y-m-d'],
            'received_at' => ['nullable', 'date_format:Y-m-d'],
            'confirmed_balance' => ['nullable', 'numeric', 'between:-999999999999999,999999999999999'],
            'difference_type' => ['nullable', Rule::in(self::DIFFERENCE_TYPES)],
            'alt_steps' => ['nullable', 'array', 'max:20'],
            'alt_steps.*' => ['string', 'max:40'],
            'explanation' => ['nullable', 'string', 'max:5000'],
            'alternative' => ['nullable', 'string', 'max:5000'],
            'notes' => ['nullable', 'string', 'max:5000'],
            'selection' => ['nullable', Rule::in(['key', 'sample', 'manual', 'carried'])],
        ];
    }

    private function clean(array $data): array
    {
        $out = array_intersect_key($data, array_flip(self::FIELDS));
        if (isset($out['currency'])) {
            $out['currency'] = strtoupper($out['currency']);
        }
        if (array_key_exists('alt_steps', $out)) {
            $out['alt_steps'] = $out['alt_steps'] === null ? null : json_encode(array_values(array_unique($out['alt_steps'])));
        }

        return $out;
    }
}
