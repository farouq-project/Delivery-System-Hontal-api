<?php

namespace App\Http\Controllers\Api\Webhooks;

use App\Http\Controllers\Controller;
use App\Models\Scopes\MerchantScope;
use App\Models\TenantWaSetting;
use App\Models\WaIntake;
use App\Services\Intake\IntakeEngine;
use App\Services\Payments\MidtransGateway;
use App\Services\Payments\PaymentGateways;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Payment notifications for chat orders paid online (one URL per provider). The intake comes from
 * the provider's order reference; the notification is verified with that merchant's own key.
 */
class PaymentWebhookController extends Controller
{
    public function midtrans(Request $request, IntakeEngine $engine): JsonResponse
    {
        $payload = $request->json()->all();
        $reference = (string) ($payload['order_id'] ?? '');
        if (!str_starts_with($reference, 'WA-')) {
            return response()->json(['ok' => true]); // not a chat order
        }
        $intake = WaIntake::withoutGlobalScope(MerchantScope::class)->where('ulid', substr($reference, 3))->first();
        if (!$intake) {
            return response()->json(['ok' => true]);
        }
        $settings = TenantWaSetting::forMerchant((int) $intake->merchant_id);
        $gateway = PaymentGateways::for($settings);
        $result = $gateway instanceof MidtransGateway ? $gateway->verifyNotification($payload, $settings) : null;
        if (!$result || $result['reference'] !== MidtransGateway::reference($intake)) {
            Log::warning('[PAYMENT] Midtrans notification rejected', ['intake_id' => $intake->id]);
            return response()->json(['message' => 'Invalid signature.'], 403);
        }
        if ($result['paid']) {
            $engine->gatewayPaid($intake, $reference);
        }
        return response()->json(['ok' => true]);
    }
}
