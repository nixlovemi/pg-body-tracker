<?php

namespace App\Console\Commands;

use App\Services\Engagement\EngagementDigestService;
use BadMethodCallException;
use Illuminate\Console\Command;
use Illuminate\Contracts\Container\BindingResolutionException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Log;
use LogicException;
use Throwable;

/**
 * Class DispatchEngagementDigest
 *
 * This command dispatches engagement digest emails for users.
 * Usage: php /home/pgbody/domains/pgbodytracker.com.br/public_html/artisan engagement:dispatch
 * Usage local: php artisan engagement:dispatch --user_id=123 --dry-run
 */
class DispatchEngagementDigest extends Command
{
    public const COMMAND_NAME = 'engagement:dispatch';
    public const OPTION_USER_ID = 'user_id';
    public const OPTION_DRY_RUN = 'dry-run';

    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'engagement:dispatch {--user_id=} {--dry-run : Simulate dispatch without queueing jobs or writing state}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Dispatch engagement digest emails for due users';

    /**
     * Execute the console command.
     *
     * @return int
     */
    public function handle()
    {
        $userId = $this->option(self::OPTION_USER_ID);
        if ($userId !== null && (!ctype_digit((string) $userId) || (int) $userId <= 0)) {
            $this->error('Invalid user ID.');
            return self::INVALID;
        }
        $forcedUserId = $userId === null ? null : (int) $userId;
        $isDryRun = (bool) $this->option(self::OPTION_DRY_RUN);
        $phase = 'load_config';
        try {
            if (config('engagement.dispatch_enabled') === null) {
                throw new LogicException('Engagement dispatch configuration is missing.');
            }

            $phase = 'resolve_service';
            $service = $this->laravel->make(EngagementDigestService::class);
            $phase = 'check_service_version';
            if (!method_exists($service, 'pendingDigestExpired')) {
                throw new LogicException('Engagement digest service is incompatible with PGBT-001.');
            }

            $phase = 'dispatch_due_users';
            $result = $service->dispatchDueUsers($forcedUserId, $isDryRun);
        } catch (Throwable $error) {
            $file = $this->projectRelativeFile($error->getFile());
            $errorClass = get_class($error);
            $context = [
                'phase' => $phase,
                'dry_run' => $isDryRun,
                'error_class' => str_contains($errorClass, '@anonymous') ? get_parent_class($error) : $errorClass,
                'error_file' => $file,
                'error_line' => $error->getLine(),
                'php_version' => PHP_VERSION,
                'laravel_version' => $this->laravel->version(),
                'config_cached' => $this->laravel->configurationIsCached(),
            ] + $this->failureDetails($error);

            if (!str_starts_with($file, 'app/')) {
                // Eloquent can throw inside vendor/. Record the application call site without stack arguments.
                foreach ($error->getTrace() as $frame) {
                    $caller = $this->projectRelativeFile($frame['file'] ?? '');
                    if (str_starts_with($caller, 'app/')) {
                        $context['caller_file'] = $caller;
                        $context['caller_line'] = $frame['line'] ?? null;
                        break;
                    }
                }
            }

            Log::error('engagement.digest.dispatch_failed', $context);
            $this->error('Engagement dispatch failed.');
            return self::FAILURE;
        }

        if ($isDryRun) {
            $this->warn('Dry run mode enabled: no emails were queued and no engagement state was persisted.');
        }

        $this->info('Engagement dispatch finished.');
        $this->line('Users scanned: ' . $result['users_scanned']);
        if ($isDryRun) {
            $this->line('Emails that would be queued: ' . $result['would_dispatch']);
        } else {
            $this->line('Emails queued: ' . $result['emails_queued']);
        }
        $this->line('Users skipped: ' . $result['users_skipped']);

        return self::SUCCESS;
    }

    private function projectRelativeFile(string $file): string
    {
        $root = $this->laravel->basePath() . DIRECTORY_SEPARATOR;

        return str_starts_with($file, $root) ? substr($file, strlen($root)) : '[outside project]';
    }

    private function failureDetails(Throwable $error): array
    {
        if ($error instanceof QueryException) {
            $sqlState = $error->errorInfo[0] ?? null;

            return is_string($sqlState) && preg_match('/\A[0-9A-Z]{5}\z/', $sqlState)
                ? ['failure_kind' => 'database_query', 'sqlstate' => $sqlState]
                : ['failure_kind' => 'database_query'];
        }

        if ($error instanceof \ParseError) {
            return ['failure_kind' => 'php_parse_error'];
        }

        if (!$error instanceof \Error && !$error instanceof BadMethodCallException && !$error instanceof BindingResolutionException) {
            return ['failure_kind' => 'unclassified'];
        }

        // Inspect recognized error formats. Emit static diagnostic labels, never the message or captured text.
        $patterns = [
            'class_not_found' => '/\A(?:Class "[^"\r\n]+" not found|Target class \[[^\]\r\n]+\] does not exist\.)\z/',
            'method_not_found' => '/\ACall to undefined method [^\s()]+\(\)\z/',
            'invalid_method_receiver' => '/\ACall to a member function [^\s()]+\(\) on [a-z]+\z/',
            'constant_not_found' => '/\AUndefined (?:class )?constant [^\r\n]+\z/',
            'function_not_found' => '/\ACall to undefined function [^\s()]+\(\)\z/',
        ];
        foreach ($patterns as $kind => $pattern) {
            if (preg_match($pattern, $error->getMessage())) {
                return ['failure_kind' => $kind];
            }
        }

        return ['failure_kind' => 'unclassified'];
    }
}
