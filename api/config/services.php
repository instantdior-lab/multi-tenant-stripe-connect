<?php

return [
    'stripe' => [
        'secret' => env('STRIPE_SECRET_KEY'),
        'connect_webhook_secret' => env('STRIPE_CONNECT_WEBHOOK_SECRET'),
        'connect_account_type' => env('STRIPE_CONNECT_ACCOUNT_TYPE', 'express'),
    ],
    'portal' => [
        'callback_secret' => env('PORTAL_CALLBACK_SECRET'),
        // Used only for the monitoring health-report push (App\Services\PortalCallbackService::sendHealthEvent).
        // Per-tenant callbacks keep using the tenant's own portal_callback_url.
        'base_url' => env('PORTAL_BASE_URL', 'https://portal.seostech.fr'),
    ],
];
