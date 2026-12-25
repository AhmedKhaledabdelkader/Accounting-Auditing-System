<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 2026-12-25: exchange rates the currency converter looked up (Frankfurter; SAMA first). Kept as audit evidence of
 * the rate used for a date, and so the same question is answered without calling the source again.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('fx_rates')) {
            Schema::create('fx_rates', function (Blueprint $table) {
                $table->id();
                $table->char('from_currency', 3);
                $table->char('to_currency', 3);
                $table->date('requested_date');
                $table->date('rate_date');                 // the day the source's rate is for (a holiday → the nearest business day)
                $table->decimal('rate', 20, 10);
                $table->string('source', 16);              // SAMA | other
                $table->unsignedBigInteger('user_id')->nullable();
                $table->timestamps();
                $table->unique(['from_currency', 'to_currency', 'requested_date'], 'fx_rates_pair_date_unique');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('fx_rates');
    }
};
