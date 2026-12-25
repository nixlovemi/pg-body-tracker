<?php

return [
    'dispatch_enabled' => env('ENGAGEMENT_DISPATCH_ENABLED', true),
    'pilot_user_id' => env('ENGAGEMENT_PILOT_USER_ID'),
    'job_max_age_minutes' => max(1, (int) env('ENGAGEMENT_JOB_MAX_AGE_MINUTES', 120)),
];
