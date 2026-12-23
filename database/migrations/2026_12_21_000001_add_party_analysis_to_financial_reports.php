<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 2026-12-21: the customers' and suppliers' analyses (PartyBalances): what each analysis file says per party, how it ties
 * to the trial balance, the related parties found among them, and the accountant's decision on the reclassification
 * entries they give. Kept on the report: {kinds: {receivables|payables: …}, decisions: {…}, requests: {…}}.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('financial_reports', function (Blueprint $table) {
            $table->json('party_analysis')->nullable()->after('comparative_statuses');
        });
    }

    public function down(): void
    {
        Schema::table('financial_reports', function (Blueprint $table) {
            $table->dropColumn('party_analysis');
        });
    }
};
