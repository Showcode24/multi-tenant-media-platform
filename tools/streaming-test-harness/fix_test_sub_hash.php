<?php
// Phase 2D fixture fix: bcrypt-hash the password column of the two TEMPORARY test accounts only (ids 2,3, username p2d_test_*).
require __DIR__.'/../xtream-local/vendor/autoload.php';
$app = require __DIR__.'/../xtream-local/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$map = ['p2d_test_a' => 'p2d-pass-a', 'p2d_test_b' => 'p2d-pass-b'];
foreach (App\Models\Subscriber::whereIn('id', [2, 3])->get() as $s) {
    if (! isset($map[$s->username])) { echo "skip id {$s->id}\n"; continue; }
    Illuminate\Support\Facades\DB::table('subscribers')->where('id', $s->id)->update(['password' => Illuminate\Support\Facades\Hash::make($map[$s->username])]);
    echo "hashed id {$s->id}\n";
}
