<?php

declare(strict_types=1);

// The private cron guard must hold the shared deployment lock before this entrypoint.
// Keep the normal Artisan CLI entrypoint separate so local debugging remains possible.
if (PHP_SAPI !== 'cli' || $argc !== 1) {
    exit(64);
}
$root = dirname(__DIR__, 2);
require $root . '/vendor/autoload.php';
$app = require $root . '/bootstrap/app.php';
$app->singleton(\App\Console\Scheduling\ScheduledTaskRunner::class);
$kernel = $app->make(\Illuminate\Contracts\Console\Kernel::class);
try {
    $kernel->bootstrap();
    if (config('scheduler.enabled') !== true) {
        fwrite(STDERR, "Scheduler is disabled.\n");
        exit(1);
    }
    // Laravel callback events run in-process even when proc_open is unavailable.
    $input = new \Symfony\Component\Console\Input\ArrayInput(['command' => 'schedule:run']);
    $output = new \Symfony\Component\Console\Output\ConsoleOutput();
    $status = $kernel->handle($input, $output);
    if ($app->make(\App\Console\Scheduling\ScheduledTaskRunner::class)->hasFailed()) {
        $status = 1;
    }
    $kernel->terminate($input, $status);
    exit($status);
} catch (\Throwable $error) {
    fwrite(STDERR, "Scheduler failed. See private application logs.\n");
    exit(1);
}
