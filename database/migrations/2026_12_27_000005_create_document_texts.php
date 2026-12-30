<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 2026-12-27 (phase 4): what the report documents of a client year keep beside the release: the English auditor's report's
 * own paragraphs (the auditor's basis, emphasis, other matter… in English, and the entity's English name) and the
 * representation letter's settings (its signatories, date and added representations in both languages).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('document_texts', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('office_id')->nullable()->index();
            $table->uuid('company_id');
            $table->unsignedSmallInteger('year');
            $table->string('doc', 40);              // auditor_report_en | representation
            $table->json('data')->nullable();
            $table->string('updated_name')->nullable();
            $table->timestamps();
            $table->unique(['company_id', 'year', 'doc']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('document_texts');
    }
};
