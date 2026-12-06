<?php

/*
 * Web Push (admin alerts on phones and desktops through the installed Hontal app).
 * VAPID keys: base64url, as produced by `php artisan webpush:keys`. The public key is served
 * by the API (GET /api/v1/push/key), so the frontend needs no configuration.
 */
return [
    'public_key'  => env('WEBPUSH_VAPID_PUBLIC_KEY'),
    'private_key' => env('WEBPUSH_VAPID_PRIVATE_KEY'),
    // Contact for push services: a mailto: or https: URL
    'subject'     => env('WEBPUSH_SUBJECT') ?: (env('FRONTEND_URL') ?: 'https://app.hontal.id'),
    'ttl'         => 6 * 3600, // an alert older than this is not delivered any more
];
