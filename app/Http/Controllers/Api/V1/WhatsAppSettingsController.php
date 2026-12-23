<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\DeliveryOrder;
use App\Models\Merchant;
use App\Models\Scopes\MerchantScope;
use App\Models\TenantWaSetting;
use App\Models\WaAccount;
use App\Models\WaConversation;
use App\Models\WaMessage;
use App\Models\WaOnboarding;
use App\Models\WaTemplate;
use App\Models\AdminAlert;
use App\Services\Alerts\AdminAlerts;
use App\Services\WhatsApp\UnansweredWatcher;
use App\Services\Alerts\WebPush;
use App\Services\WhatsApp\ConnectionCheck;
use App\Services\WhatsApp\FailureReasons;
use App\Services\WhatsApp\HontalTemplates;
use App\Services\WhatsApp\MetaPlatform;
use App\Services\WhatsApp\MetaStatus;
use App\Services\WhatsApp\PhoneNumber;
use App\Services\WhatsApp\TemplateMessage;
use App\Services\WhatsApp\WhatsAppApiException;
use App\Services\WhatsApp\WhatsAppClient;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\Rule;

/**
 * WhatsApp settings for a merchant: switches, the connected number, templates, test send,
 * and the message log of an order.
 */
class WhatsAppSettingsController extends Controller
{
    public function __construct(private readonly WhatsAppClient $client) {}

    // ── Overview ────────────────────────────────────────────────────────────────────────

    public function show(Request $request): JsonResponse
    {
        $merchantId = $this->merchantId($request);
        return response()->json(['data' => $this->overview($merchantId)]);
    }

