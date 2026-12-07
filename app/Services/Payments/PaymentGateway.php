<?php

namespace App\Services\Payments;

use App\Models\TenantWaSetting;
use App\Models\WaIntake;

/**
 * An online payment provider (QRIS / e-wallet). Each merchant uses its own account with the
 * provider, so the keys come from the merchant's settings.
 */
interface PaymentGateway
{
    /**
     * A payment page for the intake's total.
     *
     * @return array{url: string, reference: string}
     * @throws PaymentException
     */
    public function createPayment(WaIntake $intake, TenantWaSetting $settings): array;

    /**
     * Reads and verifies a payment notification from the provider.
     *
     * @return array{reference: string, paid: bool, status: string}|null null when it is not genuine
     */
    public function verifyNotification(array $payload, TenantWaSetting $settings): ?array;

    /** The reference used for an intake, to find the intake back from a notification */
    public static function reference(WaIntake $intake): string;
}
