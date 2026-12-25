<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 2026-12-24: the two dashboards (the system's owner, and each office's owner).
 *
 * - offices: its country (an Arab country's ISO code), email and phone, how it pays (kept only: nothing is collected yet),
 *   until when it may sign in (null: no end), its limits (null: none), the platform's own notes, and `assigned_only`: an
 *   employee sees only the companies assigned to them. Off for the offices that exist (nothing changes for them), on for new ones.
 * - users.last_login_at.
 * - roles.key names the role the code itself gives: `office_owner`, an administrator of their own office only.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('offices', function (Blueprint $table) {
            $table->string('country', 2)->default('SA');
            $table->string('email')->nullable();
            $table->string('phone', 60)->nullable();
            $table->json('payment_methods')->nullable();
            $table->date('access_until')->nullable();
            $table->unsignedInteger('max_users')->nullable();
            $table->unsignedInteger('max_companies')->nullable();
            $table->text('notes')->nullable();
            $table->boolean('assigned_only')->default(false);
        });
        Schema::table('users', function (Blueprint $table) {
            $table->timestamp('last_login_at')->nullable();
        });
        Schema::table('roles', function (Blueprint $table) {
            $table->string('key', 32)->nullable()->unique();
        });
        DB::table('roles')->insert(['name_ar' => 'مالك المكتب', 'name_en' => 'Office owner', 'is_admin' => true, 'is_client' => false,
            'open_for_signup' => false, 'key' => 'office_owner', 'created_at' => now(), 'updated_at' => now()]);
    }

    public function down(): void
    {
        $id = DB::table('roles')->where('key', 'office_owner')->value('id');
        if ($id && ! DB::table('users')->where('role_id', $id)->exists()) {
            DB::table('roles')->where('id', $id)->delete();
        }
        Schema::table('roles', function (Blueprint $table) {
            $table->dropUnique(['key']);
            $table->dropColumn('key');
        });
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn('last_login_at'));
        Schema::table('offices', fn (Blueprint $table) => $table->dropColumn(['country', 'email', 'phone', 'payment_methods', 'access_until',
            'max_users', 'max_companies', 'notes', 'assigned_only']));
    }
};
