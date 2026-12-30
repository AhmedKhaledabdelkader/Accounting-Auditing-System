<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 2026-12-27 (support tickets, phase 2): since when the ticket waits for the support team's answer (for the response target:
 * 4 hours when the user's work is blocked, one working day otherwise), and a fingerprint of the error the app recorded (to see
 * the same problem at several users at once).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('support_tickets', function (Blueprint $table) {
            if (! Schema::hasColumn('support_tickets', 'waiting_since')) {
                $table->dateTime('waiting_since')->nullable();
                $table->dateTime('first_response_at')->nullable();
                $table->string('signature', 40)->nullable()->index();
            }
        });
    }

    public function down(): void
    {
        Schema::table('support_tickets', fn (Blueprint $t) => $t->dropColumn(['waiting_since', 'first_response_at', 'signature']));
    }
};