    public function updateSettings(Request $request): JsonResponse
    {
        $merchantId = $this->merchantId($request);
        $data = $request->validate([
            'enabled'          => 'sometimes|boolean',
            'notify_assigned'  => 'sometimes|boolean',
            'notify_arriving'  => 'sometimes|boolean',
            'notify_delivered' => 'sometimes|boolean',
            'notify_failed'    => 'sometimes|boolean',
            'eta_minutes'      => 'sometimes|integer|min:1|max:60',
            'avg_speed_kmh'    => 'sometimes|integer|min:5|max:80',
            'stop_minutes'     => 'sometimes|integer|min:0|max:30',
            'eta_fallback_minutes' => 'sometimes|integer|min:5|max:240',
            'admin_wa_number'  => 'sometimes|nullable|string|max:32',
            'failure_messages'   => 'sometimes|nullable|array',
            'failure_messages.*' => 'nullable|string|max:200',
            'auto_reply_enabled'    => 'sometimes|boolean',
            'auto_reply_keywords'   => 'sometimes|nullable|array|max:30',
            'auto_reply_keywords.*' => 'nullable|string|max:50',
            'auto_reply_text'       => 'sometimes|nullable|string|max:1000',
            'alert_in_app'   => 'sometimes|boolean',
            'alert_push'     => 'sometimes|boolean',
            'alert_email'    => 'sometimes|boolean',
            'alert_emails'   => 'sometimes|nullable|array|max:5',
            'alert_emails.*' => 'nullable|email:rfc|max:190',
            'unanswered_alert_enabled' => 'sometimes|boolean',
            'unanswered_minutes'       => 'sometimes|integer|min:2|max:240',
            'quiet_hours_enabled'      => 'sometimes|boolean',
            'quiet_start'              => 'sometimes|nullable|date_format:H:i',
            'quiet_end'                => 'sometimes|nullable|date_format:H:i',
            'intake_enabled'           => 'sometimes|boolean',
            'intake_keywords_enabled'  => 'sometimes|boolean',
            'intake_keywords'          => 'sometimes|nullable|array|max:30',
            'intake_keywords.*'        => 'nullable|string|max:50',
            'intake_ai_budget_usd'     => 'sometimes|numeric|min:0|max:100',
            'intake_cod_enabled'       => 'sometimes|boolean',
            'intake_transfer_enabled'  => 'sometimes|boolean',
            'intake_bank_details'      => 'sometimes|nullable|string|max:500',
            'payment_gateway_enabled'  => 'sometimes|boolean',
            'payment_gateway'          => 'sometimes|nullable|in:midtrans',
            'payment_gateway_server_key' => 'sometimes|nullable|string|max:200',
            'payment_gateway_client_key' => 'sometimes|nullable|string|max:200',
            'payment_gateway_sandbox'  => 'sometimes|boolean',
            'intake_followup_ai_cap'   => 'sometimes|integer|min:1|max:50',
            'intake_auto_start_minutes' => 'sometimes|nullable|integer|min:1|max:60',
            'intake_show_stock'        => 'sometimes|boolean',
            'intake_reply_delay_min'   => 'sometimes|integer|min:0|max:600',
            'intake_reply_delay_max'   => 'sometimes|integer|min:0|max:600',
            'intake_remind_minutes'    => 'sometimes|integer|min:1|max:1380',
            'intake_expire_minutes'    => 'sometimes|integer|min:2|max:1380',
        ]);
        $current = TenantWaSetting::forMerchant($merchantId);
        $pick = fn (string $key) => array_key_exists($key, $data) ? $data[$key] : $current->{$key};
        if ((int) $pick('intake_reply_delay_max') < (int) $pick('intake_reply_delay_min')) {
            return response()->json(['message' => 'The longest reply delay must not be shorter than the shortest.', 'errors' => ['intake_reply_delay_max' => ['Must be at least the shortest delay.']]], 422);
        }
        if ((int) $pick('intake_expire_minutes') <= (int) $pick('intake_remind_minutes')) {
            return response()->json(['message' => 'The chat must expire after the reminder.', 'errors' => ['intake_expire_minutes' => ['Must be later than the reminder.']]], 422);
        }
        if ($error = $this->intakeErrors($merchantId, $data)) {
            return response()->json(['message' => reset($error)[0], 'errors' => $error], 422);
        }
        if (array_key_exists('intake_keywords', $data)) {
            $words = collect($data['intake_keywords'] ?? [])->map(fn ($k) => mb_strtolower(trim((string) $k)))->filter()->unique()->values()->all();
            $data['intake_keywords'] = $words && $words !== config('intake.default_keywords') ? $words : null; // null = defaults
        }
        if (array_key_exists('payment_gateway_server_key', $data) && trim((string) $data['payment_gateway_server_key']) === '') {
            unset($data['payment_gateway_server_key']); // left empty: keep the stored key (it is never sent back)
        }
        $quietOn = $data['quiet_hours_enabled'] ?? TenantWaSetting::forMerchant($merchantId)->quiet_hours_enabled;
        $quietStart = array_key_exists('quiet_start', $data) ? $data['quiet_start'] : TenantWaSetting::forMerchant($merchantId)->quiet_start;
        $quietEnd = array_key_exists('quiet_end', $data) ? $data['quiet_end'] : TenantWaSetting::forMerchant($merchantId)->quiet_end;
        if ($quietOn && (!$quietStart || !$quietEnd || substr((string) $quietStart, 0, 5) === substr((string) $quietEnd, 0, 5))) {
            return response()->json(['message' => 'Set different start and end times for quiet hours.', 'errors' => ['quiet_start' => ['Set different start and end times.']]], 422);
        }
        if (array_key_exists('alert_emails', $data)) {
            $data['alert_emails'] = collect($data['alert_emails'] ?? [])->map(fn ($e) => mb_strtolower(trim((string) $e)))->filter()->unique()->values()->all() ?: null;
        }
        if (!empty($data['alert_email']) && empty($data['alert_emails'] ?? TenantWaSetting::forMerchant($merchantId)->alert_emails)) {
            return response()->json(['message' => 'Add at least one email address for email alerts.', 'errors' => ['alert_emails' => ['Add at least one email address.']]], 422);
        }
        if (array_key_exists('auto_reply_keywords', $data)) {
            $keywords = collect($data['auto_reply_keywords'] ?? [])->map(fn ($k) => mb_strtolower(trim((string) $k)))->filter()->unique()->values()->all();
            $data['auto_reply_keywords'] = $keywords && $keywords !== TenantWaSetting::DEFAULT_KEYWORDS ? $keywords : null; // null = defaults
        }
        if (array_key_exists('auto_reply_text', $data)) {
            $text = trim((string) $data['auto_reply_text']);
            if ($text !== '' && !str_contains($text, '{link}')) {
                return response()->json(['message' => 'The reply must contain {link}.', 'errors' => ['auto_reply_text' => ['The reply must contain {link}, where the tracking link goes.']]], 422);
            }
            $data['auto_reply_text'] = $text !== '' && $text !== TenantWaSetting::DEFAULT_REPLY ? $text : null;
        }
        if (!empty($data['admin_wa_number']) && !PhoneNumber::toWaId($data['admin_wa_number'])) {
            return response()->json(['message' => 'Not a valid WhatsApp number.', 'errors' => ['admin_wa_number' => ['Not a valid WhatsApp number.']]], 422);
        }
        if (!empty($data['admin_wa_number']) && $this->account($merchantId)?->isOwnNumber(PhoneNumber::toWaId($data['admin_wa_number']))) {
            return response()->json(['message' => WaAccount::OWN_NUMBER_ERROR, 'errors' => ['admin_wa_number' => [WaAccount::OWN_NUMBER_ERROR]]], 422);
        }
        if (isset($data['failure_messages'])) {
            $unknown = array_diff(array_keys($data['failure_messages']), array_keys(FailureReasons::DEFAULTS));
            if ($unknown) {
                return response()->json(['message' => 'Unknown failure reason.', 'errors' => ['failure_messages' => ['Unknown: ' . implode(', ', $unknown)]]], 422);
            }
            $data['failure_messages'] = array_filter($data['failure_messages'], fn ($v) => is_string($v) && trim($v) !== '') ?: null;
        }

        $settings = TenantWaSetting::forMerchant($merchantId);
        $minutesBefore = [(bool) $settings->unanswered_alert_enabled, (int) $settings->unanswered_minutes];
        $settings->fill($data)->save();
        Cache::forget("wa:arriving:{$merchantId}");
        if ([(bool) $settings->unanswered_alert_enabled, (int) $settings->unanswered_minutes] !== $minutesBefore) {
            app(\App\Services\WhatsApp\UnansweredWatcher::class)->rescheduleWaiting($merchantId); // customers already waiting get the new minutes
        }

        return response()->json(['data' => $this->overview($merchantId)]);
    }

