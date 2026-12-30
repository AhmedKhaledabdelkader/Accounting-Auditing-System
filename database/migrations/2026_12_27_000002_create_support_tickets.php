<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 2026-12-27: the in-app support tickets (the «مساعدة» button): an office staff member reports a problem or asks for help,
 * the platform's support team answers in the same thread. What the app collected on its own (the page, the browser, the last
 * errors) is kept with the ticket; files and screenshots on the local disk.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('support_tickets', function (Blueprint $table) {
            $table->id();
            $table->string('number', 16)->unique();
            $table->unsignedBigInteger('office_id')->nullable()->index();
            $table->string('office_name')->nullable();
            $table->unsignedBigInteger('user_id')->index();
            $table->string('user_name');
            $table->string('user_email')->nullable();
            $table->string('role_name')->nullable();
            $table->string('category', 16);          // bug | usage | access | feature | other
            $table->string('priority', 8);           // normal | blocking
            $table->string('subject');
            $table->string('status', 12)->default('new'); // new | open | waiting | resolved | closed
            $table->json('context')->nullable();
            $table->string('assignee')->nullable();
            $table->boolean('unread_user')->default(false);
            $table->boolean('unread_support')->default(true);
            $table->dateTime('last_message_at')->nullable();
            $table->dateTime('resolved_at')->nullable();
            $table->timestamps();
        });
        Schema::create('support_ticket_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ticket_id')->constrained('support_tickets')->cascadeOnDelete();
            $table->string('author', 8);             // user | support
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('author_name');
            $table->text('body')->nullable();
            $table->boolean('internal')->default(false); // a support team note the user never sees
            $table->json('files')->nullable();        // [{path, name, size}]
            $table->timestamp('created_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('support_ticket_messages');
        Schema::dropIfExists('support_tickets');
    }
};
