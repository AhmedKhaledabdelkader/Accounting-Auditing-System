<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * 2026-12-08: the last locked tabs of the audit file. Each a paper of the client's year, on its audit plan:
 *  - acceptance_review: the acceptance or continuance checklist (ISA 210/220), each member's independence declaration and the
 *    engagement quality reviewer (ISQM 1/2);
 *  - journals: the journal entries read (the file or the accounts' statements already read for the samples), the entries
 *    chosen as high-risk (ISA 240.32) with each one's result;
 *  - partner_review: the partner's final review (each matter seen, the questions to the team and their answers, the EQR's clearance);
 *  - closure: the file's assembly and lock (ISA 230.14: within 60 days of the report), with the amendments after it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('audit_plans', function (Blueprint $table) {
            $table->json('acceptance_review')->nullable()->after('memo');
            $table->longText('journals')->nullable()->after('acceptance_review');
            $table->json('partner_review')->nullable()->after('journals');
            $table->json('closure')->nullable()->after('partner_review');
        });
    }

    public function down(): void
    {
        Schema::table('audit_plans', function (Blueprint $table) {
            $table->dropColumn(['acceptance_review', 'journals', 'partner_review', 'closure']);
        });
    }
};
