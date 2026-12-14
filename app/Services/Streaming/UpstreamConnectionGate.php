<?php

namespace App\Services\Streaming;

/**
 * The provider account's single connection slot, enforced by an operating-system file lock.
 *
 * - "gate" lock file: held (LOCK_EX) for the whole life of an upstream stream connection. This is the
 *   guarantee. The OS releases it if the holding process dies.
 * - "meta" lock file: held only for a few milliseconds while an admission decision is made or the
 *   holder/intent records are changed. Never held while waiting or streaming.
 *
 * Lock key: ONE fixed key for the whole installation ("account"). It deliberately does not depend on
 * the provider host, IP, port or URL, so host aliases, redirects or content items pointing at another
 * name for the same provider can never obtain a second lock. (Operational rule: one provider account
 * per installation.)
 *
 * The directory is outside the web root, outside storage/framework/cache, and lock files are never
 * deleted (deleting a held lock file would let a new file be locked independently).
 */
final class UpstreamConnectionGate
{
    public const KEY = 'account';

    /** @var resource|null */
    private $gateHandle = null;

    public function __construct(private string $dir, private string $key = self::KEY) {}

    public static function directory(): string
    {
        $dir = (string) (config('services.xtream.gate.dir') ?? '');

        return $dir !== '' ? $dir : storage_path('stream-gate');
    }

    /** @throws \RuntimeException when the lock directory cannot be used (callers fail closed). */
    public static function make(): self
    {
        $gate = new self(self::directory());
        $gate->ensureUsable();

        return $gate;
    }

    public function dir(): string
    {
        return $this->dir;
    }

    public function key(): string
    {
        return $this->key;
    }

    public function ensureUsable(): void
    {
        if (! is_dir($this->dir) && ! @mkdir($this->dir, 0700, true) && ! is_dir($this->dir)) {
            throw new \RuntimeException('stream gate directory unavailable');
        }
        foreach (['gate', 'meta'] as $kind) {
            $fh = @fopen($this->lockPath($kind), 'c');
            if ($fh === false) {
                throw new \RuntimeException('stream gate lock file unavailable');
            }
            fclose($fh);
        }
    }

    /**
     * Run $fn while holding the short-lived meta lock (blocking; it is only ever held for milliseconds).
     */
    public function withMeta(callable $fn)
    {
        $fh = @fopen($this->lockPath('meta'), 'c');
        if ($fh === false) {
            throw new \RuntimeException('stream gate meta lock unavailable');
        }
        try {
            if (! flock($fh, LOCK_EX)) {
                throw new \RuntimeException('stream gate meta lock failed');
            }

            return $fn();
        } finally {
            @flock($fh, LOCK_UN);
            fclose($fh);
        }
    }

    /** Non-blocking attempt to take the account slot. */
    public function tryAcquire(): bool
    {
        if ($this->gateHandle !== null) {
            return true;
        }
        $fh = @fopen($this->lockPath('gate'), 'c');
        if ($fh === false) {
            throw new \RuntimeException('stream gate lock unavailable');
        }
        if (flock($fh, LOCK_EX | LOCK_NB)) {
            $this->gateHandle = $fh;

            return true;
        }
        fclose($fh);

        return false;
    }

    public function isHeld(): bool
    {
        return $this->gateHandle !== null;
    }

    /** Idempotent. Callers must have destroyed the upstream cURL handle first. */
    public function release(): bool
    {
        if ($this->gateHandle === null) {
            return false;
        }
        $fh = $this->gateHandle;
        $this->gateHandle = null;
        @flock($fh, LOCK_UN);
        @fclose($fh);

        return true;
    }

    private function lockPath(string $kind): string
    {
        return $this->dir.DIRECTORY_SEPARATOR.$this->key.'.'.$kind.'.lock';
    }
}
