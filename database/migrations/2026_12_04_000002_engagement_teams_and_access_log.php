<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * B3 (2026-12-04): who signs what, per role and per file.
 *
 * - roles.sign_level: the highest sign-off a role's users may give: prepared (المراجع) → reviewed (مدير المراجعة) →
 *   approved (الشريك). Null: no cap (as before; the admin's role and the roles made before this).
 * - engagement_members: a client file's team, each with a team role (preparer, reviewer, partner). A file with a team is
 *   signed only by its members, each up to their team role; a file without one is signed as before.
 * - access_changes: every change of a user's role or status, a role's permissions, or a file's team: who, when, before, after.
 * - Three roles to start with (the admin changes their permissions on the roles page): المراجع، مدير المراجعة، الشريك.
 */
return new class extends Migration
{
    private const ROLES = [
        ['المراجع', 'Auditor', 'prepared', ['reports.view', 'reports.create', 'reports.edit', 'reports.export', 'companies.view', 'clients.view', 'clients.manage',
            'classify.view', 'classify.run', 'classify.correct', 'cache.view', 'synonyms.view', 'taxonomy.view']],
        ['مدير المراجعة', 'Audit manager', 'reviewed', ['reports.view', 'reports.create', 'reports.edit', 'reports.finalize', 'reports.export', 'companies.view',
            'companies.manage', 'clients.view', 'clients.manage', 'clients.team', 'classify.view', 'classify.run', 'classify.correct', 'cache.view', 'cache.review',
            'synonyms.view', 'synonyms.manage', 'taxonomy.view']],
        ['الشريك', 'Partner', 'approved', ['reports.view', 'reports.create', 'reports.edit', 'reports.finalize', 'reports.export', 'companies.view', 'companies.manage',
            'clients.view', 'clients.manage', 'clients.team', 'classify.view', 'classify.run', 'classify.correct', 'cache.view', 'cache.review', 'synonyms.view',
            'synonyms.manage', 'taxonomy.view']],
    ];

    public function up(): void
    {
        if (! Schema::hasColumn('roles', 'sign_level')) {
            Schema::table('roles', function (Blueprint $table) {
                $table->string('sign_level', 16)->nullable()->after('is_client');
            });
        }

        if (! Schema::hasTable('engagement_members')) {
            Schema::create('engagement_members', function (Blueprint $table) {
                $table->id();
                $table->foreignId('office_id')->nullable()->constrained('offices')->nullOnDelete();
                $table->uuid('company_id')->index();
                $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                $table->string('team_role', 16);   // preparer | reviewer | partner
                $table->unsignedBigInteger('added_by')->nullable();
                $table->timestamps();
                $table->unique(['company_id', 'user_id']);
            });
        }

        if (! Schema::hasTable('access_changes')) {
            Schema::create('access_changes', function (Blueprint $table) {
                $table->id();
                $table->foreignId('office_id')->nullable()->index();
                $table->unsignedBigInteger('actor_id')->nullable();
                $table->string('actor_name')->nullable();
                $table->string('subject', 16);         // user | role | team
                $table->string('subject_id', 64);
                $table->string('subject_name')->nullable();
                $table->uuid('company_id')->nullable()->index();
                $table->string('action', 32);
                $table->json('before')->nullable();
                $table->json('after')->nullable();
                $table->timestamp('created_at')->nullable()->index();
            });
        }

        foreach (self::ROLES as [$ar, $en, $level, $permissions]) {
            if (DB::table('roles')->where('sign_level', $level)->exists() || DB::table('roles')->where('name_en', $en)->exists()) {
                continue;
            }
            $id = DB::table('roles')->insertGetId(['name_ar' => $ar, 'name_en' => $en, 'is_admin' => false, 'is_client' => false, 'open_for_signup' => true,
                'sign_level' => $level, 'created_at' => now(), 'updated_at' => now()]);
            DB::table('role_permissions')->insert(array_map(fn ($p) => ['role_id' => $id, 'permission' => $p], $permissions));
        }
    }

    public function down(): void
    {
        foreach (self::ROLES as [, $en]) {
            $id = DB::table('roles')->where('name_en', $en)->value('id');
            if ($id && ! DB::table('users')->where('role_id', $id)->orWhere('requested_role_id', $id)->exists()) {
                DB::table('role_permissions')->where('role_id', $id)->delete();
                DB::table('roles')->where('id', $id)->delete();
            }
        }
        Schema::dropIfExists('access_changes');
        Schema::dropIfExists('engagement_members');
        if (Schema::hasColumn('roles', 'sign_level')) {
            Schema::table('roles', fn (Blueprint $table) => $table->dropColumn('sign_level'));
        }
    }
};
