<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\ClientYear;
use App\Http\Controllers\Controller;
use App\Models\ClientFile;
use App\Models\Company;
use App\Models\DocumentRequest;
use App\Services\Portal\ArchiveSorter;
use App\Services\Portal\Workspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * What the office asks a client for, over the API (BK-12: the pages had it, the API didn't): a year's requests with their
 * files and progress, the audit checklist added for a year, a request of the office's own, a review (accept, send back with
 * what to change, not applicable, reopen), files uploaded to a request, downloaded and deleted. The same service and rules
 * as the pages (Workspace), so a client's chat and the AI's review follow the same way.
 */
class RequestsController extends Controller
{
    use ClientYear;

    public function __construct(private readonly Workspace $workspace) {}

    public function index(Request $request, string $id): JsonResponse
    {
        if (($company = $this->company($id)) === null) {
            return $this->notFound();
        }
        $year = $this->yearOf($request, $company);

        return response()->json($this->state($company, $year));
    }

    /** The audit checklist for a year: the lines not yet asked for are added; those asked for stay as they are. */
    public function checklist(Request $request, string $id): JsonResponse
    {
        if (($company = $this->company($id)) === null) {
            return $this->notFound();
        }
        $year = $this->yearOf($request, $company, true);
        $added = $this->workspace->applyChecklist($company, $year, $request->user());

        return response()->json(['added' => $added, 'message' => trans_choice('portal.checklist_applied', $added, ['count' => $added])] + $this->state($company, $year));
    }

    public function store(Request $request, string $id): JsonResponse
    {
        if (($company = $this->company($id)) === null) {
            return $this->notFound();
        }
        $data = $request->validate([
            'year' => ['required', 'integer', 'between:2000,2100'], 'section' => ['required', 'string', 'max:255'], 'title' => ['required', 'string', 'max:500'],
            'format' => ['nullable', Rule::in(['excel', 'pdf'])], 'optional' => ['nullable', 'boolean'],
            // The papers and recalculations it is for («recalc.eosb», «paper.loans»); none: found by the words of its title.
            'papers' => ['nullable', 'array', 'max:'.count((array) config('paper_sources.sources'))], 'papers.*' => ['string', 'distinct', Rule::in(array_keys((array) config('paper_sources.sources')))],
        ]);
        $made = $this->workspace->addRequest($company, (int) $data['year'], $data['section'], $data['title'], $data['format'] ?? null, $request->boolean('optional'), $request->user(), $data['papers'] ?? []);

        return response()->json(self::present($made->fresh('files')), 201);
    }

    /** Accept, send back (a note is then required: the client is told it in the chat), not applicable, or reopen. */
    public function review(Request $request, string $id, string $requestId): JsonResponse
    {
        if (($company = $this->company($id)) === null) {
            return $this->notFound();
        }
        if (($doc = $this->own($company, $requestId)) === null) {
            return $this->notFound(__('api_engagement.not_found.request'));
        }
        $data = $request->validate(['status' => ['required', Rule::in(array_diff(DocumentRequest::STATUSES, [DocumentRequest::UPLOADED]))], 'note' => ['nullable', 'string', 'max:2000']],
            ['status.in' => __('portal.review.bad_status')]);
        $note = isset($data['note']) ? trim($data['note']) : null;
        if ($data['status'] === DocumentRequest::RETURNED && ($note ?? '') === '') {
            $this->refuse('note', __('portal.review.note_required'));
        }
        $this->workspace->review($doc, $data['status'], $note, $request->user());

        return response()->json(self::present($doc->fresh('files')));
    }

    /** Links a request to the papers and recalculations its files serve (`papers`; empty: found by its title again). */
    public function papers(Request $request, string $id, string $requestId): JsonResponse
    {
        if (($company = $this->company($id)) === null) {
            return $this->notFound();
        }
        if (($doc = $this->own($company, $requestId)) === null) {
            return $this->notFound(__('api_engagement.not_found.request'));
        }
        $data = $request->validate(['papers' => ['present', 'array', 'max:'.count((array) config('paper_sources.sources'))], 'papers.*' => ['string', 'distinct', Rule::in(array_keys((array) config('paper_sources.sources')))]]);
        $doc->update(['papers' => $data['papers'] === [] ? null : array_values($data['papers'])]);

        return response()->json(self::present($doc->fresh('files')));
    }

    public function destroy(string $id, string $requestId): JsonResponse
    {
        if (($company = $this->company($id)) === null) {
            return $this->notFound();
        }
        if (($doc = $this->own($company, $requestId)) === null) {
            return $this->notFound(__('api_engagement.not_found.request'));
        }
        foreach ($doc->files as $file) {
            $this->workspace->deleteFile($file);
        }
        $doc->delete();

        return response()->json(['message' => __('portal.request_deleted')]);
    }

    /** Files to a request (multipart `files[]`, up to 20): checked by their names and their bytes (BK-28). */
    public function upload(Request $request, string $id, string $requestId): JsonResponse
    {
        if (($company = $this->company($id)) === null) {
            return $this->notFound();
        }
        if (($doc = $this->own($company, $requestId)) === null) {
            return $this->notFound(__('api_engagement.not_found.request'));
        }
        $request->validate(['files' => ['required', 'array', 'min:1', 'max:20'], 'files.*' => Workspace::uploadRules()]);
        $count = $this->workspace->upload($doc, $request->file('files'), $request->user());

        return response()->json(['uploaded' => $count, 'message' => trans_choice('portal.uploaded', $count, ['count' => $count]), 'request' => self::present($doc->fresh('files'))], 201);
    }

