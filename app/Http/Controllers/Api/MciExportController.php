<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\FinancialReport;
use App\Models\FinancialReportVersion;
use App\Services\Exports\Mci\MciFiling;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Throwable;

/**
 * The Ministry of Commerce «قوائم» workbook of a version of the statements (MCI iFile, 2026-12-27): what it will hold and
 * what stops it (show), the workbook itself (download), and the auditor's choice of element for a line (mapping), kept on
 * the client so next year's file starts from it.
 */
class MciExportController extends Controller
{
    public function show(string $id, int $version, MciFiling $mci): JsonResponse
    {
        [$report, $found] = $this->find($id, $version);
        if (! $found) {
            return $this->notFound($report);
        }
        try {
            $out = $mci->build($report, $found, $this->choices($report));
        } catch (Throwable $e) {
            report($e);

            return response()->json(['message' => 'تعذّر تجهيز ملف قوائم. حاول مرة أخرى، وإذا تكرر الخطأ أرسل تذكرة دعم.'], 500);
        }
        $profile = (array) ($report->company?->profile ?? []);

        return response()->json(['data' => $out + [
            'version' => ['version' => $found->version, 'kind' => $found->kind, 'created_at' => $found->created_at?->toIso8601String()],
            'exports' => array_values(array_filter((array) ($profile['mci_exports'] ?? []), fn ($e) => ($e['report_id'] ?? null) === $report->id)),
            'submissions' => array_values(array_filter((array) ($profile['mci_submissions'] ?? []), fn ($e) => ($e['report_id'] ?? null) === $report->id)),
        ]]);
    }

