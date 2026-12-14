<?php

namespace App\Services\Streaming;

/**
 * Admission protocol (Phase 2C design review §2.2), per provider account: the OS locks (exclusivity and
 * the account's connection limit) plus the intent registry (who may wait for a slot). Every decision is
 * made while holding the global meta lock.
 *
 * Player identity = owner (authenticated subscriber key) + client fingerprint (hash of IP + User-Agent).
 *
 * - A free slot (fewer locked slots than the account's limit) is taken at once. Any other stream of the
 *   same player, on any account, is told to stop (newest request wins; provider switching included).
 * - No free slot and a holder on this account is the SAME player: supersede it and wait for its slot.
 * - No free slot otherwise: refused (the caller may try another provider line).
 */
final class StreamAdmission
{
    public const ACQUIRED = 'acquired';

    public const REFUSED = 'refused';

    public const WAIT = 'wait';

    public const SUPERSEDED = 'superseded';

    public const WAITING = 'waiting';

    public function __construct(
        private UpstreamConnectionGate $gate,
        private StreamIntentRegistry $registry,
    ) {}

    public static function make(string $key = UpstreamConnectionGate::KEY, int $slots = 1): self
    {
        $gate = UpstreamConnectionGate::make($key, $slots);

        return new self($gate, StreamIntentRegistry::forGate($gate));
    }

    public function registry(): StreamIntentRegistry
    {
        return $this->registry;
    }

    public function gate(): UpstreamConnectionGate
    {
        return $this->gate;
    }

    public function holdsGate(): bool
    {
        return $this->gate->isHeld();
    }

    /** Locked slots of this account right now. */
    public function activeConnections(): int
    {
        return (int) $this->gate->withMeta(fn () => $this->gate->activeCount());
    }

    /**
     * First admission attempt: acquired (a slot was free), wait (no free slot, but this player holds one of
     * this account's slots: newest intent set, holder told to stop) or refused.
     */
    public function enter(string $token, string $owner, string $player, array $info = [], bool $mayWait = true): string
    {
        return $this->gate->withMeta(function () use ($token, $owner, $player, $info, $mayWait) {
            if ($this->gate->tryAcquire()) {
                $this->takeOver($token, $owner, $player, $info);
                $this->registry->prune();

                return self::ACQUIRED;
            }

            $own = null;
            foreach ($this->registry->holders() as $holder) {
                if ($holder['owner'] === $owner && $holder['player'] === $player) {
                    $own = $holder;
                    break;
                }
            }
            if (! $own || ! $mayWait) {
                return self::REFUSED;
            }

            // Same player (a seek, probe or item change): newest intent wins.
            $this->registry->setLatestIntent($player, $token);
            $this->registry->markSuperseded($own['token']);

            return self::WAIT;
        });
    }

    /** One waiting step: acquired, superseded (a newer request of this player exists), refused, or waiting. */
    public function poll(string $token, string $owner, string $player, array $info = []): string
    {
        return $this->gate->withMeta(function () use ($token, $owner, $player, $info) {
            if ($this->registry->latestIntent($player) !== $token) {
                return self::SUPERSEDED;
            }
            if ($this->gate->tryAcquire()) {
                $this->takeOver($token, $owner, $player, $info);

                return self::ACQUIRED;
            }
            foreach ($this->registry->holders() as $holder) {
                if ($holder['player'] === $player) {
                    return self::WAITING; // our previous stream is still closing
                }
            }

            // The slot was taken by someone else in between: never bypass it.
            return self::REFUSED;
        });
    }

    /**
     * Release, in this order, under the meta lock: clear this request's records, then unlock the slot.
     * Idempotent. The caller guarantees the upstream cURL handle no longer exists.
     *
     * @return bool true if a slot was held and has now been released
     */
    public function leave(string $token, string $player): bool
    {
        return $this->gate->withMeta(function () use ($token, $player) {
            $wasHeld = $this->gate->isHeld();
            if ($wasHeld) {
                $this->registry->clearHolderIf($token);
            }
            $this->registry->clearLatestIntentIf($player, $token);
            $this->registry->clearSuperseded($token);
            $this->gate->release();

            return $wasHeld;
        });
    }

    /** Last resort when the records cannot be updated: free the slot itself (stale records are harmless). */
    public function releaseGateOnly(): bool
    {
        return $this->gate->release();
    }

    private function takeOver(string $token, string $owner, string $player, array $info): void
    {
        $this->registry->setHolder([
            'token' => $token,
            'owner' => $owner,
            'player' => $player,
            'pid' => getmypid(),
            'kind' => $info['kind'] ?? null,
            'started' => microtime(true),
        ], (int) $this->gate->heldSlot());
        $this->registry->setLatestIntent($player, $token);

        // Newest request wins: any other stream of this player (other slot or other account) stops.
        foreach ($this->registry->allHolders() as $other) {
            if ($other['player'] === $player && $other['token'] !== $token) {
                $this->registry->markSuperseded($other['token']);
            }
        }
    }
}
