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
        'token' => env('POSTMARK_TOKEN'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'resend' => [
        'key' => env('RESEND_KEY'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    // Powers ReceiptOcrService — a single platform-wide key (set once by
    // the hosting operator), not a per-company credential like WhatsApp's
    // SmsConfig/WhatsAppConfig: asking every company owner to sign up for
    // Google Cloud themselves would defeat the point of a feature meant
    // to make data entry faster, not slower.
    'google_vision' => [
        'key' => env('GOOGLE_VISION_API_KEY'),
    ],

    // Powers AiDocumentDraftingService and AiChatService — a single
    // platform-wide key, same reasoning as google_vision above: this is
    // an Anthropic developer-platform credential, not something every
    // company should need to sign up for separately.
    // Public, key-less rate service (opt-in per company). Returns {rates: {CODE: units per 1 base}}.
    'exchange_rates' => [
        'url' => env('EXCHANGE_RATES_URL', 'https://open.er-api.com/v6/latest'),
    ],

    'anthropic' => [
        'key' => env('ANTHROPIC_API_KEY'),
        'model' => env('ANTHROPIC_MODEL', 'claude-sonnet-5-5'),
    ],

];
