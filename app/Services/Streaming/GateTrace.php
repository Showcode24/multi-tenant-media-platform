<?php

namespace App\Services\Streaming;

/**
 * Optional event trace for testing the gate. OFF unless the process environment variable
 * XTREAM_GATE_TRACE names a file (set only on local test workers; never in .env).
 *
 * Each line: {"t_ns": hrtime, "pid", "ev", ...fields}. hrtime() is the OS monotonic counter (on
 * Windows the QueryPerformanceCounter, the same clock Python's perf_counter uses), so events from
 * several PHP workers and the test harness can be ordered on one clock.
 * Never pass URLs, hosts, credentials or tokens from the provider into fields.
 */
final class GateTrace
{
    private static ?string $file = null;

    private static bool $resolved = false;

    public static function enabled(): bool
    {
        if (! self::$resolved) {
            $f = getenv('XTREAM_GATE_TRACE');
            self::$file = is_string($f) && $f !== '' ? $f : null;
            self::$resolved = true;
        }

        return self::$file !== null;
    }

    public static function ev(string $event, array $fields = []): void
    {
        if (! self::enabled()) {
            return;
        }
        $rec = ['t_ns' => hrtime(true), 'pid' => getmypid(), 'ev' => $event] + $fields;
        @file_put_contents(self::$file, json_encode($rec, JSON_UNESCAPED_SLASHES)."\n", FILE_APPEND | LOCK_EX);
    }

    /**
     * Test-only fault injection: honoured only when XTREAM_GATE_FAULTS=1 is set in the worker's process
     * environment, via the request header X-Gate-Fault. Returns the fault name or null.
     */
    public static function fault(?\Illuminate\Http\Request $request): ?string
    {
        if (getenv('XTREAM_GATE_FAULTS') !== '1' || ! $request) {
            return null;
        }
        $f = (string) $request->header('X-Gate-Fault', '');

        return preg_match('/^[a-z_]{1,40}$/', $f) ? $f : null;
    }
}
