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

    // Ask Meta about a number in the background when a WhatsApp page opens or messages arrive and
    // the last check is old (see CheckMetaStatus). Checks after a notice from Meta always run.
    'meta_auto_check'  => (bool) env('WHATSAPP_META_AUTO_CHECK', true),

    // Links in messages point to the public tracking page. Set TRACKING_BASE_URL (or FRONTEND_URL);
    // an empty value falls through to the next one. The URL button in the Meta template must use the same base.
    'tracking_base_url' => rtrim((string) (env('TRACKING_BASE_URL') ?: env('FRONTEND_URL') ?: 'https://app.hontal.id'), '/'),

    // "Arriving soon": straight-line distance × road factor at the merchant's average speed
    'road_factor'       => 1.3,
    'default_speed_kmh' => 20,
    'default_eta_minutes' => 5,

    // ETA in the "driver assigned" message: the driver's GPS (no older than this) through the stops
    // before the order, plus handover minutes per stop; otherwise the merchant's fallback minutes
    'position_max_age_minutes'     => 15,
    'default_stop_minutes'         => 3,
    'default_eta_fallback_minutes' => 60,

    // Tracking auto-reply: at most one per order, and one admin alert per customer, in this many minutes
    'auto_reply_cooldown_minutes' => 10,

    // An order notification not sent within this many minutes of its trigger is skipped, never sent late
    'max_delay_minutes' => 30,

    // Links in admin alerts (web push, email, in-app) open the dashboard here
    'dashboard_url' => rtrim((string) (env('FRONTEND_URL') ?: 'https://app.hontal.id'), '/'),
];
