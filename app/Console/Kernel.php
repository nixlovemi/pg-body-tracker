<?php

namespace App\Console;

use App\Console\Commands\CleanupExpiredPdfCaches;
use App\Console\Commands\ConsumeEmailQueue;
use App\Console\Commands\ConsumePdfQueue;
use App\Console\Commands\DispatchDueCheckins;
use App\Console\Commands\DispatchEngagementDigest;
use App\Console\Commands\SnapshotPatientInsights;
use App\Console\Scheduling\ScheduledTaskRunner;
use DateTimeZone;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Console\Kernel as ConsoleKernel;
use LogicException;

class Kernel extends ConsoleKernel
{
    protected function schedule(Schedule $schedule)
    {
        if (config('scheduler.enabled') !== true) {
            return;
        }

        $timezone = config('scheduler.timezone');
        if (!is_string($timezone) || !in_array($timezone, DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC), true)) {
            throw new LogicException('Set PG_SCHEDULER_TIMEZONE to the verified legacy cron timezone.');
        }

        // Callback events execute in this PHP CLI process. Do not change these to
        // schedule->command()/exec() or runInBackground on this shared host.
        $task = function (string $name, string $command, string $expression, array $options = []) use ($schedule, $timezone) {
            $schedule->call(function () use ($name, $command, $options) {
                return app(ScheduledTaskRunner::class)->run($name, $command, $options);
            })->name($name)->cron($expression)->timezone($timezone);
        };

        // Preserve all six DirectAdmin schedules; time-sensitive jobs before workers.
        $task('pdf-cache-cleanup', CleanupExpiredPdfCaches::COMMAND_NAME, '5 0 * * *', ['--days' => 30]);
        $task('patient-insights-snapshot', SnapshotPatientInsights::COMMAND_NAME, '8 0 * * *');
        $task('engagement-dispatch', DispatchEngagementDigest::COMMAND_NAME, '17 8 * * *');
        $task('checkin-dispatch', DispatchDueCheckins::COMMAND_NAME, '28 * * * *');
        $task('email-queue-dispatch', ConsumeEmailQueue::COMMAND_NAME, '* * * * *');
        $task('pdf-cache-dispatch', ConsumePdfQueue::COMMAND_NAME, '* * * * *', [
            '--connection' => 'database', '--queue' => 'pdf', '--sleep' => 1,
            '--tries' => 1, '--timeout' => 300,
        ]);
    }

    protected function commands()
    {
        $this->load(__DIR__.'/Commands');

        require base_path('routes/console.php');
    }
}
