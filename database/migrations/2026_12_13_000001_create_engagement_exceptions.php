<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 2026-12-13 (خطة 9/10، البند 1): the exceptions register. A «yellow» departure from the audit program (a procedure
 * not applicable, an alternative procedure, an area not applicable) is allowed with a written reason, and stands only
 * once someone of a higher role than the one who asked approves it. Every request and decision is kept here: who, when,
 * why, who decided and what. The manager and the partner see the file's register; the area can't be reviewed while one
 * of its exceptions waits.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('engagement_exceptions')) {
            Schema::create('engagement_exceptions', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('office_id')->nullable()->index();
                $table->uuid('company_id')->index();
                $table->unsignedSmallInteger('year');
                $table->string('kind', 24);                 // procedure_na | alternative | area_na
                $table->string('area', 64);
                $table->string('code', 32)->nullable();    // the procedure's code; null for the whole area
                $table->text('reason');
                $table->unsignedBigInteger('requested_by')->nullable();
                $table->string('requested_name')->nullable();
                $table->string('status', 16)->default('pending');   // pending | approved | rejected | withdrawn
                $table->unsignedBigInteger('decided_by')->nullable();
                $table->string('decided_name')->nullable();
                $table->timestamp('decided_at')->nullable();
                $table->text('decision_note')->nullable();
                $table->timestamps();
                $table->index(['company_id', 'year', 'area']);
            });
        }
        // خطة 9/10 (البند 6): the methodology version each file is worked under.
        if (Schema::hasTable('audit_plans') && ! Schema::hasColumn('audit_plans', 'methodology')) {
            Schema::table('audit_plans', function (Blueprint $table) {
                $table->json('methodology')->nullable();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('engagement_exceptions');
        if (Schema::hasColumn('audit_plans', 'methodology')) {
            Schema::table('audit_plans', fn (Blueprint $table) => $table->dropColumn('methodology'));
        }
    }
};
