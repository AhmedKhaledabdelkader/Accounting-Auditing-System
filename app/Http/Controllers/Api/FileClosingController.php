<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\ClientYear;
use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\AuditPlan;
use App\Models\Company;
use App\Models\User;
use App\Services\Access\Team;
use App\Services\Engagement\AcceptanceReview;
use App\Services\Engagement\Engagement;
use App\Services\Engagement\FileClosure;
use App\Services\Engagement\JournalTesting;
use App\Services\Engagement\PartnerReview;
use App\Support\SpreadsheetFile;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * The last papers of a client's year over the API (2026-12-08): the acceptance and the team's independence (ISA 210/220,
 * ISQM 1/2), the journal entries test (ISA 240.32), the partner's final review (ISA 220.32, ISQM 2), the file's closure
 * and archive with its audit trail (ISA 230). Each GET gives the paper as the file already says it; each change answers
 * with the paper again.
 */
class FileClosingController extends Controller
{
    use ClientYear;

    public function __construct(
        private readonly AcceptanceReview $acceptance,
        private readonly JournalTesting $journals,
        private readonly PartnerReview $partner,
        private readonly FileClosure $closure,
        private readonly Team $team,
    ) {}

    /* ======================= acceptance and independence ======================= */

    public function acceptance(Request $request, string $id): JsonResponse
    {
        if (($company = $this->company($id)) === null) {
            return $this->notFound();
        }

        return response()->json($this->acceptance->state($company, $this->yearOf($request, $company)));
    }

    public function saveAcceptance(Request $request, string $id): JsonResponse
    {
        if (($company = $this->company($id)) === null) {
            return $this->notFound();
        }
        $d = $request->validate(AcceptanceReview::rules());
        $year = (int) $d['year'];
        $eqrUser = null;
        if (! empty($d['eqr']['required']) && ! empty($d['eqr']['user_id'])) {
            $eqrUser = User::where('office_id', $request->user()->office_id)->whereNull('company_id')->where('status', User::ACTIVE)->with('role')->find($d['eqr']['user_id']);
            if ($eqrUser === null || (! $eqrUser->isAdmin() && $eqrUser->role?->sign_level !== null && $eqrUser->role->sign_level !== 'approved')) {
                $this->refuse('eqr.user_id', __('planning.acceptance.eqr_not_staff'));
            }
            if (in_array($eqrUser->id, array_column($this->team->present($company), 'user_id'), true)) {
                $this->refuse('eqr.user_id', __('planning.acceptance.eqr_on_team'));
            }
        }
        $plan = AuditPlan::of($company, $year);
        $before = (array) ($plan->acceptance_review ?? []);
        $value = AcceptanceReview::clean($d, $before, $eqrUser, $this->acceptance->firstYear($company, $year));

        return $this->store($request, $company, $year, 'acceptance_review', $value, fn () => $this->acceptance->state($company, $year));
    }

    /** A member's own independence declaration (the team's members and the quality reviewer, each for themselves). */
    public function declare(Request $request, string $id): JsonResponse
    {
        if (($company = $this->company($id)) === null) {
            return $this->notFound();
        }
        $d = $request->validate(AcceptanceReview::declarationRules());
        $year = (int) $d['year'];
        $plan = AuditPlan::of($company, $year);
        $saved = (array) ($plan->acceptance_review ?? []);
        $user = $request->user();
        $people = array_column(AcceptanceReview::declarationsAgainst($this->team->present($company), (array) ($saved['eqr'] ?? []), []), 'user_id');
        if (! in_array((int) $user->id, array_map('intval', $people), true)) {
            $this->refuse('independent', __('planning.acceptance.not_member'));
        }
        $saved['declarations'][(string) $user->id] = ['name' => $user->name, 'independent' => (bool) $d['independent'],
            'threats' => trim((string) ($d['threats'] ?? '')), 'safeguards' => trim((string) ($d['safeguards'] ?? '')), 'at' => now()->toDateTimeString()];

        return $this->store($request, $company, $year, 'acceptance_review', $saved, fn () => ['message' => __('planning.acceptance.declared')] + $this->acceptance->state($company, $year));
    }

    /* ======================= journal entries ======================= */

    public function journals(Request $request, string $id): JsonResponse
    {
        if (($company = $this->company($id)) === null) {
            return $this->notFound();
        }

        return response()->json($this->journals->state($company, $this->yearOf($request, $company)));
    }

