<?php
// Phase 2D gate CLI (separate OS processes for T8/T9 and state checks). Uses the application's own classes.
//   hold <dir> <seconds> [owner]        acquire via StreamAdmission, print ACQUIRED <hrtime>, sleep, release
//   hammer <dir> <seconds> <id> <log>   repeatedly try the gate; append "id start_ns end_ns" for every hold
//   state <dir>                          is the gate free? leftover holder/intent/supersede files?
require 'C:/Users/user/AppData/Local/Temp/claude/s/895620537638/scratchpad/xtream-local/vendor/autoload.php';

use App\Services\Streaming\StreamAdmission;
use App\Services\Streaming\StreamIntentRegistry;
use App\Services\Streaming\UpstreamConnectionGate;

[$cmd, $dir] = [$argv[1] ?? '', $argv[2] ?? ''];
$gate = new UpstreamConnectionGate($dir);
$gate->ensureUsable();

if ($cmd === 'hold') {
    $adm = new StreamAdmission($gate, StreamIntentRegistry::forGate($gate));
    $owner = $argv[4] ?? 'cli_holder';
    $token = bin2hex(random_bytes(12));
    $deadline = microtime(true) + 30;
    while (($s = $adm->enter($token, $owner, $owner.'|cli', ['kind' => 'cli'])) !== StreamAdmission::ACQUIRED) {
        if (microtime(true) > $deadline) { echo "TIMEOUT\n"; exit(2); }
        usleep(20000);
    }
    echo 'ACQUIRED '.hrtime(true).' pid='.getmypid()."\n";
    @ob_flush(); flush();
    usleep((int) ((float) $argv[3] * 1e6));
    $adm->leave($token, $owner.'|cli');
    echo 'RELEASED '.hrtime(true)."\n";
    exit(0);
}

if ($cmd === 'hammer') {
    [$seconds, $id, $log] = [(float) $argv[3], $argv[4], $argv[5]];
    $end = microtime(true) + $seconds;
    $lines = [];
    $tries = 0;
    while (microtime(true) < $end) {
        $tries++;
        if ($gate->tryAcquire()) {
            $a = hrtime(true);
            usleep(random_int(2000, 15000));
            $b = hrtime(true);
            $gate->release();
            $lines[] = "$id $a $b";
        } else {
            usleep(random_int(200, 2000));
        }
    }
    file_put_contents($log, implode("\n", $lines)."\n", FILE_APPEND | LOCK_EX);
    echo "id=$id tries=$tries holds=".count($lines)."\n";
    exit(0);
}

if ($cmd === 'state') {
    $free = $gate->tryAcquire();
    if ($free) {
        $gate->release();
    }
    $left = array_map('basename', array_values(array_filter(glob($dir.'/account.*') ?: [], fn ($f) => ! str_ends_with($f, '.lock'))));
    echo json_encode(['gate_free' => $free, 'leftover_records' => $left]), "\n";
    exit(0);
}

fwrite(STDERR, "unknown command\n");
exit(1);
