<?php

namespace Tests\Feature\Engagement;

use App\Jobs\SendEngagementDigestEmailJob;
use App\Models\User;
use App\Models\UserEngagement;
use App\Services\Engagement\EngagementDigestDelivery;
use App\Services\Engagement\EngagementDigestService;
use App\Services\Engagement\EngagementDigestTransport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use RuntimeException;
use Tests\TestCase;

class EngagementDeliveryTest extends TestCase
{
    use RefreshDatabase;

    public function testDatabaseQueueDeduplicatesAndCommitsAcceptanceAndCooldown(): void
    {
        $user = $this->eligibleUser();
        $this->mock(EngagementDigestTransport::class)->shouldReceive('send')->once();
        config(['queue.default' => 'sync']);

        $this->enqueue($user);
        $this->enqueue($user);
        $this->assertDatabaseCount('jobs', 1);
        $this->assertDatabaseHas('jobs', ['queue' => 'emails']);
        $this->assertNull($user->engagement()->first()->last_sent_at);

        // Simulate a duplicate database delivery carrying the same token.
        $queue = Queue::connection('database');
        $queue->pushRaw(DB::table('jobs')->value('payload'), 'emails');
        $this->work();
        $this->work();

        $this->assertDatabaseCount('jobs', 0);
        $engagement = $user->engagement()->first();
        $this->assertNotNull($engagement->last_sent_at);
        $this->assertSame('digest', $engagement->last_sent_type);
        $this->assertNotEmpty($engagement->last_payload['reasons']);
        $this->assertArrayHasKey(UserEngagement::ALERT_INACTIVE_LOGIN, $engagement->trigger_state);
        $this->assertNull($engagement->pending_digest_token);

        $this->enqueue($user);
        $this->assertDatabaseCount('jobs', 0);
        $this->travel(4)->days();
        $this->enqueue($user);
        $this->assertDatabaseCount('jobs', 0);
        $this->travel(4)->days();
        $this->enqueue($user);
        $this->assertDatabaseCount('jobs', 1);
    }

    public function testEnqueueFailureRollsBackTheReservation(): void
    {
        $user = $this->eligibleUser();
        config(['queue.connections.database.table' => 'missing_engagement_queue_table']);

        try {
            $this->enqueue($user);
            $this->fail('Expected the database queue write to fail.');
        } catch (\Illuminate\Database\QueryException $error) {
            $this->assertDatabaseCount('user_engagements', 0);
            $this->assertDatabaseCount('jobs', 0);
        }
    }

    public function testRetryKeepsReservationAndDoesNotStartCooldownBeforeSuccess(): void
    {
        $user = $this->eligibleUser();
        $transport = $this->mock(EngagementDigestTransport::class);
        $transport->shouldReceive('send')->once()->ordered()->andThrow(new RuntimeException('private SMTP reply'));
        $transport->shouldReceive('send')->once()->ordered();

        $this->enqueue($user);
        $token = $user->engagement()->first()->pending_digest_token;
        $this->work();
        $this->assertDatabaseCount('jobs', 1);
        $this->assertDatabaseHas('jobs', ['attempts' => 1, 'reserved_at' => null]);
        $this->assertDatabaseCount('failed_jobs', 0);
        $this->assertSame($token, $user->engagement()->first()->pending_digest_token);
        $this->assertNull($user->engagement()->first()->last_sent_at);
        $this->assertNull($user->engagement()->first()->trigger_state);

        $this->enqueue($user);
        $this->assertDatabaseCount('jobs', 1);
        $this->travel(61)->seconds();
        $this->work();
        $this->assertDatabaseCount('jobs', 0);
        $this->assertNotNull($user->engagement()->first()->last_sent_at);
    }

    public function testTerminalFailureIsRecordedSafelyAndAllowsFreshDispatch(): void
    {
        $user = $this->eligibleUser();
        $this->mock(EngagementDigestTransport::class)->shouldReceive('send')->once()
            ->andThrow(new RuntimeException('private SMTP reply'));

        $this->enqueue($user);
        $token = $user->engagement()->first()->pending_digest_token;
        $this->work(1);

        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseHas('failed_jobs', ['queue' => 'emails', 'connection' => 'database']);
        $exception = DB::table('failed_jobs')->value('exception');
        $this->assertStringContainsString('Engagement digest attempt failed.', $exception);
        $this->assertStringNotContainsString('private SMTP reply', $exception);
        $this->assertNull($user->engagement()->first()->last_sent_at);
        $this->assertNull($user->engagement()->first()->pending_digest_token);

        $this->enqueue($user);
        $this->assertDatabaseCount('jobs', 1);
        $this->assertNotSame($token, $user->engagement()->first()->pending_digest_token);
    }

