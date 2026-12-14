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
    // Failed-login limits (App\Http\Middleware\ThrottleFailedLogins). decay = window in seconds.
    'login_throttle' => [
        'enabled' => (bool) env('LOGIN_THROTTLE_ENABLED', true),
        'console' => ['per_user' => (int) env('LOGIN_THROTTLE_CONSOLE_PER_USER', 5), 'per_ip' => (int) env('LOGIN_THROTTLE_CONSOLE_PER_IP', 20), 'decay' => 900],
        'xtream' => ['per_user' => (int) env('LOGIN_THROTTLE_XTREAM_PER_USER', 10), 'per_ip' => (int) env('LOGIN_THROTTLE_XTREAM_PER_IP', 60), 'decay' => 600],
        'stream' => ['per_user' => (int) env('LOGIN_THROTTLE_STREAM_PER_USER', 20), 'per_ip' => (int) env('LOGIN_THROTTLE_STREAM_PER_IP', 120), 'decay' => 600],
    ],

    'xtream' => [
        'host' => env('XTREAM_HOST'),
        'username' => env('XTREAM_USERNAME'),
        'password' => env('XTREAM_PASSWORD'),
        // .env provider (XTREAM_* first, else XTREAM_DEFAULT_*): used only while no provider line is enabled.
        // XTREAM_HLS_HOST: HLS segment origin when the playlist's own origin is unknown.
        'default_host' => env('XTREAM_DEFAULT_HOST'),
        'default_username' => env('XTREAM_DEFAULT_USERNAME'),
        'default_password' => env('XTREAM_DEFAULT_PASSWORD'),
        'hls_host' => env('XTREAM_HLS_HOST'),
        // Direct 302 to the provider exposes its credentials to the player. Off unless explicitly enabled.
        'allow_redirect' => (bool) env('XTREAM_ALLOW_REDIRECT', false),

        // One-connection gate for upstream streams (account-level OS file lock). The lock directory must be
        // on local disk, outside the web root, and must never be deleted or swapped while streams run.
        'gate' => [
            'dir' => env('XTREAM_GATE_DIR'),                                   // default: storage/stream-gate
            'wait_seconds' => (float) env('XTREAM_GATE_WAIT_SECONDS', 10),     // same-player handover wait
            'poll_ms' => (int) env('XTREAM_GATE_POLL_MS', 25),
            'nodata_seconds' => (int) env('XTREAM_GATE_NODATA_SECONDS', 30),   // provider silent -> stop
            'supersede_check_ms' => (int) env('XTREAM_GATE_SUPERSEDE_CHECK_MS', 250),
            'metadata_ttl' => (int) env('XTREAM_GATE_METADATA_TTL', 21600),
            'metadata_cooloff' => (int) env('XTREAM_GATE_METADATA_COOLOFF', 3600),
        ],

        // Connection limit of the legacy .env provider (used only while no provider line is enabled).
        'max_connections' => (int) env('XTREAM_MAX_CONNECTIONS', 1),
        // Connection limit for direct content-item URLs that belong to no known provider account.
        'direct_max_connections' => (int) env('XTREAM_DIRECT_MAX_CONNECTIONS', 1),

        // Provider-line failover: only before the first byte reaches the player.
        'failover' => [
            'max_candidates' => (int) env('XTREAM_FAILOVER_MAX_CANDIDATES', 3),   // lines tried per request
            'cooldown_seconds' => (int) env('XTREAM_FAILOVER_COOLDOWN_SECONDS', 60), // deprioritise a failed line
            'sticky_seconds' => (int) env('XTREAM_STICKY_SECONDS', 21600),        // player+title stays on its line
        ],

        // Scheduled provider health checks (php artisan providers:health-check).
        'health' => [
            'unhealthy_after' => (int) env('XTREAM_HEALTH_UNHEALTHY_AFTER', 2),
            'connect_timeout' => (int) env('XTREAM_HEALTH_CONNECT_TIMEOUT', 8),
            'timeout' => (int) env('XTREAM_HEALTH_TIMEOUT', 15),
        ],

        // Shared catalogue (php artisan providers:sync-catalogue).
        'catalogue' => [
            'auto_sync' => (bool) env('XTREAM_CATALOGUE_AUTO_SYNC', true),
            'download_timeout' => (int) env('XTREAM_CATALOGUE_DOWNLOAD_TIMEOUT', 600),
            'synthetic_category_ids' => ['movie' => '990001', 'live' => '990002'],
        ],

        // stream_sessions statistics (php artisan providers:prune-sessions keeps `keep_days`).
        'sessions' => [
            'enabled' => (bool) env('XTREAM_SESSIONS_ENABLED', true),
            'keep_days' => (int) env('XTREAM_SESSIONS_KEEP_DAYS', 30),
        ],
    ],

];
