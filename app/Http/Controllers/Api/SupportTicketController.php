<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * 2026-12-27: the in-app support tickets (the «مساعدة» button, office staff only; a portal client asks their audit office).
 * The user opens a ticket (what kind, how urgent, what happened, files or a masked screenshot) with what the app collected
 * on its own (the page, the browser, the last errors), follows it and answers in its thread. The platform's support team
 * (the platform office's admins, as for the trial requests) sees every ticket, answers, keeps internal notes, sets its status.
 * Every new ticket and every user reply is emailed to the support address (config mail.support_to, else the official one);
 * every support answer to the user. A mail that can't go never stops the ticket.
 *
 * Phase 2 (same day): a response target (4 hours when the work is blocked, one working day otherwise, Friday and Saturday
 * off) counted from when the ticket started waiting for the support team; and the same recorded error at 3 users or more in
 * 48 hours raises one alert email (and a «repeated» badge in the inbox).
 */
class SupportTicketController extends Controller
{
    public const CATEGORIES = ['bug', 'usage', 'access', 'feature', 'other'];

    public const PRIORITIES = ['normal', 'blocking'];

    public const STATUSES = ['new', 'open', 'waiting', 'resolved', 'closed'];

    private const FILES = ['nullable', 'array', 'max:4'];

    private const FILE = ['file', 'max:10240', 'extensions:png,jpg,jpeg,webp,pdf,xlsx,xls,csv,docx,txt,zip'];

    // ───────────── the user ─────────────

    public function mine(Request $request): JsonResponse
    {
        $this->staffOnly($request);
        $rows = DB::table('support_tickets')->where('user_id', $request->user()->id)->orderByDesc('last_message_at')->limit(100)->get();

        return response()->json(['tickets' => $rows->map(fn ($t) => self::summary($t, false))->values(), 'is_support' => self::support($request)]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->staffOnly($request);
        $data = $request->validate([
            'category' => ['required', Rule::in(self::CATEGORIES)],
            'priority' => ['required', Rule::in(self::PRIORITIES)],
            'subject' => ['required', 'string', 'max:200'],
            'body' => ['required', 'string', 'max:10000'],
            'context' => ['nullable', 'string', 'max:30000'],
            'files' => self::FILES,
            'files.*' => self::FILE,
        ]);
        $user = $request->user();
        $context = json_decode((string) ($data['context'] ?? ''), true);
        $context = is_array($context) ? $context : [];
        $context['server'] = ['ip' => $request->ip(), 'at' => now()->toIso8601String(), 'agent' => Str::limit((string) $request->userAgent(), 300, '')];
        $id = DB::transaction(function () use ($data, $user, $context, $request) {
            $id = DB::table('support_tickets')->insertGetId([
                'number' => 'T'.Str::upper(Str::random(8)), 'office_id' => $user->office_id, 'office_name' => $user->office?->name(),
                'user_id' => $user->id, 'user_name' => $user->name, 'user_email' => $user->email, 'role_name' => $user->role?->name(),
                'category' => $data['category'], 'priority' => $data['priority'], 'subject' => $data['subject'], 'status' => 'new',
                'context' => json_encode($context, JSON_UNESCAPED_UNICODE), 'unread_support' => true, 'unread_user' => false,
                'last_message_at' => now(), 'created_at' => now(), 'updated_at' => now(),
                'waiting_since' => now(), 'signature' => self::signature($context),
            ]);
            DB::table('support_tickets')->where('id', $id)->update(['number' => 'SA-'.(1000 + $id)]);
            $this->addMessage($id, 'user', $user->id, $user->name, $data['body'], false, $request->file('files', []));

            return $id;
        });
        $t = DB::table('support_tickets')->find($id);
        $this->mailSupport($t, "تذكرة دعم جديدة {$t->number}", $data['body']);
        $this->alertIfRepeated($t);

        return response()->json(['ticket' => self::full($t, false)], 201);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $t = $this->ticket($request, $id);
        $support = self::support($request) && $t->user_id !== $request->user()->id;
        if (! $support && $t->unread_user) {
            DB::table('support_tickets')->where('id', $t->id)->update(['unread_user' => false]);
        }
        if ($support && $t->unread_support) {
            DB::table('support_tickets')->where('id', $t->id)->update(['unread_support' => false]);
        }

        return response()->json(['ticket' => self::full(DB::table('support_tickets')->find($t->id), $support)]);
    }

    /** A reply in the thread: the user's, or the support team's (internal notes too, and a status change). */
    public function reply(Request $request, int $id): JsonResponse
    {
        $t = $this->ticket($request, $id);
        $user = $request->user();
        $support = self::support($request) && $t->user_id !== $user->id;
        $data = $request->validate([
            'body' => ['nullable', 'required_without:files', 'string', 'max:10000'],
            'internal' => ['nullable', 'boolean'],
            'status' => ['nullable', Rule::in(self::STATUSES)],
            'files' => self::FILES,
            'files.*' => self::FILE,
        ]);
        $internal = $support && (bool) ($data['internal'] ?? false);
        $this->addMessage($t->id, $support ? 'support' : 'user', $user->id, $support ? 'الدعم الفني · '.$user->name : $user->name,
            $data['body'] ?? null, $internal, $request->file('files', []));
        $update = ['updated_at' => now()];
        if (! $internal) {
            $update['last_message_at'] = now();
            if ($support) {
                $update += ['unread_user' => true, 'status' => $data['status'] ?? 'waiting', 'assignee' => $t->assignee ?: $user->name,
                    'waiting_since' => null, 'first_response_at' => $t->first_response_at ?? now()];
            } else {
                // The user answering, or writing again on a closed one, reopens it for the support team.
                $update += ['unread_support' => true, 'status' => in_array($t->status, ['waiting', 'resolved', 'closed'], true) ? 'open' : $t->status,
                    'waiting_since' => $t->waiting_since ?? now()];
            }
        } elseif (isset($data['status'])) {
            $update['status'] = $data['status'];
        }
        if (($update['status'] ?? null) === 'resolved') {
            $update['resolved_at'] = now();
        }
        DB::table('support_tickets')->where('id', $t->id)->update($update);
        $t = DB::table('support_tickets')->find($t->id);
        if (! $internal) {
            $support
                ? $this->mailUser($t, $data['body'] ?? '')
                : $this->mailSupport($t, "رد على التذكرة {$t->number}", $data['body'] ?? '');
        }

        return response()->json(['ticket' => self::full($t, $support)]);
    }

    /** The user closes their own ticket (solved), or the support team sets the status, the urgency or who handles it. */
    public function update(Request $request, int $id): JsonResponse
    {
        $t = $this->ticket($request, $id);
        $support = self::support($request) && $t->user_id !== $request->user()->id;
        $data = $request->validate([
            'status' => ['nullable', Rule::in($support ? self::STATUSES : ['resolved', 'open'])],
            'priority' => ['nullable', Rule::in(self::PRIORITIES)],
            'assignee' => ['nullable', 'string', 'max:120'],
        ]);
        $update = array_filter(['status' => $data['status'] ?? null], fn ($v) => $v !== null);
        if ($support) {
            $update += array_filter(['priority' => $data['priority'] ?? null], fn ($v) => $v !== null);
            if ($request->has('assignee')) {
                $update['assignee'] = $data['assignee'];
            }
        }
        if (($update['status'] ?? null) === 'resolved') {
            $update['resolved_at'] = now();
        }
        DB::table('support_tickets')->where('id', $t->id)->update($update + ['updated_at' => now()]);

        return response()->json(['ticket' => self::full(DB::table('support_tickets')->find($t->id), $support)]);
    }

    public function file(Request $request, int $id, int $message, int $index): StreamedResponse|JsonResponse
    {
        $t = $this->ticket($request, $id);
        $m = DB::table('support_ticket_messages')->where('ticket_id', $t->id)->where('id', $message)->first();
        $support = self::support($request) && $t->user_id !== $request->user()->id;
        $f = $m && (! $m->internal || $support) ? (json_decode((string) $m->files, true)[$index] ?? null) : null;
        if (! $f || ! Storage::disk('local')->exists($f['path'])) {
            return response()->json(['message' => __('api_engagement.not_found.file')], 404);
        }

        return Storage::disk('local')->download($f['path'], $f['name']);
    }

    /** The badge: the user's tickets with an answer not read yet; for the support team, the tickets waiting for it. */
    public function unread(Request $request): JsonResponse
    {
        if ($request->user()->isClient()) {
            return response()->json(['mine' => 0, 'support' => 0]);
        }
        $support = self::support($request);

        return response()->json([
            'mine' => DB::table('support_tickets')->where('user_id', $request->user()->id)->where('unread_user', true)->count(),
            'support' => $support ? DB::table('support_tickets')->where('unread_support', true)->whereNotIn('status', ['closed'])->count() : 0,
        ]);
    }

    // ───────────── the support team ─────────────

    public function inbox(Request $request): JsonResponse
    {
        if (! self::support($request)) {
            return response()->json(['message' => 'Forbidden'], 403);
        }
        $data = $request->validate(['status' => ['nullable', Rule::in([...self::STATUSES, 'active'])], 'q' => ['nullable', 'string', 'max:100']]);
        $q = DB::table('support_tickets');
        if (($s = $data['status'] ?? 'active') === 'active') {
            $q->whereIn('status', ['new', 'open', 'waiting']);
        } else {
            $q->where('status', $s);
        }
        if ($term = trim((string) ($data['q'] ?? ''))) {
            $q->where(fn ($w) => $w->where('number', 'like', "%{$term}%")->orWhere('subject', 'like', "%{$term}%")
                ->orWhere('user_name', 'like', "%{$term}%")->orWhere('office_name', 'like', "%{$term}%"));
        }
        $rows = $q->orderByRaw("priority = 'blocking' desc")->orderByDesc('unread_support')->orderByDesc('last_message_at')->limit(300)->get();
        $counts = DB::table('support_tickets')->select('status', DB::raw('count(*) as n'))->groupBy('status')->pluck('n', 'status');
        // The same recorded error: how many users had it in the last 48 hours.
        $sigs = $rows->pluck('signature')->filter()->unique()->values();
        $similar = $sigs->isEmpty() ? collect() : DB::table('support_tickets')->whereIn('signature', $sigs)->where('created_at', '>=', now()->subHours(48))
            ->select('signature', DB::raw('count(distinct user_id) as n'))->groupBy('signature')->pluck('n', 'signature');

        return response()->json(['tickets' => $rows->map(fn ($t) => self::summary($t, true) + ['similar' => $t->signature ? (int) ($similar[$t->signature] ?? 1) : 1])->values(),
            'counts' => $counts, 'overdue' => $rows->filter(fn ($t) => self::overdue($t))->count(),
            'categories' => self::CATEGORIES, 'statuses' => self::STATUSES]);
    }

    // ───────────── helpers ─────────────

    private function addMessage(int $ticketId, string $author, ?int $userId, string $name, ?string $body, bool $internal, array $files): void
    {
        $id = DB::table('support_ticket_messages')->insertGetId(['ticket_id' => $ticketId, 'author' => $author, 'user_id' => $userId,
            'author_name' => Str::limit($name, 250, ''), 'body' => $body, 'internal' => $internal, 'created_at' => now()]);
        $kept = [];
        foreach (array_slice($files, 0, 4) as $f) {
            $name = Str::limit((string) $f->getClientOriginalName(), 150, '') ?: 'file';
            $kept[] = ['path' => $f->storeAs("support/{$ticketId}/{$id}", Str::random(6).'-'.preg_replace('/[^\pL\pN._-]+/u', '_', $name), 'local'),
                'name' => $name, 'size' => $f->getSize()];
        }
        if ($kept) {
            DB::table('support_ticket_messages')->where('id', $id)->update(['files' => json_encode($kept, JSON_UNESCAPED_UNICODE)]);
        }
    }

    private function ticket(Request $request, int $id): object
    {
        $this->staffOnly($request);
        $t = DB::table('support_tickets')->find($id);
        if ($t === null || ($t->user_id !== $request->user()->id && ! self::support($request))) {
            abort(response()->json(['message' => __('api_engagement.not_found.request')], 404));
        }

        return $t;
    }

    private function staffOnly(Request $request): void
    {
        if ($request->user()->isClient()) {
            abort(response()->json(['message' => 'Forbidden'], 403));
        }
    }

    /** The platform's support team: the platform office's admins (the site's owners), as for the trial requests. */
    public static function support(Request $request): bool
    {
        $user = $request->user();

        return $user->isAdmin() && ($user->office_id === null || (bool) $user->office?->is_platform);
    }

    private static function summary(object $t, bool $support): array
    {
        return ['id' => $t->id, 'number' => $t->number, 'subject' => $t->subject, 'category' => $t->category, 'priority' => $t->priority,
            'status' => $t->status, 'unread' => (bool) ($support ? $t->unread_support : $t->unread_user),
            'last_message_at' => (string) $t->last_message_at, 'created_at' => (string) $t->created_at]
            + ($support ? ['user_name' => $t->user_name, 'office_name' => $t->office_name, 'role_name' => $t->role_name, 'assignee' => $t->assignee,
                'waiting_since' => $t->waiting_since ?? null, 'due_at' => ($due = self::dueAt($t)) ? $due->toDateTimeString() : null, 'overdue' => self::overdue($t)] : []);
    }

    private static function full(object $t, bool $support): array
    {
        $messages = DB::table('support_ticket_messages')->where('ticket_id', $t->id)->when(! $support, fn ($q) => $q->where('internal', false))->orderBy('id')->get();

        return self::summary($t, $support) + [
            'context' => $support ? (json_decode((string) $t->context, true) ?: null) : null,
            'user_email' => $support ? $t->user_email : null,
            'messages' => $messages->map(fn ($m) => ['id' => $m->id, 'author' => $m->author, 'author_name' => $m->author_name, 'body' => $m->body,
                'internal' => (bool) $m->internal, 'created_at' => (string) $m->created_at,
                'files' => array_map(fn ($f) => ['name' => $f['name'], 'size' => $f['size'] ?? null], json_decode((string) $m->files, true) ?: [])])->values(),
        ];
    }

    /** When the support team should have answered: 4 hours when blocking, else 8 working hours (Fri/Sat off). */
    public static function dueAt(object $t): ?\Carbon\CarbonInterface
    {
        if (empty($t->waiting_since) || in_array($t->status, ['resolved', 'closed'], true)) {
            return null;
        }
        $at = \Illuminate\Support\Carbon::parse($t->waiting_since);
        if ($t->priority === 'blocking') {
            return $at->copy()->addHours(4);
        }
        $left = 24;
        $due = $at->copy();
        while ($left > 0) {
            $due->addHour();
            if (! in_array($due->dayOfWeek, [5, 6], true)) {
                $left--;
            }
        }

        return $due;
    }

    public static function overdue(object $t): bool
    {
        $due = self::dueAt($t);

        return $due !== null && now()->gt($due);
    }

    /** The first error the app recorded, its numbers and ids blanked: the same problem shows the same fingerprint. */
    private static function signature(array $context): ?string
    {
        foreach ((array) ($context['log'] ?? []) as $e) {
            $text = trim((string) ($e['text'] ?? ''));
            if ($text !== '') {
                return sha1(preg_replace('/[0-9a-f]{8}-[0-9a-f-]{27,}|\d+/i', '#', $text));
            }
        }

        return null;
    }

    /** At the third user with the same recorded error within 48 hours: one alert to the support address. */
    private function alertIfRepeated(object $t): void
    {
        if (! $t->signature) {
            return;
        }
        $users = DB::table('support_tickets')->where('signature', $t->signature)->where('created_at', '>=', now()->subHours(48))->distinct()->count('user_id');
        if ($users !== 3) {
            return;
        }
        $log = collect((array) (json_decode((string) $t->context, true)['log'] ?? []))->pluck('text')->filter()->first();
        $to = (string) (config('mail.support_to') ?: config('mail.trial_to') ?: 'info@smartauditor.online');
        $this->send($to, "[تنبيه] نفس المشكلة عند 3 مستخدمين: {$t->subject}",
            "نفس الخطأ ظهر لـ3 مستخدمين مختلفين خلال 48 ساعة.\n\nالخطأ: {$log}\nآخر تذكرة: {$t->number} — {$t->subject}\nالصفحة: "
            .(json_decode((string) $t->context, true)['page'] ?? '—')."\n\nافتح «تذاكر الدعم الفني» في المنصة.", null, null);
    }

    private function mailSupport(object $t, string $subject, string $body): void
    {
        $to = (string) (config('mail.support_to') ?: config('mail.trial_to') ?: 'info@smartauditor.online');
        $cat = ['bug' => 'مشكلة تقنية', 'usage' => 'سؤال عن الاستخدام', 'access' => 'الدخول والصلاحيات', 'feature' => 'اقتراح ميزة', 'other' => 'أخرى'][$t->category] ?? $t->category;
        $text = "{$subject}\n\nالموضوع: {$t->subject}\nالنوع: {$cat}\nالأولوية: ".($t->priority === 'blocking' ? 'عاجل (العمل متوقف)' : 'عادي')
            ."\nمن: {$t->user_name} ({$t->role_name}) — {$t->office_name}\nالبريد: ".($t->user_email ?: '—')."\n\n{$body}\n\nافتح التذكرة من صفحة «تذاكر الدعم» في المنصة.";
        $this->send($to, ($t->priority === 'blocking' ? '[عاجل] ' : '')."{$subject}: {$t->subject}", $text, $t->user_email, $t->user_name);
    }

    private function mailUser(object $t, string $body): void
    {
        if (! $t->user_email) {
            return;
        }
        $text = "مرحبًا {$t->user_name}،\n\nرد فريق الدعم الفني على تذكرتك {$t->number} «{$t->subject}»:\n\n{$body}\n\n"
            .'يمكنك الرد من زر «مساعدة» داخل المراجع الذكي.';
        $this->send($t->user_email, "رد الدعم الفني على تذكرتك {$t->number}", $text, null, null);
    }

    private function send(string $to, string $subject, string $text, ?string $replyTo, ?string $replyName): void
    {
        try {
            if (config('mail.default') === 'log') {
                return;
            }
            Mail::raw($text, function ($m) use ($to, $subject, $replyTo, $replyName) {
                $m->to($to)->subject($subject);
                if ($replyTo) {
                    $m->replyTo($replyTo, $replyName);
                }
            });
        } catch (\Throwable $e) {
            Log::warning('Support mail not sent: '.$e->getMessage());
        }
    }
}