    /** Order via chat: a transfer needs bank details, an online payment its provider and key, sandbox only */
    private function intakeErrors(int $merchantId, array $data): ?array
    {
        $current = TenantWaSetting::forMerchant($merchantId);
        $value = fn (string $key) => array_key_exists($key, $data) ? $data[$key] : $current->{$key};
        if ($value('intake_transfer_enabled') && trim((string) $value('intake_bank_details')) === '') {
            return ['intake_bank_details' => ['Add the bank account details for transfers.']];
        }
        if (array_key_exists('payment_gateway_sandbox', $data) && !$data['payment_gateway_sandbox']) {
            return ['payment_gateway_sandbox' => ['Only the Midtrans sandbox can be used for now.']];
        }
        $key = array_key_exists('payment_gateway_server_key', $data) && trim((string) $data['payment_gateway_server_key']) !== ''
            ? $data['payment_gateway_server_key'] : $current->payment_gateway_server_key;
        if ($value('payment_gateway_enabled') && (!$value('payment_gateway') || !$key)) {
            return ['payment_gateway_server_key' => ['Choose the provider and add its server key.']];
        }
        if (array_key_exists('payment_gateway_server_key', $data) && str_starts_with(trim((string) $data['payment_gateway_server_key']), 'Mid-server-')) {
            return ['payment_gateway_server_key' => ['That is a production key; only sandbox keys (SB-Mid-server-…) can be used for now.']];
        }
        if (!$value('intake_cod_enabled') && !$value('intake_transfer_enabled') && !$value('payment_gateway_enabled')) {
            return ['intake_cod_enabled' => ['Keep at least one payment method.']];
        }
        return null;
    }

    // ── Number ──────────────────────────────────────────────────────────────────────────

    public function connect(Request $request): JsonResponse
    {
        $merchantId = $this->merchantId($request);
        $account = $this->account($merchantId);

        $data = $request->validate([
            'phone_number_id' => ['required', 'regex:/^\d{5,30}$/'],
            'waba_id'         => ['nullable', 'regex:/^\d{5,30}$/'],
            'access_token'    => [$account ? 'nullable' : 'required', 'string', 'max:2000'],
            'app_secret'      => ['nullable', 'string', 'max:200'],
        ]);

        $takenElsewhere = WaAccount::withoutGlobalScope(MerchantScope::class)
            ->where('phone_number_id', $data['phone_number_id'])
            ->where('merchant_id', '<>', $merchantId)
            ->exists();
        if ($takenElsewhere) {
            return response()->json(['message' => 'This WhatsApp number is already connected to another business.', 'errors' => ['phone_number_id' => ['Already connected elsewhere.']]], 422);
        }

        $account ??= new WaAccount(['merchant_id' => $merchantId, 'connection_type' => 'manual']);
        $account->phone_number_id = $data['phone_number_id'];
        $account->waba_id = $data['waba_id'] ?? null;
        if (!empty($data['access_token'])) {
            $account->access_token = trim($data['access_token']);
        }
        if (array_key_exists('app_secret', $data) && $data['app_secret'] !== null) {
            $account->app_secret = trim($data['app_secret']) ?: null;
        }
        $account->save();

        $this->checkConnection($account);
        return response()->json(['data' => $this->overview($merchantId)], $account->status === 'active' ? 200 : 422);
    }

