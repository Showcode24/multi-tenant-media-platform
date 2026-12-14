<?php
if (! function_exists('legacy_env')) {
    // Credentials live in .env.legacy-credentials (git-ignored; the app never loads it).
    function legacy_env(string $name): string
    {
        foreach (@file(__DIR__.'/.env.legacy-credentials', FILE_IGNORE_NEW_LINES) ?: [] as $line) {
            if (str_starts_with($line, $name.'=')) {
                return trim(substr($line, strlen($name) + 1), "\"'");
            }
        }
        throw new RuntimeException($name.' missing from .env.legacy-credentials');
    }
}

use App\Http\Controllers\AuthController;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Request;

require __DIR__.'/vendor/autoload.php';
$app = require_once __DIR__.'/bootstrap/app.php';
$kernel = $app->make(Kernel::class);
$kernel->bootstrap();

try {
    $request = Request::create('/api/login', 'POST', [
        'username' => legacy_env('LEGACY_TEST_LOGIN_USERNAME'),
        'password' => legacy_env('LEGACY_TEST_LOGIN_PASSWORD'),
    ]);
    $controller = new AuthController;
    $response = $controller->login($request);
    echo 'Status: '.$response->getStatusCode()."\n";
    echo 'Content: '.$response->getContent()."\n";
} catch (Exception $e) {
    echo 'Error: '.$e->getMessage()."\n".$e->getTraceAsString();
} catch (Error $e) {
    echo 'Fatal Error: '.$e->getMessage()."\n".$e->getTraceAsString();
}
