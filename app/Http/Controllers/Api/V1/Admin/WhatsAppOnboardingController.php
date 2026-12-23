<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Models\Merchant;
use App\Models\Scopes\MerchantScope;
use App\Models\WaAccount;
use App\Models\WaContact;
use App\Models\WaHistoryMessage;
use App\Models\WaOnboarding;
use App\Models\WaTemplate;
use App\Jobs\CheckMetaStatus;
use App\Models\WaMetaEvent;
use App\Services\WhatsApp\EmbeddedSignup;
use App\Services\WhatsApp\MetaStatus;
use App\Services\WhatsApp\HontalTemplates;
use App\Services\WhatsApp\MetaPlatform;
use App\Services\WhatsApp\WhatsAppApiException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Hontal admin: WhatsApp accounts clients shared through Embedded Signup, attaching one to a
 * merchant, the optional coexistence sync, copying Hontal's templates, and Hontal's Meta app
 * credentials (write-only: secrets are never returned).
 */
class WhatsAppOnboardingController extends Controller
{
    public function __construct(private readonly EmbeddedSignup $signup) {}

    public function index(): JsonResponse
    {
        return response()->json(['data' => $this->overview()]);
    }

    public function saveCredentials(Request $request): JsonResponse
    {
        $data = $request->validate([
            'app_id'            => ['nullable', 'string', 'regex:/^(\d{5,30})?$/'],
            'config_id'         => ['nullable', 'string', 'regex:/^(\d{5,30})?$/'],
            'business_id'       => ['nullable', 'string', 'regex:/^(\d{5,30})?$/'],
            'app_secret'        => ['nullable', 'string', 'max:200'],
            'system_token'      => ['nullable', 'string', 'max:2000'],
            'version'           => ['nullable', Rule::in(MetaPlatform::VERSIONS)],
            'open_to_merchants' => ['nullable', 'boolean'],
        ]);
        // Empty secret fields mean "keep"; the IDs can be cleared
        $values = array_intersect_key($data, array_flip(['app_id', 'config_id', 'business_id']));
        foreach (['app_secret', 'system_token'] as $secret) {
            if (!empty($data[$secret])) {
                $values[$secret] = $data[$secret];
            }
        }
        foreach (['app_id', 'config_id', 'business_id'] as $id) {
            if (array_key_exists($id, $values)) {
                $values[$id] = (string) $values[$id];
            }
        }
        MetaPlatform::save($values);
        MetaPlatform::setOptions($data['version'] ?? null, array_key_exists('open_to_merchants', $data) ? (bool) $data['open_to_merchants'] : null);
        return response()->json(['data' => $this->overview()]);
    }

