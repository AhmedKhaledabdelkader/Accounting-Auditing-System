<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 2026-12-28 (طلبات المستندات من العميل): the date the office wants each requested document by. Kept beside the request
 * (document_requests is untouched): one row per request, removed with it when the request is gone.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('request_due_dates', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('office_id')->nullable()->index();
            $table->uuid('company_id')->index();
            $table->unsignedBigInteger('document_request_id')->unique();
            $table->date('due_date');
            $table->string('set_name')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('request_due_dates');
    }
};
