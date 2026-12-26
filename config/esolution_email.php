<?php

return [
    'strategy' => env('LAREMAIL_STRATEGY', 'round_robin'), // round_robin|fixed
    'default_provider' => env('LAREMAIL_DEFAULT', 'sendgrid_1'),

    'providers' => [
        'sendgrid_1' => [
            'driver' => 'sendgrid',
            'api_key' => env('SENDGRID_API_KEY'),
            'from_email' => env('MAIL_FROM_ADDRESS', 'no-reply@example.com'),
            'from_name'  => env('MAIL_FROM_NAME', 'No Reply'),
            'sandbox_mode' => env('SENDGRID_SANDBOX', false),
            // 'host' => 'https://api.eu.sendgrid.com', // optional, e.g. EU data residency
            'timeout' => (int) env('SENDGRID_TIMEOUT', 30),         // seconds, whole request
            'connect_timeout' => (int) env('SENDGRID_CONNECT_TIMEOUT', 10),
        ],
    ],

    'routes' => [
        // false: the package registers no routes (prefix may then be omitted).
        'enabled' => true,
        'prefix' => 'laravel-email',
        // Admin API (templates, broadcasts, suppressions).
        'middleware' => ['api', 'auth:api'],
        // Extra limiter on the mass-send endpoints (add recipients, start).
        'send_throttle' => env('LAREMAIL_SEND_THROTTLE', '10,1'),
        // SendGrid event webhook: signature-verified, no user auth.
        'webhook_middleware' => ['api'],
        // Open pixel + unsubscribe links: reached from email clients, token-protected.
        'public_middleware' => ['api', 'throttle:120,1'],
    ],

    'permissions' => [
        'templates_view' => 'Email.Templates.View',
        'templates_create' => 'Email.Templates.Create',
        'broadcasts_create' => 'Email.Broadcasts.Create',
        'broadcasts_edit' => 'Email.Broadcasts.Edit',
        'broadcasts_send' => 'Email.Broadcasts.Send',
        'suppressions_view' => 'Email.Suppressions.View',
        'suppressions_create' => 'Email.Suppressions.Create',
        'suppressions_delete' => 'Email.Suppressions.Delete',
    ],

    'webhook' => [
        // SendGrid "Signed Event Webhook" verification key (Settings > Mail Settings > Event Webhook).
        'sendgrid_public_key' => env('SENDGRID_WEBHOOK_PUBLIC_KEY'),
        // Requests without a valid signature are rejected. Only disable for local development.
        'verify' => env('SENDGRID_WEBHOOK_VERIFY', true),
        // Max age of the signed timestamp, seconds.
        'tolerance' => (int) env('SENDGRID_WEBHOOK_TOLERANCE', 300),
    ],

    'rate_limit_per_minute' => env('LAREMAIL_RPM', 600),
    'max_recipients_per_request' => 1000,
    'list_unsubscribe' => true,
];
