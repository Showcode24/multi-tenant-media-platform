<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One upstream provider ACCOUNT. Credentials are encrypted at rest (Laravel Crypt / APP_KEY) and are
 * never serialised: toArray() exposes only a masked username hint.
 *
 * account_fingerprint = HMAC(APP_KEY, lower(username) + password). It is unique, so the same account
 * cannot be configured twice under different host names (which would double its connection limit).
 */
class ProviderLine extends Model
{
    public const HEALTH_UNKNOWN = 'unknown';

    public const HEALTH_HEALTHY = 'healthy';

    public const HEALTH_UNHEALTHY = 'unhealthy';

    protected $fillable = [
        'name', 'base_url', 'username', 'password', 'max_connections', 'enabled', 'priority', 'weight', 'notes',
    ];

    protected $hidden = ['username', 'password', 'account_fingerprint', 'imported_source_url'];

    protected $appends = ['username_hint', 'gate_key'];

    protected function casts(): array
    {
        return [
            'username' => 'encrypted',
            'password' => 'encrypted',
            'imported_source_url' => 'encrypted',
            'enabled' => 'boolean',
            'max_connections' => 'integer',
            'priority' => 'integer',
            'weight' => 'integer',
            'consecutive_failures' => 'integer',
            'health_latency_ms' => 'integer',
            'provider_max_connections' => 'integer',
            'provider_active_connections' => 'integer',
            'provider_expires_at' => 'datetime',
            'last_checked_at' => 'datetime',
            'last_success_at' => 'datetime',
            'last_failure_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (ProviderLine $line) {
            $line->base_url = self::normalizeBaseUrl((string) $line->base_url);
            if ($line->isDirty('username') || $line->isDirty('password') || ! $line->account_fingerprint) {
                $line->account_fingerprint = self::fingerprint((string) $line->username, (string) $line->password);
            }
        });
    }

    public static function fingerprint(string $username, string $password): string
    {
        return hash_hmac('sha256', strtolower(trim($username))."\n".$password, (string) config('app.key'));
    }

    /** scheme://host[:port] with no path, query or user info. */
    public static function normalizeBaseUrl(string $url): string
    {
        $url = trim($url);
        if ($url !== '' && ! preg_match('#^https?://#i', $url)) {
            $url = 'http://'.$url;
        }
        $p = parse_url($url);
        if (! is_array($p) || empty($p['host'])) {
            return rtrim($url, '/');
        }

        return strtolower($p['scheme'] ?? 'http').'://'.strtolower($p['host']).(! empty($p['port']) ? ':'.$p['port'] : '');
    }

    public function getUsernameHintAttribute(): string
    {
        try {
            $u = (string) $this->username;
        } catch (\Throwable $e) {
            return '(unreadable: APP_KEY changed?)';
        }
        if ($u === '') {
            return '';
        }

        return mb_strlen($u) <= 4 ? str_repeat('•', mb_strlen($u)) : mb_substr($u, 0, 2).'•••'.mb_substr($u, -1);
    }

    /** Lock key of this account's connection gate (by line, never by host). */
    public function getGateKeyAttribute(): string
    {
        return 'line-'.$this->id;
    }

    /** ['host' => ..., 'username' => ..., 'password' => ...] for building provider URLs (server-side only). */
    public function upstreamConfig(): array
    {
        return ['host' => rtrim((string) $this->base_url, '/'), 'username' => (string) $this->username, 'password' => (string) $this->password];
    }

    public function isUsable(): bool
    {
        return $this->enabled;
    }

    public function catalogSources(): HasMany
    {
        return $this->hasMany(CatalogItemSource::class);
    }

    public function sessions(): HasMany
    {
        return $this->hasMany(StreamSession::class);
    }
}