    /** Reads the client's journal (Excel or CSV), or the accounts' statements already uploaded for the samples. */
    public function readJournals(Request $request, string $id): JsonResponse
    {
        if (($company = $this->company($id)) === null) {
            return $this->notFound();
        }
        $d = $request->validate(['year' => ['required', 'integer', 'between:2000,2100'], 'source' => ['required', Rule::in(['file', 'statements'])],
            'file' => ['required_if:source,file', 'file', 'max:20480', SpreadsheetFile::rule()]]);
        $year = (int) $d['year'];
        $plan = AuditPlan::of($company, $year);
        if ($d['source'] === 'statements') {
            if (($s = $this->journals->statements($plan)) === null) {
                $this->refuse('source', __('planning.journals.errors.no_statements'));
            }
            $lines = JournalTesting::linesFromStatements($s);
            [$name, $path, $truncated] = [$s['name'] ?? null, $s['file'] ?? null, false];
        } else {
            $file = $request->file('file');
            $ext = strtolower($file->getClientOriginalExtension() ?: 'xlsx');
            $path = $file->storeAs("journals/{$company->id}", Str::uuid().".{$ext}", 'local');
            try {
                $read = JournalTesting::readFile(Storage::disk('local')->path($path));
            } catch (Throwable $e) {
                Log::info('journal not read', ['company' => $company->id, 'error' => $e->getMessage()]);
                Storage::disk('local')->delete($path);
                $this->refuse('file', __($e->getMessage() === 'no_header' ? 'planning.journals.errors.no_header' : 'planning.journals.errors.unreadable'));
            }
            [$lines, $name, $truncated] = [$read['lines'], $file->getClientOriginalName(), $read['truncated']];
        }
        if ($lines === []) {
            $this->refuse($d['source'] === 'file' ? 'file' : 'source', __('planning.journals.errors.empty'));
        }
        $this->journals->load($company, $year, $lines, $d['source'], $name, $path, $truncated, $request->user());
        app(Engagement::class)->forget($company, $year);

        return response()->json($this->journals->state($company, $year), 201);
    }

    public function searchJournals(Request $request, string $id): JsonResponse
    {
        if (($company = $this->company($id)) === null) {
            return $this->notFound();
        }
        $d = $request->validate(['q' => ['required', 'string', 'max:100']]);
        $year = $this->yearOf($request, $company);

        return response()->json(['year' => $year, 'entries' => $this->journals->search(AuditPlan::of($company, $year), $d['q'])]);
    }

    public function saveJournals(Request $request, string $id): JsonResponse
    {
        if (($company = $this->company($id)) === null) {
            return $this->notFound();
        }
        $d = $request->validate(JournalTesting::saveRules());
        $year = (int) $d['year'];
        $plan = AuditPlan::of($company, $year);
        if (empty($plan->journals['source'])) {
            $this->refuse('year', __('planning.journals.errors.no_journal'));
        }
        foreach ((array) ($d['remove'] ?? []) as $k) {
            if (isset($plan->journals['results'][$k]) && ! isset($d['results'][$k])) {
                $this->refuse('remove', __('planning.journals.errors.has_results'));
            }
        }
        $this->journals->save($company, $year, $d, $request->user());
        app(Engagement::class)->forget($company, $year);

        return response()->json($this->journals->state($company, $year));
    }

    /* ======================= the partner's final review ======================= */

    public function partnerReview(Request $request, string $id): JsonResponse
    {
        if (($company = $this->company($id)) === null) {
            return $this->notFound();
        }
        $year = $this->yearOf($request, $company);

        return $this->locked($company, $year, 'partner_review') ?? response()->json($this->partner->state($company, $year, $request->user()));
    }

    /** The partner marks the matters seen (with a comment). A conclusion is cleared by any change. */
    public function saveMatters(Request $request, string $id): JsonResponse
    {
        if (($company = $this->company($id)) === null) {
            return $this->notFound();
        }
        $d = $request->validate(['year' => ['required', 'integer', 'between:2000,2100'], 'matters' => ['required', 'array', 'max:200'],
            'matters.*' => ['array'], 'matters.*.seen' => ['required', 'boolean'], 'matters.*.comment' => ['nullable', 'string', 'max:2000']]);
        $year = (int) $d['year'];
        $this->partnerOnly($company, $request->user());
        $keys = array_column($this->partner->matters($company, $year), 'key');
        $saved = (array) (AuditPlan::of($company, $year)->partner_review ?? []);
        foreach ($d['matters'] as $key => $m) {
            if (in_array($key, $keys, true)) {
                $saved['matters'][$key] = ['seen' => (bool) $m['seen'], 'comment' => trim((string) ($m['comment'] ?? '')), 'by' => $request->user()->name, 'at' => now()->toDateTimeString()];
            }
        }
        unset($saved['concluded']);

        return $this->store($request, $company, $year, 'partner_review', $saved, fn () => $this->partner->state($company, $year, $request->user()));
    }