    /** Moves one of the client's files to this request (an archive's unsorted files, or a file on the wrong request). */
    public function moveFile(Request $request, string $id, string $requestId, string $fileId): JsonResponse
    {
        if (($company = $this->company($id)) === null) {
            return $this->notFound();
        }
        if (($to = $this->own($company, $requestId)) === null) {
            return $this->notFound(__('api_engagement.not_found.request'));
        }
        $file = ctype_digit($fileId) ? ClientFile::where('company_id', $company->id)->find((int) $fileId) : null;
        if ($file === null) {
            return $this->notFound(__('api_engagement.not_found.file'));
        }
        $from = $file->documentRequest;
        if ($to->paper === ArchiveSorter::UNSORTED || ($from !== null && $from->year !== $to->year)) {
            $this->refuse('request', __('portal.review.bad_target'));
        }
        if ($from?->id !== $to->id) {
            $this->workspace->moveFile($file, $to, $request->user());
        }

        return response()->json(['message' => __('portal.file_moved', ['file' => $file->original_name, 'request' => $to->title]),
            'request' => self::present($to->fresh('files')), 'from' => $from ? self::present($from->fresh('files')) : null]);
    }

    public function download(string $id, string $fileId): StreamedResponse|JsonResponse
    {
        if (($company = $this->company($id)) === null) {
            return $this->notFound();
        }
        $file = ctype_digit($fileId) ? ClientFile::where('company_id', $company->id)->find((int) $fileId) : null;
        if ($file === null || ! Storage::disk('local')->exists($file->path)) {
            return $this->notFound(__('api_engagement.not_found.file'));
        }

        return Storage::disk('local')->download($file->path, $file->original_name);
    }

    public function destroyFile(string $id, string $fileId): JsonResponse
    {
        if (($company = $this->company($id)) === null) {
            return $this->notFound();
        }
        $file = ctype_digit($fileId) ? ClientFile::where('company_id', $company->id)->find((int) $fileId) : null;
        if ($file === null) {
            return $this->notFound(__('api_engagement.not_found.file'));
        }
        $request = $file->documentRequest;
        $this->workspace->deleteFile($file);

        return response()->json(['message' => __('portal.file_deleted'), 'request' => $request ? self::present($request->fresh('files')) : null]);
    }

    private function own(Company $company, string $requestId): ?DocumentRequest
    {
        return ctype_digit($requestId) ? DocumentRequest::where('company_id', $company->id)->find((int) $requestId) : null;
    }

    /** A year's requests in the checklist's order, with how far they are done and the years the client has requests for. */
    private function state(Company $company, int $year): array
    {
        $requests = DocumentRequest::where('company_id', $company->id)->where('year', $year)->with('files')->orderBy('position')->orderBy('id')->get();
        $period = Workspace::periodOf($company, $year);

        return ['year' => $year, 'years' => array_values(array_map('intval', Workspace::years($company))),
            'period' => ['start' => $period['start']->format('Y-m-d'), 'end' => $period['end']->format('Y-m-d'), 'text' => Workspace::periodText($company, $year)],
            'progress' => Workspace::progress($requests), 'requests' => $requests->map(fn ($r) => self::present($r))->values()->all()];
    }

    public static function present(DocumentRequest $r): array
    {
        $id = $r->company_id;

        return [
            'id' => $r->id, 'year' => $r->year, 'number' => $r->number, 'section' => $r->section, 'title' => $r->title, 'format' => $r->format,
            'optional' => (bool) $r->optional, 'status' => $r->status, 'status_text' => __("portal.status.{$r->status}"), 'note' => $r->note,
            'instructions' => $r->instructions, 'position' => $r->position,
            'period_start' => $r->period_start?->format('Y-m-d'), 'period_end' => $r->period_end?->format('Y-m-d'),
            'papers' => \App\Services\WorkingPapers\RequestPapers::of($r), 'has_paper' => $r->paper !== null, 'letter_url' => $r->letter ? route('api.clients.requests.letter', [$id, $r->id], false) : null,
            'files' => $r->files->map(fn (ClientFile $f) => [
                'id' => $f->id, 'name' => $f->original_name, 'size' => (int) $f->size, 'from_client' => (bool) $f->from_client,
                'uploaded_at' => $f->created_at?->toIso8601String(), 'review' => $f->review,
                'download_url' => route('api.clients.files.download', [$id, $f->id], false),
            ])->values()->all(),
            'unsorted' => $r->paper === ArchiveSorter::UNSORTED, 'decisions' => self::decisions($r),
            'updated_at' => $r->updated_at?->toIso8601String(),
        ];
    }

    /**
     * What the accountant can decide on the request, and what to tell them first (2026-12-30: «قبول» was missing without a
     * word): `reason` why a decision isn't offered, `warning` what to confirm before it.
     */
    private static function decisions(DocumentRequest $r): array
    {
        $files = $r->files->count();
        $unread = config('portal.ai_review') === 'off' ? 0 : $r->files->filter(fn (ClientFile $f) => $f->from_client && empty($f->review))->count();
        $accept = match (true) {
            $r->paper === ArchiveSorter::UNSORTED => 'unsorted',
            $r->status === DocumentRequest::ACCEPTED => 'accepted',
            default => null,
        };

        return [
            'accept' => ['allowed' => $accept === null, 'reason' => $accept === null ? null : __("portal.review.why.{$accept}"),
                'warning' => match (true) {
                    $accept !== null => null,
                    $files === 0 => __('portal.review.warn.no_files'),
                    $unread > 0 => __('portal.review.warn.unread', ['count' => $unread]),
                    default => null,
                }],
            'not_applicable' => ['allowed' => $accept !== 'unsorted' && $r->status !== DocumentRequest::NOT_APPLICABLE,
                'warning' => $files > 0 && $r->status !== DocumentRequest::NOT_APPLICABLE ? __('portal.review.warn.na_files', ['count' => $files]) : null],
        ];
    }
}
