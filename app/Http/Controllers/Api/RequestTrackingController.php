<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\ClientYear;
use App\Http\Controllers\Controller;
use App\Models\DocumentRequest;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 2026-12-28 (طلبات المستندات من العميل): what the office needs to follow the documents asked of a client for a year.
 * For each request: when it was asked, when the client first uploaded, its last activity, how many days it has been
 * waiting on the client, the date it is due by (set here) and whether it is late, and its history (the request's own
 * events from the chat: uploaded, sent back, accepted, not applicable, reopened). With the year's totals and the last
 * follow-up email (the reminders themselves stay with FollowUp). Reads only; the one write is the due date.
 */
class RequestTrackingController extends Controller
{
    use ClientYear;

    public function show(Request $request, string $id): JsonResponse
    {
        if (($company = $this->company($id)) === null) {
            return $this->notFound();
        }
        $year = $this->yearOf($request, $company);
        $today = CarbonImmutable::today();
        $requests = DocumentRequest::where('company_id', $company->id)->where('year', $year)->with('files')->get();
        $ids = $requests->pluck('id')->all();
        $due = $ids ? DB::table('request_due_dates')->whereIn('document_request_id', $ids)->pluck('due_date', 'document_request_id') : collect();
        $events = $ids
            ? DB::table('client_messages')->whereIn('document_request_id', $ids)->orderBy('id')
                ->get(['document_request_id', 'from_client', 'kind', 'body', 'created_at', 'user_id'])->groupBy('document_request_id')
            : collect();
        $names = DB::table('users')->whereIn('id', $events->flatten()->pluck('user_id')->filter()->unique()->all())->pluck('name', 'id');

        $items = [];
        $summary = ['open' => 0, 'to_review' => 0, 'overdue' => 0, 'due_soon' => 0, 'oldest_days' => 0, 'no_due_date' => 0];
        foreach ($requests as $r) {
            $open = in_array($r->status, DocumentRequest::OPEN, true);
            $list = $events[$r->id] ?? collect();
            $asked = CarbonImmutable::parse($r->created_at);
            // Waiting since it was asked, or since it was last sent back to the client.
            $since = $asked;
            if ($r->status === DocumentRequest::RETURNED) {
                $back = $list->where('from_client', false)->where('kind', 'event')->last();
                $since = $back ? CarbonImmutable::parse($back->created_at) : CarbonImmutable::parse($r->updated_at);
            }
            $clientFiles = $r->files->where('from_client', true);
            $dueDate = isset($due[$r->id]) ? CarbonImmutable::parse($due[$r->id]) : null;
            $days = $open ? (int) $since->startOfDay()->diffInDays($today) : null;
            $late = $open && $dueDate !== null && $dueDate->lt($today);
            $soon = $open && $dueDate !== null && ! $late && $dueDate->lte($today->addDays(3));
            if ($open) {
                $summary['open']++;
                $summary['oldest_days'] = max($summary['oldest_days'], (int) $days);
                if ($dueDate === null && ! $r->optional) {
                    $summary['no_due_date']++;
                }
            }
            if ($r->status === DocumentRequest::UPLOADED) {
                $summary['to_review']++;
            }
            $summary['overdue'] += $late ? 1 : 0;
            $summary['due_soon'] += $soon ? 1 : 0;
            $last = collect([$r->updated_at, $list->last()?->created_at, $r->files->max('created_at')])->filter()->map(fn ($d) => CarbonImmutable::parse($d))->max();
            $items[(string) $r->id] = [
                'asked_at' => $asked->toIso8601String(),
                'first_upload_at' => $clientFiles->min('created_at') ? CarbonImmutable::parse($clientFiles->min('created_at'))->toIso8601String() : null,
                'last_activity_at' => $last?->toIso8601String(),
                'due_date' => $dueDate?->format('Y-m-d'),
                'days_waiting' => $days,
                'overdue' => $late,
                'due_soon' => $soon,
                'days_late' => $late ? (int) $dueDate->diffInDays($today) : 0,
                'events' => $list->take(-30)->map(fn ($m) => [
                    'at' => CarbonImmutable::parse($m->created_at)->toIso8601String(),
                    'from_client' => (bool) $m->from_client,
                    'kind' => $m->kind,
                    'text' => mb_substr((string) $m->body, 0, 300),
                    'by' => $m->user_id ? ($names[$m->user_id] ?? null) : null,
                ])->values()->all(),
            ];
        }

        return response()->json(['year' => $year, 'today' => $today->format('Y-m-d'), 'summary' => $summary, 'items' => (object) $items, 'follow_up' => $this->followUp($company->id, $year)]);
    }

    /** The due date of some requests (null clears it). Only the client's own requests of that year. */
    public function due(Request $request, string $id): JsonResponse
    {
        if (($company = $this->company($id)) === null) {
            return $this->notFound();
        }
        $data = $request->validate([
            'year' => ['required', 'integer', 'between:2000,2100'],
            'ids' => ['required', 'array', 'min:1', 'max:500'],
            'ids.*' => ['integer'],
            'due_date' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:2000-01-01', 'before:2101-01-01'],
        ]);
        $ids = DocumentRequest::where('company_id', $company->id)->where('year', (int) $data['year'])->whereIn('id', $data['ids'])->pluck('id')->all();
        if ($ids === []) {
            $this->refuse('ids', __('api_engagement.not_found.request'));
        }
        if (($data['due_date'] ?? null) === null) {
            DB::table('request_due_dates')->whereIn('document_request_id', $ids)->delete();
        } else {
            foreach ($ids as $rid) {
                DB::table('request_due_dates')->updateOrInsert(['document_request_id' => $rid], [
                    'company_id' => $company->id, 'office_id' => $request->user()->office_id, 'due_date' => $data['due_date'],
                    'set_name' => $request->user()->name, 'updated_at' => now(), 'created_at' => now(),
                ]);
            }
        }
        // Rows of requests that were deleted since go with them.
        DB::table('request_due_dates')->where('company_id', $company->id)->whereNotIn('document_request_id', DocumentRequest::where('company_id', $company->id)->select('id'))->delete();

        return $this->show($request->merge(['year' => (int) $data['year']]), $id);
    }

    /** The last follow-up email of the year and its reminders (FollowUp sends them; this only reads). */
    private function followUp(string $companyId, int $year): ?array
    {
        if (! Schema::hasTable('client_emails')) {
            return null;
        }
        $last = DB::table('client_emails')->where('company_id', $companyId)->where('year', $year)->where('direction', 'out')->orderByDesc('id')->first();

        return [
            'last_sent_at' => $last && $last->last_sent_at ? CarbonImmutable::parse($last->last_sent_at)->toIso8601String() : null,
            'emails' => DB::table('client_emails')->where('company_id', $companyId)->where('year', $year)->where('direction', 'out')->count(),
            'replies' => DB::table('client_emails')->where('company_id', $companyId)->where('year', $year)->where('direction', 'in')->count(),
            'auto_remind' => (bool) config('portal.mail.auto_remind'),
            'remind_after_days' => (int) config('portal.mail.remind_after_days'),
            'max_reminders' => (int) config('portal.mail.max_reminders'),
        ];
    }
}
