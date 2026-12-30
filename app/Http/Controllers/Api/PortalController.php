<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\ClientYear;
use App\Http\Controllers\Controller;
use App\Models\ClientArchive;
use App\Models\ClientFile;
use App\Models\ClientMessage;
use App\Models\Company;
use App\Models\DocumentRequest;
use App\Services\Engagement\FileClosure;
use App\Services\Portal\DocumentReviewer;
use App\Services\Portal\Workspace;
use App\Services\WorkingPapers\Papers;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

/**
 * The client's own side over the API (2026-12-25, the React portal): their company's checklist, uploads, «doesn't apply»,
 * the letters, one compressed file with everything, and the chat. The company is always the signed-in client's own; nothing
 * takes a company id. What is the office's only (the audit areas, what the AI stored) isn't sent.
 */
class PortalController extends Controller
{
    use ClientYear;

    public function __construct(private readonly Workspace $workspace) {}

    public function show(Request $request): JsonResponse
    {
        $company = $this->own($request);
        $years = Workspace::years($company);
        $data = $request->validate(['year' => ['nullable', 'integer', Rule::in($years)]]);
        $year = (int) ($data['year'] ?? $years[0]);
        $requests = DocumentRequest::where('company_id', $company->id)->where('year', $year)->with('files')->orderBy('position')->orderBy('id')->get();

        return response()->json([
            'company' => ['id' => $company->id, 'name_ar' => $company->name_ar],
            'office' => ['name' => $request->user()->office?->name()],
            'years' => $years, 'year' => $year, 'period' => Workspace::periodText($company, $year),
            'closed' => FileClosure::closed($company->id, $year),
            'progress' => Workspace::progress($requests),
            'inbox' => $requests->whereIn('status', DocumentRequest::OPEN)->count(),
            'unread' => (object) $this->workspace->unread($company->id, true),
            'limits' => [
                'extensions' => array_values(config('portal.extensions')), 'max_file_kb' => (int) config('portal.max_file_kb'), 'max_files' => 20,
                'archive_extensions' => array_values(config('portal.archive_extensions')), 'max_archive_kb' => (int) config('portal.max_archive_kb'),
            ],
            'requests' => $requests->map(fn ($r) => self::present($r))->values()->all(),
            'archives' => ClientArchive::where('company_id', $company->id)->orderByDesc('id')->limit(6)->get()->map(fn ($a) => ClientsController::archive($a))->all(),
        ]);
    }

    public function upload(Request $request, int $id): JsonResponse
    {
        if (($doc = $this->ownRequest($request, $id)) === null) {
            return $this->notFound(__('api_engagement.not_found.request'));
        }
        if ($closed = $this->closed($doc)) {
            return $closed;
        }
        $request->validate(['files' => ['required', 'array', 'min:1', 'max:20'], 'files.*' => Workspace::uploadRules()]);
        // As the page has it: nothing is sent to a document already accepted, or said not to apply (taken back first).
        if (! self::takesFiles($doc)) {
            $this->refuse('files', __('portal.not_open'));
        }
        $n = $this->workspace->upload($doc, array_values($request->file('files')), $request->user());

        return response()->json(['uploaded' => $n, 'request' => self::present($doc->fresh('files'))], 201);
    }

    /** «This doesn't apply to us» on a request, or taking it back. */
    public function declare(Request $request, int $id): JsonResponse
    {
        if (($doc = $this->ownRequest($request, $id)) === null) {
            return $this->notFound(__('api_engagement.not_found.request'));
        }
        if ($closed = $this->closed($doc)) {
            return $closed;
        }
        $data = $request->validate(['not_applicable' => ['required', 'boolean']]);
        if (! $this->workspace->declare($doc, (bool) $data['not_applicable'], $request->user())) {
            $this->refuse('not_applicable', __('portal.already_accepted'));
        }

        return response()->json(['request' => self::present($doc->fresh('files'))]);
    }

    /** The letter the request carries (Word), filled with the company's details: to sign, stamp and upload back. */
    public function letter(Request $request, int $id): Response
    {
        $doc = $this->ownRequest($request, $id);
        if ($doc === null || ! self::hasLetter($doc)) {
            return $this->notFound(__('api_engagement.not_found.request'));
        }

        return app(\App\Http\Controllers\Portal\LettersController::class)->portalLetter($request, $doc);
    }

    public function download(Request $request, int $id): Response
    {
        $file = $this->ownFile($request, $id);
        if ($file === null || ! Storage::disk('local')->exists($file->path)) {
            return $this->notFound(__('api_engagement.not_found.file'));
        }

        return Storage::disk('local')->download($file->path, $file->original_name);
    }

    /** A file the client sent themselves, while its request isn't accepted. */
    public function destroyFile(Request $request, int $id): JsonResponse
    {
        if (($file = $this->ownFile($request, $id)) === null) {
            return $this->notFound(__('api_engagement.not_found.file'));
        }
        $doc = $file->documentRequest;
        if ($doc && ($closed = $this->closed($doc))) {
            return $closed;
        }
        if (! $file->from_client || $doc?->status === DocumentRequest::ACCEPTED) {
            return response()->json(['message' => __('portal.file_not_yours')], 403);
        }
        $this->workspace->deleteFile($file);

        return response()->json(['request' => $doc ? self::present($doc->fresh('files')) : null]);
    }

