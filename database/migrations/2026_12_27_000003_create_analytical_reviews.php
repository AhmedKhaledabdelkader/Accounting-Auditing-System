<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 2026-12-27: the analytical procedures of a client year (ISA 520): one at planning, one at completion. What the auditor
 * wrote (the thresholds, the explanation of each flagged line, the expectations built and their conclusions, the overall
 * conclusion) and, once concluded, the figures it was done on (a snapshot: the statements move after adjustments).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('analytical_reviews', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('office_id')->nullable()->index();
            $table->uuid('company_id');
            $table->unsignedSmallInteger('year');
            $table->string('stage', 12);             // planning | completion
            $table->json('data')->nullable();
            $table->json('snapshot')->nullable();
            $table->dateTime('concluded_at')->nullable();
            $table->string('concluded_name')->nullable();
            $table->string('updated_name')->nullable();
            $table->timestamps();
            $table->unique(['company_id', 'year', 'stage']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('analytical_reviews');
    }
};
