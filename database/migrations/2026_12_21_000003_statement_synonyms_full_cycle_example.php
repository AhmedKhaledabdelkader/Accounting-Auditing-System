<?php

use App\Services\Statements\StatementSynonyms;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Reading last year's statements (2026-12-21, the full-cycle example): wordings issued Saudi statements use that matched
 * no line — the end-of-service provision «للموظفين», contract liabilities as «التزامات عقود» / «دفعات مقدمة من العملاء»
 * (in the cash flow too: it was proposed as the lease payments), the impairment added back in the cash flow, the partners'
 * current accounts. Added once per statement; a wording already there (a user's) is left as it is.
 */
return new class extends Migration
{
    private const NEW = ['مخصص مكافأة نهاية الخدمة للموظفين', 'التزامات مكافأة نهاية الخدمة للموظفين', 'التزامات عقود', 'دفعات مقدمة من العملاء',
        'التزامات عقود - دفعات مقدمة من العملاء', 'إيرادات مقدمة', 'خسائر الانخفاض في قيمة الذمم المدينة التجارية', 'مخصص الديون المشكوك في تحصيلها',
        'خسائر الائتمان المتوقعة', 'مخصص الخسائر الائتمانية المتوقعة', 'التزامات العقود', 'جاري الشركاء', 'الحسابات الجارية للشركاء', 'جاري الشريك',
        'صافي الربح قبل الزكاة وضريبة الدخل', 'الربح قبل الزكاة وضريبة الدخل', 'صافي النقد الناتج من الأنشطة التمويلية', 'صافي النقد الناتج من الأنشطة الاستثمارية'];

    public function up(): void
    {
        $now = now();
        foreach (StatementSynonyms::initial() as $s) {
            if (in_array($s['label'], self::NEW, true)
                && ! DB::table('statement_synonyms')->where('statement', $s['statement'])->where('wording', $s['wording'])->exists()) {
                DB::table('statement_synonyms')->insert($s + ['created_at' => $now, 'updated_at' => $now]);
            }
        }
    }

    public function down(): void
    {
        // Kept: a user may have relied on them.
    }
};
