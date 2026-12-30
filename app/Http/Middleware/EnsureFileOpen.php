<?php

namespace App\Http\Middleware;

use App\Models\Company;
use App\Models\FinancialReport;
use App\Services\Engagement\Engagement;
use App\Services\Engagement\FileClosure;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * A closed client's year is read only (ISA 230.15, 2026-12-08): every change to its papers over the API is refused (423,
 * code FILE_CLOSED) — the year's work (`clients/{id}/<paper>`, the year of the body or the query, else the client's) and its
 * statements (`financial-reports/{id}/…`, the report's year). What isn't the year's work stays open: the client's details,
 * team, messages and follow-up, its files, and the closure's own amendments.
 */
class EnsureFileOpen
{
    /** The client's papers of a year (the first segment after clients/{id}/). */
    private const YEAR_PAPERS = ['adjustments', 'completion', 'controls', 'engagement', 'findings', 'materiality', 'misstatements', 'planning-memo',
        'prepared-papers', 'procedures', 'release', 'requests', 'review-notes', 'risks', 'sampling', 'understanding', 'acceptance-review', 'journals', 'partner-review'];

    public function handle(Request $request, Closure $next): Response
    {
        if ($request->isMethodSafe()) {
            return $next($request);
        }
        $segments = $request->segments();   // api, v1, clients|financial-reports, {id}, …
        $base = array_search('v1', $segments, true);
        if ($base === false || ! isset($segments[$base + 2])) {
            return $next($request);
        }
        [$kind, $id, $paper] = [$segments[$base + 1], $segments[$base + 2], $segments[$base + 3] ?? null];

        $companyId = $year = null;
        if ($kind === 'clients' && in_array($paper, self::YEAR_PAPERS, true) && Str::isUuid($id) && ($company = Company::find($id)) !== null) {
            [$companyId, $year] = [$company->id, Engagement::year($request, $company)];
        } elseif ($kind === 'financial-reports' && $paper !== null && ($report = FinancialReport::find($id)) !== null && $report->period_end) {
            [$companyId, $year] = [$report->company_id, (int) $report->period_end->format('Y')];
        }
        // The archive's own sign-off is the review of the closed file, so it is made after the closure (2026-12-21).
        $archiveSign = $kind === 'clients' && implode('/', array_slice($segments, $base + 3)) === 'engagement/steps/archive/sign';
        if ($companyId !== null && $year !== null && ! $archiveSign && FileClosure::closed($companyId, $year)) {
            $closure = \App\Models\AuditPlan::withoutGlobalScopes()->where('company_id', $companyId)->where('year', $year)->value('closure');
            $closure = is_string($closure) ? json_decode($closure, true) : (array) $closure;

            return response()->json(['message' => __('planning.closure.locked', ['date' => substr((string) ($closure['closed_at'] ?? ''), 0, 10)]),
                'code' => 'FILE_CLOSED', 'year' => $year], 423);
        }

        return $next($request);
    }
}
