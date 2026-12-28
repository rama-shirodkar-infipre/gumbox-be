<?php

return [

    'gumbox_mock_payments' => env('GUMBOX_MOCK_PAYMENTS', false),
    'gumbox_manual_document_review' => env('GUMBOX_MANUAL_DOCUMENT_REVIEW', false),
    'gumbox_webhook_secrets' => [
        'RAZORPAY' => json_decode(env('GUMBOX_RAZORPAY_WEBHOOK_SECRETS', '{}'), true) ?: [],
        'CASHFREE' => json_decode(env('GUMBOX_CASHFREE_WEBHOOK_SECRETS', '{}'), true) ?: [],
    ],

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

];
