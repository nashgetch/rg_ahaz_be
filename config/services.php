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

    'sms' => [
        'base_url' => env('SMS_BASE_URL'),
        'api_key' => env('SMS_API_KEY'),
        'username' => env('SMS_USERNAME'),
        'password' => env('SMS_PASSWORD'),
        'from' => env('SMS_FROM', '8419'),
        // Local/testing only: accept the last six digits of the phone as the
        // login code. Ignored in production regardless of this value.
        'allow_phone_suffix_otp' => (bool) env('AUTH_ALLOW_PHONE_SUFFIX_OTP', false),
    ],

    // Numbers set aside for testing, honoured in every environment including
    // production: they sign in with the last six digits of the number as the
    // code (no SMS is sent) and play without a subscription. Comma-separated;
    // empty turns it off. See App\Support\TestPhones.
    'test_phones' => [
        'numbers' => env('TEST_PHONE_NUMBERS', ''),
        // Tokens a test account starts with when it is first created.
        'starting_tokens' => (int) env('TEST_PHONE_STARTING_TOKENS', 500),
    ],

    'subscription' => [
        // Local/testing only: let anyone sign in and play without a paid
        // subscription. Ignored in production regardless of this value.
        'disable_gate' => (bool) env('SUBSCRIPTION_GATE_DISABLED', false),
        // Tokens given to an account created while the gate is disabled.
        'local_starting_tokens' => (int) env('LOCAL_STARTING_TOKENS', 500),
    ],

];
