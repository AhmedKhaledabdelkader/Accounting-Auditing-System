<?php

namespace App\Http\Controllers\Api\Concerns;

use App\Models\Company;
use App\Services\Engagement\Engagement;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * What the engagement file's API controllers share: the client (a UUID of the office's own clients, else a JSON 404), the
 * year asked for (validated; default the year of the client's period), a step's lock (423 with its blockers, as the pages
 * show them), and a refusal of the service as a validation error on a field.
 */
trait ClientYear
{
    protected function company(string $id): ?Company
    {
        return Str::isUuid($id) ? Company::find($id) : null;
    }

    protected function notFound(?string $message = null): JsonResponse
    {
        return response()->json(['message' => $message ?? __('api_engagement.not_found.company')], 404);
    }

    /** The year of the query or the body: validated when given, else the client's period's. */
    protected function yearOf(Request $request, Company $company, bool $required = false): int
    {
        $request->validate(['year' => [$required ? 'required' : 'nullable', 'integer', 'between:2000,2100']]);

        return Engagement::year($request, $company);
    }

    /** A step whose requirements aren't done (when locks are enforced): 423 with what it waits for; null when open. */
    protected function locked(Company $company, int $year, string $step): ?JsonResponse
    {
        $e = app(Engagement::class);
        if (! $e->locked($company, $year, $step)) {
            return null;
        }

        return response()->json(['message' => __('engagement.sign_errors.locked'), 'step_key' => $step,
            'blockers' => array_values(array_filter($e->blockersOf($company, $year, $step), fn ($b) => ! $b['soft'])),
            // Each step it waits on, with what that step still needs (2026-12-07).
            'waiting_on' => $e->waitingOn($company, $year, $step)], 423);
    }

    /** A refusal of the service (not the form's rules) as a validation error on $field. */
    protected function refuse(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }
}
