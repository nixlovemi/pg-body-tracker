<?php

return [
    // Opt in only after the legacy panel jobs have been disabled and drained.
    'enabled' => env('PG_SCHEDULER_ENABLED', false),
    // Deliberately not inferred from APP_TIME_ZONE: the old cron used the host clock.
    'timezone' => env('PG_SCHEDULER_TIMEZONE'),
];
