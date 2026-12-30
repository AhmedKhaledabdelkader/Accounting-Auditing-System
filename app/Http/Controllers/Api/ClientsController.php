<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\ClientYear;
use App\Http\Controllers\Controller;
use App\Models\ClientArchive;
use App\Models\ClientMessage;
use App\Models\Company;
use App\Models\DocumentRequest;
use App\Models\Role;
use App\Models\User;
use App\Services\Portal\Workspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

/**
 * The client portal over the API, for the React front end (it read these from the pages' HTML before, 2026-12-04): the
 * office's clients with what waits on each (the main portal), a client's workspace (years, the portal login, the
 * checklist's size), the client's portal login, the compressed files sent for a client, the general chat, the client's
 * files that can serve a purpose, and deleting a client for good. The same services and rules as the pages
 * (Portal\ClientController, Portal\WorkspaceController), so both stay one.
 */
class ClientsController extends Controller
{
    use ClientYear;

    public function __construct(private readonly Workspace $workspace) {}

    /** The main portal: the office, its totals, and each client with how far its checklist is and what waits for the office. */
    public function index(Request $request): JsonResponse
    {
        $request->validate(['mine' => ['nullable', 'boolean']]);
        // B3 «ملفاتي»: only the files whose team the user is on («كل ملفات المكتب» without it).
        $myFiles = \App\Services\Access\Team::filesOf($request->user());
        $companies = Company::when($request->boolean('mine'), fn ($q) => $q->whereIn('id', $myFiles))->orderByDesc('updated_at')->orderBy('id')->get();
        $logins = User::whereIn('company_id', $companies->pluck('id'))->get()->keyBy('company_id');
        $latest = DocumentRequest::selectRaw('company_id, max(year) as year')->groupBy('company_id')->pluck('year', 'company_id');
        $requests = DocumentRequest::get(['id', 'company_id', 'year', 'status'])->groupBy('company_id');
        $unread = ClientMessage::where('from_client', true)->where('kind', ClientMessage::TEXT)->whereNull('read_at')
            ->selectRaw('company_id, count(*) as n')->groupBy('company_id')->pluck('n', 'company_id');
        $canManage = $request->user()->can('clients.manage');

        $clients = $companies->map(function (Company $c) use ($logins, $latest, $requests, $unread, $canManage) {
            $year = isset($latest[$c->id]) ? (int) $latest[$c->id] : null;

            return $this->card($c, $logins[$c->id] ?? null, $year, Workspace::progress(($requests[$c->id] ?? collect())->where('year', $year)), (int) ($unread[$c->id] ?? 0), $canManage);
        })->values();
        $totals = [
            'clients' => $clients->count(),
            'review' => $clients->sum(fn ($c) => $c['progress']['by'][DocumentRequest::UPLOADED]),
            'open' => $clients->sum(fn ($c) => $c['progress']['by'][DocumentRequest::PENDING] + $c['progress']['by'][DocumentRequest::RETURNED]),
            'unread' => $clients->sum('unread'),
        ];
        $office = $request->user()->office;

        return response()->json([
            'office' => ['id' => $office?->id, 'code' => $office?->code, 'name' => $office?->name_ar],
            'can_manage' => $canManage, 'can_delete' => $request->user()->can('clients.delete'),
            'totals' => $totals,
            // The totals as the page shows them (label, value, and whether it asks for attention), in the request's language.
            'stats' => [
                ['key' => 'clients', 'label' => __('portal.main.clients'), 'value' => $totals['clients'], 'warn' => false],
                ['key' => 'review', 'label' => __('portal.main.to_review'), 'value' => $totals['review'], 'warn' => true],
                ['key' => 'open', 'label' => __('portal.main.open'), 'value' => $totals['open'], 'warn' => false],
                ['key' => 'unread', 'label' => __('portal.main.unread'), 'value' => $totals['unread'], 'warn' => $totals['unread'] > 0],
            ],
            'clients' => $clients->all(),
        ]);
    }

