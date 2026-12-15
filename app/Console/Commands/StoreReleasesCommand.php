<?php

namespace App\Console\Commands;

use App\Services\StoreReleases;
use Illuminate\Console\Command;

/**
 * Reads the versions live in the two stores and, while the forced update is on, raises the minimum
 * (see StoreReleases for the safety rules). Scheduled hourly; STORES_FOLLOW=false switches it off.
 */
class StoreReleasesCommand extends Command
{
    protected $signature = 'farah:store-releases';

    protected $description = 'Note the app versions live in the stores and raise the required minimum when it is safe';

    public function handle(StoreReleases $releases): int
    {
        if (! config('farah.stores.follow')) {
            $this->line('Following the stores is switched off (STORES_FOLLOW).');

            return self::SUCCESS;
        }

        foreach ($releases->run() as $platform => $outcome) {
            $this->line("{$platform}: {$outcome}");
        }

        return self::SUCCESS;
    }
}
