<?php
// Prints booleans only: is this worker's effective provider host the "localhost" alias of the fake provider?
require __DIR__.'/../xtream-local/vendor/autoload.php';
$app = require __DIR__.'/../xtream-local/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$h = (string) config('services.xtream.host');
echo json_encode(['host_is_localhost_alias' => str_starts_with($h, 'http://localhost:18190'), 'host_is_ip_form' => str_starts_with($h, 'http://127.0.0.1:18190'),
  'gate_dir' => App\Services\Streaming\UpstreamConnectionGate::directory() === storage_path('stream-gate'), 'key' => App\Services\Streaming\UpstreamConnectionGate::KEY]), "\n";
