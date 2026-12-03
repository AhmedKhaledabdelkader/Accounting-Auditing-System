<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The office's own details for its letters and the auditor's report (its legal name, licence, address, partners), and the
 * statutory letter a document request carries (the client downloads it filled, signs it and sends it back).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('offices', function (Blueprint $table) {
            $table->json('profile')->nullable()->after('status');
        });
        Schema::table('document_requests', function (Blueprint $table) {
            $table->string('letter', 40)->nullable()->after('paper');
        });
    }

    public function down(): void
    {
        Schema::table('document_requests', fn (Blueprint $table) => $table->dropColumn('letter'));
        Schema::table('offices', fn (Blueprint $table) => $table->dropColumn('profile'));
    }
};
