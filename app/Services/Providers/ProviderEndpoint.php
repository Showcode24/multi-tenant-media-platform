<?php

namespace App\Services\Providers;

use App\Models\ProviderLine;

/**
 * One upstream provider account as the streaming code uses it: a provider line, or the legacy
 * single-provider configuration from .env. Holds credentials in memory only; never serialise it.
 */
final class ProviderEndpoint
{
    public function __construct(
        public readonly ?int $lineId,
        public readonly string $name,
        public readonly string $host,
        public readonly string $username,
        public readonly string $password,
        public readonly int $maxConnections,
        public readonly string $gateKey,
        public readonly int $priority = 100,
        public readonly int $weight = 1,
        public readonly string $health = ProviderLine::HEALTH_UNKNOWN,
        public readonly bool $enabled = true,
    ) {}

    public static function fromLine(ProviderLine $line): self
    {
        return new self(
            (int) $line->id,
            (string) $line->name,
            rtrim((string) $line->base_url, '/'),
            (string) $line->username,
            (string) $line->password,
            max(1, (int) $line->max_connections),
            'line-'.$line->id,
            (int) $line->priority,
            (int) $line->weight,
            (string) ($line->health_status ?: ProviderLine::HEALTH_UNKNOWN),
            (bool) $line->enabled,
        );
    }

    /** The .env provider (XTREAM_* / XTREAM_DEFAULT_*), gate key "account" as before Phase 2E. */
    public static function legacy(array $config, int $maxConnections): ?self
    {
        if (($config['host'] ?? '') === '') {
            return null;
        }

        return new self(null, 'Environment provider', rtrim((string) $config['host'], '/'), (string) ($config['username'] ?? ''),
            (string) ($config['password'] ?? ''), max(1, $maxConnections), 'account');
    }

    /** ['host', 'username', 'password'] as used by the controller's URL builders. */
    public function config(): array
    {
        return ['host' => $this->host, 'username' => $this->username, 'password' => $this->password];
    }

    /** "{host}/{kind}/{user}/{pass}/{id}.{ext}" (kind: live, movie, series). */
    public function streamUrl(string $kind, string $streamId, string $ext): string
    {
        return "{$this->host}/{$kind}/{$this->username}/{$this->password}/{$streamId}.{$ext}";
    }

    /** Whether $url carries this account's credentials (Xtream path or query). */
    public function ownsUrl(string $url): bool
    {
        if ($this->username === '' || $this->password === '') {
            return false;
        }
        foreach ([[$this->username, $this->password], [rawurlencode($this->username), rawurlencode($this->password)]] as [$u, $p]) {
            if (str_contains($url, '/'.$u.'/'.$p.'/')) {
                return true;
            }
        }
        $q = parse_url($url, PHP_URL_QUERY);
        if (is_string($q) && $q !== '') {
            parse_str($q, $params);
            if (($params['username'] ?? null) === $this->username && ($params['password'] ?? null) === $this->password) {
                return true;
            }
        }

        return false;
    }
}
