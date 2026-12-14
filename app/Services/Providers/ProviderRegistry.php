<?php

namespace App\Services\Providers;

use App\Models\ProviderLine;
use Illuminate\Support\Facades\Schema;

/**
 * Which provider accounts exist and which one serves the catalogue.
 *
 * - When at least one provider line is enabled, lines are used and the .env provider is ignored for
 *   streaming (otherwise the same account could be reached under two gate keys).
 * - With no enabled line the legacy .env provider is used exactly as before (gate key "account").
 *
 * Resolved once per request (bound as a scoped singleton).
 */
class ProviderRegistry
{
    /** @var array<int, ProviderEndpoint>|null */
    private ?array $enabled = null;

    /** @var array<int, ProviderEndpoint>|null */
    private ?array $all = null;

    /** Legacy provider from .env: XTREAM_* (all three set), else XTREAM_DEFAULT_*. */
    public static function legacyConfig(): array
    {
        $envHost = trim((string) config('services.xtream.host'));
        $envUser = trim((string) config('services.xtream.username'));
        $envPass = (string) config('services.xtream.password');
        if ($envHost !== '' && $envUser !== '' && $envPass !== '') {
            return ['host' => rtrim(self::withScheme($envHost), '/'), 'username' => $envUser, 'password' => $envPass];
        }

        $host = (string) config('services.xtream.default_host', '');

        return [
            'host' => rtrim($host === '' ? '' : self::withScheme($host), '/'),
            'username' => (string) config('services.xtream.default_username', ''),
            'password' => (string) config('services.xtream.default_password', ''),
        ];
    }

    private static function withScheme(string $host): string
    {
        return preg_match('#^https?://#i', $host) ? $host : 'http://'.$host;
    }

    public function legacy(): ?ProviderEndpoint
    {
        return ProviderEndpoint::legacy(self::legacyConfig(), (int) config('services.xtream.max_connections', 1));
    }

    /** @return array<int, ProviderEndpoint> enabled lines by id */
    public function enabledLines(): array
    {
        if ($this->enabled === null) {
            $this->enabled = array_filter($this->allLines(), fn (ProviderEndpoint $e) => $e->enabled);
        }

        return $this->enabled;
    }

    /** @return array<int, ProviderEndpoint> every line by id (disabled included) */
    public function allLines(): array
    {
        if ($this->all === null) {
            $this->all = [];
            try {
                if (Schema::hasTable('provider_lines')) {
                    foreach (ProviderLine::orderBy('id')->get() as $line) {
                        try {
                            $this->all[(int) $line->id] = ProviderEndpoint::fromLine($line);
                        } catch (\Throwable $e) {
                            // Undecryptable credentials (APP_KEY changed): the line cannot be used.
                        }
                    }
                }
            } catch (\Throwable $e) {
                $this->all = [];
            }
        }

        return $this->all;
    }

    public function usingLines(): bool
    {
        return $this->enabledLines() !== [];
    }

    public function line(int $id): ?ProviderEndpoint
    {
        return $this->allLines()[$id] ?? null;
    }

    /**
     * The provider whose catalogue (category and stream IDs) apps see: the preferred enabled line
     * (not unhealthy, then lowest priority number, highest weight, lowest id), else the .env provider.
     */
    public function primary(): ?ProviderEndpoint
    {
        $lines = array_values($this->enabledLines());
        if ($lines === []) {
            return $this->legacy();
        }
        usort($lines, fn (ProviderEndpoint $a, ProviderEndpoint $b) => [($a->health === ProviderLine::HEALTH_UNHEALTHY) ? 1 : 0, $a->priority, -$a->weight, $a->lineId]
            <=> [($b->health === ProviderLine::HEALTH_UNHEALTHY) ? 1 : 0, $b->priority, -$b->weight, $b->lineId]);

        return $lines[0];
    }

    /**
     * The account whose credentials $url carries (any line, enabled or not, else the .env provider), so a
     * direct URL is counted against that account's own connection limit. Null: not a known account.
     */
    public function endpointForUrl(string $url): ?ProviderEndpoint
    {
        foreach ($this->allLines() as $endpoint) {
            if ($endpoint->ownsUrl($url)) {
                return $endpoint;
            }
        }
        $legacy = $this->legacy();

        return ($legacy && ! $this->usingLines() && $legacy->ownsUrl($url)) ? $legacy : null;
    }

    /** Every credential set the installation knows (for the response secret guard). */
    public function allConfigs(): array
    {
        $configs = array_map(fn (ProviderEndpoint $e) => $e->config(), array_values($this->allLines()));
        $legacy = self::legacyConfig();
        if ($legacy['host'] !== '' || $legacy['username'] !== '') {
            $configs[] = $legacy;
        }

        return $configs;
    }

    public function forget(): void
    {
        $this->enabled = null;
        $this->all = null;
    }
}
