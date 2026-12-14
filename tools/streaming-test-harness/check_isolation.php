<?php
// Phase 2D isolation check. Prints booleans and error classes only - never hosts, users or passwords.
// Run with the same environment as start_fake_worker.sh.
$root = 'C:/Users/user/AppData/Local/Temp/claude/s/895620537638/scratchpad/xtream-local';
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$c = new App\Http\Controllers\XtreamCodeController();
$m = new ReflectionMethod($c, 'getUpstreamConfig'); $m->setAccessible(true);
$cfg = $m->invoke($c);
$out = [
  'config_cached' => $app->configurationIsCached(),
  'effective_host_is_fake_127.0.0.1:18190' => $cfg['host'] === 'http://127.0.0.1:18190',
  'effective_user_is_dummy' => $cfg['username'] === 'p2d_dummy_user',
  'effective_pass_is_dummy' => $cfg['password'] === 'p2d_dummy_pass',
  'allow_redirect' => (bool) config('services.xtream.allow_redirect'),
  'gate_dir' => str_replace('\\', '/', App\Services\Streaming\UpstreamConnectionGate::directory()),
  'gate_dir_inside_public' => str_starts_with(realpath($root.'/public') ?: 'x', 'x') ? null :
        str_starts_with(str_replace('\\','/',App\Services\Streaming\UpstreamConnectionGate::directory()), str_replace('\\','/',realpath($root.'/public'))),
  'env_proxy' => getenv('http_proxy'), 'env_no_proxy' => getenv('no_proxy'),
];
// Outbound guard: any non-local host must fail at the dead proxy, never resolve or connect directly.
foreach (['http://192.0.2.1/' => 'testnet_http', 'https://provider-alias.invalid/' => 'invalid_https', 'http://127.0.0.1:18190/player_api.php' => 'local_fake'] as $url => $label) {
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 3, CURLOPT_TIMEOUT => 5, CURLOPT_NOBODY => true]);
    curl_exec($ch);
    $err = curl_errno($ch); $msg = curl_error($ch); $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $viaProxy = curl_getinfo($ch, CURLINFO_PRIMARY_PORT) === 9 || str_contains($msg, 'port 9');
    $out['outbound_'.$label] = ['curl_errno' => $err, 'http_code' => $code, 'blocked_by_dead_proxy_port_9' => $viaProxy];
}
echo json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), "\n";
