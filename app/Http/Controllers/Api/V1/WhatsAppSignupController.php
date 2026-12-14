<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\WhatsApp\EmbeddedSignup;
use App\Services\WhatsApp\MetaPlatform;
use App\Services\WhatsApp\WhatsAppApiException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * "Hubungkan WhatsApp": the Embedded Signup popup finished in the browser of a merchant owner
 * or a Hontal admin. The code is exchanged for the client's business token straight away (it
 * lives 5 minutes); a Hontal admin then attaches the account to the merchant.
 */
class WhatsAppSignupController extends Controller
{
    public function complete(Request $request, EmbeddedSignup $signup): JsonResponse
    {
        abort_unless(MetaPlatform::signupReady(), 422, 'WhatsApp signup is not set up yet. Ask Hontal.');
        $data = $request->validate([
            'event'  => ['required', Rule::in(EmbeddedSignup::FINISH_EVENTS)],
            'data'   => ['nullable', 'array'],
            'data.waba_id'         => ['nullable', 'regex:/^\d{5,30}$/'],
            'data.phone_number_id' => ['nullable', 'regex:/^\d{5,30}$/'],
            'data.business_id'     => ['nullable', 'regex:/^\d{5,30}$/'],
            'data.messaging_account_ids'   => ['nullable', 'array', 'max:10'],
            'data.messaging_account_ids.*' => ['regex:/^\d{5,30}$/'],
            'data.is_on_biz_app'   => ['nullable', 'boolean'],
            'code'   => ['nullable', 'string', 'max:2000'],
        ]);
        abort_unless(!empty($data['code']) || !empty($data['data']['waba_id']) || !empty($data['data']['messaging_account_ids']), 422,
            'The signup returned nothing to connect. Start it again and click Finish at the end.');

        try {
            $onboarding = $signup->complete($request->user(), $data['event'], $data['data'] ?? [], $data['code'] ?? null);
        } catch (WhatsAppApiException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
        return response()->json(['data' => [
            'waba_id' => $onboarding->waba_id, 'display_phone_number' => $onboarding->display_phone_number,
            'verified_name' => $onboarding->verified_name, 'is_on_biz_app' => $onboarding->is_on_biz_app,
            'status' => $onboarding->status, 'has_token' => (bool) $onboarding->business_token,
        ]]);
    }
}
