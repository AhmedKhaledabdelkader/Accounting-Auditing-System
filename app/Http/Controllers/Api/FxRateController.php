<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * 2026-12-25: the currency converter next to the calculator. GET /api/fx-rate?from=USD&to=SAR&date=2025-12-01
 * The rate comes from Frankfurter (api.frankfurter.dev): SAMA's own published rate first (available from April 2021),
 * else a rate from other central banks. Every rate is kept in fx_rates (audit evidence, and no second call):
 * a past date is answered from the table; today's rate is fetched again until the day is over.
 */
class FxRateController extends Controller
{
    private const API = 'https://api.frankfurter.dev/v2/rate';

    public function show(Request $request): JsonResponse
    {
        $data = $request->validate([
            'from' => ['required', 'string', 'regex:/^[A-Za-z]{3}$/'],
            'to' => ['required', 'string', 'regex:/^[A-Za-z]{3}$/'],
            'date' => ['required', 'date_format:Y-m-d', 'after_or_equal:1999-01-01', 'before_or_equal:today'],
        ]);
        $from = strtoupper($data['from']);
        $to = strtoupper($data['to']);
        $date = $data['date'];

        if ($from === $to) {
            return response()->json(['rate' => 1, 'rate_date' => $date, 'source' => 'SAMA']);
        }

        $past = $date < now()->toDateString();
        $key = ['from_currency' => $from, 'to_currency' => $to, 'requested_date' => $date];
        if ($past && ($row = DB::table('fx_rates')->where($key)->first())) {
            return response()->json(['rate' => (float) $row->rate, 'rate_date' => $row->rate_date, 'source' => $row->source]);
        }

        try {
            $url = self::API."/{$from}/{$to}";
            $res = Http::timeout(10)->acceptJson()->get($url, ['date' => $date, 'providers' => 'SAMA']);
            $source = 'SAMA';
            if ($res->status() === 404) {
                $res = Http::timeout(10)->acceptJson()->get($url, ['date' => $date]);
                $source = 'other';
            }
            if (! $res->successful() || ! is_numeric($res->json('rate'))) {
                return response()->json(['message' => 'لا يوجد سعر متاح لهذا التاريخ أو لهذه العملة.'], $res->status() === 404 ? 404 : 502);
            }
        } catch (\Throwable $e) {
            Log::warning("FX rate {$from}/{$to} {$date} failed: ".$e->getMessage());

            return response()->json(['message' => 'تعذّر الوصول لمصدر أسعار الصرف حاليًا.'], 502);
        }

        $rate = (float) $res->json('rate');
        $rateDate = (string) ($res->json('date') ?: $date);
        DB::table('fx_rates')->updateOrInsert($key, [
            'rate_date' => $rateDate, 'rate' => $rate, 'source' => $source, 'user_id' => $request->user()?->id,
            'updated_at' => now(), 'created_at' => now(),
        ]);

        return response()->json(['rate' => $rate, 'rate_date' => $rateDate, 'source' => $source]);
    }
}
