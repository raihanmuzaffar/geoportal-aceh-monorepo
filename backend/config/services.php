<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Resend, Postmark, AWS, and more. This file provides the de facto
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

    'ml' => [
        'url' => env('ML_SERVICE_URL', 'http://ml-service:8001'),
        'api_key' => env('ML_SERVICE_API_KEY'),
        'timeout' => (int) env('ML_SERVICE_TIMEOUT', 30),
        'training_timeout' => (int) env('ML_SERVICE_TRAINING_TIMEOUT', 600),
        'max_concurrent_training_jobs' => (int) env('ML_MAX_CONCURRENT_TRAINING_JOBS', 2),
        'max_training_dataset_bytes' => (int) env('ML_MAX_TRAINING_DATASET_BYTES', 26214400),
        'enforce_maker_checker' => filter_var(
            env('ML_ENFORCE_MAKER_CHECKER', true),
            FILTER_VALIDATE_BOOLEAN,
        ),
    ],

];
