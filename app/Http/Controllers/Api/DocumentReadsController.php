<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\ClientYear;
use App\Http\Controllers\Controller;
use App\Models\ClientFile;
use App\Models\DocumentRequest;
use App\Services\Audit\DocumentReading;
use App\Services\Portal\DocumentReviewer;
use App\Support\Llm\ProviderException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * 2026-12-28 (قراءة المستندات بالذكاء الاصطناعي): every document of a client year with what the AI read on it, in one place:
 * what it is, the company and registration number, the period, its dates, the signature, its key totals, the balances it
 * states against the trial balance, and the problems found. A document not read yet (the office's own, or before the AI
 * review was on) can be read on demand. Reading never accepts or sends back a request.
 */
class DocumentReadsController extends Controller
{
    use ClientYear;

    public function index(Request $request, string $id): JsonResponse
    {
        if (($company = $this->company($id)) === null) {
            return $this->notFound();
        }
        $year = $this->yearOf($request, $company);
        $requests = DocumentRequest::where('company_id', $company->id)->where('year', $year)->with('files')->orderBy('position')->orderBy('id')->get();
        $items = [];
        foreach ($requests as $r) {
            foreach ($r->files as $f) {
                $items[] = self::present($f, $r);
            }
        }
        $summary = ['files' => count($items), 'read' => 0, 'ok' => 0, 'issues' => 0, 'unread' => 0, 'tb_differs' => 0, 'tb_matched' => 0];
        foreach ($items as $i) {
            if ($i['review'] === null || in_array($i['review']['status'], ['unavailable', 'unsupported'], true)) {
                $i['readable'] && $summary['unread']++;
                continue;
            }
            $summary['read']++;
            $i['review']['status'] === 'ok' ? $summary['ok']++ : $summary['issues']++;
            foreach ($i['review']['tb'] as $t) {
                $t['status'] === 'differs' && $summary['tb_differs']++;
                $t['status'] === 'matched' && $summary['tb_matched']++;
            }
        }

        return response()->json(['year' => $year, 'ai_review' => (string) config('portal.ai_review'), 'summary' => $summary, 'items' => $items]);
    }

    /** Reads one document now (the AI budget of the office). */
    public function read(Request $request, string $id, string $fileId, DocumentReading $reading): JsonResponse
    {
        if (($company = $this->company($id)) === null) {
            return $this->notFound();
        }
        $file = ctype_digit($fileId) ? ClientFile::where('company_id', $company->id)->find((int) $fileId) : null;
        if ($file === null || $file->documentRequest === null) {
            return $this->notFound(__('api_engagement.not_found.file'));
        }
        if (! DocumentReading::readable($file)) {
            $this->refuse('file', __('portal.ai.issue.unsupported'));
        }
        try {
            $reading->read($file, (string) $request->user()->name);
        } catch (ProviderException $e) {
            return response()->json(['message' => $e->getMessage()], 502);
        } catch (\DomainException $e) {
            $this->refuse('file', $e->getMessage());
        } catch (\RuntimeException $e) {
            return response()->json(['message' => __('portal.ai.unavailable', ['file' => $file->original_name])], 502);
        }
        $file = $file->fresh();

        return response()->json(self::present($file, $file->documentRequest));
    }

    public static function present(ClientFile $f, DocumentRequest $r): array
    {
        $v = is_array($f->review) ? $f->review : null;
        $read = $v['read'] ?? null;

        return [
            'id' => $f->id, 'name' => $f->original_name, 'size' => (int) $f->size, 'from_client' => (bool) $f->from_client,
            'uploaded_at' => $f->created_at?->toIso8601String(), 'readable' => DocumentReading::readable($f),
            'download_url' => route('api.clients.files.download', [$r->company_id, $f->id], false),
            'request' => ['id' => $r->id, 'number' => $r->number, 'title' => $r->title, 'section' => $r->section, 'status' => $r->status],
            'review' => $v === null ? null : [
                'status' => (string) ($v['status'] ?? ''),
                'issues' => array_values(array_map(fn ($i) => DocumentReviewer::issueText($i), $v['issues'] ?? [])),
                'at' => $v['at'] ?? null, 'read_by' => $v['read_by'] ?? null, 'office_read' => (bool) ($v['office_read'] ?? false),
                'target' => $v['target'] ?? null, 'moved_from' => $v['moved_from'] ?? null,
                'read' => $read === null ? null : [
                    'document_type' => $read['document_type'] ?? '', 'summary' => $read['summary'] ?? '',
                    'company_name' => $read['company_name'] ?? null, 'registration_number' => $read['registration_number'] ?? null,
                    'period_year' => $read['period_year'] ?? null, 'document_date' => $read['document_date'] ?? null,
                    'expiry_date' => $read['expiry_date'] ?? null, 'issuer' => $read['issuer'] ?? null,
                    'has_signature_or_stamp' => $read['has_signature_or_stamp'] ?? null,
                    'amounts' => array_values($read['amounts'] ?? []), 'balances' => array_values($read['balances'] ?? []),
                ],
                'tb' => array_values(array_map(fn ($t) => [
                    'kind' => $t['kind'] ?? 'other', 'label' => $t['label'] ?? '', 'counterparty' => $t['counterparty'] ?? null, 'reference' => $t['reference'] ?? null,
                    'as_of' => $t['as_of'] ?? null, 'document' => $t['document'] ?? null, 'book' => $t['book'] ?? null, 'difference' => $t['difference'] ?? null,
                    'account' => $t['account'] ?? null, 'status' => $t['status'] ?? 'not_found',
                ], $v['tb'] ?? [])),
            ],
        ];
    }
}