    public function ask(Request $request, string $id): JsonResponse
    {
        if (($company = $this->company($id)) === null) {
            return $this->notFound();
        }
        $d = $request->validate(['year' => ['required', 'integer', 'between:2000,2100'], 'text' => ['required', 'string', 'max:3000'],
            'step_key' => ['nullable', Rule::in(array_keys(Engagement::steps()))]]);
        $year = (int) $d['year'];
        $this->partnerOnly($company, $request->user());
        $saved = (array) (AuditPlan::of($company, $year)->partner_review ?? []);
        $next = 1 + max([0, ...array_column((array) ($saved['questions'] ?? []), 'id')]);
        $saved['questions'][] = ['id' => $next, 'text' => trim($d['text']), 'step_key' => $d['step_key'] ?? null, 'asked_by' => $request->user()->name,
            'asked_at' => now()->toDateTimeString(), 'answer' => null, 'answered_by' => null, 'answered_at' => null, 'status' => 'open'];
        unset($saved['concluded']);

        return $this->store($request, $company, $year, 'partner_review', $saved, fn () => $this->partner->state($company, $year, $request->user()), 201);
    }

    /** The team answers a question; the partner closes it (or opens it again). */
    public function question(Request $request, string $id, int $question): JsonResponse
    {
        if (($company = $this->company($id)) === null) {
            return $this->notFound();
        }
        $d = $request->validate(['year' => ['required', 'integer', 'between:2000,2100'], 'answer' => ['nullable', 'string', 'max:3000', 'required_without:status'],
            'status' => ['nullable', Rule::in(['open', 'closed'])]]);
        $year = (int) $d['year'];
        $saved = (array) (AuditPlan::of($company, $year)->partner_review ?? []);
        $i = array_search($question, array_column((array) ($saved['questions'] ?? []), 'id'), true);
        if ($i === false) {
            return response()->json(['message' => __('planning.partner.question_unknown')], 404);
        }
        $q = &$saved['questions'][$i];
        if (isset($d['answer']) && trim($d['answer']) !== '') {
            $q = array_merge($q, ['answer' => trim($d['answer']), 'answered_by' => $request->user()->name, 'answered_at' => now()->toDateTimeString(), 'status' => 'answered']);
        }
        if (isset($d['status'])) {
            $this->partnerOnly($company, $request->user());
            if ($d['status'] === 'closed' && empty($q['answer'])) {
                $this->refuse('status', __('planning.partner.question_answered_only'));
            }
            $q['status'] = $d['status'];
        }
        unset($q);
        unset($saved['concluded']);

        return $this->store($request, $company, $year, 'partner_review', $saved, fn () => $this->partner->state($company, $year, $request->user()));
    }

    /** The engagement quality reviewer clears the review (or not), by the reviewer named on the acceptance only. */
    public function eqr(Request $request, string $id): JsonResponse
    {
        if (($company = $this->company($id)) === null) {
            return $this->notFound();
        }
        $d = $request->validate(['year' => ['required', 'integer', 'between:2000,2100'], 'cleared' => ['required', 'boolean'], 'comment' => ['nullable', 'string', 'max:3000']]);
        $year = (int) $d['year'];
        $plan = AuditPlan::of($company, $year);
        $eqrUser = AcceptanceReview::done((array) ($plan->acceptance_review ?? []), $this->team->present($company))['eqr_user'];
        $user = $request->user();
        if ($eqrUser === null || ((int) $eqrUser !== (int) $user->id && ! $user->isAdmin())) {
            return response()->json(['message' => __('planning.partner.not_eqr')], 403);
        }
        $saved = (array) ($plan->partner_review ?? []);
        $saved['eqr'] = $d['cleared'] ? ['cleared' => true, 'comment' => trim((string) ($d['comment'] ?? '')), 'by' => $user->name, 'at' => now()->toDateTimeString()] : null;
        $saved = array_filter($saved, fn ($v) => $v !== null);

        return $this->store($request, $company, $year, 'partner_review', $saved, fn () => $this->partner->state($company, $year, $user));
    }

    /** The partner concludes: every matter seen, every question closed, the quality review cleared where required. */
    public function conclude(Request $request, string $id): JsonResponse
    {
        if (($company = $this->company($id)) === null) {
            return $this->notFound();
        }
        $d = $request->validate(['year' => ['required', 'integer', 'between:2000,2100'], 'comment' => ['nullable', 'string', 'max:3000']]);
        $year = (int) $d['year'];
        if (($locked = $this->locked($company, $year, 'partner_review')) !== null) {
            return $locked;
        }
        $this->partnerOnly($company, $request->user());
        $plan = AuditPlan::of($company, $year);
        $saved = (array) ($plan->partner_review ?? []);
        $keys = array_column($this->partner->matters($company, $year, $plan), 'key');
        $eqrUser = AcceptanceReview::done((array) ($plan->acceptance_review ?? []), $this->team->present($company))['eqr_user'];
        $check = PartnerReview::done($saved + ['concluded' => ['matters' => $keys]], $eqrUser, $keys);
        if (! $check['complete']) {
            $this->refuse('conclude', __('planning.partner.not_ready'));
        }
        $saved['concluded'] = ['by' => $request->user()->name, 'user_id' => $request->user()->id, 'at' => now()->toDateTimeString(),
            'comment' => trim((string) ($d['comment'] ?? '')), 'matters' => $keys];

        return $this->store($request, $company, $year, 'partner_review', $saved, fn () => $this->partner->state($company, $year, $request->user()));
    }

