<?php
// Contract-run safety check. Prints one JSON line of booleans (never values) and exits 1 unless the app,
// as booted with the runner's environment, uses only the throwaway SQLite file and no real provider.
// Usage: php guard.php <app_root> <expected_sqlite_path> <expected_storage_path>
require $argv[1].'/vendor/autoload.php';
$app = require $argv[1].'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$norm = fn ($p) => strtolower(str_replace('\\', '/', (string) realpath($p) ?: (string) $p));
$xt = config('services.xtream');
$checks = [
    'db_is_sqlite' => config('database.default') === 'sqlite',
    'db_is_throwaway_file' => $norm(config('database.connections.sqlite.database')) === $norm($argv[2]),
    'storage_is_throwaway' => $norm(storage_path()) === $norm($argv[3]),
    'config_not_cached' => ! $app->configurationIsCached(),
    'no_env_provider' => ($xt['host'] ?? '') === '' && ($xt['default_host'] ?? '') === '' && ($xt['hls_host'] ?? '') === '',
    'no_env_provider_credentials' => ($xt['username'] ?? '') === '' && ($xt['password'] ?? '') === ''
        && ($xt['default_username'] ?? '') === '' && ($xt['default_password'] ?? '') === '',
    'redirects_off' => ! ($xt['allow_redirect'] ?? false),
];
echo json_encode($checks), "\n";
exit(in_array(false, $checks, true) ? 1 : 0);
