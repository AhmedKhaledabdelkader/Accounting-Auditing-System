<?php

namespace App\Console\Commands;

use App\Models\ClassificationCacheEntry;
use App\Services\ClassificationCache;
use Illuminate\Console\Command;

/**
 * B4 (2026-12-04): removes the AI's answers no one approved, kept from before the memory needed an approval. Manual
 * corrections, imported entries and approved AI answers stay. Run once after deploying; --dry-run only counts.
 */
class PurgeUnapprovedClassificationCache extends Command
{
    protected $signature = 'classification-cache:purge-unapproved {--dry-run : only count what would be deleted}';

    protected $description = 'Delete the classification memory\'s AI answers that no one approved (B4)';

    public function handle(): int
    {
        $query = ClassificationCacheEntry::where('source', ClassificationCache::AI)->whereNull('approved_at');
        $count = (clone $query)->count();
        $used = (clone $query)->where('hit_count', '>', 0)->count();
        $this->table(['unapproved_ai', 'of_them_used_before', 'kept'], [[$count, $used, ClassificationCacheEntry::count() - $count]]);
        if ($this->option('dry-run')) {
            $this->comment('Dry run: nothing deleted.');

            return self::SUCCESS;
        }
        $deleted = 0;
        do {
            $ids = (clone $query)->limit(1000)->pluck('id');
            $deleted += ClassificationCacheEntry::whereKey($ids)->delete();
        } while ($ids->isNotEmpty());
        $this->info("Deleted {$deleted} unapproved AI answers.");

        return self::SUCCESS;
    }
}
