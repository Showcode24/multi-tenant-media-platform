<?php
// Prints only the FORMAT of subscribers' password column (never values).
require __DIR__.'/../xtream-local/vendor/autoload.php';
$app = require __DIR__.'/../xtream-local/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
foreach (App\Models\Subscriber::orderBy('id')->get() as $s) {
    $p = (string) $s->getRawOriginal('password');
    echo json_encode(['id' => $s->id, 'test_account' => str_starts_with((string) $s->username, 'p2d_test_'), 'password_empty' => $p === '',
        'password_bcrypt' => (bool) preg_match('/^\$2[aby]\$/', $p), 'raw_password_set' => (string) $s->getRawOriginal('raw_password') !== '']), "\n";
}
