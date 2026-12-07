<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The classification memory keeps only what someone approved (B4, 2026-12-04):
 *  - each entry says who approved it and when, and the run (and its file) it came from;
 *  - a run keeps the AI's answers worth remembering until they are approved (memory_candidates), and whether it was
 *    classified with the memory at all (use_memory);
 *  - the key no longer holds the budget item (a client's trial balance seldom has that column, so the same account missed
 *    its own answer): the AI's answers and manual corrections are re-keyed by code + name; where two collide the manual
 *    correction stays, else the one used most. The accountants' imported files keep their key (budget item included).
 * Manual corrections and imported entries were approved by the accountant who made them; the AI's answers by no one
 * (`php artisan classification-cache:purge-unapproved` removes them).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('classification_cache', function (Blueprint $table) {
            $table->timestamp('approved_at')->nullable()->after('hit_count');
            $table->unsignedBigInteger('approved_by')->nullable()->after('approved_at');
            $table->string('approved_name')->nullable()->after('approved_by');
            $table->uuid('run_id')->nullable()->after('approved_name')->index();
            $table->string('source_file')->nullable()->after('run_id');
        });
        Schema::table('classification_runs', function (Blueprint $table) {
            $table->longText('memory_candidates')->nullable();
            $table->boolean('use_memory')->default(true);
            $table->timestamp('memory_approved_at')->nullable();
        });

        DB::table('classification_cache')->whereIn('source', ['manual_correction', 'imported'])->update(['approved_at' => DB::raw('updated_at')]);

        // Re-key the AI's answers and the manual corrections without the budget item.
        $rank = fn ($e) => [$e->source === 'manual_correction' ? 1 : 0, (int) $e->hit_count, (string) $e->updated_at];
        $groups = [];
        DB::table('classification_cache')->where('source', '!=', 'imported')->where('normalized_key', 'like', 'code:%|budget:%')
            ->orderBy('id')->select(['id', 'normalized_key', 'source', 'hit_count', 'updated_at'])
            ->chunk(1000, function ($rows) use (&$groups) {
                foreach ($rows as $e) {
                    $key = preg_replace('/\|budget:.*$/u', '|budget:', $e->normalized_key);
                    $groups[$key][] = $e;
                }
            });
        foreach ($groups as $key => $list) {
            usort($list, fn ($a, $b) => $rank($b) <=> $rank($a));
            $keep = array_shift($list);
            $hash = sha1($key);
            // An imported entry, or one not re-keyed, may hold the new key already: the manual one wins, else the existing.
            $holder = DB::table('classification_cache')->where('key_hash', $hash)->where('id', '!=', $keep->id)->first(['id', 'source']);
            if ($holder && $holder->source !== 'manual_correction' && $keep->source === 'manual_correction') {
                DB::table('classification_cache')->where('id', $holder->id)->delete();
                $holder = null;
            }
            $drop = array_map(fn ($e) => $e->id, $list);
            if ($holder) {
                $drop[] = $keep->id;
            } elseif ($keep->normalized_key !== $key) {
                DB::table('classification_cache')->where('id', $keep->id)->update(['normalized_key' => $key, 'key_hash' => $hash, 'budget_item' => null]);
            }
            foreach (array_chunk($drop, 500) as $ids) {
                DB::table('classification_cache')->whereIn('id', $ids)->delete();
            }
        }
    }

    public function down(): void
    {
        Schema::table('classification_cache', function (Blueprint $table) {
            $table->dropIndex(['run_id']);
            $table->dropColumn(['approved_at', 'approved_by', 'approved_name', 'run_id', 'source_file']);
        });
        Schema::table('classification_runs', function (Blueprint $table) {
            $table->dropColumn(['memory_candidates', 'use_memory', 'memory_approved_at']);
        });
    }
};
