<?php

namespace App\Console\Commands;

use App\Models\ClientArchive;
use App\Services\Portal\ArchiveSorter;
use Illuminate\Console\Command;

/**
 * 2026-12-14: sorts again the files an archive left in «ملفات غير مصنفة» (Lwlwa: 164 of 226), with the folder rules and the
 * folders' votes. --dry shows what would move without moving anything.
 */
class ResortClientArchive extends Command
{
    protected $signature = 'archives:resort {archive : the archive id} {--dry : only count, move nothing}';

    protected $description = "Sorts again the files a client archive left unsorted";

    public function handle(ArchiveSorter $sorter): int
    {
        $archive = ClientArchive::withoutGlobalScopes()->find((int) $this->argument('archive'));
        if ($archive === null || $archive->status !== ClientArchive::DONE) {
            $this->error('No finished archive with this id.');

            return self::FAILURE;
        }
        if ($this->option('dry')) {
            $s = (array) ($archive->summary ?? []);
            $this->info("Archive #{$archive->id}: ".count((array) ($s['unsorted_files'] ?? [])).' files unsorted (nothing moved).');

            return self::SUCCESS;
        }
        $r = $sorter->resort($archive);
        $this->info("Archive #{$archive->id}: asked {$r['asked']}, moved {$r['moved']}, still unsorted {$r['left']}.");

        return self::SUCCESS;
    }
}
