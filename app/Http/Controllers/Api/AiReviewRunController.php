<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\FinancialReport;
use App\Services\Statements\AiStatementsReview;
use App\Services\Statements\ReportStatements;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Throwable;

use function Illuminate\Support\defer;

/**
 * 2026-12-29 (تقرير الأخطاء 3.1): مراجعة الذكاء الاصطناعي للقوائم بتاخد أكتر من دقيقتين، والطلب الواحد كان بيفضل مستني
 * لحد ما السيرفر يقطعه، والضغطة التانية بترجع «طلب مماثل قيد التنفيذ». هنا المراجعة بتبدأ وتشتغل بعد ما الرد يوصل
 * (defer)، والصفحة بتسأل عن حالتها كل كام ثانية. لو مراجعة شغالة، الضغطة التانية بترجع «شغالة» بدل الخطأ.
 * النتيجة بتتحفظ على القوائم زي المراجعة القديمة بالظبط (ai_review)، ومن نفس الخدمة.
 */
class AiReviewRunController extends Controller
{
    /** أطول مدة نعتبر فيها المراجعة لسه شغالة (بعدها تتحسب متوقفة ويتسمح ببدء واحدة جديدة). */
    private const RUNNING_FOR = 480;

    private static function key(string $id): string
    {
        return "ai-review-run:{$id}";
    }

    public function start(string $id): JsonResponse
    {
        $report = FinancialReport::find($id);
        if (! $report) {
            return response()->json(['message' => __('report_messages.errors.report_not_found')], 404);
        }
        $state = Cache::get(self::key($id));
        if (($state['status'] ?? null) === 'running' && now()->getTimestamp() - (int) ($state['started'] ?? 0) < self::RUNNING_FOR) {
            return response()->json(self::present($state, $report), 202);
        }
        $run = (string) Str::uuid();
        $state = ['status' => 'running', 'started' => now()->getTimestamp(), 'run' => $run];
        Cache::put(self::key($id), $state, 3600);

        defer(function () use ($id, $run) {
            @set_time_limit(600);
            // The server ended the process (its time or memory limit): no exception to catch, so said here.
            register_shutdown_function(function () use ($id, $run) {
                try {
                    self::finish($id, $run, 'failed');
                } catch (Throwable) {
                    // The application is already gone: RUNNING_FOR ends the run.
                }
            });
            try {
                $report = FinancialReport::find($id);
                $built = app(ReportStatements::class)->build($report);
                $review = app(AiStatementsReview::class)->run($built);
                if (self::current($id, $run)) {   // cancelled, or another one started since: its result is dropped
                    $report->forceFill(['ai_review' => $review])->saveQuietly();
                    self::finish($id, $run, 'done');
                }
            } catch (Throwable $e) {
                report($e);
                self::finish($id, $run, 'failed');
            }
        });

        return response()->json(self::present($state, $report), 202);
    }

    /** Cancels the review running (a stuck one): another can start at once, and the cancelled one's answer is not kept. */
    public function cancel(string $id): JsonResponse
    {
        $report = FinancialReport::find($id);
        if (! $report) {
            return response()->json(['message' => __('report_messages.errors.report_not_found')], 404);
        }
        Cache::forget(self::key($id));

        return response()->json(self::present(['status' => 'idle'], $report));
    }

    private static function current(string $id, string $run): bool
    {
        $state = Cache::get(self::key($id));

        return ($state['status'] ?? null) === 'running' && ($state['run'] ?? null) === $run;
    }

    /** Ends a run, if it is still the one running. */
    private static function finish(string $id, string $run, string $status): void
    {
        if (self::current($id, $run)) {
            Cache::put(self::key($id), ['status' => $status, 'finished' => now()->getTimestamp()], 3600);
        }
    }

    public function status(string $id): JsonResponse
    {
        $report = FinancialReport::find($id);
        if (! $report) {
            return response()->json(['message' => __('report_messages.errors.report_not_found')], 404);
        }

        return response()->json(self::present(Cache::get(self::key($id)) ?? ['status' => 'idle'], $report));
    }

    private static function present(array $state, FinancialReport $report): array
    {
        $status = $state['status'] ?? 'idle';
        if ($status === 'running' && now()->getTimestamp() - (int) ($state['started'] ?? 0) >= self::RUNNING_FOR) {
            $status = 'failed';
        }

        return ['status' => $status, 'seconds' => isset($state['started']) ? now()->getTimestamp() - (int) $state['started'] : null,
            'message' => $status === 'failed' ? __('report_messages.errors.ai_review_failed') : null,
            'reviewed_at' => is_array($report->ai_review) ? ($report->ai_review['at'] ?? null) : null];
    }
}