    /** Everything in one compressed file: kept and queued; each file inside goes to the request it answers (ArchiveSorter). */
    public function archive(Request $request): JsonResponse
    {
        $company = $this->own($request);
        $data = $request->validate(['archive' => Workspace::archiveRules(), 'year' => ['required', 'integer', Rule::in(Workspace::years($company))]]);
        $doc = DocumentRequest::where('company_id', $company->id)->where('year', $data['year'])->first();
        if ($doc === null) {
            $this->refuse('year', __('portal.archive.no_requests'));
        }
        if ($closed = $this->closed($doc)) {
            return $closed;
        }
        $archive = $this->workspace->receiveArchive($company, $request->file('archive'), (int) $data['year'], $request->user());

        return response()->json(['message' => __('portal.archive.queued'), 'archive' => ClientsController::archive($archive->fresh())], 202);
    }

    /** The general chat with the office, or a request's own thread (`request`), after a message id. */
    public function messages(Request $request): JsonResponse
    {
        $company = $this->own($request);
        $data = $request->validate(['request' => ['nullable', 'integer'], 'after' => ['nullable', 'integer', 'min:0']]);
        $thread = isset($data['request']) ? (int) $data['request'] : null;
        if ($thread !== null && $this->ownRequest($request, $thread) === null) {
            return $this->notFound(__('api_engagement.not_found.request'));
        }

        return response()->json([
            'messages' => $this->workspace->thread($company, $thread, (int) ($data['after'] ?? 0), true),
            'unread' => (object) $this->workspace->unread($company->id, true),
        ]);
    }

    public function send(Request $request): JsonResponse
    {
        $company = $this->own($request);
        $data = $request->validate(['body' => ['required', 'string', 'max:4000'], 'request' => ['nullable', 'integer']]);
        $doc = isset($data['request']) ? $this->ownRequest($request, (int) $data['request']) : null;
        if (isset($data['request']) && $doc === null) {
            return $this->notFound(__('api_engagement.not_found.request'));
        }
        $message = $this->workspace->say($doc, $request->user(), true, ClientMessage::TEXT, trim($data['body']), $company->id);

        return response()->json(['id' => $message->id], 201);
    }

    /** The signed-in client's company; anyone else has no portal. */
    private function own(Request $request): Company
    {
        $user = $request->user();
        $company = $user->isClient() ? $user->company : null;
        if ($company === null) {
            throw new \Illuminate\Http\Exceptions\HttpResponseException(response()->json(['message' => __('portal.clients_only')], 403));
        }

        return $company;
    }

    private function ownRequest(Request $request, int $id): ?DocumentRequest
    {
        return DocumentRequest::where('company_id', $this->own($request)->id)->find($id);
    }

    private function ownFile(Request $request, int $id): ?ClientFile
    {
        return ClientFile::where('company_id', $this->own($request)->id)->find($id);
    }

    /** The year's file was closed (ISA 230): the client reads it and sends nothing more to it. */
    private function closed(DocumentRequest $doc): ?JsonResponse
    {
        return FileClosure::closed($doc->company_id, (int) $doc->year)
            ? response()->json(['message' => __('portal.year_closed', ['year' => $doc->year]), 'code' => 'FILE_CLOSED', 'year' => (int) $doc->year], 423) : null;
    }

    private static function hasLetter(DocumentRequest $r): bool
    {
        return $r->letter !== null && config("letters.letters.{$r->letter}") !== null;
    }

    private static function takesFiles(DocumentRequest $r): bool
    {
        return ! in_array($r->status, [DocumentRequest::ACCEPTED, DocumentRequest::NOT_APPLICABLE], true);
    }

    private static function present(DocumentRequest $r): array
    {
        return [
            'id' => $r->id, 'number' => $r->number, 'section' => $r->section, 'title' => $r->title, 'format' => $r->format,
            'optional' => (bool) $r->optional, 'status' => $r->status, 'note' => $r->note, 'instructions' => $r->instructions,
            'can_upload' => self::takesFiles($r), 'can_declare' => $r->status !== DocumentRequest::ACCEPTED,
            'letter_url' => self::hasLetter($r) ? route('api.portal.requests.letter', $r->id, false) : null,
            'paper_reading' => $r->analysis ? Papers::summary($r->analysis) : null,
            'files' => $r->files->map(fn (ClientFile $f) => [
                'id' => $f->id, 'name' => $f->original_name, 'size' => (int) $f->size, 'from_client' => (bool) $f->from_client,
                'uploaded_at' => $f->created_at?->toIso8601String(), 'review' => self::review($f->review),
                'can_delete' => $f->from_client && $r->status !== DocumentRequest::ACCEPTED,
                'download_url' => route('api.portal.files.download', $f->id, false),
            ])->values()->all(),
        ];
    }

    /** What the AI reviewer said of a file, in words: its verdict, what the document is, and what to fix. */
    private static function review(?array $review): ?array
    {
        if (! $review) {
            return null;
        }
        $status = $review['status'] ?? 'unavailable';
        $read = $review['read'] ?? [];

        return [
            'status' => $status, 'status_text' => __("portal.ai.status.{$status}"), 'superseded' => isset($review['superseded']),
            'document' => implode(' — ', array_filter([$read['document_type'] ?? '', $read['summary'] ?? ''])) ?: null,
            'issues' => array_values(array_map(fn ($i) => DocumentReviewer::issueText($i), $review['issues'] ?? [])),
        ];
    }
}
