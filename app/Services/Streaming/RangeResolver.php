<?php

namespace App\Services\Streaming;

/**
 * Single-range HTTP Range handling (RFC 9110 §14) for answers built from trusted metadata.
 *
 * Only "no Range" or exactly one well-formed byte range is eligible. Anything else (several ranges,
 * another unit, malformed syntax, first > last) is "ineligible": the request then takes the normal
 * path and the provider decides.
 */
final class RangeResolver
{
    /**
     * @return array{type: string, first?: int, last?: ?int, suffix?: int}
     *                                                                     type: none | single | suffix | ineligible
     */
    public static function parse(?string $header): array
    {
        if ($header === null || trim($header) === '') {
            return ['type' => 'none'];
        }

        $h = trim($header);
        if (preg_match('/^bytes=(\d{1,18})-(\d{0,18})$/i', $h, $m)) {
            $first = (int) $m[1];
            $last = $m[2] === '' ? null : (int) $m[2];
            if ($last !== null && $first > $last) {
                return ['type' => 'ineligible'];
            }

            return ['type' => 'single', 'first' => $first, 'last' => $last];
        }

        if (preg_match('/^bytes=-(\d{1,18})$/i', $h, $m)) {
            return ['type' => 'suffix', 'suffix' => (int) $m[1]];
        }

        return ['type' => 'ineligible'];
    }

    /**
     * Resolve a parsed range against the total size S (> 0).
     *
     * @return array{status: int, first?: int, last?: int, length: int, size: int}|null null when not eligible
     */
    public static function resolve(array $parsed, int $size): ?array
    {
        if ($size <= 0) {
            return null;
        }

        switch ($parsed['type']) {
            case 'none':
                return ['status' => 200, 'first' => 0, 'last' => $size - 1, 'length' => $size, 'size' => $size];

            case 'single':
                $first = $parsed['first'];
                if ($first >= $size) {
                    return ['status' => 416, 'length' => 0, 'size' => $size];
                }
                $last = $parsed['last'] === null ? $size - 1 : min($parsed['last'], $size - 1);

                return ['status' => 206, 'first' => $first, 'last' => $last, 'length' => $last - $first + 1, 'size' => $size];

            case 'suffix':
                $k = $parsed['suffix'];
                if ($k === 0) {
                    return ['status' => 416, 'length' => 0, 'size' => $size];
                }
                $first = $k >= $size ? 0 : $size - $k;

                return ['status' => 206, 'first' => $first, 'last' => $size - 1, 'length' => $size - $first, 'size' => $size];
        }

        return null;
    }

    /**
     * The absolute Range header to ask the provider for, for a resolved 200/206 plan.
     */
    public static function upstreamRange(array $plan): string
    {
        return $plan['last'] === $plan['size'] - 1
            ? 'bytes='.$plan['first'].'-'
            : 'bytes='.$plan['first'].'-'.$plan['last'];
    }

    /**
     * Does a provider answer carry exactly the bytes promised by $plan?
     * 206 with Content-Range "bytes first-last/size", or 200 with Content-Length = size for the whole entity.
     */
    public static function upstreamMatches(array $plan, int $status, ?string $contentRange, ?string $contentLength): bool
    {
        if ($status === 206) {
            if ($contentRange === null || ! preg_match('#^\s*bytes\s+(\d+)-(\d+)/(\d+)\s*$#i', $contentRange, $m)) {
                return false;
            }

            return (int) $m[1] === $plan['first'] && (int) $m[2] === $plan['last'] && (int) $m[3] === $plan['size'];
        }

        if ($status === 200) {
            return $plan['first'] === 0 && $plan['last'] === $plan['size'] - 1
                && $contentLength !== null && ctype_digit(trim($contentLength)) && (int) trim($contentLength) === $plan['size'];
        }

        return false;
    }
}