    public function discover(): JsonResponse
    {
        try {
            $added = $this->signup->discover();
        } catch (WhatsAppApiException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
        return response()->json(['data' => $this->overview(), 'added' => $added]);
    }

    public function refresh(WaOnboarding $onboarding): JsonResponse
    {
        return $this->act(fn () => $this->signup->refresh($onboarding));
    }

    /** "Check with Meta": the number's status now; also ends a stale "connection ended" once Meta says it is connected */
    public function metaCheck(WaAccount $account, MetaStatus $status): JsonResponse
    {
        $result = $status->check($account, repair: true);
        return response()->json(['data' => $this->overview(), 'check' => $result], $result['ok'] ? 200 : 422);
    }

    public function attach(Request $request, WaOnboarding $onboarding): JsonResponse
    {
        $data = $request->validate([
            'merchant_id'     => ['required', 'integer', 'exists:merchants,id'],
            'phone_number_id' => ['nullable', 'regex:/^\d{5,30}$/'],
            'pin'             => ['nullable', 'regex:/^\d{6}$/'],
            'replace'         => ['sometimes', 'boolean'],
        ]);
        abort_if(in_array($onboarding->status, ['removed', 'ignored'], true), 422, 'This account was removed or ignored. Ask the client to run the signup again.');
        $merchant = Merchant::withoutGlobalScopes()->findOrFail($data['merchant_id']);
        return $this->act(fn () => $this->signup->attach($onboarding, $merchant, $request->user(), $data['phone_number_id'] ?? null, $data['pin'] ?? null, (bool) ($data['replace'] ?? false)));
    }

    public function sync(WaOnboarding $onboarding): JsonResponse
    {
        return $this->act(fn () => $this->signup->syncCoexistence($onboarding));
    }

    /** Submits Hontal's six standard templates to the attached account's WABA and shows their review status */
    public function copyTemplates(WaOnboarding $onboarding): JsonResponse
    {
        $account = $this->attachedAccount($onboarding);
        $results = app(HontalTemplates::class)->copyStandard($account);
        $onboarding->update(['template_results' => ['at' => now()->toIso8601String(), 'results' => $results]]);
        return response()->json(['data' => $this->overview(), 'results' => $results]);
    }

    /** Refreshes the review status of the attached account's templates from Meta */
    public function templates(WaOnboarding $onboarding): JsonResponse
    {
        $account = $this->attachedAccount($onboarding);
        return $this->act(fn () => app(HontalTemplates::class)->pull($account));
    }

    public function ignore(WaOnboarding $onboarding): JsonResponse
    {
        abort_if($onboarding->status === 'attached', 422, 'Attached accounts cannot be ignored.');
        $onboarding->update(['status' => 'ignored']);
        return response()->json(['data' => $this->overview()]);
    }

    // ── Helpers ─────────────────────────────────────────────────────────────────────────

    private function act(callable $action): JsonResponse
    {
        try {
            $action();
        } catch (WhatsAppApiException $e) {
            return response()->json(['message' => $e->getMessage(), 'data' => $this->overview()], 422);
        }
        return response()->json(['data' => $this->overview()]);
    }

    private function attachedAccount(WaOnboarding $onboarding): WaAccount
    {
        abort_unless($onboarding->status === 'attached' && $onboarding->wa_account_id, 422, 'Attach the account to a merchant first.');
        return WaAccount::withoutGlobalScope(MerchantScope::class)->findOrFail($onboarding->wa_account_id);
    }

    /** Merchants to attach to, each with its connected number (if any) */
    private function merchants(): array
    {
        $accounts = WaAccount::withoutGlobalScope(MerchantScope::class)->where('status', 'active')->orderBy('id')
            ->get(['merchant_id', 'display_phone_number', 'connection_type'])->keyBy('merchant_id');
        return Merchant::withoutGlobalScopes()->orderBy('company_name')->get(['id', 'company_name'])
            ->map(fn ($m) => ['id' => $m->id, 'name' => $m->company_name, 'account' => isset($accounts[$m->id]) ? [
                'display_phone_number' => $accounts[$m->id]->display_phone_number, 'connection_type' => $accounts[$m->id]->connection_type,
            ] : null])->all();
    }

    private function overview(): array
    {
        $onboardings = WaOnboarding::with(['merchant:id,company_name', 'requestedFor:id,company_name'])
            ->orderByRaw("CASE status WHEN 'detected' THEN 0 WHEN 'attached' THEN 1 WHEN 'removed' THEN 2 ELSE 3 END")->latest('id')->limit(100)->get();

        $standard = array_keys(HontalTemplates::STANDARD);
        $templates = WaTemplate::withoutGlobalScope(MerchantScope::class)
            ->whereIn('merchant_id', $onboardings->pluck('merchant_id')->filter())->whereIn('name', $standard)
            ->get(['merchant_id', 'name', 'meta_status'])->groupBy('merchant_id');
        $accountIds = $onboardings->pluck('wa_account_id')->filter();
        $contacts = WaContact::withoutGlobalScope(MerchantScope::class)->whereIn('wa_account_id', $accountIds)->whereNull('removed_at')
            ->selectRaw('wa_account_id, count(*) as n')->groupBy('wa_account_id')->pluck('n', 'wa_account_id');
        $history = WaHistoryMessage::withoutGlobalScope(MerchantScope::class)->whereIn('wa_account_id', $accountIds)
            ->selectRaw('wa_account_id, count(*) as n')->groupBy('wa_account_id')->pluck('n', 'wa_account_id');

        return [
            'meta' => MetaPlatform::status() + [
                'graph_version' => config('whatsapp.graph_version'),
                'webhook_url' => rtrim(config('app.url'), '/') . '/api/webhooks/whatsapp',
                'webhook_fields' => ['messages', 'smb_message_echoes', 'account_update', 'history', 'smb_app_state_sync'],
            ],
            'onboardings' => $onboardings->map(fn (WaOnboarding $o) => [
                'id' => $o->id, 'waba_id' => $o->waba_id, 'waba_name' => $o->waba_name, 'owner_business_id' => $o->owner_business_id,
                'source' => $o->source, 'status' => $o->status, 'last_event' => $o->last_event, 'removed_reason' => $o->removed_reason,
                'phone_number_id' => $o->phone_number_id, 'display_phone_number' => $o->display_phone_number, 'verified_name' => $o->verified_name,
                'phone_numbers' => $o->phone_numbers ?? [], 'is_on_biz_app' => $o->is_on_biz_app, 'platform_type' => $o->platform_type,
                'number_status' => $o->number_status, 'has_token' => (bool) $o->business_token, 'token_source' => $o->token_source,
                'requested_for' => $o->requestedFor ? ['id' => $o->requestedFor->id, 'name' => $o->requestedFor->company_name] : null,
                'merchant' => $o->merchant ? ['id' => $o->merchant->id, 'name' => $o->merchant->company_name] : null,
                'wa_account_id' => $o->wa_account_id, 'onboarded_at' => $o->onboarded_at, 'attached_at' => $o->attached_at,
                'sync' => [
                    'possible' => $o->canSync(), 'deadline' => $o->syncDeadline(),
                    'contacts_at' => $o->contacts_sync_at, 'history_at' => $o->history_sync_at, 'history_progress' => $o->history_progress,
                    'history_declined' => $o->history_declined,
                    'contacts' => (int) ($contacts[$o->wa_account_id] ?? 0), 'messages' => (int) ($history[$o->wa_account_id] ?? 0),
                ],
                'templates' => collect($standard)->map(fn ($name) => [
                    'name' => $name,
                    'status' => optional(($templates[$o->merchant_id] ?? collect())->firstWhere('name', $name))->meta_status,
                ])->values(),
                'template_results' => $o->template_results,
                'checklist' => $this->signup->checklist($o),
                'last_error' => $o->last_error, 'created_at' => $o->created_at,
            ]),
            'merchants' => $this->merchants(),
            'numbers' => $this->numbers(),
            'meta_events' => WaMetaEvent::withoutGlobalScope(MerchantScope::class)->latest('id')->limit(30)->get()
                ->map(fn (WaMetaEvent $e) => $e->only(['id', 'merchant_id', 'wa_account_id', 'source', 'event', 'level', 'title', 'detail', 'resolved_at', 'created_at'])
                    + ['merchant' => $e->merchant_id ? Merchant::withoutGlobalScopes()->whereKey($e->merchant_id)->value('company_name') : null]),
            'meta_fields' => MetaStatus::FIELDS,
        ];
    }

    /** Every connected number (Embedded Signup and manual) with what Meta last said about it */
    private function numbers(): array
    {
        $names = Merchant::withoutGlobalScopes()->pluck('company_name', 'id');
        return WaAccount::withoutGlobalScope(MerchantScope::class)->whereIn('status', ['active', 'error'])->orderBy('id')->get()
            ->map(function (WaAccount $a) use ($names) {
                CheckMetaStatus::soon($a->id); // refreshed in the background when the last check is old
                return [
                    'id' => $a->id, 'merchant' => ['id' => $a->merchant_id, 'name' => $names[$a->merchant_id] ?? null],
                    'display_phone_number' => $a->display_phone_number, 'verified_name' => $a->verified_name,
                    'connection_type' => $a->connection_type, 'status' => $a->status, 'last_error' => $a->last_error,
                    'last_webhook_at' => $a->last_webhook_at, 'meta' => MetaStatus::summary($a),
                ];
            })->all();
    }
}
