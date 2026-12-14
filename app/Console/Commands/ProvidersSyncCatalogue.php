<?php

namespace App\Console\Commands;

use App\Services\Providers\CatalogueSync;
use Illuminate\Console\Command;

/**
 * Download the movie/live catalogue of every enabled provider line and map it to shared public IDs.
 */
class ProvidersSyncCatalogue extends Command
{
    protected $signature = 'providers:sync-catalogue {--line=* : Only these line IDs} {--kind=* : movie and/or live}';

    protected $description = 'Sync the shared catalogue from the enabled provider lines';

    public function handle(CatalogueSync $sync): int
    {
        $kinds = array_values(array_intersect((array) $this->option('kind') ?: ['movie', 'live'], ['movie', 'live']));
        $ids = array_values(array_filter(array_map('intval', (array) $this->option('line')))) ?: null;

        try {
            $stats = $sync->syncAll($ids, $kinds ?: ['movie', 'live']);
        } catch (\Throwable $e) {
            $this->error(CatalogueSync::safeMessage($e));

            return self::FAILURE;
        }
        if ($stats === []) {
            $this->info('No enabled provider lines to sync.');
        }
        $failed = false;
        foreach ($stats as $key => $s) {
            if (isset($s['error'])) {
                $failed = true;
                $this->warn("{$key}: {$s['error']}");
            } else {
                $this->line($key.': '.json_encode($s));
            }
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
