<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 2026-12-26 (2): how each confirmation was chosen (a key item, the statistical sample, by hand, carried from last year),
 * who sends it (the auditor, or the client in their portal), and what the AI read from the reply: the balance, the party,
 * and whether it agrees with the books.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('confirmations', function (Blueprint $table) {
            if (! Schema::hasColumn('confirmations', 'selection')) {
                $table->string('selection', 12)->nullable();          // key | sample | manual | carried
                $table->string('sent_by', 8)->default('auditor');     // auditor | client
                $table->date('client_sent_at')->nullable();            // the client said they sent it to the party
                $table->string('ai_status', 12)->nullable();          // matched | difference | no_balance | not_reply | unreadable | failed
                $table->decimal('ai_balance', 20, 2)->nullable();
                $table->json('ai_read')->nullable();                   // what the AI copied from the reply
                $table->dateTime('ai_read_at')->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('confirmations', function (Blueprint $table) {
            $table->dropColumn(['selection', 'sent_by', 'client_sent_at', 'ai_status', 'ai_balance', 'ai_read', 'ai_read_at']);
        });
    }
};
