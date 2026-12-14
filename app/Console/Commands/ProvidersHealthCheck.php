<?php

namespace App\Console\Commands;

use App\Models\ProviderLine;
use App\Services\Providers\ProviderHealthChecker;
use Illuminate\Console\Command;

/**
 * Health check of provider lines: one account-info API request per line. It is not a stream connection
 * and takes none of the line's stream slots. Never prints credentials or request URLs.
 */
class ProvidersHealthCheck extends Command
{
    protected $signature = 'providers:health-check {--line=* : Only these line IDs} {--all : Also check disabled lines}';

    protected $description = 'Check provider line health (account info request; no stream slot is used)';

    public function handle(ProviderHealthChecker $checker): int
    {
        $query = ProviderLine::query()->orderBy('id');
        if (! $this->option('all')) {
            $query->where('enabled', true);
        }
        if ($ids = array_filter(array_map('intval', (array) $this->option('line')))) {
            $query->whereIn('id', $ids);
        }

        foreach ($query->get() as $line) {
            try {
                $r = $checker->check($line);
                $this->line(sprintf('#%d %s: %s (%s ms)%s', $line->id, $line->name, $r['status'] ?? $line->health_status,
                    $line->health_latency_ms ?? '-', $line->health_message ? ' '.$line->health_message : ''));
            } catch (\Throwable $e) {
                $this->warn(sprintf('#%d %s: check failed (%s)', $line->id, $line->name, class_basename($e)));
            }
        }

        return self::SUCCESS;
    }
}
