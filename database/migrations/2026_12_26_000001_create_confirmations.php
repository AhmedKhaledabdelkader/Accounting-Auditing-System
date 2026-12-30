<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 2026-12-26: external confirmations (ISA 505). One row per confirmation request of a client's year: the party (bank,
 * customer, supplier, related party, lawyer), the balance in the books, the request's progress (sent, reminded, replied),
 * the balance the party confirmed and the difference, its explanation, the alternative procedure when no reply came, and
 * the reply itself (a file or through a one-time link), and the client's approval of the letter. Who added and who last
 * changed each row is kept.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('confirmations')) {
            return;
        }
        Schema::create('confirmations', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('office_id')->nullable()->index();
            $table->uuid('company_id');
            $table->unsignedSmallInteger('year');
            $table->string('party_type', 16);                     // bank | customer | supplier | related | lawyer | other
            $table->string('party_name');
            $table->string('party_email')->nullable();
            $table->string('party_address', 500)->nullable();
            $table->string('account_ref')->nullable();             // the trial balance account(s) it covers
            $table->string('form', 12)->default('positive');       // positive | negative | blank
            $table->decimal('book_balance', 20, 2)->nullable();
            $table->char('currency', 3)->default('SAR');
            $table->string('status', 16)->default('draft');        // draft | sent | reminded | received | alternative | cancelled
            $table->string('method', 12)->nullable();              // email | post | hand | portal
            $table->date('sent_at')->nullable();
            $table->date('reminded_at')->nullable();
            $table->date('received_at')->nullable();
            $table->decimal('confirmed_balance', 20, 2)->nullable();
            $table->text('explanation')->nullable();               // why the confirmed balance differs
            $table->text('alternative')->nullable();               // the alternative procedure when there is no reply
            $table->string('difference_type', 16)->nullable();    // timing | misstatement | resolved
            $table->json('alt_steps')->nullable();                 // the alternative procedures ticked (keys)
            $table->date('as_of')->nullable();                     // the date the balance is confirmed at (period end)
            $table->text('notes')->nullable();
            // The client's approval of the letter before it goes out (portal, or recorded by the auditor), and a fingerprint
            // (SHA-256) of the letter's content at that moment: changing the letter afterwards takes the approval back.
            $table->string('approval_status', 12)->default('none'); // none | pending | approved | rejected
            $table->dateTime('approval_requested_at')->nullable();
            $table->dateTime('approved_at')->nullable();
            $table->string('approved_name')->nullable();
            $table->string('approval_via', 8)->nullable();         // portal | auditor
            $table->text('approval_note')->nullable();
            $table->char('letter_hash', 64)->nullable();
            // The party's reply through a one-time link (no account): only the link's hash is kept.
            $table->char('token_hash', 64)->nullable()->unique();
            $table->dateTime('token_expires_at')->nullable();
            $table->string('replied_via', 8)->nullable();          // link | upload
            $table->boolean('reply_agrees')->nullable();
            $table->string('reply_by_name')->nullable();
            $table->string('reply_by_email')->nullable();
            $table->string('reply_ip', 45)->nullable();
            $table->dateTime('replied_at')->nullable();
            $table->text('reply_note')->nullable();
            $table->boolean('email_mismatch')->default(false);    // the reply's email domain isn't the party's
            $table->string('reply_path')->nullable();
            $table->string('reply_name')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->string('created_name')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->string('updated_name')->nullable();
            $table->timestamps();
            $table->index(['company_id', 'year']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('confirmations');
    }
};