    /* ======================= closure and archive ======================= */

    public function closure(Request $request, string $id): JsonResponse
    {
        if (($company = $this->company($id)) === null) {
            return $this->notFound();
        }

        return response()->json($this->closure->state($company, $this->yearOf($request, $company), $request->user()));
    }

    public function close(Request $request, string $id): JsonResponse
    {
        if (($company = $this->company($id)) === null) {
            return $this->notFound();
        }
        $year = $this->yearOf($request, $company, true);
        if ($this->team->refusal($company, 'approved', $request->user()) !== null) {
            return response()->json(['message' => __('planning.closure.not_partner')], 403);
        }
        if (($error = $this->closure->close($company, $year, $request->user())) !== null) {
            $this->refuse('close', __($error));
        }

        return response()->json($this->closure->state($company, $year, $request->user()));
    }

    public function amend(Request $request, string $id): JsonResponse
    {
        if (($company = $this->company($id)) === null) {
            return $this->notFound();
        }
        $d = $request->validate(['year' => ['required', 'integer', 'between:2000,2100'], 'reason' => ['required', 'string', 'max:2000'], 'description' => ['required', 'string', 'max:5000']]);
        $year = (int) $d['year'];
        if ($this->team->refusal($company, 'approved', $request->user()) !== null) {
            return response()->json(['message' => __('planning.closure.not_partner')], 403);
        }
        if (($error = $this->closure->amend($company, $year, $d, $request->user())) !== null) {
            $this->refuse('reason', __($error));
        }

        return response()->json($this->closure->state($company, $year, $request->user()), 201);
    }

    /** The year's audit trail (who did what and when), newest first; paged. */
    public function trail(Request $request, string $id): JsonResponse
    {
        if (($company = $this->company($id)) === null) {
            return $this->notFound();
        }
        $year = $this->yearOf($request, $company);
        $page = AuditLog::where('company_id', $company->id)->where('year', $year)->orderByDesc('id')->paginate(50);

        return response()->json(['year' => $year, 'data' => collect($page->items())->map(fn (AuditLog $l) => self::logRow($l))->all(),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()]]);
    }

    /** The audit trail as CSV (Excel opens it: UTF-8 with its mark). */
    public function trailExport(Request $request, string $id): StreamedResponse|JsonResponse
    {
        if (($company = $this->company($id)) === null) {
            return $this->notFound();
        }
        $year = $this->yearOf($request, $company);
        $name = 'سجل التدقيق - '.$company->name_ar.' - '.$year.'.csv';

        return response()->streamDownload(function () use ($company, $year) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, ['التاريخ', 'المستخدم', 'الإجراء', 'العنصر', 'المعرف']);
            AuditLog::where('company_id', $company->id)->where('year', $year)->orderBy('id')->chunk(500, function ($rows) use ($out) {
                foreach ($rows as $l) {
                    $r = self::logRow($l);
                    fputcsv($out, [$r['at'], $r['user'], $r['action'], $r['target_type'], $r['target_id']]);
                }
            });
            fclose($out);
        }, str_replace(['/', chr(92), ':', '*', '?', '"', '<', '>', '|'], '-', $name), ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    private static function logRow(AuditLog $l): array
    {
        return ['id' => $l->id, 'at' => $l->created_at?->toDateTimeString(), 'user' => $l->user_name, 'action' => $l->action, 'target_type' => $l->target_type,
            'target_id' => $l->target_id];
    }

    /* ======================= helpers ======================= */

    private function partnerOnly(Company $company, User $user): void
    {
        if ($this->team->refusal($company, 'approved', $user) !== null) {
            abort(response()->json(['message' => __('planning.partner.not_partner')], 403));
        }
    }

    private function store(Request $request, Company $company, int $year, string $column, array $value, callable $view, int $status = 200): JsonResponse
    {
        $plan = AuditPlan::of($company, $year);
        $before = $plan->{$column};
        $plan->{$column} = $value === [] ? null : $value;
        $plan->updated_by = $request->user()->id;
        $plan->save();
        AuditLog::record($company, $year, 'update', $column, $plan->id, $before, $plan->{$column});
        app(Engagement::class)->forget($company, $year);

        return response()->json($view(), $status);
    }
}
