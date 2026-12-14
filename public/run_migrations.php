<?php

use Illuminate\Contracts\Console\Kernel;

// Database migration runner for GoDaddy deployment
header('Content-Type: text/plain; charset=utf-8');

try {
    if (file_exists(__DIR__.'/vendor/autoload.php')) {
        require __DIR__.'/vendor/autoload.php';
        $app = require_once __DIR__.'/bootstrap/app.php';
    } elseif (file_exists(__DIR__.'/../vendor/autoload.php')) {
        require __DIR__.'/../vendor/autoload.php';
        $app = require_once __DIR__.'/../bootstrap/app.php';
    } else {
        exit("Autoloader not found\n");
    }

    $kernel = $app->make(Kernel::class);
    $kernel->call('migrate', ['--force' => true]);
    echo "Migrate Output:\n".$kernel->output()."\n";

    $kernel->call('config:clear');
    $kernel->call('cache:clear');
    $kernel->call('view:clear');
    $kernel->call('route:clear');

    if (function_exists('opcache_reset')) {
        @opcache_reset();
        echo "OPCache reset success\n";
    }

    echo "ALL DEPLOYMENT ACTIONS COMPLETED SUCCESSFULLY!\n";
} catch (Throwable $e) {
    echo 'ERROR: '.$e->getMessage()."\n".$e->getTraceAsString()."\n";
}
