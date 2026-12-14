<?php

use Illuminate\Contracts\Console\Kernel;

// One-click extraction and deployment script for Hostinger / cPanel
header('Content-Type: text/plain; charset=utf-8');

$zipFile = __DIR__.'/deploy_update.zip';

if (! file_exists($zipFile)) {
    // Check if in parent directory
    if (file_exists(dirname(__DIR__).'/deploy_update.zip')) {
        $zipFile = dirname(__DIR__).'/deploy_update.zip';
    } else {
        exit('ERROR: deploy_update.zip not found in '.__DIR__."\n");
    }
}

echo 'Opening '.basename($zipFile)."...\n";
$zip = new ZipArchive;
if ($zip->open($zipFile) === true) {
    $targetDir = __DIR__;
    // If public_html or public, extract to root if app exists
    if (! file_exists($targetDir.'/artisan') && file_exists(dirname($targetDir).'/artisan')) {
        $targetDir = dirname($targetDir);
    }
    echo "Extracting to: {$targetDir}\n";
    $zip->extractTo($targetDir);
    $zip->close();
    echo "Extraction complete!\n\n";
} else {
    exit("ERROR: Failed to open zip archive.\n");
}

// Run migrations and clear cache
try {
    if (file_exists($targetDir.'/vendor/autoload.php')) {
        require $targetDir.'/vendor/autoload.php';
        $app = require_once $targetDir.'/bootstrap/app.php';
        $kernel = $app->make(Kernel::class);

        echo "Running database migrations...\n";
        $kernel->call('migrate', ['--force' => true]);
        echo $kernel->output()."\n";

        echo "Clearing application cache and route cache...\n";
        $kernel->call('config:clear');
        $kernel->call('cache:clear');
        $kernel->call('view:clear');
        $kernel->call('route:clear');

        if (function_exists('opcache_reset')) {
            @opcache_reset();
            echo "OPCache reset successfully.\n";
        }

        echo "\nSUCCESS: All files extracted, migrations executed, and caches cleared!\n";
    }
} catch (Throwable $e) {
    echo 'Notice during cache clear/migration: '.$e->getMessage()."\n";
}
