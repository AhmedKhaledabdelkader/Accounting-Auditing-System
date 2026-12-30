<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\ClientYear;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Portal\EngagementController as Board;
use App\Models\AuditLog;
use App\Models\EngagementSignoff;
use App\Models\ReviewNote;
use App\Services\Engagement\Engagement;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * The engagement file over the API: GET /engagements/{client}/status?year= (and /clients/{client}/engagement): the steps
 * (phase, status, sign-offs, locked), the blockers (code, the message in Arabic and English, the link), the current phase and
 * the next step. Decided by the server (App\Services\Engagement\Engagement); a client screen only shows it. Also a step's
 * sign-offs (prepared, reviewed, approved, eqr) and the reviewer's notes on the steps (raised, answered, closed).
 */
class EngagementController extends Controller
{
    use ClientYear;

    public function status(Request $request, string $id, Engagement $engagement): JsonResponse
    {
        if (($company = $this->company($id)) === null) {
            return $this->notFound();
        }
        $request->validate(['year' => ['nullable', 'integer', 'between:2000,2100']]);

        return response()->json(Board::present($engagement->status($company, Engagement::year($request, $company)))
            + ['sign_chain' => \App\Services\Access\SignChain::chain($company)]);
    }

    /**
     * Every audit file's status at once (B8: the home page asked one per client). A file is a client's year with statements
     * (the latest report of each client and year), most recently changed first; or the files asked for (`files=id:year,…`).
     */
    public function index(Request $request, Engagement $engagement): JsonResponse
    {
        $request->validate(['files' => ['nullable', 'string', 'max:5000', 'regex:/^[0-9a-f-]{36}:\d{4}(,[0-9a-f-]{36}:\d{4})*$/i'],
            'limit' => ['nullable', 'integer', 'between:1,100'], 'mine' => ['nullable', 'boolean']]);
        $limit = (int) ($request->query('limit') ?? 50);
        // B3 «ملفاتي»: only the files whose team the user is on.
        $mine = $request->boolean('mine') ? array_flip(\App\Services\Access\Team::filesOf($request->user())) : null;

        if ($request->filled('files')) {
            $wanted = array_slice(array_unique(explode(',', strtolower((string) $request->query('files')))), 0, $limit);
            $pairs = array_map(fn ($f) => [explode(':', $f)[0], (int) explode(':', $f)[1]], $wanted);
        } else {
            $pairs = [];
            $reports = \App\Models\FinancialReport::whereNotNull('company_id')->orderByDesc('updated_at')->get(['company_id', 'period_end', 'updated_at']);
            foreach ($reports as $r) {
                if ($mine !== null && ! isset($mine[$r->company_id])) {
                    continue;
                }
                $key = $r->company_id.':'.$r->period_end->format('Y');
                $pairs[$key] ??= [$r->company_id, (int) $r->period_end->format('Y')];
                if (count($pairs) >= $limit) {
                    break;
                }
            }
            $pairs = array_values($pairs);
        }

        // The office's own clients only (the model's scope): another office's id is left out, as if it did not exist.
        $ids = array_unique(array_column($pairs, 0));
        $companies = \App\Models\Company::whereIn('id', $mine === null ? $ids : array_values(array_filter($ids, fn ($id) => isset($mine[$id]))))->get()->keyBy('id');
        $out = [];
        foreach ($pairs as [$id, $year]) {
            if (($company = $companies->get($id)) !== null && $year >= 2000 && $year <= 2100) {
                $out[] = Board::present($engagement->status($company, $year));
            }
        }

        return response()->json(['engagements' => $out]);
    }

    /** Signs a step off in a role (or takes it back with `off`): refused when the step isn't done, is blocked, or the same person signs twice. */
    /** Going on although the step isn't finished, with the written reason kept in the file's log. */
    public function continuePast(Request $request, string $id, string $step, Engagement $engagement): JsonResponse
    {
        if (($company = $this->company($id)) === null) {
            return $this->notFound();
        }
        if (! array_key_exists($step, Engagement::steps())) {
            return $this->notFound(__('api_engagement.not_found.step'));
        }
        $request->merge(['reason' => trim((string) $request->input('reason'))]);
        $data = $request->validate(['year' => ['required', 'integer', 'between:2000,2100'], 'reason' => ['required', 'string', 'min:5', 'max:1000']]);
        if (! $engagement->continuePast($company, (int) $data['year'], $step, $data['reason'])) {
            $this->refuse('step', __('engagement.nothing_waits'));
        }

        return response()->json(Board::present($engagement->status($company, (int) $data['year']))
            + ['sign_chain' => \App\Services\Access\SignChain::chain($company)]);
    }

