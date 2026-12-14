<?php
// Phase 2D cleanup: delete ONLY the two temporary test subscribers (ids 2,3 with username p2d_test_*).
require __DIR__.'/../xtream-local/vendor/autoload.php';
$app = require __DIR__.'/../xtream-local/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
foreach (App\Models\Subscriber::whereIn('id', [2, 3])->get() as $s) {
    if (! str_starts_with((string) $s->username, 'p2d_test_')) { echo "SKIP id {$s->id} (not a test account)\n"; continue; }
    Illuminate\Support\Facades\DB::table('subscribers')->where('id', $s->id)->delete();
    echo "deleted id {$s->id}\n";
}
echo 'subscribers now: '.App\Models\Subscriber::count().'; test accounts left: '.App\Models\Subscriber::where('username', 'like', 'p2d_test_%')->count()."\n";
