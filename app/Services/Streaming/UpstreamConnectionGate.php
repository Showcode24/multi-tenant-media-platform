<?php

namespace App\Services\Streaming;

/**
 * Connection slots of ONE provider account, enforced by operating-system file locks.
 *
 * - Slot lock files "{key}.gate.lock", "{key}.gate.1.lock", ...: one is held (LOCK_EX) for the whole life
 *   of an upstream stream connection. This is the guarantee. The OS releases it if the process dies.
 * - One global meta lock "_admission.meta.lock": held only for milliseconds while an admission decision is
 *   made or holder/intent records change (for every account, so a player's newer request can supersede its
 *   older stream even when that one runs on another account). Never held while waiting or streaming.
 *
 * Key: "account" for the legacy single-provider configuration (.env), "line-{id}" for provider lines. It
 * never depends on the provider host, IP, port or URL, so host aliases or redirects cannot obtain extra
 * slots (and the same account cannot be stored twice as a line: see ProviderLine::fingerprint()).
 *
 * A slot is only granted while the number of locked slot files (all of them, not only the first $slots)
 * is below $slots, so lowering a limit while streams run can never let the account exceed it.
 *
 * Scope: one host. The lock directory must be on local disk shared by every PHP worker of the installation;
 * several app servers need a distributed implementation (not provided).
 *
 * The directory is outside the web root and lock files are never deleted (deleting a held lock file would
 * let a new file be locked independently).
 */
final class UpstreamConnectionGate
{
    public const KEY = 'account';

    private const META = '_admission';

    /** @var resource|null */
    private $gateHandle = null;

    private ?int $heldSlot = null;

    private int $slots;

    public function __construct(private string $dir, private string $key = self::KEY, int $slots = 1)
    {
        if (! preg_match('/^[a-z0-9][a-z0-9_-]{0,39}$/', $key)) {
            throw new \InvalidArgumentException('invalid gate key');
        }
        $this->slots = max(1, min(1000, $slots));
    }

    public static function directory(): string
    {
        $dir = (string) (config('services.xtream.gate.dir') ?? '');

        return $dir !== '' ? $dir : storage_path('stream-gate');
    }

    /** @throws \RuntimeException when the lock directory cannot be used (callers fail closed). */
    public static function make(string $key = self::KEY, int $slots = 1): self
    {
        $gate = new self(self::directory(), $key, $slots);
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

    public function slots(): int
    {
        return $this->slots;
    }

    public function ensureUsable(): void
    {
        if (! is_dir($this->dir) && ! @mkdir($this->dir, 0700, true) && ! is_dir($this->dir)) {
            throw new \RuntimeException('stream gate directory unavailable');
        }
        foreach ([$this->metaPath(), $this->lockPath(0)] as $path) {
            $fh = @fopen($path, 'c');
            if ($fh === false) {
                throw new \RuntimeException('stream gate lock file unavailable');
            }
            fclose($fh);
        }
    }

    /**
     * Run $fn while holding the short-lived global meta lock (blocking; only ever held for milliseconds).
     */
    public function withMeta(callable $fn)
    {
        $fh = @fopen($this->metaPath(), 'c');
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

    /** Non-blocking attempt to take one of the account's slots. Call under the meta lock. */
    public function tryAcquire(): bool
    {
        if ($this->gateHandle !== null) {
            return true;
        }
        if ($this->activeCount() >= $this->slots) {
            return false;
        }
        for ($k = 0; $k < $this->slots; $k++) {
            $fh = @fopen($this->lockPath($k), 'c');
            if ($fh === false) {
                throw new \RuntimeException('stream gate lock unavailable');
            }
            if (flock($fh, LOCK_EX | LOCK_NB)) {
                $this->gateHandle = $fh;
                $this->heldSlot = $k;

                return true;
            }
            fclose($fh);
        }

        return false;
    }

    /**
     * Number of this account's slot files that are locked right now (this instance's own slot included).
     * Call under the meta lock: slots are only taken under it, so probing cannot make a taker fail.
     */
    public function activeCount(): int
    {
        $count = 0;
        foreach ($this->slotFiles() as $k => $path) {
            if ($this->heldSlot === $k) {
                $count++;

                continue;
            }
            $fh = @fopen($path, 'c');
            if ($fh === false) {
                $count++; // unknown state counts as busy (fail closed)

                continue;
            }
            if (flock($fh, LOCK_EX | LOCK_NB)) {
                flock($fh, LOCK_UN);
            } else {
                $count++;
            }
            fclose($fh);
        }

        return $count;
    }

    public function isHeld(): bool
    {
        return $this->gateHandle !== null;
    }

    public function heldSlot(): ?int
    {
        return $this->heldSlot;
    }

    /** Idempotent. Callers must have destroyed the upstream cURL handle first. */
    public function release(): bool
    {
        if ($this->gateHandle === null) {
            return false;
        }
        $fh = $this->gateHandle;
        $this->gateHandle = null;
        $this->heldSlot = null;
        @flock($fh, LOCK_UN);
        @fclose($fh);

        return true;
    }

    /** @return array<int, string> slot number => existing lock file of this key */
    private function slotFiles(): array
    {
        $files = [0 => $this->lockPath(0)];
        foreach (glob($this->dir.DIRECTORY_SEPARATOR.$this->key.'.gate.*.lock') ?: [] as $f) {
            if (preg_match('/\.gate\.(\d+)\.lock$/', $f, $m)) {
                $files[(int) $m[1]] = $f;
            }
        }
        ksort($files);

        return $files;
    }

    private function lockPath(int $slot): string
    {
        return $this->dir.DIRECTORY_SEPARATOR.$this->key.($slot === 0 ? '.gate.lock' : '.gate.'.$slot.'.lock');
    }

    private function metaPath(): string
    {
        return $this->dir.DIRECTORY_SEPARATOR.self::META.'.meta.lock';
    }
}
