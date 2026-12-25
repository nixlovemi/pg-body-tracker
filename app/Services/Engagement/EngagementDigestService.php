<?php

namespace App\Services\Engagement;

use App\Jobs\SendEngagementDigestEmailJob;
use App\Models\Avaliation;
use App\Models\Client;
use App\Models\User;
use App\Models\UserEngagement;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use LogicException;

class EngagementDigestService
{
    public function dispatchDueUsers(?int $forcedUserId = null, bool $dryRun = false): array
    {
        $totals = [
            'users_scanned' => 0,
            'emails_queued' => 0,
            'would_dispatch' => 0,
            'users_skipped' => 0,
        ];

        if (!config('engagement.dispatch_enabled')) {
            return $totals;
        }

        $users = User::query()->where('active', true)
            ->whereIn('role', [User::ROLE_MANAGER, User::ROLE_ROOT]);

        if ($forcedUserId !== null) {
            $users->whereKey($forcedUserId);
        }
        $pilotUserId = config('engagement.pilot_user_id');
        if ($pilotUserId !== null && $pilotUserId !== '') {
            $users->whereKey((int) $pilotUserId);
        }

        foreach ($users->lazyById() as $user) {
            $totals['users_scanned']++;

            if ($dryRun) {
                $engagement = $user->engagement ?? new UserEngagement();
                $due = $this->duePayload($user, $engagement) !== null;
            } else {
                $token = $this->enqueueForUser($user->id);
                $due = $token !== null;
                if ($due) {
                    $totals['emails_queued']++;
                    Log::info('engagement.digest.queued', ['digest' => $token]);
                }
            }

            if (!$due) {
                $totals['users_skipped']++;
            } elseif ($dryRun) {
                $totals['would_dispatch']++;
            }
        }

        return $totals;
    }

    private function enqueueForUser(int $userId): ?string
    {
        $queueConfig = config('queue.connections.' . SendEngagementDigestEmailJob::CONNECTION);
        if (($queueConfig['connection'] ?? DB::getDefaultConnection()) !== DB::getDefaultConnection()
            || ($queueConfig['driver'] ?? null) !== 'database') {
            throw new LogicException('Engagement queue and state must share the application database connection.');
        }

        return DB::transaction(function () use ($userId) {
            $user = User::query()->lockForUpdate()->find($userId);
            if (!$user) {
                return null;
            }
            $engagement = UserEngagement::query()->where('user_id', $userId)->lockForUpdate()->first()
                ?? new UserEngagement(['user_id' => $userId]);
            $payload = $this->duePayload($user, $engagement);
            if ($payload === null) {
                return null;
            }

            $token = (string) Str::uuid();
            $engagement->pending_digest_token = $token;
            $engagement->pending_digest_at = now();
            $engagement->save();

            $job = (new SendEngagementDigestEmailJob($userId, $payload, $token))
                ->onConnection(SendEngagementDigestEmailJob::CONNECTION)
                ->onQueue(SendEngagementDigestEmailJob::QUEUE)
                ->beforeCommit();
            Queue::connection(SendEngagementDigestEmailJob::CONNECTION)->pushOn(SendEngagementDigestEmailJob::QUEUE, $job);

            return $token;
        }, 3);
    }

    private function duePayload(User $user, UserEngagement $engagement): ?array
    {
        if (!$this->isEligible($user) || $engagement->opt_out
            || ($engagement->pending_digest_token && !$this->pendingDigestExpired($engagement))) {
            return null;
        }

        $payload = $this->buildDigestPayload($user->setRelation('engagement', $engagement));

        return $payload['reasons'] && $this->canSendNow($engagement, $payload) ? $payload : null;
    }

    public function isEligible(User $user): bool
    {
        $pilotUserId = config('engagement.pilot_user_id');

        return $user->active && !empty($user->email)
            && in_array($user->role, [User::ROLE_MANAGER, User::ROLE_ROOT], true)
            && ($pilotUserId === null || $pilotUserId === '' || $user->id === (int) $pilotUserId);
    }

    public function pendingDigestExpired(UserEngagement $engagement): bool
    {
        return !$engagement->pending_digest_at
            || $engagement->pending_digest_at->lte(now()->subMinutes(config('engagement.job_max_age_minutes')));
    }

    public function buildDigestPayload(User $user): array
    {
        $preferences = $this->getAlertPreferences($user);
        $abVariant = $this->resolveAbVariant($user);

        $payload = [
            'reasons' => [],
            'meta' => [
                'client_count' => $user->clients()->count(),
                'avaliation_count' => $user->avaliations()->count(),
                'ab_variant' => $abVariant,
            ],
        ];

        $reasons = [
            $this->buildInactiveLoginReason($user, $preferences),
            $this->buildMissingSetupReason($payload, $preferences),
            $this->buildBirthdayTodayReason($user, $preferences),
            $this->buildGoalNearDeadlineReason($user, $preferences),
            $this->buildClientWithoutRecentAvaliationReason($user, $preferences),
            $this->buildRevaluationNearReason($user, $preferences),
        ];

        $payload['reasons'] = array_values(array_filter($reasons));

        return $payload;
    }

    private function resolveAbVariant(User $user): string
    {
        if (!(bool) env('ENGAGEMENT_AB_TEST_ENABLED', true)) {
            return 'a';
        }

        $variantBPercent = max(0, min(100, (int) env('ENGAGEMENT_AB_TEST_B_PERCENT', 50)));
        $bucket = (abs(crc32('engagement_ab_' . $user->id)) % 100) + 1;

        return $bucket <= $variantBPercent ? 'b' : 'a';
    }

