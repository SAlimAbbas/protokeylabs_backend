<?php

return [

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

    'razorpay' => [
        'key' => env('RAZORPAY_KEY_ID'),
        'secret' => env('RAZORPAY_KEY_SECRET'),
        'webhook_secret' => env('RAZORPAY_WEBHOOK_SECRET'),
        'currency' => env('RAZORPAY_CURRENCY', 'INR'),
        'online_enabled' => filter_var(env('PAYMENT_ONLINE_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
    ],

    'google' => [
        'client_id' => env('GOOGLE_CLIENT_ID'),
        'client_secret' => env('GOOGLE_CLIENT_SECRET'),
        'redirect' => env('GOOGLE_REDIRECT_URI', '/api/auth/google/callback'),
    ],

    'cloudinary' => [
        'cloud_name' => env('CLOUDINARY_CLOUD_NAME'),
        'api_key' => env('CLOUDINARY_API_KEY'),
        'api_secret' => env('CLOUDINARY_API_SECRET'),
        'upload_preset' => env('CLOUDINARY_UPLOAD_PRESET'),
    ],

    'frontend' => [
        'url' => rtrim((string) env('FRONTEND_URL', 'http://localhost:3000'), '/'),
    ],

    'turnstile' => [
        'secret' => env('TURNSTILE_SECRET_KEY'),
        'hostnames' => env('TURNSTILE_HOSTNAMES', ''),
    ],

    'captcha' => [
        'required' => env('CAPTCHA_REQUIRED') !== null
            ? filter_var(env('CAPTCHA_REQUIRED'), FILTER_VALIDATE_BOOLEAN)
            : null,
    ],

    'admin' => [
        'require_mfa' => env('ADMIN_REQUIRE_MFA') !== null
            ? filter_var(env('ADMIN_REQUIRE_MFA'), FILTER_VALIDATE_BOOLEAN)
            : null,
    ],

    'countrystatecity' => [
        'key' => env('COUNTRYSTATECITY_API_KEY'),
    ],

    'exchangerate' => [
        'key' => env('EXCHANGERATE_API_KEY'),
    ],

];
