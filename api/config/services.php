<?php

return [
    'stripe' => [
        'secret' => env('STRIPE_SECRET_KEY'),
        'connect_webhook_secret' => env('STRIPE_CONNECT_WEBHOOK_SECRET'),
        'connect_account_type' => env('STRIPE_CONNECT_ACCOUNT_TYPE', 'express'),
    ],
    'portal' => [
        'callback_secret' => env('PORTAL_CALLBACK_SECRET'),
    ],
];
