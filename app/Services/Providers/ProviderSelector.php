<?php

namespace App\Services\Providers;

use App\Models\ProviderLine;
use App\Services\Streaming\StreamAdmission;
use Illuminate\Support\Facades\Cache;

/**
 * Orders the provider lines that carry a requested title. Every candidate stays in the list (a refused or
 * failed one is followed by the next); the order decides which is tried first:
 *
 *   1. the line this player is already bound to for this title (seeks stay on the same file/provider);
 *   2. usable lines before lines in failure cool-down, before unhealthy lines;
 *   3. lines with a free connection slot before full ones;
 *   4. least active connections;
 *   5. priority (lower first), then weight (higher first), then line id.
 */
class ProviderSelector
{
    /**
     * @param  list<array{endpoint: ProviderEndpoint}>  $candidates
     * @return list<array>
     */
    public function order(array $candidates, ?string $stickyGateKey = null): array
    {
        $rows = [];
        foreach ($candidates as $i => $cand) {
            /** @var ProviderEndpoint|null $e */
            $e = $cand['endpoint'] ?? null;
            $gateKey = $cand['gateKey'];
            $max = (int) $cand['slots'];
            $active = $this->activeConnections($gateKey, $max);
            $cand['active'] = $active;
            $rows[] = [
                'sort' => [
                    $stickyGateKey !== null && $gateKey === $stickyGateKey ? 0 : 1,
                    $this->healthRank($e, $gateKey),
                    $active >= $max ? 1 : 0,
                    $active,
                    $e?->priority ?? 100,
                    -($e?->weight ?? 1),
                    $e?->lineId ?? PHP_INT_MAX,
                    $i,
                ],
                'cand' => $cand,
            ];
        }
        usort($rows, fn ($a, $b) => $a['sort'] <=> $b['sort']);

        return array_map(fn ($r) => $r['cand'], $rows);
    }

    private function healthRank(?ProviderEndpoint $e, string $gateKey): int
    {
        if ($e && $e->health === ProviderLine::HEALTH_UNHEALTHY) {
            return 2;
        }

        return self::inCooldown($gateKey) ? 1 : 0;
    }

    public function activeConnections(string $gateKey, int $slots): int
    {
        try {
            return StreamAdmission::make($gateKey, $slots)->activeConnections();
        } catch (\Throwable $e) {
            return $slots; // unknown: treat as full
        }
    }

    /** After a failure before the first byte, prefer other lines for a while (does not exclude the line). */
    public static function startCooldown(string $gateKey): void
    {
        $seconds = (int) config('services.xtream.failover.cooldown_seconds', 60);
        if ($seconds > 0) {
            try {
                Cache::put('provider_cooldown_'.$gateKey, time() + $seconds, $seconds);
            } catch (\Throwable $e) {
            }
        }
    }

    public static function inCooldown(string $gateKey): bool
    {
        try {
            return (int) Cache::get('provider_cooldown_'.$gateKey, 0) > time();
        } catch (\Throwable $e) {
            return false;
        }
    }
}
