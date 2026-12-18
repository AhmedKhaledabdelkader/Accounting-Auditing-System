<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 2026-12-09 (feature 5): a client year's tax checks as the auditor fills them: the VAT reconciliation (revenue in the
 * books against the returns), withholding tax on payments to non-residents, and the transfer pricing checklist.
 * One row per client year and kind; the figures are the auditor's own (JSON), saved as they are.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('tax_checks')) {
            Schema::create('tax_checks', function (Blueprint $table) {
                $table->id();
                $table->foreignId('office_id')->nullable()->index();
                $table->uuid('company_id');
                $table->unsignedSmallInteger('year');
                $table->string('kind', 16);              // vat | wht | tp
                $table->json('data');
                $table->unsignedBigInteger('updated_by')->nullable();
                $table->string('updated_name')->nullable();
                $table->timestamps();
                $table->unique(['company_id', 'year', 'kind']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('tax_checks');
    }
};
