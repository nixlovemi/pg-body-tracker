<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'mailgun' => [
        'domain' => env('MAILGUN_DOMAIN'),
        'secret' => env('MAILGUN_SECRET'),
        'endpoint' => env('MAILGUN_ENDPOINT', 'api.mailgun.net'),
    ],

    'postmark' => [
        'token' => env('POSTMARK_TOKEN'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    // Existing public GA4 measurement IDs; optional deployment overrides.
    'analytics' => [
        'site' => [
            'measurement_id' => env('GOOGLE_ANALYTICS_SITE_ID', 'G-EN2Y0DK5RE'),
            'routes' => ['site.home', 'site.privacy', 'site.terms', 'site.faq'],
        ],
        'app' => [
            'measurement_id' => env('GOOGLE_ANALYTICS_APP_ID', 'G-J4EGCK5K6Z'),
            // Only generic navigation. No signed links, patient IDs, photos or reports.
            'routes' => [
                'app.login', 'app.register', 'app.registerPremium',
                'app.dashboard.index', 'app.client.index', 'app.client.add',
                'app.avaliation.index', 'app.calendar.index', 'app.report.index',
                'app.subscription.upgrade', 'app.support.index',
            ],
        ],
    ],

    'google' => [
        'client_id' => env('GOOGLE_CLIENT_ID'),
        'client_secret' => env('GOOGLE_CLIENT_SECRET'),
        'redirect' => env('GOOGLE_REDIRECT_URI'),
    ],

];
