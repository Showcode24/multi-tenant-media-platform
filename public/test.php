<?php

// Standalone Diagnostic & PHP Version Checker
error_reporting(E_ALL);
ini_set('display_errors', 1);

header('Content-Type: text/html; charset=utf-8');

echo '<h2>GoDaddy Environment Diagnostic</h2>';
echo '<b>PHP Version:</b> '.PHP_VERSION.'<br>';

if (version_compare(PHP_VERSION, '8.2.0', '<')) {
    echo "<h3 style='color:red'>CRITICAL WARNING: PHP Version is ".PHP_VERSION.'. Laravel 11 requires PHP 8.2 or PHP 8.3! Please switch PHP version to 8.3 in cPanel MultiPHP Manager!</h3>';
} else {
    echo "<h3 style='color:green'>✔ PHP Version is compatible (".PHP_VERSION.').</h3>';
}

echo '<h3>Latest Laravel Error Logs (storage/logs/laravel.log):</h3>';
$logFile = __DIR__.'/../storage/logs/laravel.log';
if (file_exists($logFile)) {
    $lines = file($logFile);
    $lastLines = array_slice($lines, -30);
    echo "<pre style='background:#f4f4f4;padding:10px;border:1px solid #ccc;'>".htmlspecialchars(implode('', $lastLines)).'</pre>';
} else {
    echo "<p>No log file found at <code>$logFile</code>.</p>";
}
