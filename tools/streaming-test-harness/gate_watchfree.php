<?php
// Phase 2D closure check 1: wait until the account gate is HELD, then report (hrtime) the first instant it is FREE.
// Probing = LOCK_EX|LOCK_NB then immediate unlock (holds for microseconds). Usage: gate_watchfree.php <dir> <timeout_s> <log>
require 'C:/Users/user/AppData/Local/Temp/claude/s/895620537638/scratchpad/xtream-local/vendor/autoload.php';
use App\Services\Streaming\UpstreamConnectionGate;
[$dir, $timeout, $log] = [$argv[1], (float) $argv[2], $argv[3]];
$end = microtime(true) + $timeout; $sawHeld = false; $heldAt = null;
while (microtime(true) < $end) {
    $g = new UpstreamConnectionGate($dir);
    $free = $g->tryAcquire();
    if ($free) { $g->release(); }
    unset($g);
    if (! $free && ! $sawHeld) { $sawHeld = true; $heldAt = hrtime(true); }
    if ($free && $sawHeld) {
        file_put_contents($log, json_encode(['t_ns' => hrtime(true), 'ev' => 'os_lock_observed_free', 'held_seen_ns' => $heldAt, 'pid' => getmypid()])."\n", FILE_APPEND);
        echo "free\n"; exit(0);
    }
    usleep(1000);
}
echo $sawHeld ? "timeout_still_held\n" : "never_held\n"; exit(1);
