<?php

namespace App\Services\Streaming;

/**
 * Per-request state of one gated stream: identity, early-header plan, metadata learning, supersede
 * checks, and a WEAK reference to the cURL handle so release can prove the handle (and with it the
 * provider socket) no longer exists before the account lock is unlocked.
 */
final class StreamTransfer
{
    /** Resolved plan when early headers were sent: status, first, last, length, size, type. */
    public ?array $early = null;

    public bool $earlyVerified = false;

    public ?string $metaKey = null;

    public ?StreamMetadataCache $metaCache = null;

    public ?StreamIntentRegistry $registry = null;

    public bool $learnMetadata = false;

    public ?string $fault = null;

    public bool $finished = false;

    public ?string $callbackError = null;

    /** Non-sensitive fields repeated on every trace event of this request. */
    public array $traceFields = [];

    /** stream_sessions row of this attempt (null: not recorded). */
    public ?int $sessionId = null;

    public ?float $startedAt = null;

    public ?float $firstByteAt = null;

    private ?\WeakReference $handle = null;

    public function __construct(public string $token) {}

    public function attachHandle(\CurlHandle $ch): void
    {
        $this->handle = \WeakReference::create($ch);
    }

    public function handleAlive(): bool
    {
        return $this->handle !== null && $this->handle->get() !== null;
    }

    public function isSuperseded(): bool
    {
        return $this->registry !== null && $this->registry->isSuperseded($this->token);
    }

    /** Milliseconds from slot acquisition to the first body byte sent to the player, or null. */
    public function firstByteAfter(): ?int
    {
        return ($this->startedAt !== null && $this->firstByteAt !== null)
            ? (int) round(($this->firstByteAt - $this->startedAt) * 1000) : null;
    }
}
