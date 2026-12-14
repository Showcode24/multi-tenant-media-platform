<?php

use Illuminate\Foundation\Application;
use Illuminate\Http\Request;

define('LARAVEL_START', microtime(true));

error_reporting(E_ALL);
ini_set('display_errors', 1);

try {
    // Determine if the application is in maintenance mode...
    if (file_exists($maintenance = __DIR__.'/../storage/framework/maintenance.php')) {
        require $maintenance;
    }

    // Register the Composer autoloader...
    if (! file_exists(__DIR__.'/../vendor/autoload.php')) {
        exit('<h2>Vendor Autoload Missing</h2><p>Please upload the <code>vendor/</code> directory or run composer install.</p>');
    }
    require __DIR__.'/../vendor/autoload.php';

    // Bootstrap Laravel and handle the request...
    /** @var Application $app */
    $app = require_once __DIR__.'/../bootstrap/app.php';

    $app->handleRequest(Request::capture());
} catch (Throwable $e) {
    http_response_code(500);
    echo '<div style="background:#fee2e2;color:#991b1b;padding:20px;font-family:sans-serif;border-radius:8px;margin:20px;box-shadow:0 4px 6px rgba(0,0,0,0.1);">';
    echo '<h2 style="margin-top:0;">Laravel Bootstrapping Error Details</h2>';
    echo '<p style="font-size:16px;"><b>Message:</b> '.htmlspecialchars($e->getMessage()).'</p>';
    echo '<p><b>File:</b> <code>'.htmlspecialchars($e->getFile()).'</code> (Line <b>'.$e->getLine().'</b>)</p>';
    echo '<h4>Stack Trace:</h4>';
    echo '<pre style="background:#fff;padding:12px;overflow:auto;max-height:400px;border:1px solid #fca5a5;border-radius:4px;font-size:13px;">'.htmlspecialchars($e->getTraceAsString()).'</pre>';
    echo '</div>';
}
