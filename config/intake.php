<?php

/*
|--------------------------------------------------------------------------
| Order via WhatsApp chat ("intake")
|--------------------------------------------------------------------------
| The bot collects an order in the customer's chat: products and quantities,
| location, payment, then confirms. Switched on per merchant in
| tenant_wa_settings (default off). The AI only reads the chat; prices always
| come from the merchant's own products and units.
*/

return [

    // Extraction model behind App\Services\Intake\Ai\OrderExtractor
    'ai' => [
        'provider'         => env('INTAKE_AI_PROVIDER', 'openai'),
        'api_key'          => env('OPENAI_API_KEY'),
        'base_url'         => env('OPENAI_BASE_URL', 'https://api.openai.com/v1'),
        // gpt-5-mini was shut down by OpenAI on 11 Dec 2026 (every call returned 404)
        'model'            => env('INTAKE_AI_MODEL', 'gpt-5.4-mini'),
        'reasoning_effort' => env('INTAKE_AI_REASONING', 'low'),
        'timeout'          => (int) env('INTAKE_AI_TIMEOUT', 45),
        // USD per 1M tokens: input, cached input, output (reasoning tokens are billed as output)
        'prices' => [
            'gpt-5.4-mini'  => ['input' => 0.75, 'cached' => 0.075, 'output' => 4.50],
            'gpt-6.1-terra' => ['input' => 1.00, 'cached' => 0.05, 'output' => 5.00],
            'gpt-5-mini' => ['input' => 0.25, 'cached' => 0.025, 'output' => 2.00],
            'gpt-5-nano' => ['input' => 0.05, 'cached' => 0.005, 'output' => 0.40],
            'gpt-5'      => ['input' => 1.25, 'cached' => 0.125, 'output' => 10.00],
        ],
    ],

    // Per-merchant monthly AI spending cap when the merchant has none set (USD)
    'default_budget_usd' => 2.00,

    // Silence: a reminder after this long without an answer, then the intake expires (defaults; per merchant in tenant_wa_settings)
    'remind_after_minutes' => 60,
    'expire_after_minutes' => 360,

    // Times the bot asks for the same detail before it hands the chat to the admin
    'max_retries' => 2,

    // An earlier customer message is read with the first one when an intake starts (minutes)
    'lookback_minutes' => 120,

    // Products of the catalogue sent to the model at most
    'catalogue_limit' => 200,

    // Typed addresses: Google results trusted without a pin check never; these are the ones
    // precise enough to propose as a pin (anything vaguer asks for a shared location instead)
    'precise_location_types' => ['ROOFTOP', 'RANGE_INTERPOLATED'],
    'precise_result_types'   => ['street_address', 'premise', 'subpremise', 'establishment', 'point_of_interest'],

    // Words that may start an intake from the customer's own message (only with the
    // keyword switch on; the model then decides whether it really is an order)
    'default_keywords' => ['pesan', 'order', 'beli', 'mau ambil', 'minta kirim', 'antar', 'stok', 'ready'],

    // Chat orders are filed under this cashier, so they show in the Cashier Report
    'cashier_name' => 'Chat WhatsApp',

    // Payment proof photos (private disk)
    'proof_disk' => 'local',
];
