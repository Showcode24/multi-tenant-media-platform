<?php

namespace App\Services\Streaming;

/**
 * Admission protocol (Phase 2C design review §2.2), combining the OS lock (exclusivity) and the intent
 * registry (who may wait for it). Every decision is made while holding the gate's meta lock.
 *
 * Player identity = owner (authenticated subscriber key) + client fingerprint (hash of IP + User-Agent).
 * A request may only wait for, and supersede, a holder of the SAME player. Any other holder -> refused.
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

    public static function make(): self
    {
        $gate = UpstreamConnectionGate::make();

        return new self($gate, StreamIntentRegistry::forGate($gate));
    }

    public function registry(): StreamIntentRegistry
    {
        return $this->registry;
    }

    public function holdsGate(): bool
    {
        return $this->gate->isHeld();
    }

    /**
     * First admission attempt: acquired (gate was free), wait (same player holds it: newest intent set,
     * holder told to stop) or refused (anyone else holds it, or the holder is unknown).
     */
    public function enter(string $token, string $owner, string $player, array $info = [], bool $mayWait = true): string
    {
        return $this->gate->withMeta(function () use ($token, $owner, $player, $info, $mayWait) {
            if ($this->gate->tryAcquire()) {
                $this->takeOver($token, $owner, $player, $info);
                $this->registry->prune();

                return self::ACQUIRED;
            }

            $holder = $this->registry->holder();
            if (! $holder || $holder['owner'] !== $owner || $holder['player'] !== $player || ! $mayWait) {
                return self::REFUSED;
            }

            // Same player (a seek, probe or item change): newest intent wins.
            $this->registry->setLatestIntent($player, $token);
            $this->registry->markSuperseded($holder['token']);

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
            $holder = $this->registry->holder();
            if (! $holder || $holder['player'] !== $player) {
                // The slot was taken by someone else in between: never bypass it.
                return self::REFUSED;
            }

            return self::WAITING;
        });
    }

    /**
     * Release, in this order, under the meta lock: clear this request's records, then unlock the gate.
     * Idempotent. The caller guarantees the upstream cURL handle no longer exists.
     *
     * @return bool true if the gate was held and has now been released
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
        ]);
        $this->registry->setLatestIntent($player, $token);
    }
}
