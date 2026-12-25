<?php

namespace App\Services\Engagement;

use App\Jobs\SendEngagementDigestEmailJob;
use App\Models\User;
use App\Models\UserEngagement;
use Illuminate\Support\Facades\DB;

class EngagementDigestDelivery
{
    public function __construct(
        private EngagementDigestService $digests,
        private EngagementDigestTransport $transport
    ) {
    }

    public function process(SendEngagementDigestEmailJob $job): string
    {
        if ($job->digestToken === null) {
            return 'discarded_legacy';
        }

        // Keep the locks through SMTP and commit. A second worker cannot send
        // the same reservation, even if Laravel's queue reservation is redelivered.
        return DB::transaction(function () use ($job) {
            $user = User::query()->lockForUpdate()->find($job->userId);
            if (!$user) {
                return 'discarded_ineligible';
            }

            $engagement = $this->reservation($job)->lockForUpdate()->first();
            if (!$engagement) {
                return 'discarded_duplicate';
            }

            $outcome = $this->sendIfRelevant($user, $engagement, $job);
            $engagement->pending_digest_token = null;
            $engagement->pending_digest_at = null;
            $engagement->save();

            return $outcome;
        });
    }

    public function releaseReservation(SendEngagementDigestEmailJob $job): void
    {
        if ($job->digestToken !== null) {
            $this->reservation($job)->update(['pending_digest_token' => null, 'pending_digest_at' => null]);
        }
    }

    private function reservation(SendEngagementDigestEmailJob $job)
    {
        return UserEngagement::query()->where('user_id', $job->userId)
            ->where('pending_digest_token', $job->digestToken);
    }

    private function sendIfRelevant(User $user, UserEngagement $engagement, SendEngagementDigestEmailJob $job): string
    {
        if ($this->digests->pendingDigestExpired($engagement)) {
            return 'discarded_expired';
        }

        if (!$this->digests->isEligible($user) || $engagement->opt_out) {
            return 'discarded_ineligible';
        }

        $payload = $this->digests->buildDigestPayload($user->setRelation('engagement', $engagement));
        $queuedTypes = array_column($job->payload['reasons'], 'type');
        if (!$engagement->pending_digest_at->isToday()) {
            // A birthday from a different day is a new trigger.
            $queuedTypes = array_diff($queuedTypes, [UserEngagement::ALERT_BIRTHDAY_TODAY]);
        }

        $payload['reasons'] = array_values(array_filter($payload['reasons'], function (array $reason) use ($queuedTypes) {
            return in_array($reason['type'], $queuedTypes, true);
        }));
        if (!$payload['reasons']) {
            return 'discarded_irrelevant';
        }
        if (!$this->digests->canSendNow($engagement, $payload)) {
            return 'discarded_cooldown';
        }

        $this->transport->send($user, $payload);

        $state = $engagement->trigger_state ?? [];
        $acceptedAt = now();
        foreach ($payload['reasons'] as $reason) {
            $state[$reason['type']] = $acceptedAt->format('Y-m-d H:i:s');
        }

        $engagement->last_sent_at = $acceptedAt;
        $engagement->last_sent_type = UserEngagement::SENT_TYPE_DIGEST;
        $engagement->last_payload = $payload;
        $engagement->trigger_state = $state;

        return 'transport_accepted';
    }
}
