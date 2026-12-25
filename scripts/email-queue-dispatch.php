<?php

declare(strict_types=1);

use App\Jobs\SendEngagementDigestEmailJob;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    echo "This script must be executed via CLI.\n";
    exit(1);
}

if (in_array('--help', $argv, true)) {
    echo "Usage: php scripts/email-queue-dispatch.php [--check] [--external-timeout]\n";
    echo "--external-timeout requires launching PHP under GNU timeout --signal=KILL 55s.\n";
    exit(0);
}

if (array_diff(array_slice($argv, 1), ['--check', '--external-timeout'])) {
    fwrite(STDERR, "Unknown option. See --help.\n");
    exit(1);
}

$jobTimeout = 30;
$externalTimeout = in_array('--external-timeout', $argv, true);
$checkOnly = in_array('--check', $argv, true);

if (!$externalTimeout && (!function_exists('pcntl_alarm') || !function_exists('pcntl_async_signals') || !function_exists('pcntl_signal'))) {
    fwrite(STDERR, "PCNTL unavailable. Use GNU timeout with --external-timeout.\n");
    exit(1);
}

ini_set('zend.exception_ignore_args', '1');
$projectRoot = dirname(__DIR__);
$lock = @fopen($projectRoot . '/storage/framework/email-queue.lock', 'c');
if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB, $wouldBlock)) {
    if ($lock !== false && $wouldBlock) {
        echo "Email queue consumer already running.\n";
        exit(0);
    }

    fwrite(STDERR, "Cannot acquire email queue lock.\n");
    exit(1);
}

try {
    require $projectRoot . '/vendor/autoload.php';
    $app = require $projectRoot . '/bootstrap/app.php';
    $app->make(Kernel::class)->bootstrap();

    $queue = config('queue.connections.' . SendEngagementDigestEmailJob::CONNECTION);
    $failed = config('queue.failed');
    if (($queue['driver'] ?? null) !== 'database'
        || ($queue['connection'] ?? DB::getDefaultConnection()) !== DB::getDefaultConnection()
        || (int) ($queue['retry_after'] ?? 0) <= ($externalTimeout ? 55 : $jobTimeout)
        || ($failed['driver'] ?? null) !== 'database-uuids'
        || config('mail.mailers.smtp.transport') !== 'smtp'
        || !config('mail.mailers.smtp.host')) {
        fwrite(STDERR, "Invalid database queue, retry window, failed job or SMTP configuration.\n");
        exit(1);
    }

    // Check the actual configured connections and required columns without reserving jobs.
    DB::table($queue['table'])->select('id', 'queue', 'payload', 'attempts', 'reserved_at', 'available_at', 'created_at')
        ->whereRaw('1 = 0')->get();
    DB::table('user_engagements')->select('pending_digest_token', 'pending_digest_at')->whereRaw('1 = 0')->get();
    DB::connection($failed['database'])->table($failed['table'])
        ->select('id', 'uuid', 'connection', 'queue', 'payload', 'exception', 'failed_at')->whereRaw('1 = 0')->get();

    if ($checkOnly) {
        echo "Email queue preflight passed.\n";
        exit(0);
    }

    if ($app->isDownForMaintenance()) {
        echo "Email queue paused for maintenance.\n";
        exit(0);
    }

    $exitCode = Artisan::call('queue:work', [
        'connection' => SendEngagementDigestEmailJob::CONNECTION,
        '--queue' => SendEngagementDigestEmailJob::QUEUE,
        '--stop-when-empty' => true,
        '--max-jobs' => 10,
        '--max-time' => 45,
        '--timeout' => $jobTimeout,
        '--tries' => 3,
        '--backoff' => 60,
        '--sleep' => 0,
        '--force' => true,
    ]);

    echo json_encode([
        'message' => 'Email queue worker finished.',
        'output' => trim(Artisan::output()),
        'exit_code' => $exitCode,
    ], JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) . PHP_EOL;
    exit($exitCode);
} catch (Throwable $error) {
    fwrite(STDERR, "Email queue worker failed. Check CLI configuration, database schema and logs.\n");
    exit(1);
}
