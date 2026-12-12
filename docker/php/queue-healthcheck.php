<?php

declare(strict_types=1);

$workerAlive = false;
foreach (glob('/proc/[0-9]*/cmdline') ?: [] as $cmdlineFile) {
    $raw = @file_get_contents($cmdlineFile);
    if ($raw === false) {
        continue;
    }
    $cmd = str_replace("\0", ' ', $raw);
    if (str_contains($cmd, 'artisan') && str_contains($cmd, 'queue:work')) {
        $workerAlive = true;
        break;
    }
}

if (! $workerAlive) {
    fwrite(STDERR, "Queue worker process not running.\n");
    exit(1);
}

require '/var/www/html/vendor/autoload.php';
$app = require '/var/www/html/bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();

try {
    Illuminate\Support\Facades\DB::connection()->select('SELECT 1');
    if (! Illuminate\Support\Facades\Schema::hasTable('jobs')) {
        fwrite(STDERR, "Queue jobs table missing.\n");
        exit(1);
    }
} catch (Throwable $e) {
    fwrite(STDERR, "Queue DB check failed.\n");
    exit(1);
}

exit(0);
