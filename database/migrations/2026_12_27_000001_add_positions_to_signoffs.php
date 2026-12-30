<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 2026-12-27: the office's own positions (SignChain): a file team member's position, and the position each sign-off was given
 * under (shown beside the name: «راجعه: سارة — مشرف»). The positions themselves live in the office's profile.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('engagement_members', 'position')) {
            Schema::table('engagement_members', fn (Blueprint $t) => $t->string('position', 8)->nullable()->after('team_role'));
        }
        if (! Schema::hasColumn('engagement_signoffs', 'title')) {
            Schema::table('engagement_signoffs', fn (Blueprint $t) => $t->string('title', 80)->nullable()->after('user_name'));
        }
    }

    public function down(): void
    {
        Schema::table('engagement_members', fn (Blueprint $t) => $t->dropColumn('position'));
        Schema::table('engagement_signoffs', fn (Blueprint $t) => $t->dropColumn('title'));
    }
};
