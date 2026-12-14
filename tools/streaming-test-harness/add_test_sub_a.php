<?php
// Phase 2D: re-create the temporary test account A for one extra VLC stop run (removed afterwards by remove_test_subs.php).
require __DIR__.'/../xtream-local/vendor/autoload.php';
$app = require __DIR__.'/../xtream-local/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
use Illuminate\Support\Facades\DB;
DB::table('subscribers')->insert(['id' => 2, 'name' => 'P2D TEST ACCOUNT A (temporary, Phase 2D)', 'username' => 'p2d_test_a',
  'password' => Illuminate\Support\Facades\Hash::make('p2d-pass-a'), 'raw_password' => 'p2d-pass-a', 'status' => 'active',
  'expires_at' => now()->addDays(3), 'max_connections' => 1, 'created_at' => now(), 'updated_at' => now()]);
DB::table('subscribers')->insert(['id' => 3, 'name' => 'P2D TEST ACCOUNT B (temporary, Phase 2D)', 'username' => 'p2d_test_b',
  'password' => Illuminate\Support\Facades\Hash::make('p2d-pass-b'), 'raw_password' => 'p2d-pass-b', 'status' => 'active',
  'expires_at' => now()->addDays(3), 'max_connections' => 1, 'created_at' => now(), 'updated_at' => now()]);
echo 'inserted ids 2,3; subscribers now: '.App\Models\Subscriber::count()."\n";
