<?php

// Clear OPCache and cached bootstrap files safely in PHP
header('Content-Type: text/html; charset=utf-8');

echo '<h2>Clearing Application Cache</h2>';

// 1. Reset OPCache
if (function_exists('opcache_reset')) {
    @opcache_reset();
    echo "<span style='color:green'>✔ OPCache reset success.</span><br>";
}

// 2. Remove cached bootstrap files
$bootstrapCache = __DIR__.'/bootstrap/cache';
if (is_dir($bootstrapCache)) {
    foreach (glob($bootstrapCache.'/*.php') as $file) {
        @unlink($file);
    }
    echo "<span style='color:green'>✔ Bootstrap cache files cleared.</span><br>";
}

// 3. Clear compiled view files if any
$viewCache = __DIR__.'/storage/framework/views';
if (is_dir($viewCache)) {
    foreach (glob($viewCache.'/*') as $file) {
        if (is_file($file) && basename($file) !== '.gitignore') {
            @unlink($file);
        }
    }
    echo "<span style='color:green'>✔ View cache cleared.</span><br>";
}

echo '<h3>All caches cleared successfully!</h3>';
