<?php

namespace App\Services\Streaming;

/**
 * Who holds each slot of an account, which request is the newest one for each player, and which holders
 * have been superseded. It coordinates intent only; the OS locks in UpstreamConnectionGate are the sole
 * authority for "may open an upstream connection".
 *
 * - Holder records are per account and slot ("{key}.holder.{slot}.json").
 * - Latest-intent and supersede records are global ("_intent.*", "_sup.*"): a player is one player
 *   whichever provider account serves it, so its newest request can stop its previous stream anywhere.
 *
 * Records are read and written ONLY while the global meta lock is held, so a decision always sees the
 * record written by the process that really owns a slot. A stale record left by a crashed process is
 * harmless: its slot lock was released by the OS, the next tryAcquire() succeeds and overwrites it.
 *
 * Supersede markers are separate empty files (read without the meta lock by the running relay).
 */
final class StreamIntentRegistry
{
    private const PRUNE_AFTER_SECONDS = 21600;

    private const GLOBAL = '_';

    public function __construct(private string $dir, private string $key = UpstreamConnectionGate::KEY) {}

    public static function forGate(UpstreamConnectionGate $gate): self
    {
        return new self($gate->dir(), $gate->key());
    }

    /** First holder of this account (compatibility helper for the single-slot case). */
    public function holder(): ?array
    {
        $all = $this->holders();

        return $all ? reset($all) : null;
    }

    /** @return array<int, array> slot => holder record, for this account */
    public function holders(): array
    {
        $out = [];
        foreach (glob($this->dir.DIRECTORY_SEPARATOR.$this->key.'.holder.*.json') ?: [] as $f) {
            if (! preg_match('/\.holder\.(\d+)\.json$/', $f, $m)) {
                continue;
            }
            $rec = $this->readRecord($f);
            if ($rec) {
                $out[(int) $m[1]] = $rec;
            }
        }
        ksort($out);

        return $out;
    }

    /** @return list<array> holder records of every account, each with 'gate_key' */
    public function allHolders(): array
    {
        $out = [];
        foreach (glob($this->dir.DIRECTORY_SEPARATOR.'*.holder.*.json') ?: [] as $f) {
            if (! preg_match('/([a-z0-9][a-z0-9_-]*)\.holder\.(\d+)\.json$/', $f, $m)) {
                continue;
            }
            $rec = $this->readRecord($f);
            if ($rec) {
                $out[] = $rec + ['gate_key' => $m[1], 'slot' => (int) $m[2]];
            }
        }

        return $out;
    }

    public function setHolder(array $record, int $slot = 0): void
    {
        $this->putPath($this->holderPath($slot), json_encode($record));
    }

    public function clearHolderIf(string $token): void
    {
        foreach ($this->holders() as $slot => $h) {
            if ($h['token'] === $token) {
                @unlink($this->holderPath($slot));
            }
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
            glob($this->dir.DIRECTORY_SEPARATOR.self::GLOBAL.'sup.*') ?: [],
            glob($this->dir.DIRECTORY_SEPARATOR.self::GLOBAL.'intent.*') ?: []
        ) as $f) {
            if (@filemtime($f) !== false && @filemtime($f) < $limit) {
                @unlink($f);
            }
        }
    }

    private function readRecord(string $file): ?array
    {
        $raw = @file_get_contents($file);
        $rec = $raw ? json_decode($raw, true) : null;

        return is_array($rec) && isset($rec['token'], $rec['owner'], $rec['player']) ? $rec : null;
    }

    private function holderPath(int $slot): string
    {
        return $this->dir.DIRECTORY_SEPARATOR.$this->key.'.holder.'.$slot.'.json';
    }

    private function intentPath(string $player): string
    {
        return $this->dir.DIRECTORY_SEPARATOR.self::GLOBAL.'intent.'.substr(hash('sha256', $player), 0, 24);
    }

    private function supersedePath(string $token): string
    {
        return $this->dir.DIRECTORY_SEPARATOR.self::GLOBAL.'sup.'.preg_replace('/[^a-f0-9]/', '', $token);
    }

    private function putPath(string $path, string $content): void
    {
        if (@file_put_contents($path, $content) === false) {
            throw new \RuntimeException('stream intent registry not writable');
        }
    }
}
