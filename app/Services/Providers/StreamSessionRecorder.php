<?php

namespace App\Services\Providers;

use App\Models\StreamSession;

/**
 * Writes one stream_sessions row per upstream connection attempt. Never throws: statistics must not be
 * able to break or delay a stream beyond one small insert/update. No URLs, hosts or credentials.
 */
class StreamSessionRecorder
{
    public function enabled(): bool
    {
        return (bool) config('services.xtream.sessions.enabled', true);
    }

    public function start(?int $lineId, string $gateKey, $subscriber, string $kind, ?string $streamRef, ?string $providerStreamId, int $attempt): ?int
    {
        if (! $this->enabled()) {
            return null;
        }
        try {
            $owner = null;
            if ($subscriber && ! empty($subscriber->id)) {
                $owner = $subscriber->exists ? 's' : 'r';
            }

            return (int) StreamSession::create([
                'provider_line_id' => $lineId,
                'gate_key' => substr($gateKey, 0, 40),
                'subscriber_id' => $subscriber->id ?? null,
                'owner_type' => $owner,
                'kind' => substr($kind, 0, 12),
                'stream_ref' => $streamRef !== null ? substr($streamRef, 0, 32) : null,
                'provider_stream_id' => $providerStreamId !== null ? substr($providerStreamId, 0, 32) : null,
                'attempt' => max(1, min(255, $attempt)),
                'started_at' => now(),
            ])->id;
        } catch (\Throwable $e) {
            return null;
        }
    }

    public function finish(?int $id, string $outcome, ?array $result, ?float $firstByteAfter, ?string $failureReason = null): void
    {
        if (! $id) {
            return;
        }
        try {
            StreamSession::whereKey($id)->update([
                'ended_at' => now(),
                'outcome' => substr($outcome, 0, 40),
                'bytes' => (int) ($result['bytes'] ?? 0),
                'upstream_status' => ($result['http_code'] ?? 0) ?: null,
                'first_byte_ms' => $firstByteAfter !== null ? (int) round($firstByteAfter * 1000) : null,
                'failure_reason' => $failureReason !== null ? substr($failureReason, 0, 120) : null,
            ]);
        } catch (\Throwable $e) {
        }
    }
}
