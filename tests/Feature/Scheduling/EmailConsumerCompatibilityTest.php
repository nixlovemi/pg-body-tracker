<?php

declare(strict_types=1);

namespace Tests\Feature\Scheduling;

use App\Console\Commands\ConsumeEmailQueue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class EmailConsumerCompatibilityTest extends TestCase
{
    use RefreshDatabase;

    public function testCheckModeDoesNotReserveOrSendJobs(): void
    {
        config([
            'queue.connections.database.driver' => 'database',
            'queue.connections.database.retry_after' => 90,
            'queue.failed.driver' => 'database-uuids',
            'mail.mailers.smtp.transport' => 'smtp',
            'mail.mailers.smtp.host' => 'example.invalid',
        ]);
        $before = DB::table('jobs')->count();
        $this->assertSame(0, Artisan::call(ConsumeEmailQueue::COMMAND_NAME, ['--check' => true]));
        $this->assertStringContainsString('Email queue preflight passed.', Artisan::output());
        $this->assertSame($before, DB::table('jobs')->count());
    }

    public function testUsesSameLegacyLockAndDoesNotStartAnotherWorker(): void
    {
        $lock = fopen(storage_path('framework/email-queue.lock'), 'c');
        $this->assertTrue(flock($lock, LOCK_EX | LOCK_NB));
        try {
            $this->assertSame(0, Artisan::call(ConsumeEmailQueue::COMMAND_NAME));
            $this->assertStringContainsString('Email queue consumer already running.', Artisan::output());
        } finally {
            fclose($lock);
        }
    }
}
