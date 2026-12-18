<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 2026-12-09: «ابدأ تجربتك الآن» on the public first page. A visitor's request for a demo (office, contact, mobile,
 * email) is kept here and emailed to the official address; the system admin follows it up from inside the app.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('trial_requests')) {
            Schema::create('trial_requests', function (Blueprint $table) {
                $table->id();
                $table->string('office_name');
                $table->string('contact_name');
                $table->string('phone', 40)->nullable();
                $table->string('email')->nullable();
                $table->string('status', 16)->default('new');   // new | contacted | demo | closed
                $table->text('note')->nullable();
                $table->string('ip', 64)->nullable();
                $table->boolean('mailed')->default(false);
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('trial_requests');
    }
};
