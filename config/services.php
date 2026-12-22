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

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    'scanner' => [
        'cron_token' => env('SCANNER_CRON_TOKEN'),
    ],

    'groww' => [
        'access_token' => env('GROWW_ACCESS_TOKEN'),
        'api_key' => env('GROWW_API_KEY'),
        'api_secret' => env('GROWW_API_SECRET'),
    ],

    'groww_temp_prev_day_sync' => [
        'enabled' => filter_var(env('GROWW_TEMP_PREV_DAY_SYNC_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
        'cron_secret' => env('GROWW_TEMP_PREV_DAY_SYNC_SECRET'),
        'rate_limit_per_minute' => max(1, (int) env('GROWW_TEMP_PREV_DAY_SYNC_RATE_LIMIT', 10)),
    ],

];
