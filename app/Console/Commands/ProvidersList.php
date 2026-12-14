<?php

namespace App\Console\Commands;

use App\Models\ProviderLine;
use App\Services\Providers\ProviderSelector;
use Illuminate\Console\Command;

/** Provider lines with masked usernames (passwords are never shown). */
class ProvidersList extends Command
{
    protected $signature = 'providers:list';

    protected $description = 'List provider lines (credentials masked)';

    public function handle(ProviderSelector $selector): int
    {
        $rows = ProviderLine::orderBy('id')->get()->map(fn (ProviderLine $l) => [
            $l->id, $l->name, $l->base_url, $l->username_hint, $l->enabled ? 'yes' : 'no',
            $selector->activeConnections($l->gate_key, max(1, (int) $l->max_connections)).'/'.$l->max_connections,
            $l->priority, $l->weight, $l->health_status, $l->last_checked_at?->toDateTimeString() ?? '-',
        ])->all();
        $this->table(['ID', 'Name', 'Base URL', 'User', 'Enabled', 'Active', 'Priority', 'Weight', 'Health', 'Last check'], $rows);

        return self::SUCCESS;
    }
}
