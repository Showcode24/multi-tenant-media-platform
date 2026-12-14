<?php

namespace App\Services\Streaming;

/**
 * Who currently holds the account slot, which request is the newest one for each player, and which
 * holders have been superseded. It coordinates intent only; the OS lock in UpstreamConnectionGate is
 * the sole authority for "may open an upstream connection".
 *
 * Holder and latest-intent records are read and written ONLY while the gate's meta lock is held, so a
 * decision always sees the record written by the process that really owns the gate. A stale record
 * left by a crashed process is harmless: its gate lock was released by the OS, the next requester's
 * tryAcquire() succeeds and overwrites the record.
 *
 * Supersede markers are separate empty files (read without the meta lock by the running relay).
 */
final class StreamIntentRegistry
{
    private const PRUNE_AFTER_SECONDS = 21600;

    public function __construct(private string $dir, private string $key = UpstreamConnectionGate::KEY) {}

    public static function forGate(UpstreamConnectionGate $gate): self
    {
        return new self($gate->dir(), $gate->key());
    }

    /** @return array{token: string, owner: string, player: string, pid: int, kind: ?string, started: float}|null */
    public function holder(): ?array
    {
        $raw = @file_get_contents($this->path('holder.json'));
        $rec = $raw ? json_decode($raw, true) : null;

        return is_array($rec) && isset($rec['token'], $rec['owner'], $rec['player']) ? $rec : null;
    }

    public function setHolder(array $record): void
    {
        $this->put('holder.json', json_encode($record));
    }

    public function clearHolderIf(string $token): void
    {
        $h = $this->holder();
        if ($h && $h['token'] === $token) {
            @unlink($this->path('holder.json'));
        }
    }

    public function latestIntent(string $player): ?string
    {
        $raw = @file_get_contents($this->intentPath($player));

        return $raw !== false && $raw !== '' ? trim($raw) : null;
    }

    public function setLatestIntent(string $player, string $token): void
    {
        $this->putPath($this->intentPath($player), $token);
    }

    public function clearLatestIntentIf(string $player, string $token): void
    {
        if ($this->latestIntent($player) === $token) {
            @unlink($this->intentPath($player));
        }
    }

    public function markSuperseded(string $token): void
    {
        $this->putPath($this->supersedePath($token), '');
    }

    public function isSuperseded(string $token): bool
    {
        $p = $this->supersedePath($token);
        clearstatcache(true, $p);

        return file_exists($p);
    }

    public function clearSuperseded(string $token): void
    {
        @unlink($this->supersedePath($token));
    }

    /** Remove leftovers of crashed requests (old supersede markers / intents). Called under the meta lock. */
    public function prune(): void
    {
        $limit = time() - self::PRUNE_AFTER_SECONDS;
        foreach (array_merge(
            glob($this->dir.DIRECTORY_SEPARATOR.$this->key.'.sup.*') ?: [],
            glob($this->dir.DIRECTORY_SEPARATOR.$this->key.'.intent.*') ?: []
        ) as $f) {
            if (@filemtime($f) !== false && @filemtime($f) < $limit) {
                @unlink($f);
            }
        }
    }

    private function path(string $name): string
    {
        return $this->dir.DIRECTORY_SEPARATOR.$this->key.'.'.$name;
    }

    private function intentPath(string $player): string
    {
        return $this->path('intent.'.substr(hash('sha256', $player), 0, 24));
    }

    private function supersedePath(string $token): string
    {
        return $this->path('sup.'.preg_replace('/[^a-f0-9]/', '', $token));
    }

    private function put(string $name, string $content): void
    {
        $this->putPath($this->path($name), $content);
    }

    private function putPath(string $path, string $content): void
    {
        if (@file_put_contents($path, $content) === false) {
            throw new \RuntimeException('stream intent registry not writable');
        }
    }
}
