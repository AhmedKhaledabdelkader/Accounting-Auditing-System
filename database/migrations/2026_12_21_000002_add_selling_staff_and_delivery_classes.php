<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// 2026-12-21 (the full-cycle example): two selling and distribution natures, «رواتب ومزايا موظفي المبيعات» and «مصروفات نقل
// وتوزيع», under «المصروفات البيعية والتوزيعية» (already in config('classification.taxonomy'), so a fresh install has them from
// the taxonomy's migration). One added in the app before becomes built in.
return new class extends Migration
{
    private const SUBS = ['رواتب ومزايا موظفي المبيعات', 'مصروفات نقل وتوزيع'];

    public function up(): void
    {
        if (! DB::getSchemaBuilder()->hasTable('taxonomy_main_classes')) {
            return;
        }
        $main = DB::table('taxonomy_main_classes')->where('origin_name', 'المصروفات البيعية والتوزيعية')->value('id')
            ?? DB::table('taxonomy_main_classes')->where('name', 'المصروفات البيعية والتوزيعية')->value('id');
        if ($main === null) {
            return;
        }
        $now = now();
        foreach (self::SUBS as $name) {
            $existing = DB::table('taxonomy_sub_classes')->where('name', $name)->orWhere('origin_name', $name)->first();
            if ($existing) {
                DB::table('taxonomy_sub_classes')->where('id', $existing->id)->whereNull('origin_name')->update(['origin_name' => $name, 'line_key' => null, 'updated_at' => $now]);
                continue;
            }
            DB::table('taxonomy_sub_classes')->insert(['main_class_id' => $main, 'name' => $name, 'normal_side' => 'debit',
                'sort' => (int) DB::table('taxonomy_sub_classes')->max('sort') + 1, 'origin_name' => $name, 'created_at' => $now, 'updated_at' => $now]);
        }
    }

    public function down(): void
    {
        DB::table('taxonomy_sub_classes')->whereIn('origin_name', self::SUBS)
            ->whereNotExists(fn ($q) => $q->from('classification_cache')->whereColumn('classification_cache.sub_class', 'taxonomy_sub_classes.name'))
            ->delete();
    }
};
