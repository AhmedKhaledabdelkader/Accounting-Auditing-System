<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 2026-12-09: the office's practice tables (features 10 and 2).
 *
 * - cpd_records: each member's continuing professional development hours (title, provider, category, date, hours).
 * - annual_declarations: each member's yearly independence and ethics declaration (independent, threats, safeguards).
 * - time_entries: hours a member spent on a client's year (date, hours, step, note). Every member logs their own.
 * - engagement_fees: a client's year's agreed fee, budgeted hours and the hourly cost per team role. Only the partner
 *   (or the office admin) sees and edits it, and the profitability made from it.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('cpd_records')) {
            Schema::create('cpd_records', function (Blueprint $table) {
                $table->id();
                $table->foreignId('office_id')->nullable()->index();
                $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                $table->unsignedSmallInteger('year')->index();
                $table->date('date');
                $table->string('title');
                $table->string('provider')->nullable();
                $table->string('category', 24);          // technical | ethics | tax | other
                $table->decimal('hours', 6, 2);
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('annual_declarations')) {
            Schema::create('annual_declarations', function (Blueprint $table) {
                $table->id();
                $table->foreignId('office_id')->nullable()->index();
                $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                $table->unsignedSmallInteger('year');
                $table->boolean('independent');
                $table->text('threats')->nullable();
                $table->text('safeguards')->nullable();
                $table->timestamp('declared_at');
                $table->timestamps();
                $table->unique(['user_id', 'year']);
            });
        }

        if (! Schema::hasTable('time_entries')) {
            Schema::create('time_entries', function (Blueprint $table) {
                $table->id();
                $table->foreignId('office_id')->nullable()->index();
                $table->uuid('company_id')->index();
                $table->unsignedSmallInteger('year');
                $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                $table->date('date');
                $table->decimal('hours', 6, 2);
                $table->string('step_key', 40)->nullable();
                $table->string('note', 500)->nullable();
                $table->boolean('out_of_scope')->default(false);
                $table->timestamps();
                $table->index(['company_id', 'year']);
            });
        }

        if (! Schema::hasTable('engagement_fees')) {
            Schema::create('engagement_fees', function (Blueprint $table) {
                $table->id();
                $table->foreignId('office_id')->nullable()->index();
                $table->uuid('company_id');
                $table->unsignedSmallInteger('year');
                $table->decimal('fee', 14, 2)->nullable();
                $table->decimal('budget_hours', 8, 2)->nullable();
                $table->json('rates')->nullable();       // {preparer, reviewer, partner}: SAR per hour
                $table->unsignedBigInteger('updated_by')->nullable();
                $table->timestamps();
                $table->unique(['company_id', 'year']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('engagement_fees');
        Schema::dropIfExists('time_entries');
        Schema::dropIfExists('annual_declarations');
        Schema::dropIfExists('cpd_records');
    }
};