    /** A client's workspace for a year: the names, the years with requests, the portal login, the checklist's size, the archives. */
    public function show(Request $request, string $id): JsonResponse
    {
        if (($company = $this->company($id)) === null) {
            return $this->notFound();
        }
        $request->validate(['year' => ['nullable', 'integer', 'between:2000,2100']]);
        $years = array_map('intval', Workspace::years($company));
        $year = (int) $request->query('year', $years[0]);
        $requests = DocumentRequest::where('company_id', $company->id)->where('year', $year)->get(['id', 'status']);
        $period = Workspace::periodOf($company, $year);

        return response()->json([
            'id' => $company->id, 'name' => $company->clientName(), 'name_ar' => $company->name_ar, 'name_en' => $company->name_en,
            'cr_number' => $company->cr_number, 'meta' => $this->meta($company),
            'contact' => ['client_name' => $company->client_name, 'client_email' => $company->client_email],
            'year' => $year, 'years' => array_values(array_unique(array_merge($years, [$year]))),
            'period' => ['start' => $period['start']->format('Y-m-d'), 'end' => $period['end']->format('Y-m-d'), 'text' => Workspace::periodText($company, $year)],
            'progress' => Workspace::progress($requests), 'unread' => $this->workspace->unread($company->id, false),
            'can_manage' => $request->user()->can('clients.manage'), 'can_delete' => $request->user()->can('clients.delete'),
            'checklist_size' => collect(config('audit_requirements'))->flatten(1)->count(),
            'login' => $this->login($company, $request->user()->office?->code),
            'archives' => $this->archiveList($company),
        ]);
    }

    /** The client's portal login: made when the client has none (username + password), else a new password and/or on/off. */
    public function access(Request $request, string $id): JsonResponse
    {
        if (($company = $this->company($id)) === null) {
            return $this->notFound();
        }
        $login = User::where('company_id', $company->id)->first();
        if (! $login) {
            $request->merge(['username' => mb_strtolower(trim((string) $request->input('username')))]);
            $data = $request->validate([
                'username' => ['required', User::USERNAME_RULE, Rule::unique('users', 'username')],
                'password' => ['required', Password::min(8)->letters()->numbers()],
            ]);
            $this->makeLogin($company, $data['username'], $data['password']);

            return response()->json(['message' => __('portal.login_created'), 'login' => $this->login($company, $request->user()->office?->code)], 201);
        }
        $data = $request->validate(['password' => ['nullable', Password::min(8)->letters()->numbers()], 'active' => ['nullable', 'boolean']]);
        if (! empty($data['password'])) {
            $login->update(['password' => $data['password']]);
            $login->tokens()->delete();
        }
        if ($request->has('active')) {
            $login->update(['status' => $request->boolean('active') ? User::ACTIVE : User::DISABLED]);
        }

        return response()->json(['message' => __('portal.login_saved'), 'login' => $this->login($company, $request->user()->office?->code)]);
    }

    /** The latest compressed files sent for the client (by the office or the client), with what came of each. */
    public function archives(string $id): JsonResponse
    {
        if (($company = $this->company($id)) === null) {
            return $this->notFound();
        }

        return response()->json(['archives' => $this->archiveList($company)]);
    }

    /** A compressed file with the client's documents: kept and queued; each file inside goes to its request (ArchiveSorter). */
    public function storeArchive(Request $request, string $id): JsonResponse
    {
        if (($company = $this->company($id)) === null) {
            return $this->notFound();
        }
        $data = $request->validate(['archive' => Workspace::archiveRules(), 'year' => ['required', 'integer', Rule::in(Workspace::years($company))]]);
        if (! DocumentRequest::where('company_id', $company->id)->where('year', $data['year'])->exists()) {
            $this->refuse('year', __('portal.archive.no_requests'));
        }
        $archive = $this->workspace->receiveArchive($company, $request->file('archive'), (int) $data['year'], $request->user());

        return response()->json(['message' => __('portal.archive.queued'), 'archive' => self::archive($archive->fresh())], 202);
    }

    /** The general chat with the client (or one request's, `request`), the messages after `after`, and what is unread. */
    public function messages(Request $request, string $id): JsonResponse
    {
        if (($company = $this->company($id)) === null) {
            return $this->notFound();
        }
        $data = $request->validate(['request' => ['nullable', 'integer'], 'after' => ['nullable', 'integer', 'min:0']]);
        $thread = isset($data['request']) ? $this->ownRequest($company, (int) $data['request']) : null;
        if (isset($data['request']) && $thread === null) {
            return $this->notFound(__('api_engagement.not_found.request'));
        }

        return response()->json([
            'messages' => $this->workspace->thread($company, $thread?->id, (int) ($data['after'] ?? 0), false),
            'unread' => $this->workspace->unread($company->id, false),
        ]);
    }

