<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 2026-12-24: whose a file is. A trial balance or a report linked to no company is seen by who made it and by those who see
 * every file of the office (BelongsToOffice); an older one, whose maker isn't known, by the latter only. An imported file
 * of classified accounts belongs to the office that uploaded it; the older ones are the platform's.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['classification_runs', 'financial_reports'] as $t) {
            Schema::table($t, fn (Blueprint $table) => $table->unsignedBigInteger('created_by')->nullable()->index());
        }
        Schema::table('classification_imports', fn (Blueprint $table) => $table->unsignedBigInteger('office_id')->nullable()->index());
        DB::table('classification_imports')->update(['office_id' => DB::table('offices')->where('is_platform', true)->value('id')]);
    }

    public function down(): void
    {
        foreach (['classification_runs' => 'created_by', 'financial_reports' => 'created_by', 'classification_imports' => 'office_id'] as $t => $c) {
            Schema::table($t, function (Blueprint $table) use ($c) {
                $table->dropIndex([$c]);
                $table->dropColumn($c);
            });
        }
    }
};
