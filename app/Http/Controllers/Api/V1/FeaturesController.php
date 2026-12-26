<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\FeatureManager;
use Illuminate\Http\Request;

class FeaturesController extends Controller
{
    public function __construct(private readonly FeatureManager $features) {}

    public function index(Request $request)
    {
        $user       = $request->user();
        $merchantId = $user->merchant_id;

        // pos/inventory are never bypassed by role: they need a real merchant with the flag on,
        // exactly as EnsureFeatureEnabled enforces on their routes.
        $operational = [
            'pos'       => $merchantId ? $this->features->isEnabled($merchantId, 'pos') : false,
            'inventory' => $merchantId ? $this->features->isEnabled($merchantId, 'inventory') : false,
            // Order via WhatsApp chat (WhatsApp settings), for the "Chat orders" page
            'chat_orders' => $merchantId ? \App\Models\TenantWaSetting::forMerchant((int) $merchantId)->intakes() : false,
            // The owner's chatbot texts page: hidden unless Hontal shows it for this merchant
            'chatbot_replies' => $merchantId ? $this->features->isEnabled($merchantId, \App\Services\Intake\ChatbotTexts::FEATURE) : false,
            // The customer import button: hidden unless Hontal turns it on for this merchant (onboarding)
            'customer_import' => $merchantId ? $this->features->isEnabled($merchantId, \App\Services\Billing\AgreementService::IMPORT_FEATURE) : false,
            // Follow-up & promo buttons in CRM (the owner's switch on the WhatsApp page)
            'wa_outreach' => $merchantId ? \App\Models\WaOutreachSetting::for((int) $merchantId)->enabled : false,
            // Pricing v2 (5% of every delivery order): admins can mark an order as picked up at the store; off for
            // merchants on the old rule
            'fulfilment_choice' => $merchantId ? \App\Services\Billing\OrderFulfilment::onAllDeliveryRule((int) $merchantId) : false,
            // POS for delivered orders only (the new rule, unless Hontal turned on in-store sales); old merchants: false
            'pos_delivery_only' => $merchantId ? !\App\Services\Pos\PosTransactionService::walkInAllowed((int) $merchantId) : false,
        ];

        if (in_array($user->role, ['super_admin', 'developer'])) {
            return response()->json(['data' => [
                'customer_domain'        => true,
                'executive_dashboard'    => true,
                'merchant_platform'      => true,
                'business_intelligence'  => true,
                ...$operational,
            ]]);
        }

        if (!$merchantId) {
            return response()->json(['data' => [
                'customer_domain'        => false,
                'executive_dashboard'    => false,
                'merchant_platform'      => false,
                'business_intelligence'  => false,
                ...$operational,
            ]]);
        }

        return response()->json(['data' => [
            'customer_domain'        => $this->features->isEnabled($merchantId, 'customer_domain'),
            'executive_dashboard'    => $this->features->isEnabled($merchantId, 'executive_dashboard'),
            'merchant_platform'      => $this->features->isEnabled($merchantId, 'merchant_platform'),
            'business_intelligence'  => $this->features->isEnabled($merchantId, 'business_intelligence'),
            ...$operational,
        ]]);
    }
}
