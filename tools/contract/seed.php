<?php
// Contract-run fixtures in the throwaway database: two provider lines on the local fake providers, one subscriber,
// one local live channel. Dummy credentials only. Usage: php seed.php <app_root> <fake1_port> <fake2_port>
require $argv[1].'/vendor/autoload.php';
$app = require $argv[1].'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
use App\Models\ContentItem;
use App\Models\ProviderLine;
use App\Models\Subscriber;
use Illuminate\Support\Facades\Hash;

if (config('database.default') !== 'sqlite') {
    fwrite(STDERR, "refusing: not the throwaway SQLite database\n");
    exit(1);
}
$l1 = ProviderLine::create(['name' => 'Contract One', 'base_url' => 'http://127.0.0.1:'.$argv[2], 'username' => 'contractone',
    'password' => 'contractonepw', 'max_connections' => 1, 'enabled' => true, 'priority' => 10]);
$l2 = ProviderLine::create(['name' => 'Contract Two', 'base_url' => 'http://127.0.0.1:'.$argv[3], 'username' => 'contracttwo',
    'password' => 'contracttwopw', 'max_connections' => 1, 'enabled' => true, 'priority' => 20]);
Subscriber::create(['name' => 'Contract Viewer', 'username' => 'viewer', 'password' => Hash::make('viewerpw'),
    'status' => 'active', 'expires_at' => '2030-01-01 00:00:00', 'max_connections' => 1]);
ContentItem::create(['name' => 'Local Channel', 'content_type' => 'live_tv', 'category' => 'Local', 'status' => 'active',
    'stream_url' => 'http://127.0.0.1:'.$argv[2].'/live/contractone/contractonepw/8880001.ts']);
echo json_encode(['lines' => [$l1->id, $l2->id]]), "\n";
