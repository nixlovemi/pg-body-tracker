<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Jobs\SendEngagementDigestEmailJob;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Throwable;

class ConsumeEmailQueue extends Command
{
    public const COMMAND_NAME = 'emails:consume-queue';

    protected $signature = self::COMMAND_NAME
        . ' {--check : Validate queue configuration without reserving jobs}'
        . ' {--external-timeout : Caller provides an external 55 second watchdog}';
    protected $description = 'Consume the bounded engagement email queue';

    public function handle(): int
    {
        $jobTimeout = 30;
        $externalTimeout = (bool) $this->option('external-timeout');
        if (!$externalTimeout && (!function_exists('pcntl_alarm') || !function_exists('pcntl_async_signals') || !function_exists('pcntl_signal'))) {
            $this->error('PCNTL unavailable. Use GNU timeout with --external-timeout.');
            return 1;
        }

        ini_set('zend.exception_ignore_args', '1');
        // Same inode as the legacy standalone consumer, so cutover cannot overlap it.
        $lock = @fopen(storage_path('framework/email-queue.lock'), 'c');
        if ($lock === false) {
            $this->error('Cannot acquire email queue lock.');
            return 1;
        }

        try {
            if (!flock($lock, LOCK_EX | LOCK_NB, $wouldBlock)) {
                if ($wouldBlock) {
                    $this->info('Email queue consumer already running.');
                    return 0;
                }
                $this->error('Cannot acquire email queue lock.');
                return 1;
            }

            $queue = config('queue.connections.' . SendEngagementDigestEmailJob::CONNECTION);
            $failed = config('queue.failed');
            if (($queue['driver'] ?? null) !== 'database'
                || ($queue['connection'] ?? DB::getDefaultConnection()) !== DB::getDefaultConnection()
                || (int) ($queue['retry_after'] ?? 0) <= ($externalTimeout ? 55 : $jobTimeout)
                || ($failed['driver'] ?? null) !== 'database-uuids'
                || config('mail.mailers.smtp.transport') !== 'smtp'
                || !config('mail.mailers.smtp.host')) {
                $this->error('Invalid database queue, retry window, failed job or SMTP configuration.');
                return 1;
            }

            DB::table($queue['table'])->select('id', 'queue', 'payload', 'attempts', 'reserved_at', 'available_at', 'created_at')
                ->whereRaw('1 = 0')->get();
            DB::table('user_engagements')->select('pending_digest_token', 'pending_digest_at')->whereRaw('1 = 0')->get();
            DB::connection($failed['database'])->table($failed['table'])
                ->select('id', 'uuid', 'connection', 'queue', 'payload', 'exception', 'failed_at')->whereRaw('1 = 0')->get();

            if ($this->option('check')) {
                $this->info('Email queue preflight passed.');
                return 0;
            }
            if (app()->isDownForMaintenance()) {
                $this->info('Email queue paused for maintenance.');
                return 0;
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

            $this->line(json_encode([
                'message' => 'Email queue worker finished.',
                'output' => trim(Artisan::output()),
                'exit_code' => $exitCode,
            ], JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE));
            return $exitCode;
        } catch (Throwable $error) {
            $this->error('Email queue worker failed. Check CLI configuration, database schema and logs.');
            return 1;
        } finally {
            fclose($lock);
        }
    }
}