    public function sendMessage(Request $request, string $id): JsonResponse
    {
        if (($company = $this->company($id)) === null) {
            return $this->notFound();
        }
        $data = $request->validate(['body' => ['required', 'string', 'max:4000'], 'request' => ['nullable', 'integer']]);
        $thread = isset($data['request']) ? $this->ownRequest($company, (int) $data['request']) : null;
        if (isset($data['request']) && $thread === null) {
            return $this->notFound(__('api_engagement.not_found.request'));
        }
        if (trim($data['body']) === '') {
            $this->refuse('body', __('validation.required', ['attribute' => 'body']));
        }
        $message = $this->workspace->say($thread, $request->user(), false, ClientMessage::TEXT, trim($data['body']), $company->id);

        return response()->json(['id' => $message->id], 201);
    }

    /** The client's uploaded files that can serve a purpose (trial_balance, prior_statements, articles), the likeliest first. */
    public function files(Request $request, string $id): JsonResponse
    {
        if (($company = $this->company($id)) === null) {
            return $this->notFound();
        }
        $data = $request->validate(['purpose' => ['required', Rule::in(array_keys(\App\Support\ClientFileSource::PURPOSES))], 'year' => ['nullable', 'integer', 'between:2000,2100']]);

        return response()->json(\App\Support\ClientFileSource::forPurpose($company->id, $data['purpose'], isset($data['year']) ? (int) $data['year'] : null));
    }

    /** Deletes the client for good with everything of theirs (ClientEraser); `confirm` is the client's name as shown. */
    public function destroy(Request $request, string $id): JsonResponse
    {
        if (($company = $this->company($id)) === null) {
            return $this->notFound();
        }
        $request->validate(['confirm' => ['required', 'string']]);
        if (trim((string) $request->input('confirm')) !== $company->clientName()) {
            $this->refuse('confirm', __('portal.erase.mismatch'));
        }
        $name = $company->clientName();
        $gone = app(\App\Services\Portal\ClientEraser::class)->erase($company);

        return response()->json(['message' => __('portal.erase.done', ['name' => $name, 'files' => $gone['files'], 'statements' => $gone['statements']]),
            'deleted' => ['files' => $gone['files'], 'statements' => $gone['statements']]]);
    }

    /** A client's card in the main portal: the facts, and the page's pills (key, text in the request's language, tone). */
    private function card(Company $c, ?User $login, ?int $year, array $progress, int $unread, bool $canManage): array
    {
        $by = $progress['by'];
        $open = $by[DocumentRequest::PENDING] + $by[DocumentRequest::RETURNED];
        $nameMissing = $c->clientName() === $c->name_ar;
        $pills = array_values(array_filter([
            $by[DocumentRequest::UPLOADED] ? ['key' => 'review', 'text' => __('portal.main.pill_review', ['count' => $by[DocumentRequest::UPLOADED]]), 'tone' => 'warn'] : null,
            $unread ? ['key' => 'unread', 'text' => __('portal.main.pill_unread', ['count' => $unread]), 'tone' => 'bad'] : null,
            $open ? ['key' => 'open', 'text' => __('portal.main.pill_open', ['count' => $open]), 'tone' => 'info'] : null,
            $progress['total'] && $progress['percent'] === 100 ? ['key' => 'complete', 'text' => __('portal.main.pill_complete'), 'tone' => 'ok'] : null,
            $canManage && $nameMissing ? ['key' => 'name_missing', 'text' => __('portal.main.name_missing'), 'tone' => 'warn', 'hint' => __('portal.main.name_missing_hint')] : null,
            ! $login ? ['key' => 'no_login', 'text' => __('portal.main.no_login'), 'tone' => 'muted']
                : ($login->status !== User::ACTIVE ? ['key' => 'login_off', 'text' => __('portal.main.login_off'), 'tone' => 'bad'] : null),
        ]));

        return [
            'id' => $c->id, 'name' => $c->clientName(), 'name_ar' => $c->name_ar, 'name_en' => $c->name_en, 'cr_number' => $c->cr_number,
            'client_email' => $c->client_email, 'meta' => $c->name_ar.($c->cr_number ? ' · '.$c->cr_number : ''),
            'year' => $year, 'progress' => $progress,
            'checklist' => $progress['total'] ? ['label' => __('portal.main.checklist', ['year' => $year]), 'done' => $progress['done'], 'total' => $progress['total'], 'percent' => $progress['percent']] : null,
            'note' => $progress['total'] ? null : __('portal.main.no_requests'),
            'unread' => $unread, 'name_missing' => $nameMissing,
            'login' => $login ? ['username' => $login->username, 'active' => $login->status === User::ACTIVE] : null,
            'attention' => $by[DocumentRequest::UPLOADED] > 0 || $unread > 0,
            'pills' => $pills,
            'updated_at' => $c->updated_at?->toIso8601String(),
        ];
    }