    public function sign(Request $request, string $id, string $step, Engagement $engagement): JsonResponse
    {
        if (($company = $this->company($id)) === null) {
            return $this->notFound();
        }
        if (! array_key_exists($step, Engagement::steps())) {
            return $this->notFound(__('api_engagement.not_found.step'));
        }
        $data = $request->validate(['year' => ['required', 'integer', 'between:2000,2100'], 'role' => ['required', 'string', 'max:16', 'regex:/^(prepared|reviewed|approved|eqr|c:p\d{1,4})$/'],
            'off' => ['nullable', 'boolean'], 'reason' => ['nullable', 'string', 'max:1000']]);
        if (($error = $engagement->sign($company, (int) $data['year'], $step, $data['role'], $request->user(), (bool) ($data['off'] ?? false), $data['reason'] ?? null)) !== null) {
            $this->refuse('role', $engagement->signMessage($error));
        }

        return response()->json(Board::present($engagement->status($company, (int) $data['year']))
            + ['sign_chain' => \App\Services\Access\SignChain::chain($company)]);
    }

    /** The reviewer's notes of the year: all, or of one status or step. */
    public function notes(Request $request, string $id): JsonResponse
    {
        if (($company = $this->company($id)) === null) {
            return $this->notFound();
        }
        $data = $request->validate(['status' => ['nullable', Rule::in([ReviewNote::OPEN, ReviewNote::ANSWERED, ReviewNote::CLOSED])],
            'step' => ['nullable', Rule::in(array_keys(Engagement::steps()))]]);
        $year = $this->yearOf($request, $company);
        $notes = ReviewNote::where('company_id', $company->id)->where('year', $year)
            ->when($data['status'] ?? null, fn ($q, $s) => $q->where('status', $s))->when($data['step'] ?? null, fn ($q, $s) => $q->where('step_key', $s))
            ->orderBy('id')->get();

        return response()->json(['year' => $year, 'notes' => $notes->map(fn ($n) => self::note($n))->all()]);
    }

    /** A reviewer's note on a step. */
    public function addNote(Request $request, string $id, string $step): JsonResponse
    {
        if (($company = $this->company($id)) === null) {
            return $this->notFound();
        }
        if (! array_key_exists($step, Engagement::steps())) {
            return $this->notFound(__('api_engagement.not_found.step'));
        }
        $data = $request->validate(['year' => ['required', 'integer', 'between:2000,2100'], 'text' => ['required', 'string', 'max:3000']]);
        $note = ReviewNote::create(['office_id' => $company->office_id, 'company_id' => $company->id, 'year' => (int) $data['year'], 'step_key' => $step,
            'text' => trim($data['text']), 'raised_by' => $request->user()->id]);
        AuditLog::record($company, (int) $data['year'], 'raise', 'review_note', $note->id, null, ['step' => $step, 'text' => $note->text]);

        return response()->json(self::note($note->fresh()), 201);
    }

    /** answer (with a `response`), close (the one who raised it, or anyone when they are gone), reopen. */
    public function act(Request $request, string $id, int $note, string $action): JsonResponse
    {
        if (($company = $this->company($id)) === null) {
            return $this->notFound();
        }
        $n = ReviewNote::find($note);
        if ($n === null || $n->company_id !== $company->id) {
            return $this->notFound(__('api_engagement.not_found.note'));
        }
        $data = $request->validate(['response' => [$action === 'answer' ? 'required' : 'nullable', 'string', 'max:3000']]);
        $before = $n->only(['status', 'response']);
        if ($action === 'answer') {
            $n->fill(['response' => trim($data['response']), 'responded_by' => $request->user()->id, 'status' => ReviewNote::ANSWERED]);
        } elseif ($action === 'close') {
            if ($n->raised_by !== null && $n->raised_by !== $request->user()->id && $n->raiser !== null) {
                $this->refuse('note', __('engagement.notes.close_own'));
            }
            $n->fill(['status' => ReviewNote::CLOSED, 'closed_by' => $request->user()->id, 'closed_at' => now()]);
        } else {
            $n->fill(['status' => ReviewNote::OPEN, 'closed_by' => null, 'closed_at' => null]);
        }
        $n->save();
        AuditLog::record($company, $n->year, $action, 'review_note', $n->id, $before, $n->only(['status', 'response']));

        return response()->json(self::note($n));
    }

    public static function note(ReviewNote $n): array
    {
        return ['id' => $n->id, 'year' => $n->year, 'step_key' => $n->step_key, 'text' => $n->text, 'status' => $n->status, 'raised_by' => $n->raised_by,
            'raised_name' => $n->raiser?->name, 'response' => $n->response, 'responded_by' => $n->responded_by, 'closed_by' => $n->closed_by,
            'closed_at' => $n->closed_at?->toIso8601String(), 'created_at' => $n->created_at?->toIso8601String()];
    }
}
