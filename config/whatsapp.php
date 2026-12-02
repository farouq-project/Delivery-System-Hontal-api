<?php

/*
 * WhatsApp Business Platform (Cloud API) — order notifications.
 *
 * Accounts are per merchant (wa_accounts). A future single Hontal Meta app with
 * Embedded Signup can use the platform-level app secret and verify token below;
 * an account's own app secret, when set, takes precedence.
 */
return [

    'graph_url'     => env('WHATSAPP_GRAPH_URL', 'https://graph.facebook.com'),
    'graph_version' => env('WHATSAPP_GRAPH_VERSION') ?: 'v23.0',
    'timeout'       => (int) env('WHATSAPP_HTTP_TIMEOUT', 15),

    // Platform-level Meta app (optional today)
    'app_secret'   => env('WHATSAPP_APP_SECRET'),
    'verify_token' => env('WHATSAPP_WEBHOOK_VERIFY_TOKEN'),

    // Outgoing messages always go through this queue, independent of the app's default
    // connection (production runs QUEUE_CONNECTION=sync for the existing jobs).
    'queue_connection' => env('WHATSAPP_QUEUE_CONNECTION') ?: 'database',
    'queue'            => env('WHATSAPP_QUEUE') ?: 'whatsapp',

    // Links in messages point to the public tracking page. Set TRACKING_BASE_URL (or FRONTEND_URL);
    // an empty value falls through to the next one. The URL button in the Meta template must use the same base.
    'tracking_base_url' => rtrim((string) (env('TRACKING_BASE_URL') ?: env('FRONTEND_URL') ?: 'https://app.hontal.id'), '/'),

    // "Arriving soon": straight-line distance × road factor at the merchant's average speed
    'road_factor'       => 1.3,
    'default_speed_kmh' => 20,
    'default_eta_minutes' => 5,
];
