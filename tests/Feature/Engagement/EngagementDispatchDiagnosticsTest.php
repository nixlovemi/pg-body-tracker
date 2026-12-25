<?php

namespace Tests\Feature\Engagement;

use App\Services\Engagement\EngagementDigestService;
use BadMethodCallException;
use Error;
use ErrorException;
use Illuminate\Contracts\Container\BindingResolutionException;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;
use Throwable;

class EngagementDispatchDiagnosticsTest extends TestCase
{
    /** @dataProvider failureCases */
    public function testDryRunLogsOnlySafeFailureMetadata(Throwable $error, string $kind): void
    {
        $this->mock(EngagementDigestService::class)->shouldReceive('dispatchDueUsers')
            ->with(1, true)->once()->andThrow($error);
        Log::shouldReceive('error')->once()->with('engagement.digest.dispatch_failed', [
            'phase' => 'dispatch_due_users',
            'dry_run' => true,
            'error_class' => get_class($error),
            'error_file' => $error instanceof ErrorException
                ? '[outside project]'
                : 'tests/Feature/Engagement/EngagementDispatchDiagnosticsTest.php',
            'error_line' => $error->getLine(),
            'php_version' => PHP_VERSION,
            'laravel_version' => $this->app->version(),
            'config_cached' => $this->app->configurationIsCached(),
            'failure_kind' => $kind,
        ]);

        $this->artisan('engagement:dispatch', ['--user_id' => 1, '--dry-run' => true])
            ->expectsOutput('Engagement dispatch failed.')->assertExitCode(1);
    }

    public function failureCases(): array
    {
        return [
            [new Error('Class "App\Models\SyntheticClass" not found'), 'class_not_found'],
            [new BadMethodCallException('Call to undefined method Illuminate\Database\Eloquent\Builder::lazyById()'), 'method_not_found'],
            [new Error('Call to a member function lte() on string'), 'invalid_method_receiver'],
            [new Error('Undefined constant App\Models\User::ROLE_MANAGER'), 'constant_not_found'],
            [new Error('Call to undefined function App\Services\Engagement\crc32()'), 'function_not_found'],
            [new Error('synthetic@example.test SMTP response password=fixture-secret'), 'unclassified'],
            [new ErrorException('fixture-secret absolute path', 0, E_WARNING, '/private/fixture/service.php', 42), 'unclassified'],
        ];
    }

    public function testMissingConfigurationFailsBeforeResolvingDispatchService(): void
    {
        config(['engagement.dispatch_enabled' => null]);
        $this->mock(EngagementDigestService::class)->shouldNotReceive('dispatchDueUsers');
        Log::shouldReceive('error')->once()->withArgs(fn ($event, $context) =>
            $event === 'engagement.digest.dispatch_failed'
            && $context['phase'] === 'load_config'
            && $context['error_file'] === 'app/Console/Commands/DispatchEngagementDigest.php'
            && !isset($context['message'])
        );

        $this->artisan('engagement:dispatch', ['--dry-run' => true])->assertExitCode(1);
    }

    public function testMissingServiceDuringResolutionIsReportedWithSafeMetadata(): void
    {
        $this->app->bind(EngagementDigestService::class, 'App\Services\Engagement\MissingFixtureService');
        Log::shouldReceive('error')->once()->withArgs(fn ($event, $context) =>
            $event === 'engagement.digest.dispatch_failed'
            && $context['phase'] === 'resolve_service'
            && $context['failure_kind'] === 'class_not_found'
            && $context['error_class'] === BindingResolutionException::class
            && str_starts_with($context['error_file'], 'vendor/')
            && $context['caller_file'] === 'app/Console/Commands/DispatchEngagementDigest.php'
            && !isset($context['message'])
        );

        $this->artisan('engagement:dispatch', ['--dry-run' => true])->assertExitCode(1);
    }

    public function testOldServiceCannotEnqueueJobsBeforeCompatibilityCheck(): void
    {
        $this->app->instance(EngagementDigestService::class, new \stdClass());
        Log::shouldReceive('error')->once()->withArgs(fn ($event, $context) =>
            $event === 'engagement.digest.dispatch_failed'
            && $context['phase'] === 'check_service_version'
        );

        $this->artisan('engagement:dispatch')->assertExitCode(1);
    }
}