    private function buildInactiveLoginReason(User $user, array $preferences): ?array
    {
        $inactiveDaysThreshold = (int) env('ENGAGEMENT_INACTIVE_DAYS', 5);
        $lastLoginAt = $user->last_login_at ?? $user->created_at;
        if (!$lastLoginAt) {
            return null;
        }

        $daysWithoutLogin = Carbon::parse($lastLoginAt)->diffInDays(now());
        if (!$preferences[UserEngagement::ALERT_INACTIVE_LOGIN] || $daysWithoutLogin < $inactiveDaysThreshold) {
            return null;
        }

        return [
            'type' => UserEngagement::ALERT_INACTIVE_LOGIN,
            'days' => $daysWithoutLogin,
        ];
    }

    private function buildMissingSetupReason(array $payload, array $preferences): ?array
    {
        $missingClient = $payload['meta']['client_count'] === 0;
        $missingAvaliation = $payload['meta']['avaliation_count'] === 0;

        if (!$preferences[UserEngagement::ALERT_MISSING_SETUP] || (!$missingClient && !$missingAvaliation)) {
            return null;
        }

        return [
            'type' => UserEngagement::ALERT_MISSING_SETUP,
            'missing_client' => $missingClient,
            'missing_avaliation' => $missingAvaliation,
        ];
    }

    private function buildBirthdayTodayReason(User $user, array $preferences): ?array
    {
        $today = now()->format('m-d');
        $birthdaysToday = $user->clients()
            ->whereRaw("DATE_FORMAT(birthdate, '%m-%d') = ?", [$today])
            ->count();

        if (!$preferences[UserEngagement::ALERT_BIRTHDAY_TODAY] || $birthdaysToday <= 0) {
            return null;
        }

        return [
            'type' => UserEngagement::ALERT_BIRTHDAY_TODAY,
            'count' => $birthdaysToday,
        ];
    }

    private function buildGoalNearDeadlineReason(User $user, array $preferences): ?array
    {
        $goalsDays = (int) env('ENGAGEMENT_GOAL_NEAR_DAYS', 7);
        $goalsNear = Client::query()
            ->where('user_id', $user->id)
            ->whereHas('goals', function ($query) use ($goalsDays) {
                $query->whereBetween('deadline', [now()->startOfDay(), now()->addDays($goalsDays)->endOfDay()]);
            })
            ->count();

        if (!$preferences[UserEngagement::ALERT_GOAL_NEAR_DEADLINE] || $goalsNear <= 0) {
            return null;
        }

        return [
            'type' => UserEngagement::ALERT_GOAL_NEAR_DEADLINE,
            'count' => $goalsNear,
            'days' => $goalsDays,
        ];
    }

    private function buildClientWithoutRecentAvaliationReason(User $user, array $preferences): ?array
    {
        $noAvalDays = (int) env('ENGAGEMENT_NO_AVALIATION_DAYS', 30);
        $clientsNoRecentAval = Client::query()
            ->where('user_id', $user->id)
            ->whereDoesntHave('avaliations', function ($query) use ($noAvalDays) {
                $query->where('date', '>=', now()->subDays($noAvalDays)->format('Y-m-d'));
            })
            ->count();

        if (!$preferences[UserEngagement::ALERT_CLIENT_WITHOUT_RECENT_AVALIATION] || $clientsNoRecentAval <= 0) {
            return null;
        }

        return [
            'type' => UserEngagement::ALERT_CLIENT_WITHOUT_RECENT_AVALIATION,
            'count' => $clientsNoRecentAval,
            'days' => $noAvalDays,
        ];
    }

    private function buildRevaluationNearReason(User $user, array $preferences): ?array
    {
        if (!$user->hasPremiumPlan()) {
            return null;
        }

        $revalDays = (int) env('ENGAGEMENT_REVALUATION_DAYS', 2);
        $clientIds = $user->clients()->pluck('id')->toArray();
        if (empty($clientIds)) {
            return null;
        }

        $revaluationsNear = Avaliation::query()
            ->whereIn('client_id', $clientIds)
            ->whereNotNull('revaluation_date')
            ->whereBetween('revaluation_date', [now()->format('Y-m-d'), now()->addDays($revalDays)->format('Y-m-d')])
            ->count();

        if (!$preferences[UserEngagement::ALERT_REVALUATION_NEAR] || $revaluationsNear <= 0) {
            return null;
        }

        return [
            'type' => UserEngagement::ALERT_REVALUATION_NEAR,
            'count' => $revaluationsNear,
            'days' => $revalDays,
        ];
    }

    private function getAlertPreferences(User $user): array
    {
        $engagement = $user->engagement;
        if (!$engagement) {
            return UserEngagement::getDefaultAlertPreferences();
        }

        return $engagement->getMergedAlertPreferences();
    }

    public function canSendNow(UserEngagement $engagement, array $payload): bool
    {
        if ($engagement->opt_out) {
            return false;
        }

        $minDaysBetweenEmails = (int) env('ENGAGEMENT_MIN_DAYS_BETWEEN_EMAILS', 3);
        if ($engagement->last_sent_at && $engagement->last_sent_at->diffInDays(now()) < $minDaysBetweenEmails) {
            return false;
        }

        $state = $engagement->trigger_state ?? [];
        $perTypeCooldown = (int) env('ENGAGEMENT_PER_TYPE_COOLDOWN_DAYS', 7);
        foreach ($payload['reasons'] as $reason) {
            $type = $reason['type'] ?? '';
            $lastTypeSentAt = $state[$type] ?? null;
            if (!$lastTypeSentAt) {
                continue;
            }

            if (Carbon::parse($lastTypeSentAt)->diffInDays(now()) < $perTypeCooldown) {
                return false;
            }
        }

        return true;
    }
}
