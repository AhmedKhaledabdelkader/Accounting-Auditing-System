<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\Rule;

/**
 * 2026-12-09: the first page's «ابدأ تجربتك الآن». `store` is public (no account; limited per IP); the request is kept and
 * emailed to the official address (info@smartauditor.online, or config mail.trial_to). If the email can't go
 * (mail not configured), the request is still kept and shows in the admin's list. The list and its status are the
 * system admin's.
 */
class TrialRequestController extends Controller
{
    public const STATUSES = ['new', 'contacted', 'demo', 'closed'];

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'office_name' => ['required', 'string', 'max:200'],
            'contact_name' => ['required', 'string', 'max:200'],
            'phone' => ['nullable', 'required_without:email', 'string', 'max:40', 'regex:/^[0-9+\s\-()]{6,40}$/'],
            'email' => ['nullable', 'required_without:phone', 'email', 'max:200'],
            // A hidden field real visitors leave empty: anything in it is a bot.
            'website' => ['nullable', 'max:0'],
        ]);
        $id = DB::table('trial_requests')->insertGetId([
            'office_name' => $data['office_name'], 'contact_name' => $data['contact_name'], 'phone' => $data['phone'] ?? null,
            'email' => $data['email'] ?? null, 'status' => 'new', 'ip' => $request->ip(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        try {
            $to = (string) (config('mail.trial_to') ?: 'info@smartauditor.online');
            $body = "طلب تجربة جديد من الصفحة الأولى\n\n"
                ."اسم المكتب: {$data['office_name']}\nمسؤول التواصل: {$data['contact_name']}\n"
                .'رقم الجوال: '.($data['phone'] ?? '—')."\nالبريد الإلكتروني: ".($data['email'] ?? '—')."\n\nرقم الطلب: {$id}";
            Mail::raw($body, function ($m) use ($to, $data) {
                $m->to($to)->subject('طلب تجربة Smart Auditor: '.$data['office_name']);
                if (! empty($data['email'])) {
                    $m->replyTo($data['email'], $data['contact_name']);
                }
            });
            DB::table('trial_requests')->where('id', $id)->update(['mailed' => true]);
        } catch (\Throwable $e) {
            Log::warning('Trial request '.$id.' kept but not emailed: '.$e->getMessage());
        }

        return response()->json(['ok' => true], 201);
    }

    public function index(Request $request): JsonResponse
    {
        if (! self::platformAdmin($request)) {
            return response()->json(['message' => 'Forbidden'], 403);
        }

        return response()->json(['statuses' => self::STATUSES, 'requests' => DB::table('trial_requests')->orderByDesc('id')->limit(500)->get()
            ->map(fn ($r) => ['id' => $r->id, 'office_name' => $r->office_name, 'contact_name' => $r->contact_name, 'phone' => $r->phone,
                'email' => $r->email, 'status' => $r->status, 'note' => $r->note, 'mailed' => (bool) $r->mailed, 'created_at' => (string) $r->created_at])->values()]);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        if (! self::platformAdmin($request)) {
            return response()->json(['message' => 'Forbidden'], 403);
        }
        $data = $request->validate(['status' => ['required', Rule::in(self::STATUSES)], 'note' => ['nullable', 'string', 'max:2000']]);
        // An unknown request: 404, as documented (2026-12-21: it answered 200 having changed nothing).
        if (! DB::table('trial_requests')->where('id', $id)->exists()) {
            return response()->json(['message' => __('api_engagement.not_found.trial_request')], 404);
        }
        DB::table('trial_requests')->where('id', $id)->update(['status' => $data['status'], 'note' => $data['note'] ?? null, 'updated_at' => now()]);

        return $this->index($request);
    }

    /** Only the platform office's admin (the site's owners) sees the requests: an admin of a customer's office, a trial office included, does not. */
    private static function platformAdmin(Request $request): bool
    {
        $user = $request->user();

        return $user->isAdmin() && ($user->office_id === null || (bool) $user->office?->is_platform);
    }
}
