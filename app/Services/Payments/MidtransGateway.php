<?php

namespace App\Services\Payments;

use App\Models\TenantWaSetting;
use App\Models\WaIntake;
use App\Services\WhatsApp\PhoneNumber;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * Midtrans Snap with QRIS and e-wallets, on the merchant's own Midtrans account. Sandbox only
 * for now: a merchant set to production is refused, so no live key is ever used.
 *
 * Notifications are verified with signature_key = sha512(order_id + status_code + gross_amount
 * + server key); settlement (or an accepted capture) means paid.
 */
class MidtransGateway implements PaymentGateway
{
    public const SANDBOX_URL = 'https://app.sandbox.midtrans.com/snap/v1/transactions';

    public static function reference(WaIntake $intake): string
    {
        return 'WA-' . $intake->ulid;
    }

    public function createPayment(WaIntake $intake, TenantWaSetting $settings): array
    {
        if (!$settings->payment_gateway_sandbox) {
            throw new PaymentException('Only the Midtrans sandbox is enabled for now.');
        }
        $key = (string) $settings->payment_gateway_server_key;
        if ($key === '') {
            throw new PaymentException('The Midtrans server key is missing.');
        }
        $amount = (int) round((float) $intake->total);
        try {
            $response = Http::withBasicAuth($key, '')->acceptJson()->timeout(20)->post(self::SANDBOX_URL, [
                'transaction_details' => ['order_id' => self::reference($intake), 'gross_amount' => $amount],
                'enabled_payments'    => ['other_qris', 'gopay', 'shopeepay'],
                'customer_details'    => array_filter([
                    'first_name' => $intake->customer_name ?: null,
                    'phone'      => PhoneNumber::display($intake->wa_id),
                ]),
            ]);
        } catch (ConnectionException $e) {
            throw new PaymentException('Could not reach Midtrans: ' . $e->getMessage());
        }
        if ($response->failed() || !$response->json('redirect_url')) {
            throw new PaymentException('Midtrans error ' . $response->status() . ': ' . mb_substr($response->body(), 0, 300));
        }
        return ['url' => (string) $response->json('redirect_url'), 'reference' => self::reference($intake)];
    }

    public function verifyNotification(array $payload, TenantWaSetting $settings): ?array
    {
        $key = (string) $settings->payment_gateway_server_key;
        $orderId = (string) ($payload['order_id'] ?? '');
        if ($key === '' || $orderId === '') {
            return null;
        }
        $expected = hash('sha512', $orderId . ($payload['status_code'] ?? '') . ($payload['gross_amount'] ?? '') . $key);
        if (!hash_equals($expected, (string) ($payload['signature_key'] ?? ''))) {
            return null;
        }
        $status = (string) ($payload['transaction_status'] ?? '');
        $paid = $status === 'settlement' || ($status === 'capture' && ($payload['fraud_status'] ?? 'accept') === 'accept');
        return ['reference' => $orderId, 'paid' => $paid, 'status' => $status];
    }
}