    public function refresh(Request $request): JsonResponse
    {
        $merchantId = $this->merchantId($request);
        $account = $this->account($merchantId);
        abort_unless($account, 404, 'No WhatsApp number connected.');
        $this->checkConnection($account);
        return response()->json(['data' => $this->overview($merchantId)], $account->status === 'active' ? 200 : 422);
    }

    /** "Check with Meta": what Meta says about the number now (also ends a stale "connection ended") */
    public function metaCheck(Request $request, MetaStatus $status): JsonResponse
    {
        $merchantId = $this->merchantId($request);
        $account = $this->account($merchantId);
        abort_unless($account, 404, 'No WhatsApp number connected.');
        $result = $status->check($account, repair: true);
        return response()->json(['data' => $this->overview($merchantId), 'check' => $result], $result['ok'] ? 200 : 422);
    }

    public function disconnect(Request $request): JsonResponse
    {
        $merchantId = $this->merchantId($request);
        $account = $this->account($merchantId);
        if ($account) {
            $account->update(['status' => 'disconnected', 'access_token' => null, 'last_error' => null]);
        }
        return response()->json(['data' => $this->overview($merchantId)]);
    }

    /** Sends a template now (not queued) to check the setup. Without a template: Meta's hello_world. */
    public function test(Request $request): JsonResponse
    {
        $merchantId = $this->merchantId($request);
        $data = $request->validate([
            'to'          => 'required|string|max:30',
            'template_id' => 'nullable|integer',
        ]);
        $account = WaAccount::activeFor($merchantId);
        abort_unless($account, 422, 'Connect a WhatsApp number first.');
        $to = PhoneNumber::toWaId($data['to']);
        abort_unless($to, 422, 'Not a valid WhatsApp number.');

        if (!empty($data['template_id'])) {
            $template = WaTemplate::where('merchant_id', $merchantId)->findOrFail($data['template_id']);
            ['payload' => $payload, 'body' => $body] = TemplateMessage::build($template, $this->sampleVariables($request), $to);
            $name = $template->name;
        } else {
            $payload = WhatsAppClient::templatePayload($to, 'hello_world', 'en_US');
            $body = 'hello_world';
            $name = 'hello_world';
        }

        $message = WaMessage::create([
            'merchant_id' => $merchantId, 'wa_account_id' => $account->id, 'direction' => 'outbound', 'event' => 'test',
            'type' => 'template', 'template_name' => $name, 'wa_id' => $to, 'body' => $body, 'payload' => $payload,
            'status' => 'queued', 'attempts' => 1,
        ]);
        try {
            $result = $this->client->send($account, $payload);
            $message->update(['wamid' => $result['wamid'], 'status' => 'sent', 'sent_at' => now()]);
        } catch (WhatsAppApiException $e) {
            $message->update(['status' => 'failed', 'failed_at' => now(), 'error_code' => $e->errorCode, 'error_message' => $e->getMessage()]);
            return response()->json(['message' => $e->getMessage(), 'data' => $this->messageRow($message)], 422);
        }
        return response()->json(['data' => $this->messageRow($message)]);
    }

    // ── Templates ───────────────────────────────────────────────────────────────────────

    public function templates(Request $request): JsonResponse
    {
        $merchantId = $this->merchantId($request);
        return response()->json(['data' => WaTemplate::where('merchant_id', $merchantId)->orderBy('event')->orderBy('name')->get()]);
    }

    public function storeTemplate(Request $request): JsonResponse
    {
        $merchantId = $this->merchantId($request);
        $data = $this->validateTemplate($request, $merchantId);
        $template = WaTemplate::create($data + ['merchant_id' => $merchantId, 'wa_account_id' => $this->account($merchantId)?->id]);
        return response()->json(['data' => $template], 201);
    }

    public function updateTemplate(Request $request, WaTemplate $template): JsonResponse
    {
        $merchantId = $this->merchantId($request);
        abort_unless((int) $template->merchant_id === $merchantId, 404);
        $template->update($this->validateTemplate($request, $merchantId, $template));
        return response()->json(['data' => $template->fresh()]);
    }

    public function destroyTemplate(Request $request, WaTemplate $template): JsonResponse
    {
        abort_unless((int) $template->merchant_id === $this->merchantId($request), 404);
        $template->delete();
        return response()->json(null, 204);
    }