    public function download(Request $request, string $id, int $version, MciFiling $mci): Response|JsonResponse
    {
        [$report, $found] = $this->find($id, $version);
        if (! $found) {
            return $this->notFound($report);
        }
        try {
            $out = $mci->build($report, $found, $this->choices($report), true);
        } catch (Throwable $e) {
            report($e);

            return response()->json(['message' => 'تعذّر تجهيز ملف قوائم. حاول مرة أخرى، وإذا تكرر الخطأ أرسل تذكرة دعم.'], 500);
        }
        if ($out['blocking'] || ! isset($out['file'])) {
            return response()->json(['message' => 'في ملف قوائم أخطاء يجب تصحيحها قبل تحميله.', 'checks' => $out['checks']], 422);
        }

        // Who took the file, when, of which version (the last 30 of the client).
        $company = $report->company;
        if ($company) {
            $profile = (array) ($company->profile ?? []);
            $log = (array) ($profile['mci_exports'] ?? []);
            $log[] = ['report_id' => $report->id, 'version' => $found->version, 'kind' => $found->kind, 'at' => now()->toIso8601String(),
                'by' => (string) ($request->user()?->name ?? ''), 'template' => $out['template']['key'], 'sha1' => sha1($out['file'])];
            $profile['mci_exports'] = array_slice($log, -30);
            $company->profile = $profile;
            $company->save();
        }

        $p = $found->exportPayload();
        $name = implode(' - ', array_filter(['ملف قوائم', $p['company']['name_ar'] ?? null, $p['period_end'] ?? null, "نسخة {$found->version}"]));
        $name = trim(preg_replace('/[\\\\\/:*?"<>|\x00-\x1F]+/u', ' ', $name)).'.xlsx';
        $ascii = 'qawaem-mci-'.($p['period_end'] ?? 'report')."-v{$found->version}.xlsx";

        return response($out['file'], 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => "attachment; filename=\"{$ascii}\"; filename*=UTF-8''".rawurlencode($name),
            'Content-Length' => (string) strlen($out['file']),
        ]);
    }

    /** The element a line goes to (null: back to the default), for this client from now on. */
    public function mapping(Request $request, string $id): JsonResponse
    {
        $report = FinancialReport::find($id);
        if (! $report || ! $report->company) {
            return $this->notFound($report);
        }
        $data = $request->validate([
            'key' => ['required', 'string', 'max:80'],
            'element' => ['nullable', 'string', 'max:200'],
        ]);
        $line = config("mci.lines.{$data['key']}");
        if ($line === null) {
            return response()->json(['message' => 'هذا البند لا يُختار له عنصر في ملف قوائم.'], 422);
        }
        if ($data['element'] !== null && ! in_array($data['element'], [$line[1], ...$line[2]], true)) {
            return response()->json(['message' => 'هذا العنصر ليس من الاختيارات المتاحة لهذا البند.'], 422);
        }
        $company = $report->company;
        $profile = (array) ($company->profile ?? []);
        $map = (array) ($profile['mci_mapping'] ?? []);
        if ($data['element'] === null || $data['element'] === $line[1]) {
            unset($map[$data['key']]);
        } else {
            $map[$data['key']] = $data['element'];
        }
        $profile['mci_mapping'] = $map;
        $company->profile = $profile;
        $company->save();

        return response()->json(['data' => ['mapping' => $map]]);
    }

    /**
     * 2026-12-28: the filing on Qawaem as the auditor did it (the platform never files): the version uploaded, the date, the
     * platform's request number, a note. Kept on the client (the last 20); `remove` takes one back out.
     */
    public function submission(Request $request, string $id): JsonResponse
    {
        $report = FinancialReport::find($id);
        if (! $report || ! $report->company) {
            return $this->notFound($report);
        }
        $data = $request->validate([
            'version' => ['required', 'integer', 'min:1'],
            'submitted_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'reference' => ['nullable', 'string', 'max:100'],
            'note' => ['nullable', 'string', 'max:500'],
            'remove' => ['nullable', 'string', 'max:40'],
        ]);
        $company = $report->company;
        // 29 ديسمبر 2026: تسجيل الإيداع بعد إقفال الملف واكتماله (الحذف مسموح).
        $year = (int) ($report->period_end?->format('Y') ?? 0);
        if (empty($data['remove']) && ! \App\Services\Engagement\FileClosure::closed($company->id, $year)) {
            return response()->json(['message' => __('engagement.blockers.FILE_NOT_CLOSED_YET')], 422);
        }
        $profile = (array) ($company->profile ?? []);
        $list = (array) ($profile['mci_submissions'] ?? []);
        if (($data['remove'] ?? null) !== null) {
            $list = array_values(array_filter($list, fn ($e) => ($e['id'] ?? null) !== $data['remove']));
        } else {
            if (! FinancialReportVersion::where('report_id', $id)->where('version', (int) $data['version'])->exists()) {
                return $this->notFound($report);
            }
            $list[] = ['id' => bin2hex(random_bytes(6)), 'report_id' => $report->id, 'version' => (int) $data['version'], 'submitted_on' => $data['submitted_on'],
                'reference' => isset($data['reference']) ? trim($data['reference']) : null, 'note' => isset($data['note']) ? trim($data['note']) : null,
                'by' => (string) ($request->user()?->name ?? ''), 'at' => now()->toIso8601String()];
            $list = array_slice($list, -20);
        }
        $profile['mci_submissions'] = $list;
        $company->profile = $profile;
        $company->save();

        return response()->json(['data' => ['submissions' => array_values(array_filter($list, fn ($e) => ($e['report_id'] ?? null) === $report->id))]]);
    }

    private function choices(FinancialReport $report): array
    {
        return array_filter((array) (((array) ($report->company?->profile ?? []))['mci_mapping'] ?? []), 'is_string');
    }

    /** @return array{0: ?FinancialReport, 1: ?FinancialReportVersion} */
    private function find(string $id, int $version): array
    {
        $report = FinancialReport::find($id);

        return [$report, $report ? FinancialReportVersion::where('report_id', $id)->where('version', $version)->first() : null];
    }

    private function notFound(?FinancialReport $report): JsonResponse
    {
        return response()->json(['message' => $report ? 'هذا الإصدار غير موجود.' : 'القوائم المالية هذه غير موجودة.'], 404);
    }
}
