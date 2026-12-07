<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\ClientYear;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Portal\LettersController;
use App\Models\AuditLog;
use App\Models\AuditPlan;
use App\Models\Company;
use App\Services\Documents\EngagementFacts;
use App\Services\Documents\PlanningDocx;
use App\Services\Engagement\Engagement;
use App\Services\Engagement\PlanningPapers;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * The planning papers of a client's year over the API (2026-12-07): understanding the entity with the preliminary analytics
 * (ISA 315/520), the internal control evaluation and its management letter (ISA 315/265), the planning memo (ISA 300).
 * Each GET gives what the trial balance and the client's documents already say, with the texts suggested from them; each
 * PUT saves the paper as a whole (a field left out is cleared) and answers with the paper again.
 */
class PlanningController extends Controller
{
    use ClientYear;

    public function __construct(private readonly PlanningPapers $papers) {}

    public function understanding(Request $request, string $id): JsonResponse
    {
        if (($company = $this->company($id)) === null) {
            return $this->notFound();
        }
        $year = $this->yearOf($request, $company);

        return $this->locked($company, $year, 'understanding') ?? response()->json($this->papers->understanding($company, $year));
    }

    public function saveUnderstanding(Request $request, string $id): JsonResponse
    {
        if (($company = $this->company($id)) === null) {
            return $this->notFound();
        }
        $d = $request->validate(PlanningPapers::understandingRules());
        $year = (int) $d['year'];
        $current = $this->papers->understanding($company, $year);
        $keys = array_column($current['analytics']['rows'], 'key');
        $saved = [];
        foreach (PlanningPapers::UNDERSTANDING_FIELDS as $f) {
            $saved[$f] = trim((string) ($d[$f] ?? ''));
        }
        $saved['policies_assessment'] = $d['policies_assessment'] ?? null;
        $saved['policies_comment'] = trim((string) ($d['policies_comment'] ?? ''));
        $saved['analytics_conclusion'] = trim((string) ($d['analytics_conclusion'] ?? ''));
        // Only the lines of the statements are explained; what asked for an explanation is kept with it (the status reads it).
        $saved['explanations'] = array_filter(array_map(fn ($v) => trim((string) $v), array_intersect_key((array) ($d['explanations'] ?? []), array_flip($keys))), fn ($v) => $v !== '');
        $saved['significant'] = PlanningPapers::significantKeys($current['analytics']);

        return $this->store($request, $company, $year, 'understanding', array_filter($saved, fn ($v) => $v !== null && $v !== '' && $v !== []),
            fn () => $this->papers->understanding($company, $year));
    }

    public function controls(Request $request, string $id): JsonResponse
    {
        if (($company = $this->company($id)) === null) {
            return $this->notFound();
        }
        $year = $this->yearOf($request, $company);

        return $this->locked($company, $year, 'controls') ?? response()->json($this->papers->controls($company, $year));
    }

    public function saveControls(Request $request, string $id): JsonResponse
    {
        if (($company = $this->company($id)) === null) {
            return $this->notFound();
        }
        $d = $request->validate(PlanningPapers::controlsRules());
        $year = (int) $d['year'];
        $ids = array_filter(array_column((array) ($d['weaknesses'] ?? []), 'id'));
        if (count($ids) !== count(array_unique($ids))) {
            $this->refuse('weaknesses', __('report_messages.note_custom_duplicate'));
        }

        return $this->store($request, $company, $year, 'controls', PlanningPapers::cleanControls($d), fn () => $this->papers->controls($company, $year));
    }

    /** The management letter (ISA 265): the weaknesses marked for it, as Word. */
    public function letter(Request $request, string $id): Response|JsonResponse
    {
        if (($company = $this->company($id)) === null) {
            return $this->notFound();
        }
        $year = $this->yearOf($request, $company);

        return $this->word(app(PlanningDocx::class)->managementLetter(new EngagementFacts($company, $year), $this->papers->controls($company, $year)),
            __('planning.letter_name', [], 'ar').' - '.$company->name_ar.' - '.$year.'.docx');
    }

    public function memo(Request $request, string $id): JsonResponse
    {
        if (($company = $this->company($id)) === null) {
            return $this->notFound();
        }
        $year = $this->yearOf($request, $company);

        return $this->locked($company, $year, 'planning_memo') ?? response()->json($this->papers->memo($company, $year));
    }

    public function saveMemo(Request $request, string $id): JsonResponse
    {
        if (($company = $this->company($id)) === null) {
            return $this->notFound();
        }
        $d = $request->validate(PlanningPapers::memoRules());
        $year = (int) $d['year'];
        if (($locked = $this->locked($company, $year, 'planning_memo')) !== null) {
            return $locked;
        }

        return $this->store($request, $company, $year, 'memo', PlanningPapers::cleanMemo($d), fn () => $this->papers->memo($company, $year));
    }

    /** The planning memo as Word (a draft until the reviewer approves the step). */
    public function memoExport(Request $request, string $id): Response|JsonResponse
    {
        if (($company = $this->company($id)) === null) {
            return $this->notFound();
        }
        $year = $this->yearOf($request, $company);
        if (($locked = $this->locked($company, $year, 'planning_memo')) !== null) {
            return $locked;
        }
        $approved = app(Engagement::class)->step($company, $year, 'planning_memo')['status'] === 'approved';

        return $this->word(app(PlanningDocx::class)->planningMemo(new EngagementFacts($company, $year), $this->papers->memo($company, $year)),
            __('planning.memo_name', [], 'ar').' - '.$company->name_ar.' - '.$year.($approved ? '' : ' (مسودة)').'.docx');
    }

    private function store(Request $request, Company $company, int $year, string $column, array $value, callable $view): JsonResponse
    {
        $plan = AuditPlan::of($company, $year);
        $before = $plan->{$column};
        $plan->{$column} = $value === [] ? null : $value;
        $plan->updated_by = $request->user()->id;
        $plan->save();
        AuditLog::record($company, $year, 'update', $column, $plan->id, $before, $plan->{$column});
        app(Engagement::class)->forget($company, $year);

        return response()->json($view());
    }

    private function word(string $bytes, string $name): Response
    {
        return response($bytes, 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'Content-Disposition' => LettersController::disposition(str_replace(['/', chr(92), ':', '*', '?', '"', '<', '>', '|'], '-', $name))]);
    }
}