    /** Pulls the templates from Meta: adds new ones, refreshes text and approval status. Event mapping is kept. */
    public function syncTemplates(Request $request): JsonResponse
    {
        $merchantId = $this->merchantId($request);
        $account = WaAccount::activeFor($merchantId);
        abort_unless($account, 422, 'Connect a WhatsApp number first.');

        try {
            $synced = app(HontalTemplates::class)->pull($account);
        } catch (WhatsAppApiException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
        return response()->json(['data' => WaTemplate::where('merchant_id', $merchantId)->orderBy('event')->orderBy('name')->get(), 'synced' => $synced]);
    }

    /** Submits Hontal's six standard Utility templates to the merchant's WhatsApp Business Account, with sample values */
    public function copyStandardTemplates(Request $request): JsonResponse
    {
        $merchantId = $this->merchantId($request);
        $account = WaAccount::activeFor($merchantId);
        abort_unless($account, 422, 'Connect a WhatsApp number first.');
        abort_unless($account->waba_id, 422, 'Add the WhatsApp Business Account ID first.');

        $results = app(HontalTemplates::class)->copyStandard($account);
        return response()->json([
            'data' => WaTemplate::where('merchant_id', $merchantId)->orderBy('event')->orderBy('name')->get(),
            'results' => $results,
        ]);
    }

    /** Submits a template saved in Hontal (not yet at Meta) for review, with sample values for its variables */
    public function submitTemplate(Request $request, WaTemplate $template): JsonResponse
    {
        $merchantId = $this->merchantId($request);
        abort_unless((int) $template->merchant_id === $merchantId, 404);
        abort_if($template->meta_template_id, 422, 'This template is already at Meta. Use “Sync from Meta” to refresh its status.');
        abort_unless($template->body_text, 422, 'Add the template text first.');
        $account = WaAccount::activeFor($merchantId);
        abort_unless($account, 422, 'Connect a WhatsApp number first.');

        $result = app(HontalTemplates::class)->submitOwn($account, $template, $this->sampleVariables($request));
        $status = $result['result'] === 'failed' ? 422 : 200;
        return response()->json(['data' => $template->fresh(), 'result' => $result, 'message' => $result['error']], $status);
    }

    // ── Customer questions the auto-reply could not answer ─────────────────────────────

    /** Open questions, each with its own text, time and admin alert, grouped by customer (latest first). */
    public function attention(Request $request): JsonResponse
    {
        $merchantId = $this->merchantId($request);
        $questions = $this->openQuestions($merchantId)->orderBy('id')->limit(200)->get();
        $alerts = WaMessage::where('merchant_id', $merchantId)
            ->whereIn('id', $questions->pluck('alert_message_id')->filter())
            ->get(['id', 'status', 'error_code', 'error_message'])
            ->keyBy('id');
        $chats = WaConversation::where('merchant_id', $merchantId)->whereIn('id', $questions->pluck('wa_conversation_id'))->get()->keyBy('id');
        $customers = Customer::where('merchant_id', $merchantId)->whereIn('id', $chats->pluck('customer_id')->filter())->pluck('customer_name', 'id');
        $appReplies = WaMessage::where('merchant_id', $merchantId)->whereIn('wa_conversation_id', $chats->keys())
            ->where('event', 'app_reply')->orderBy('id')->get(['wa_conversation_id', 'body', 'created_at'])
            ->keyBy('wa_conversation_id'); // keyBy keeps the latest per chat

        $channels = AdminAlert::where('merchant_id', $merchantId)->whereIn('source_message_id', $questions->pluck('id'))
            ->where('channel', '<>', 'in_app')->orderBy('id')->get(['source_message_id', 'channel', 'status', 'error'])
            ->groupBy('source_message_id');
        $inApp = AdminAlert::where('merchant_id', $merchantId)->whereIn('source_message_id', $questions->pluck('id'))
            ->where('channel', 'in_app')->pluck('source_message_id')->unique()->flip();
        $settings = TenantWaSetting::forMerchant($merchantId);
        $heldUntil = UnansweredWatcher::quietUntil($settings, UnansweredWatcher::timezone($merchantId));

        $data = $questions->groupBy('wa_conversation_id')->map(function ($asked, $chatId) use ($chats, $customers, $alerts, $appReplies, $channels, $inApp, $heldUntil) {
            $chat = $chats[$chatId];
            return [
                'id' => $chat->id, 'wa_id' => $chat->wa_id, 'profile_name' => $chat->profile_name,
                'customer_name' => $customers[$chat->customer_id] ?? null,
                'questions' => $asked->map(fn (WaMessage $q) => [
                    'id' => $q->id, 'body' => $q->body, 'received_at' => $q->created_at, 'reason' => $q->attention_reason,
                    'alert' => ($alert = $alerts[$q->alert_message_id] ?? null)
                        ? ['status' => $alert->status, 'error' => $alert->error_message, 'error_code' => $alert->error_code]
                        : null,
                ])->values(),
                'latest_at' => $asked->last()->created_at,
                'waiting_since' => $chat->unanswered_since ?? $asked->first()->created_at,
                // Alerts sent for this customer's waiting messages, per channel (bell, push, email, WhatsApp)
                'alert_channels' => $asked->flatMap(fn (WaMessage $q) => ($channels[$q->id] ?? collect())->map(fn ($a) => [
                        'channel' => $a->channel, 'status' => $a->status, 'error' => $a->error,
                    ])->when(isset($inApp[$q->id]), fn ($c) => $c->prepend(['channel' => 'in_app', 'status' => 'sent', 'error' => null])))
                    ->unique('channel')->values(),
                'alert_held_until' => $chat->unanswered_since && !$chat->unanswered_alerted_at ? $heldUntil : null,
                'last_app_reply' => isset($appReplies[$chatId]) ? ['body' => $appReplies[$chatId]->body, 'at' => $appReplies[$chatId]->created_at] : null,
            ];
        })->sortByDesc('latest_at')->values();

        return response()->json(['data' => $data]);
    }

    public function resolveAttention(Request $request, WaConversation $conversation): JsonResponse
    {
        abort_unless((int) $conversation->merchant_id === $this->merchantId($request), 404);
        $conversation->markHandled();
        return response()->json(null, 204);
    }

    private function openQuestions(int $merchantId)
    {
        return WaMessage::withoutGlobalScope(MerchantScope::class)
            ->where('merchant_id', $merchantId)
            ->where('direction', 'inbound')
            ->whereNotNull('attention_reason')
            ->whereNull('resolved_at');
    }

    // ── Order log ───────────────────────────────────────────────────────────────────────

    public function orderMessages(Request $request, DeliveryOrder $order): JsonResponse
    {
        abort_unless((int) $order->merchant_id === (int) $request->user()->merchant_id || $request->user()->isSuperAdmin(), 404);
        $messages = WaMessage::withoutGlobalScope(MerchantScope::class)
            ->where('merchant_id', $order->merchant_id)
            ->where('order_id', $order->id)
            ->orderBy('id')
            ->get();
        return response()->json([
            'data'     => $messages->map(fn ($m) => $this->messageRow($m)),
            'timezone' => $this->timezone((int) $order->merchant_id), // times are shown in the merchant's zone
        ]);
    }

    // ── Helpers ─────────────────────────────────────────────────────────────────────────

    private function timezone(int $merchantId): string
    {
        return Merchant::withoutGlobalScopes()->whereKey($merchantId)->value('timezone') ?: config('app.timezone');
    }

    private function merchantId(Request $request): int
    {
        $id = $request->user()->merchant_id;
        abort_unless($id, 422, 'This needs a merchant account.');
        return (int) $id;
    }

    private function account(int $merchantId): ?WaAccount
    {
        return WaAccount::withoutGlobalScope(MerchantScope::class)->where('merchant_id', $merchantId)->latest('id')->first();
    }

    /** "Save and check" — see ConnectionCheck */
    private function checkConnection(WaAccount $account): void
    {
        app(ConnectionCheck::class)->run($account);
    }

    private function overview(int $merchantId): array
    {
        $settings = TenantWaSetting::forMerchant($merchantId);
        $account  = $this->account($merchantId);
        if ($account && in_array($account->status, ['active', 'error'], true)) {
            \App\Jobs\CheckMetaStatus::soon($account->id); // Meta's view of the number, refreshed when old
        }
        return [
            'settings' => $settings->only(['enabled', 'notify_assigned', 'notify_arriving', 'notify_delivered', 'notify_failed', 'eta_minutes', 'avg_speed_kmh',
                                           'stop_minutes', 'eta_fallback_minutes', 'failure_messages', 'admin_wa_number',
                                           'auto_reply_enabled', 'auto_reply_keywords', 'auto_reply_text',
                                           'alert_in_app', 'alert_push', 'alert_email', 'alert_emails',
                                           'unanswered_alert_enabled', 'unanswered_minutes', 'quiet_hours_enabled'])
                + ['quiet_start' => $settings->quiet_start ? substr((string) $settings->quiet_start, 0, 5) : null,
                   'quiet_end' => $settings->quiet_end ? substr((string) $settings->quiet_end, 0, 5) : null],
            'alert_channels' => [
                'push_configured'  => WebPush::configured(),
                'email_configured' => AdminAlerts::emailConfigured(),
                'push_devices'     => \App\Models\PushSubscription::withoutGlobalScope(MerchantScope::class)->where('merchant_id', $merchantId)->count(),
                'recipients'       => app(AdminAlerts::class)->recipients($merchantId)->count(),
            ],
            'auto_reply_defaults' => ['keywords' => TenantWaSetting::DEFAULT_KEYWORDS, 'text' => TenantWaSetting::DEFAULT_REPLY],
            'intake' => $settings->only(['intake_enabled', 'intake_keywords_enabled', 'intake_keywords', 'intake_ai_budget_usd', 'intake_show_stock',
                                         'intake_cod_enabled', 'intake_transfer_enabled', 'intake_bank_details',
                                         'payment_gateway_enabled', 'payment_gateway', 'payment_gateway_client_key', 'payment_gateway_sandbox',
                                         'intake_greeting', 'intake_bot_reply', 'intake_cannot_answer', 'intake_change_reply'])
                + [
                    'intake_followup_ai_cap' => (int) ($settings->intake_followup_ai_cap ?? 10),
                    'intake_auto_start_minutes' => $settings->intake_auto_start_minutes ? (int) $settings->intake_auto_start_minutes : null,
                    'intake_reply_delay_min' => (int) ($settings->intake_reply_delay_min ?? 90),
                    'intake_reply_delay_max' => (int) ($settings->intake_reply_delay_max ?? 150),
                    'intake_remind_minutes' => \App\Services\Intake\IntakeEngine::silenceMinutes($settings)[0],
                    'intake_expire_minutes' => \App\Services\Intake\IntakeEngine::silenceMinutes($settings)[1],
                    'default_texts' => [
                        'greeting' => \App\Services\Intake\IntakeReplies::DEFAULT_GREETING,
                        'bot_reply' => \App\Services\Intake\IntakeReplies::DEFAULT_BOT_REPLY,
                        'cannot_answer' => \App\Services\Intake\IntakeReplies::DEFAULT_CANNOT_ANSWER,
                        'change_reply' => \App\Services\Intake\IntakeReplies::DEFAULT_CHANGE_REPLY,
                    ],
                    'has_gateway_server_key' => (bool) $settings->payment_gateway_server_key,
                    'default_keywords' => config('intake.default_keywords'),
                    'ai_spent_usd' => round(\App\Models\AiUsageLog::spentThisMonth($merchantId, $this->timezone($merchantId)), 4),
                    'ai_configured' => (bool) config('intake.ai.api_key'),
                    'ai_model' => config('intake.ai.model'),
                    'payment_notification_url' => rtrim(config('app.url'), '/') . '/api/webhooks/payments/midtrans',
                    'catalogue_priced' => \Illuminate\Support\Facades\DB::table('product_units')->where('merchant_id', $merchantId)
                        ->where('is_active', true)->where('selling_price', '>', 0)->count(),
                ],
            'attention_count' => $this->openQuestions($merchantId)->distinct()->count('wa_conversation_id'),
            'admin_number_is_business' => (bool) $account?->isOwnNumber(PhoneNumber::toWaId($settings->admin_wa_number)),
            'timezone' => $this->timezone($merchantId),
            'account'  => $account ? [
                'id' => $account->id, 'connection_type' => $account->connection_type, 'phone_number_id' => $account->phone_number_id,
                'waba_id' => $account->waba_id, 'display_phone_number' => $account->display_phone_number, 'verified_name' => $account->verified_name,
                'status' => $account->status, 'last_error' => $account->last_error, 'has_access_token' => (bool) $account->access_token,
                'has_app_secret' => (bool) $account->app_secret, 'connected_at' => $account->connected_at, 'last_webhook_at' => $account->last_webhook_at,
                'is_on_biz_app' => $account->is_on_biz_app, 'platform_type' => $account->platform_type, 'number_status' => $account->number_status,
                'webhook_subscribed' => $account->webhook_subscribed, 'subscribed_apps' => $account->subscribed_apps,
                'subscription_error' => $account->subscription_error, 'checked_at' => $account->checked_at,
                'meta' => MetaStatus::summary($account, forMerchant: true),
            ] : null,
            'signup' => $this->signup($merchantId),
            'webhook' => [
                'url'                     => rtrim(config('app.url'), '/') . '/api/webhooks/whatsapp',
                'verify_token'            => $account?->webhook_verify_token,
                'platform_secret_present' => (bool) config('whatsapp.app_secret'),
            ],
            'events'          => WaTemplate::EVENTS,
            'variables'       => WaTemplate::VARIABLES,
            'admin_variables' => WaTemplate::ADMIN_VARIABLES,
            'inquiry_variables' => WaTemplate::INQUIRY_VARIABLES,
            'failure_reasons' => collect(FailureReasons::DEFAULTS)->map(fn ($text, $code) => [
                'code' => $code, 'label' => FailureReasons::LABELS[$code], 'default' => $text,
            ])->values(),
            'tracking_base_url' => config('whatsapp.tracking_base_url'),
        ];
    }

    /** "Hubungkan WhatsApp" (Embedded Signup): what the button needs, and an account waiting for Hontal to attach it */
    private function signup(int $merchantId): array
    {
        $pending = WaOnboarding::where('requested_for_merchant_id', $merchantId)->where('status', 'detected')->latest('id')->first();
        return [
            // Open for everyone after App Review, or for one merchant (the review tenant) with the whatsapp_signup flag
            'ready' => MetaPlatform::signupReady(),
            'open_to_merchants' => MetaPlatform::openToMerchants() || app(\App\Services\FeatureManager::class)->isEnabled($merchantId, 'whatsapp_signup'),
            'app_id' => MetaPlatform::appId(), 'config_id' => MetaPlatform::configId(), 'version' => MetaPlatform::version(),
            'graph_version' => config('whatsapp.graph_version'),
            'prefill' => $this->signupPrefill($merchantId),
            'pending' => $pending ? [
                'display_phone_number' => $pending->display_phone_number, 'verified_name' => $pending->verified_name,
                'is_on_biz_app' => $pending->is_on_biz_app, 'onboarded_at' => $pending->onboarded_at,
            ] : null,
        ];
    }

    /**
     * What Meta's signup form starts with (its business portfolio screen; the client can still edit
     * it): name, email, country, and the published Hontal business page as the website.
     */
    private function signupPrefill(int $merchantId): array
    {
        $merchant = Merchant::withoutGlobalScopes()->find($merchantId);
        $page = \App\Models\MerchantPublicPage::where('merchant_id', $merchantId)->where('enabled', true)->first();
        return array_filter([
            'name' => $merchant?->company_name ? mb_substr($merchant->company_name, 0, 75) : null,
            'email' => $merchant?->email && filter_var($merchant->email, FILTER_VALIDATE_EMAIL) ? $merchant->email : null,
            'website' => $page ? \App\Services\BusinessPage::url($page->slug) : null,
            'country' => 'ID',
            'timezone' => 'UTC+07:00',
        ]);
    }

    private function validateTemplate(Request $request, int $merchantId, ?WaTemplate $template = null): array
    {
        // The driver's own words, contact details and questions may only go to the admin, never to customers
        $allowed = WaTemplate::allowedVariables($request->input('event'));
        return $request->validate([
            'name' => ['required', 'string', 'max:512', Rule::unique('wa_templates')->where(fn ($q) => $q->where('merchant_id', $merchantId)->where('language', $request->input('language', 'id')))->ignore($template?->id)],
            'language'             => 'required|string|max:15',
            'category'             => 'nullable|string|max:20',
            'event'                => ['nullable', Rule::in(WaTemplate::EVENTS)],
            'body_text'            => 'nullable|string|max:1024',
            'parameters'           => 'nullable|array|max:10',
            'parameters.*'         => [Rule::in($allowed)],
            'button_url_parameter' => ['nullable', Rule::in($allowed)],
            'is_active'            => 'sometimes|boolean',
        ]);
    }

    private function sampleVariables(Request $request): array
    {
        return [
            'customer_name' => 'Pelanggan Contoh', 'order_number' => 'ORD-CONTOH-0001', 'merchant_name' => $request->user()->merchant?->company_name,
            'driver_name' => 'Driver Contoh', 'tracking_token' => 'contoh', 'tracking_url' => config('whatsapp.tracking_base_url') . '/track/contoh',
            'eta_minutes' => '5', 'failure_reason' => FailureReasons::DEFAULTS['address_not_found'], 'products' => 'Air Mineral Galon 19L x2', 'order_value' => 'Rp 44.000',
            'failure_detail' => 'Address not found', 'customer_phone' => '0812-0000-0000', 'delivery_address' => 'Jl. Contoh No. 1',
            'customer_contact' => 'Sari (0812-0000-0000)', 'customer_question' => 'Kak, pesanan saya sampai mana ya?',
        ];
    }

    private function messageRow(WaMessage $m): array
    {
        return ['body' => $m->displayText()] + $m->only(['id', 'event', 'direction', 'type', 'template_name', 'wa_id', 'body', 'status', 'error_code', 'error_message',
                         'attempts', 'sent_at', 'delivered_at', 'read_at', 'failed_at', 'created_at']);
    }
}
