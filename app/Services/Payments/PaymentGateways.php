<?php

namespace App\Services\Payments;

use App\Models\TenantWaSetting;

/** The merchant's online payment provider, when switched on (default off) */
class PaymentGateways
{
    public const PROVIDERS = ['midtrans' => MidtransGateway::class];

    public static function for(TenantWaSetting $settings): ?PaymentGateway
    {
        if (!$settings->payment_gateway_enabled || !isset(self::PROVIDERS[$settings->payment_gateway])) {
            return null;
        }
        return app(self::PROVIDERS[$settings->payment_gateway]);
    }
}
