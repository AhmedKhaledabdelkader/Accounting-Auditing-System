<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** 2026-12-30: a working paper or recalculation that doesn't apply to the client: {reason, by, name, at} (null: it applies). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('prepared_papers', function (Blueprint $table) {
            $table->json('not_applicable')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('prepared_papers', function (Blueprint $table) {
            $table->dropColumn('not_applicable');
        });
    }
};
