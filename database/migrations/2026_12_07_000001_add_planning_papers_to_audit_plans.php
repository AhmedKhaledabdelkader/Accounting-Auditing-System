<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * 2026-12-07: the planning papers of a client's year that were «قريبًا» in the front end: understanding the entity (ISA 315),
 * the internal control evaluation (ISA 315/265) and the planning memo (ISA 300). Each a JSON of the accountant's answers;
 * what the trial balance and the client's documents already say is computed (App\Services\Engagement\PlanningPapers).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('audit_plans', function (Blueprint $table) {
            if (! Schema::hasColumn('audit_plans', 'understanding')) {
                $table->json('understanding')->nullable();
            }
            if (! Schema::hasColumn('audit_plans', 'controls')) {
                $table->json('controls')->nullable();
            }
            if (! Schema::hasColumn('audit_plans', 'memo')) {
                $table->json('memo')->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('audit_plans', function (Blueprint $table) {
            foreach (['understanding', 'controls', 'memo'] as $c) {
                if (Schema::hasColumn('audit_plans', $c)) {
                    $table->dropColumn($c);
                }
            }
        });
    }
};
