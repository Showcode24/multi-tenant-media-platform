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

    // Upstream IPTV (Xtream Codes) provider. Used only when all three are set;
    // otherwise the active Stream Source / built-in default is used.
    'xtream' => [
        'host' => env('XTREAM_HOST'),
        'username' => env('XTREAM_USERNAME'),
        'password' => env('XTREAM_PASSWORD'),
        // Last-resort provider (after XTREAM_* and an active Stream Source) and the HLS server.
        'default_host' => env('XTREAM_DEFAULT_HOST'),
        'default_username' => env('XTREAM_DEFAULT_USERNAME'),
        'default_password' => env('XTREAM_DEFAULT_PASSWORD'),
        'hls_host' => env('XTREAM_HLS_HOST'),
        // Direct 302 to the provider exposes its credentials to the player. Off unless explicitly enabled.
        'allow_redirect' => (bool) env('XTREAM_ALLOW_REDIRECT', false),
    ],

];
