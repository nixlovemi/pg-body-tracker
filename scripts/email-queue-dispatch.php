<?php

declare(strict_types=1);

use App\Console\Commands\ConsumeEmailQueue;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Symfony\Component\Console\Output\BufferedOutput;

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

$externalTimeout = in_array('--external-timeout', $argv, true);
if (!$externalTimeout && (!function_exists('pcntl_alarm') || !function_exists('pcntl_async_signals') || !function_exists('pcntl_signal'))) {
    fwrite(STDERR, "PCNTL unavailable. Use GNU timeout with --external-timeout.\n");
    exit(1);
}
ini_set('zend.exception_ignore_args', '1');

try {
    $projectRoot = dirname(__DIR__);
    require $projectRoot . '/vendor/autoload.php';
    $app = require $projectRoot . '/bootstrap/app.php';
    $app->make(Kernel::class)->bootstrap();
    $output = new BufferedOutput();
    $exitCode = Artisan::call(ConsumeEmailQueue::COMMAND_NAME, [
        '--check' => in_array('--check', $argv, true),
        '--external-timeout' => $externalTimeout,
    ], $output);
    fwrite($exitCode === 0 ? STDOUT : STDERR, $output->fetch());
    exit($exitCode);
} catch (Throwable $error) {
    fwrite(STDERR, "Email queue worker failed. Check CLI configuration, database schema and logs.\n");
    exit(1);
}
