<?php

namespace App\Jobs;

use App\Services\Engagement\EngagementDigestDelivery;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

class SendEngagementDigestEmailJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public const CONNECTION = 'database';
    public const QUEUE = 'emails';

    // Older serialized jobs have no reservation token.
    public ?string $digestToken = null;

    public function __construct(public int $userId, public array $payload, ?string $digestToken = null)
    {
        $this->digestToken = $digestToken;
    }

    public function handle(EngagementDigestDelivery $delivery): void
    {
        try {
            $outcome = $delivery->process($this);
        } catch (Throwable $error) {
            Log::warning('engagement.digest.attempt_failed', [
                'digest' => $this->digestToken,
                'attempt' => $this->attempts(),
                'error_class' => get_class($error),
            ]);
            // SMTP replies and database exceptions may contain personal data.
            throw new RuntimeException('Engagement digest attempt failed.');
        }

        Log::info('engagement.digest.' . $outcome, ['digest' => $this->digestToken]);
    }

    public function failed(Throwable $exception): void
    {
        Log::warning('engagement.digest.failed', ['digest' => $this->digestToken]);
        try {
            app(EngagementDigestDelivery::class)->releaseReservation($this);
        } catch (Throwable $error) {
            Log::error('engagement.digest.release_failed', ['digest' => $this->digestToken]);
        }
    }
}