    /** The workspace's heading line: the company's names and its commercial registration. */
    private function meta(Company $c): string
    {
        return implode(' · ', array_filter([$c->name_ar, $c->name_en, $c->cr_number ? __('portal.client_info.cr').' '.$c->cr_number : null]));
    }

    /** The client's portal login: where to sign in and the username (never the password), and whether it is on. */
    private function login(Company $company, ?string $officeCode): ?array
    {
        $login = User::where('company_id', $company->id)->first();

        return $login ? ['username' => $login->username, 'office_code' => $officeCode, 'link' => rtrim((string) config('app.frontend_url'), '/').'/login',
            'active' => $login->status === User::ACTIVE] : null;
    }

    private function archiveList(Company $company): array
    {
        return ClientArchive::where('company_id', $company->id)->orderByDesc('id')->limit(6)->get()->map(fn ($a) => self::archive($a))->all();
    }

    /** An archive as the page shows it: its state, and once sorted what came of it (or why it failed), in the request's language. */
    public static function archive(ClientArchive $a): array
    {
        $s = $a->summary ?? [];
        $skipped = array_map(fn ($k) => ['name' => $k['name'], 'reason' => $k['reason'], 'text' => __('portal.archive.why.'.$k['reason'])], $s['skipped'] ?? []);

        return [
            'id' => $a->id, 'name' => $a->original_name, 'year' => $a->year, 'from_client' => (bool) $a->from_client,
            'status' => $a->status, 'status_text' => __('portal.archive.status.'.$a->status),
            'summary' => $a->status === ClientArchive::DONE ? ['total' => (int) ($s['total'] ?? 0), 'placed' => (int) ($s['placed'] ?? 0), 'unsorted' => (int) ($s['unsorted'] ?? 0)] : null,
            // While it is worked on: `phase` (queued, unpacking, reading: the names, filing), the files done of `total` (0: not known yet).
            'progress' => in_array($a->status, [ClientArchive::QUEUED, ClientArchive::SORTING], true)
                ? ($s['progress'] ?? ['phase' => $a->status === ClientArchive::QUEUED ? 'queued' : 'unpacking', 'done' => 0, 'total' => 0]) : null,
            'result' => match ($a->status) {
                ClientArchive::DONE => __('portal.archive.result', ['total' => $s['total'] ?? 0, 'placed' => $s['placed'] ?? 0, 'unsorted' => $s['unsorted'] ?? 0])
                    .($skipped ? ' · '.__('portal.archive.skipped', ['count' => count($skipped)]) : ''),
                ClientArchive::FAILED => __('portal.archive.error.'.($a->error ?? 'unreadable')),
                default => null,
            },
            'error' => $a->status === ClientArchive::FAILED ? ($a->error ?? 'unreadable') : null,
            'skipped' => $skipped,
            'created_at' => $a->created_at?->toIso8601String(),
        ];
    }

    private function ownRequest(Company $company, int $requestId): ?DocumentRequest
    {
        return DocumentRequest::where('company_id', $company->id)->find($requestId);
    }

    /** The client's portal user: active at once, with the client role (as Portal\ClientController makes it). */
    private function makeLogin(Company $company, string $username, string $password): User
    {
        $role = Role::client() ?? Role::create(['name_ar' => 'عميل', 'name_en' => 'Client', 'is_client' => true, 'open_for_signup' => false]);
        if (! $role->allows('portal.use')) {
            $role->syncPermissions(['portal.use']);
        }
        $email = $company->client_email && ! User::withoutGlobalScopes()->where('email', $company->client_email)->exists() ? $company->client_email : null;

        return User::create(['office_id' => $company->office_id, 'company_id' => $company->id, 'name' => $company->clientName(), 'email' => $email, 'username' => $username,
            'password' => $password, 'role_id' => $role->id, 'status' => User::ACTIVE, 'locale' => 'ar']);
    }
}
