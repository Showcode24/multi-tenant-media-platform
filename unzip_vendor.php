<?php

// unzip_vendor.php - Unzip vendor.zip on GoDaddy
header('Content-Type: text/html; charset=utf-8');

echo '<h2>Vendor Extractor for GoDaddy</h2>';

if (! file_exists(__DIR__.'/vendor.zip')) {
    exit("<h3 style='color:red'>vendor.zip not found in public_html! Please upload vendor.zip (16.2 MB) first.</h3>");
}

try {
    $zip = new ZipArchive;
    if ($zip->open(__DIR__.'/vendor.zip') === true) {
        $zip->extractTo(__DIR__);
        $zip->close();
        echo "<h3 style='color:green'>🎉 SUCCESS! vendor.zip extracted successfully into public_html/vendor/!</h3>";
        echo "<p>You can now open <a href='/seed_admin.php'>/seed_admin.php</a> or your main site!</p>";
    } else {
        echo "<h3 style='color:red'>Failed to open vendor.zip</h3>";
    }
} catch (Exception $e) {
    echo "<h3 style='color:red'>Extraction Error: ".htmlspecialchars($e->getMessage()).'</h3>';
}