    /**
     * @dataProvider invalidationCases
     */
    public function testRevalidatesBeforeSending(string $change): void
    {
        $user = $this->eligibleUser();
        $this->mock(EngagementDigestTransport::class)->shouldNotReceive('send');
        $this->enqueue($user);
        $engagement = $user->engagement()->first();

        switch ($change) {
            case 'opt-out':
                $engagement->update(['opt_out' => true]);
                break;
            case 'inactive':
                $user->update(['active' => false]);
                break;
            case 'preferences':
                $engagement->update(['alert_preferences' => [
                    UserEngagement::ALERT_INACTIVE_LOGIN => false,
                    UserEngagement::ALERT_MISSING_SETUP => false,
                ]]);
                break;
            case 'irrelevant':
                $engagement->update(['alert_preferences' => [UserEngagement::ALERT_MISSING_SETUP => false]]);
                $user->update(['last_login_at' => now()]);
                break;
            case 'expired':
                config(['engagement.job_max_age_minutes' => 5]);
                $this->travel(5)->minutes();
                break;
        }

        $this->work();

        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseCount('failed_jobs', 0);
        $this->assertNull($engagement->fresh()->last_sent_at);
        $this->assertNull($engagement->fresh()->pending_digest_token);
    }

    public function invalidationCases(): array
    {
        return [['opt-out'], ['inactive'], ['preferences'], ['irrelevant'], ['expired']];
    }

    public function testRebuildsPayloadWithOnlyStillRelevantReasons(): void
    {
        $user = $this->eligibleUser();
        $this->enqueue($user);
        $user->update(['last_login_at' => now()]);
        $this->mock(EngagementDigestTransport::class)->shouldReceive('send')->once()->withArgs(
            function (User $recipient, array $payload) use ($user) {
                return $recipient->is($user)
                    && array_column($payload['reasons'], 'type') === [UserEngagement::ALERT_MISSING_SETUP];
            }
        );

        $this->work();

        $this->assertSame([UserEngagement::ALERT_MISSING_SETUP], array_keys($user->engagement()->first()->trigger_state));
    }

    public function testExpiredReservationCanBeReplacedAndOldJobCannotClearNewOne(): void
    {
        $user = $this->eligibleUser();
        config(['engagement.job_max_age_minutes' => 5]);
        $this->enqueue($user);
        $token = $user->engagement()->first()->pending_digest_token;
        $this->travel(6)->minutes();
        $this->enqueue($user);
        $replacement = $user->engagement()->first()->pending_digest_token;
        $this->assertNotSame($token, $replacement);

        $this->mock(EngagementDigestTransport::class)->shouldReceive('send')->once();
        $this->work();
        $this->assertSame($replacement, $user->engagement()->first()->pending_digest_token);
        $this->work();
        $this->assertNotNull($user->engagement()->first()->last_sent_at);
    }

    public function testLegacyJobHasNoAuthorityToSend(): void
    {
        $user = $this->eligibleUser();
        $this->mock(EngagementDigestTransport::class)->shouldNotReceive('send');
        $job = new SendEngagementDigestEmailJob($user->id, []);
        unset($job->digestToken);

        $job = unserialize(serialize($job));
        $job->handle(app(EngagementDigestDelivery::class));

        $this->assertDatabaseCount('user_engagements', 0);
    }

    public function testDispatchCanBePausedAndLimitedToAnAuthorizedPilot(): void
    {
        $pilot = $this->eligibleUser();
        $other = $this->eligibleUser();
        config(['engagement.dispatch_enabled' => false]);

        $this->enqueue($pilot);
        $this->assertDatabaseCount('jobs', 0);

        config(['engagement.dispatch_enabled' => true, 'engagement.pilot_user_id' => $pilot->id]);
        $this->enqueue($other);
        app(EngagementDigestService::class)->dispatchDueUsers();

        $this->assertDatabaseCount('jobs', 1);
        $this->assertDatabaseHas('user_engagements', ['user_id' => $pilot->id]);
        $this->assertDatabaseMissing('user_engagements', ['user_id' => $other->id]);
    }

    private function eligibleUser(): User
    {
        return User::factory()->create([
            'role' => User::ROLE_MANAGER,
            'active' => true,
            'last_login_at' => now()->subDays(10),
        ]);
    }

    private function enqueue(User $user): void
    {
        app(EngagementDigestService::class)->dispatchDueUsers($user->id);
    }

    private function work(int $tries = 3): void
    {
        $this->artisan('queue:work', [
            'connection' => 'database',
            '--queue' => 'emails',
            '--once' => true,
            '--tries' => $tries,
            '--backoff' => 60,
        ])->assertSuccessful();
    }
}
