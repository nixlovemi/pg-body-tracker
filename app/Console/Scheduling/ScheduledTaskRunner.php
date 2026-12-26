<?php

declare(strict_types=1);

namespace App\Console\Scheduling;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/** Single-host, in-process scheduled commands. No Symfony Process/proc_open. */
class ScheduledTaskRunner
{
    private bool $failed = false;

    public function hasFailed(): bool
    {
        return $this->failed;
    }

    public function run(string $name, string $command, array $options = []): bool
    {
        if (!preg_match('/\A[a-z][a-z0-9-]*\z/D', $name)) {
            throw new RuntimeException('Invalid scheduled task name.');
        }

        // Each task has a permanent inode. No cache TTL or deleting lock files.
        $path = storage_path('framework/scheduler-' . $name . '.lock');
        $lock = @fopen($path, 'c');
        if ($lock === false) {
            $this->failed = true;
            Log::error('scheduler.task.lock_unavailable', ['task' => $name]);
            return false;
        }
        try {
            if (!flock($lock, LOCK_EX | LOCK_NB, $blocked)) {
                if (!$blocked) {
                    $this->failed = true;
                    Log::error('scheduler.task.lock_failed', ['task' => $name]);
                    return false;
                }
                return true;
            }
            if (app()->isDownForMaintenance()) {
                return true;
            }
            $code = Artisan::call($command, $options);
            if ($code !== 0) {
                $this->failed = true;
                Log::error('scheduler.task.failed', ['task' => $name, 'exit_code' => $code]);
                return false;
            }
            return true;
        } catch (Throwable $e) {
            // No exception messages, raw command output, SQL or patient data.
            $this->failed = true;
            Log::error('scheduler.task.exception', ['task' => $name]);
            return false;
        } finally {
            fclose($lock);
        }
    }
}
