<?php

namespace App\Console\Commands;

use App\Models\ProviderLine;
use App\Services\Providers\ProviderRegistry;
use Illuminate\Console\Command;

/**
 * Copy the .env provider (XTREAM_* / XTREAM_DEFAULT_*) into a provider line. The line is created DISABLED
 * unless --enable is given; .env itself is not changed. Credentials are never printed.
 */
class ProvidersImportEnv extends Command
{
    protected $signature = 'providers:import-env {--name=Environment provider} {--max=1 : Connection limit of the account} {--enable : Enable the line now}';

    protected $description = 'Create a provider line from the .env provider settings (disabled by default)';

    public function handle(): int
    {
        $config = ProviderRegistry::legacyConfig();
        if ($config['host'] === '' || $config['username'] === '' || $config['password'] === '') {
            $this->error('No complete provider is configured in .env.');

            return self::FAILURE;
        }
        $fp = ProviderLine::fingerprint($config['username'], $config['password']);
        if ($existing = ProviderLine::where('account_fingerprint', $fp)->first()) {
            $this->warn("This account is already provider line #{$existing->id} ({$existing->name}). Nothing changed.");

            return self::SUCCESS;
        }

        $line = ProviderLine::create([
            'name' => (string) $this->option('name'),
            'base_url' => $config['host'],
            'username' => $config['username'],
            'password' => $config['password'],
            'max_connections' => max(1, (int) $this->option('max')),
            'enabled' => (bool) $this->option('enable'),
        ]);
        $this->info(sprintf('Created provider line #%d (%s, user %s, %s).', $line->id, $line->base_url, $line->username_hint,
            $line->enabled ? 'enabled' : 'disabled: enable it in the admin console'));

        return self::SUCCESS;
    }
}
