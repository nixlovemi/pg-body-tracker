<?php

return [
    // Disabled by default. Absolute physical path outside the application.
    'private_root' => env('PGBT_DEPLOY_STATUS_PRIVATE_ROOT'),

    // UI only. Manual installations must opt in and record a verified tag.
    // Switch back to confirmed before enabling receipt-based automation.
    'display_source' => env('PGBT_RELEASE_DISPLAY_SOURCE', 'confirmed'),
    'manual_tag' => env('PGBT_MANUAL_RELEASE_TAG'),
];
