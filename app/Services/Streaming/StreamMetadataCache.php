<?php

namespace App\Services\Streaming;

/**
 * Trusted size/type of an upstream entity, learned ONLY from a successful provider response received by
 * this application (never from client input or catalogue data). Used to answer a seek with early headers
 * before the provider is contacted, and to answer HEAD / unsatisfiable ranges locally.
 *
 * Stored as small JSON files in the gate directory. The key is a hash of (kind, full target URL), so
 * no URL or credential is written to disk. Any failure to read or write simply means "no metadata"
 * (= no early headers), which is the safe direction.
 */
final class StreamMetadataCache
{
    public function __construct(
        private string $dir,
        private int $ttlSeconds = 21600,
        private int $cooloffSeconds = 3600,
    ) {}

    public static function make(): self
    {
        $cfg = (array) config('services.xtream.gate', []);

        return new self(
            rtrim(UpstreamConnectionGate::directory(), '/\\').DIRECTORY_SEPARATOR.'meta',
            (int) ($cfg['metadata_ttl'] ?? 21600),
            (int) ($cfg['metadata_cooloff'] ?? 3600),
        );
    }

    public function key(string $kind, string $targetUrl): string
    {
        return hash('sha256', $kind."\n".$targetUrl);
    }

    /**
     * @return array{size: int, type: string, learned_at: int}|null
     */
    public function get(string $key): ?array
    {
        $rec = $this->read($key);
        if (! $rec || isset($rec['blocked_until'])) {
            return null;
        }
        if (! isset($rec['size'], $rec['type'], $rec['learned_at']) || ! is_int($rec['size']) || $rec['size'] <= 0
            || ! is_string($rec['type']) || $rec['type'] === '') {
            return null;
        }
        if (time() - (int) $rec['learned_at'] > $this->ttlSeconds) {
            return null;
        }

        return $rec;
    }

    /**
     * Learn from a final (post-redirect) provider answer. $headers: lower-case name => raw value.
     * Returns 'learned' | 'unchanged' | 'conflict' | 'ignored' | 'blocked'.
     */
    public function learn(string $key, int $status, array $headers): string
    {
        $size = null;
        if ($status === 206) {
            $cr = $headers['content-range'] ?? null;
            if ($cr !== null && preg_match('#^\s*bytes\s+(\d{1,18})-(\d{1,18})/(\d{1,18})\s*$#i', $cr, $m)) {
                [$a, $b, $s] = [(int) $m[1], (int) $m[2], (int) $m[3]];
                if ($s > 0 && $a <= $b && $b < $s) {
                    $size = $s;
                }
            }
        } elseif ($status === 200) {
            $cl = isset($headers['content-length']) ? trim($headers['content-length']) : '';
            $enc = strtolower(trim($headers['content-encoding'] ?? ''));
            if ($cl !== '' && ctype_digit($cl) && strlen($cl) <= 18 && (int) $cl > 0 && ($enc === '' || $enc === 'identity')) {
                $size = (int) $cl;
            }
        }

        // The MIME type is never invented: without one from the provider there is nothing trustworthy to store.
        $type = trim((string) ($headers['content-type'] ?? ''));
        if ($size === null || $type === '') {
            return 'ignored';
        }

        $existing = $this->read($key);
        if ($existing && isset($existing['blocked_until']) && $existing['blocked_until'] > time()) {
            return 'blocked';
        }
        if ($existing && isset($existing['size'], $existing['type']) && ! isset($existing['blocked_until'])
            && time() - (int) ($existing['learned_at'] ?? 0) <= $this->ttlSeconds) {
            if ($existing['size'] === $size && $existing['type'] === $type) {
                return 'unchanged';
            }
            $this->invalidate($key);

            return 'conflict';
        }

        $this->write($key, ['size' => $size, 'type' => $type, 'learned_at' => time()]);

        return 'learned';
    }

    /** Forget the metadata and block early headers for this entity for the cool-off period. */
    public function invalidate(string $key): void
    {
        $this->write($key, ['blocked_until' => time() + $this->cooloffSeconds]);
    }

    private function path(string $key): string
    {
        return $this->dir.DIRECTORY_SEPARATOR.$key.'.json';
    }

    private function read(string $key): ?array
    {
        $raw = @file_get_contents($this->path($key));
        if ($raw === false || $raw === '') {
            return null;
        }
        $rec = json_decode($raw, true);

        return is_array($rec) ? $rec : null;
    }

    private function write(string $key, array $rec): void
    {
        try {
            if (! is_dir($this->dir)) {
                @mkdir($this->dir, 0700, true);
            }
            $tmp = $this->path($key).'.'.bin2hex(random_bytes(4)).'.tmp';
            if (@file_put_contents($tmp, json_encode($rec)) === false) {
                return;
            }
            if (! @rename($tmp, $this->path($key))) {
                @unlink($tmp);
            }
        } catch (\Throwable $e) {
        }
    }
}
