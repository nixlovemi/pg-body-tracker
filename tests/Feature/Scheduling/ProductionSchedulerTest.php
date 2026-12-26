<?php

declare(strict_types=1);

namespace Tests\Feature\Scheduling;

use App\Console\Scheduling\ScheduledTaskRunner;
use Illuminate\Console\Scheduling\CallbackEvent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Mockery;
use Tests\TestCase;

class ProductionSchedulerTest extends TestCase
{
    public function testSchedulerIsOptIn(): void
    {
        config(['scheduler.enabled' => false]);
        $this->assertSame([], app(Schedule::class)->events());
    }

    public function testRequiresExplicitValidLegacyTimezone(): void
    {
        config(['scheduler.enabled' => true, 'scheduler.timezone' => null]);
        $this->expectException(\LogicException::class);
        app(Schedule::class);
    }

    public function testPreservesAllLegacyFrequenciesAndUsesInProcessCallbacks(): void
    {
        config(['scheduler.enabled' => true, 'scheduler.timezone' => 'America/Sao_Paulo']);
        $events = app(Schedule::class)->events();
        $expected = [
            'pdf-cache-cleanup' => '5 0 * * *',
            'patient-insights-snapshot' => '8 0 * * *',
            'engagement-dispatch' => '17 8 * * *',
            'checkin-dispatch' => '28 * * * *',
            'email-queue-dispatch' => '* * * * *',
            'pdf-cache-dispatch' => '* * * * *',
        ];
        $this->assertCount(count($expected), $events);
        foreach ($events as $event) {
            $this->assertInstanceOf(CallbackEvent::class, $event);
            $this->assertSame($expected[$event->description], $event->expression);
            $this->assertSame('America/Sao_Paulo', $event->timezone);
        }

        Carbon::setTestNow(Carbon::parse('2026-12-25 03:05:00', 'UTC'));
        try {
            $due = array_values(array_filter($events, fn ($event) => $event->isDue($this->app)));
            $this->assertSame(['pdf-cache-cleanup','email-queue-dispatch','pdf-cache-dispatch'],
                array_map(fn ($event) => $event->description, $due));
        } finally {
            Carbon::setTestNow();
        }
    }

    public function testCallbacksInvokeAllSixCommandsWithoutSpawningProcesses(): void
    {
        config(['scheduler.enabled' => true, 'scheduler.timezone' => 'UTC']);
        $runner = Mockery::mock(ScheduledTaskRunner::class);
        $runner->shouldReceive('run')->once()->with('pdf-cache-cleanup','pdf:cleanup-expired',['--days'=>30])->andReturn(true);
        $runner->shouldReceive('run')->once()->with('patient-insights-snapshot','patient-insights:snapshot',[])->andReturn(true);
        $runner->shouldReceive('run')->once()->with('engagement-dispatch','engagement:dispatch',[])->andReturn(true);
        $runner->shouldReceive('run')->once()->with('checkin-dispatch','checkin:dispatch-due',[])->andReturn(true);
        $runner->shouldReceive('run')->once()->with('email-queue-dispatch','emails:consume-queue',[])->andReturn(true);
        $runner->shouldReceive('run')->once()->with('pdf-cache-dispatch','pdf:consume-queue',[
            '--connection'=>'database','--queue'=>'pdf','--sleep'=>1,'--tries'=>1,'--timeout'=>300,
        ])->andReturn(true);
        $this->app->instance(ScheduledTaskRunner::class, $runner);
        foreach (app(Schedule::class)->events() as $event) {
            $event->run($this->app);
        }
    }

    public function testTaskLockPreventsOverlapAndIsReleasedAfterFailure(): void
    {
        $name = 'scheduler-test-' . bin2hex(random_bytes(8));
        $path = storage_path('framework/scheduler-' . $name . '.lock');
        $held = fopen($path, 'c');
        $this->assertTrue(flock($held, LOCK_EX | LOCK_NB));
        try {
            Artisan::shouldReceive('call')->once()->with('fixture:job', [])->andReturn(1);
            $runner = new ScheduledTaskRunner();
            $this->assertTrue($runner->run($name, 'fixture:job'));
            $this->assertFalse($runner->hasFailed());
            flock($held, LOCK_UN);
            $this->assertFalse($runner->run($name, 'fixture:job'));
            $this->assertTrue($runner->hasFailed());
            $this->assertTrue(flock($held, LOCK_EX | LOCK_NB));
        } finally {
            fclose($held);
            unlink($path);
        }
    }

    public function testRunnerUsesArtisanInProcess(): void
    {
        $name = 'scheduler-test-' . bin2hex(random_bytes(8));
        $path = storage_path('framework/scheduler-' . $name . '.lock');
        try {
            Artisan::shouldReceive('call')->once()->with('fixture:job', ['--limit'=>1])->andReturn(0);
            $runner = new ScheduledTaskRunner();
            $this->assertTrue($runner->run($name, 'fixture:job', ['--limit'=>1]));
            $this->assertFalse($runner->hasFailed());
        } finally {
            if (is_file($path)) unlink($path);
        }
    }
}
