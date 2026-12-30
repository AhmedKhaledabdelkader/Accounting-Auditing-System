<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Release gates (2026-12-08): a comparative cell left empty says why — «غير منطبق», or «ناقص» with its reason — and a cash
 * flow statement not prepared says why it does not apply. Kept on the report: [{key, status, reason, by, at}].
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('financial_reports', function (Blueprint $table) {
            $table->json('comparative_statuses')->nullable()->after('acknowledgements');
        });
    }

    public function down(): void
    {
        Schema::table('financial_reports', function (Blueprint $table) {
            $table->dropColumn('comparative_statuses');
        });
    }
};
