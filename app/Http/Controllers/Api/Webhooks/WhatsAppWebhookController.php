<?php

namespace App\Http\Controllers\Api\Webhooks;

use App\Http\Controllers\Controller;
use App\Jobs\AutoStartIntake;
use App\Jobs\CheckIntakeKeyword;
use App\Models\Customer;
use App\Models\Scopes\MerchantScope;
use App\Models\TenantWaSetting;
use App\Models\WaAccount;
use App\Models\WaConversation;
use App\Models\WaIntake;
use App\Models\WaMessage;
use App\Services\Intake\IntakeEngine;
use App\Services\Intake\IntakeScheduler;
use App\Jobs\DownloadWhatsAppMedia;
use App\Services\BotTraining\ShadowMode;
use App\Services\ChatData\ChatText;
use App\Services\WhatsApp\MetaStatus;
use App\Services\WhatsApp\EmbeddedSignup;
use App\Services\WhatsApp\MetaPlatform;
use App\Services\WhatsApp\PhoneNumber;
use App\Services\WhatsApp\TrackingAutoReply;
use App\Services\WhatsApp\TrackingKeywords;
use App\Services\WhatsApp\UnansweredWatcher;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;

/**
 * WhatsApp Cloud API webhook (one URL for every merchant).
 *
 * GET  — Meta's verification handshake (platform verify token or the account's own).
 * POST — message statuses and incoming messages ("messages" field), and replies the business
 *        sent from the WhatsApp Business app ("smb_message_echoes", coexistence). The merchant
 *        comes from value.metadata.phone_number_id; the X-Hub-Signature-256 signature is checked
 *        with that account's app secret, or the platform app secret when the account has none.
 *        Embedded Signup: "account_update" (a client shared or removed an account, signed with
 *        the platform app secret) and the one-off coexistence sync ("history", "smb_app_state_sync").
 *
 * Meta's timestamps are Unix seconds; they are stored in the app's time zone like every other
 * time in the database.
 *
 * Order via chat (per-merchant switch, default off): while the bot is taking an order in a chat,
 * the customer's messages go to the bot (after the response), not to the unanswered-message
 * alert or the tracking auto-reply.
 */
class WhatsAppWebhookController extends Controller
{
    public function verify(Request $request): Response
    {
        // PHP turns "hub.mode" into "hub_mode"
        $token = (string) $request->query('hub_verify_token', '');
        if ($request->query('hub_mode') === 'subscribe' && $token !== '' && $this->knownVerifyToken($token)) {
            return response((string) $request->query('hub_challenge', ''), 200)->header('Content-Type', 'text/plain');
        }
        return response('Forbidden', 403);
    }

    public function receive(Request $request): JsonResponse
    {
        $raw       = $request->getContent();
        $signature = (string) $request->header('X-Hub-Signature-256', '');
        $payload   = json_decode($raw, true);

        if (!is_array($payload) || ($payload['object'] ?? null) !== 'whatsapp_business_account') {
            return response()->json(['ok' => true]); // not ours — acknowledge so Meta stops retrying
        }

        $processed = 0;
        $rejected  = 0;
        foreach ($payload['entry'] ?? [] as $entry) {
            foreach ($entry['changes'] ?? [] as $change) {
                $field = $change['field'] ?? null;
                $value = $change['value'] ?? [];
                if ($field === 'account_update') {
                    $ok = $this->accountUpdate($raw, $signature, (string) ($entry['id'] ?? ''), $value);
                    $ok === true ? $processed++ : ($ok === false ? $rejected++ : null);
                    continue;
                }
                if (in_array($field, MetaStatus::FIELDS, true)) {
                    $ok = $this->metaNotice($raw, $signature, (string) ($entry['id'] ?? ''), $field, $value);
                    $ok === true ? $processed++ : ($ok === false ? $rejected++ : null);
                    continue;
                }
                if (!in_array($field, ['messages', 'smb_message_echoes', 'history', 'smb_app_state_sync'], true)) {
                    continue;
                }
                $account = WaAccount::withoutGlobalScope(MerchantScope::class)
                    ->where('phone_number_id', (string) ($value['metadata']['phone_number_id'] ?? ''))
                    ->first();
                if (!$account) {
                    continue;
                }
                $secret = $account->signingSecret();
                if (!$secret || !hash_equals('sha256=' . hash_hmac('sha256', $raw, $secret), $signature)) {
                    $rejected++;
                    Log::warning('[WA WEBHOOK] signature rejected', ['wa_account_id' => $account->id]);
                    continue;
                }
                if ($field === 'messages') {
                    $this->statuses($account, $value['statuses'] ?? []);
                    $this->incoming($account, $value);
                } elseif ($field === 'smb_message_echoes') {
                    $this->appReplies($account, $value['message_echoes'] ?? []);
                } else {
                    $this->synced($account, $field, $value);
                }
                $account->forceFill(['last_webhook_at' => now()])->saveQuietly();
                $processed++;
                try {
                    \App\Jobs\PruneChats::daily((int) $account->merchant_id); // retention, at most once a day
                } catch (\Throwable $e) {
                    report($e);
                }
                \App\Jobs\CheckMetaStatus::soon($account->id); // Meta's view of the number, when the last check is old
            }
        }

        if ($rejected && !$processed) {
            return response()->json(['message' => 'Invalid signature.'], 401);
        }
        return response()->json(['ok' => true]);
    }

    /**
     * account_update: a client finished Embedded Signup (PARTNER_ADDED) or the connection ended.
     * Signed with Hontal's app secret; the entry may name no number, so no account's own secret
     * applies — except for a WABA that one of our accounts uses (ACCOUNT_OFFBOARDED names it).
     * Null: no secret to check it with (Hontal's app secret not set yet), acknowledged and ignored.
     */
    private function accountUpdate(string $raw, string $signature, string $entryId, array $value): ?bool
    {
        $valid = $this->platformSigned($raw, $signature, (string) ($value['waba_info']['waba_id'] ?? $entryId), 'account_update');
        if ($valid !== true) {
            return $valid;
        }
        try {
            app(EmbeddedSignup::class)->recordWebhook($entryId, $value);
        } catch (\Throwable $e) {
            report($e); // Meta must still get its 200
        }
        return true;
    }

    /** Optional account notices: review decision, display-name decision, quality changes, Meta alerts (see MetaStatus) */
    private function metaNotice(string $raw, string $signature, string $entryId, string $field, array $value): ?bool
    {
        $valid = $this->platformSigned($raw, $signature, $entryId, $field);
        if ($valid !== true) {
            return $valid;
        }
        try {
            app(MetaStatus::class)->field($field, $entryId, $value);
        } catch (\Throwable $e) {
            report($e);
        }
        return true;
    }

    /**
     * Account-level webhooks are signed with Hontal's app secret, or with the app secret of a
     * manually connected account that uses this WABA. Null: no secret to check with (ignored).
     */
    private function platformSigned(string $raw, string $signature, string $wabaId, string $field): ?bool
    {
        $secrets = array_filter([MetaPlatform::appSecret()]);
        foreach (WaAccount::withoutGlobalScope(MerchantScope::class)->where('waba_id', $wabaId)->whereNotNull('app_secret')->get() as $account) {
            $secrets[] = $account->app_secret;
        }
        if (!$secrets) {
            Log::info("[WA WEBHOOK] {$field} ignored: no app secret to check it");
            return null;
        }
        foreach (array_unique($secrets) as $secret) {
            if (hash_equals('sha256=' . hash_hmac('sha256', $raw, $secret), $signature)) {
                return true;
            }
        }
        Log::warning("[WA WEBHOOK] {$field} signature rejected");
        return false;
    }

    /** Coexistence sync webhooks: chat history and the business app's contacts */
    private function synced(WaAccount $account, string $field, array $value): void
    {
        try {
            $field === 'history'
                ? app(EmbeddedSignup::class)->storeHistory($account, $value)
                : app(EmbeddedSignup::class)->storeContacts($account, $value);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    private function knownVerifyToken(string $token): bool
    {
        $platform = (string) config('whatsapp.verify_token');
        if ($platform !== '' && hash_equals($platform, $token)) {
            return true;
        }
        return WaAccount::withoutGlobalScope(MerchantScope::class)->where('webhook_verify_token', $token)->exists();
    }

    /** sent → delivered → read; a late or repeated webhook never moves a message backwards. */
    private function statuses(WaAccount $account, array $statuses): void
    {
        foreach ($statuses as $s) {
            $message = WaMessage::withoutGlobalScope(MerchantScope::class)
                ->where('merchant_id', $account->merchant_id)
                ->where('wamid', $s['id'] ?? '')
                ->first();
            if (!$message || $message->status === 'failed') {
                continue;
            }
            $at = $this->at($s['timestamp'] ?? null);
            $status = $s['status'] ?? '';

            if ($status === 'failed') {
                $error = $s['errors'][0] ?? [];
                $message->update([
                    'status' => 'failed', 'failed_at' => $at,
                    'error_code' => isset($error['code']) ? (string) $error['code'] : null,
                    'error_message' => mb_substr(trim(($error['title'] ?? 'Failed') . ' ' . ($error['error_data']['details'] ?? '')), 0, 1000),
                ]);
                continue;
            }
            $rank = WaMessage::STATUS_RANK;
            if (!isset($rank[$status]) || $rank[$status] <= ($rank[$message->status] ?? -1)) {
                continue;
            }
            $update = ['status' => $status, "{$status}_at" => $at];
            if ($status !== 'sent' && !$message->sent_at) {
                $update['sent_at'] = $at;
            }
            if ($status === 'read' && !$message->delivered_at) {
                $update['delivered_at'] = $at;
            }
            $message->update($update);
        }
    }

    private function incoming(WaAccount $account, array $value): void
    {
        foreach ($value['messages'] ?? [] as $m) {
            $waId = (string) ($m['from'] ?? '');
            $userId = self::userId($m['from_user_id'] ?? collect($value['contacts'] ?? [])->first()['user_id'] ?? null);
            $phoneless = $waId === '' && $userId !== null;
            $waId = $phoneless ? self::userKey($userId) : $waId;
            if ($waId === '' || WaMessage::withoutGlobalScope(MerchantScope::class)->where('wamid', $m['id'] ?? '')->exists()) {
                continue; // Meta can deliver the same event twice
            }
            $at   = $this->at($m['timestamp'] ?? null);
            $contact = collect($value['contacts'] ?? [])->first(fn ($c) => ($c['wa_id'] ?? null) === $waId || ($userId && ($c['user_id'] ?? null) === $userId));
            $name = $contact['profile']['name'] ?? $contact['profile']['username'] ?? null;

            $conversation = WaConversation::withoutGlobalScope(MerchantScope::class)->firstOrCreate(
                ['wa_account_id' => $account->id, 'wa_id' => $waId],
                ['merchant_id' => $account->merchant_id, 'user_id' => $userId,
                 'customer_id' => $phoneless ? null : $this->customerId((int) $account->merchant_id, $waId)],
            );

            $type = (string) ($m['type'] ?? 'unknown');
            $mediaId = ChatText::mediaId($type, $m);
            $message = WaMessage::create([
                'merchant_id' => $account->merchant_id, 'wa_account_id' => $account->id, 'wa_conversation_id' => $conversation->id,
                'direction' => 'inbound', 'type' => $type, 'wa_id' => $waId, 'user_id' => $userId, 'wamid' => $m['id'] ?? null,
                'body' => $m['text']['body'] ?? $m[$type]['caption'] ?? "[{$type}]",
                'payload' => $m, 'status' => 'received', 'media_status' => $mediaId ? 'pending' : null,
            ]);
            $conversation->update([
                'profile_name' => $name ?? $conversation->profile_name, 'user_id' => $conversation->user_id ?? $userId,
                'last_inbound_at' => $at, 'last_message_at' => $at, 'unread_count' => $conversation->unread_count + 1,
            ]);
            $this->keepMedia($message, $mediaId);
            $this->shadow(fn () => app(\App\Services\WhatsApp\Outreach::class)->reply($message)); // "stop", or YA to "boleh kirim info promo?"
            if (is_array($m['referral'] ?? null)) {
                $this->shadow(fn () => app(\App\Services\WhatsApp\AdReferrals::class)->record($message, $m['referral'])); // a Click-to-WhatsApp ad
            }
            $this->shadow(fn () => ShadowMode::consider($message)); // a draft only, never sent
            if ($phoneless) {
                continue; // stored; without a phone number nothing can answer this customer
            }

            if (!$message->isContent()) {
                // A deleted message, a reaction, an edit: shown in the chat, never answered nor counted as a question
                if ($intake = $this->openIntake($account, $conversation)) {
                    $message->update(['wa_intake_id' => $intake->id]);
                }
                continue;
            }
            if ($intake = $this->openIntake($account, $conversation)) {
                $message->update(['wa_intake_id' => $intake->id]);
                try {
                    app(IntakeScheduler::class)->customerWrote($intake, $message); // answered after a natural delay
                } catch (\Throwable $e) {
                    report($e);
                }
                continue;
            }

            if ($this->followUp($conversation, $message)) {
                continue; // after the customer's chat order: the bot answers (status, change requests, questions)
            }
            if ($this->catalogueStart($conversation, $message)) {
                continue; // "ada barang apa saja?": answered from the catalogue, and a chat order starts
            }
            if ($this->questionStart($conversation, $message)) {
                continue; // "jam buka?": one of the owner's questions, answered by the bot
            }

            try {
                // First the unanswered clock (a tracking auto-reply may answer right after)
                app(UnansweredWatcher::class)->received($account, $conversation, $message);
            } catch (\Throwable $e) {
                report($e);
            }
            $reply = null;
            try {
                $reply = app(TrackingAutoReply::class)->handle($account, $conversation, $message, $at);
            } catch (\Throwable $e) {
                report($e); // the message is stored either way; Meta must still get its 200
            }
            if (!$reply) {
                $this->intakeKeyword($account, $conversation, $message);
                $this->autoStartLater($conversation, $message);
            }
        }
    }

    /** The bot may start by itself when nobody takes this message up within the merchant's minutes */
    private function autoStartLater(WaConversation $conversation, WaMessage $message): void
    {
        try {
            $settings = TenantWaSetting::forMerchant((int) $conversation->merchant_id);
            $minutes = (int) $settings->intake_auto_start_minutes;
            if ($minutes > 0 && $settings->intakes() && $message->type === 'text' && !WaIntake::activeFor($conversation->id)) {
                AutoStartIntake::dispatch($message->id)->delay(now()->addMinutes($minutes));
            }
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /** The chat order the bot is working on in this chat, when order via chat is on */
    private function openIntake(WaAccount $account, WaConversation $conversation): ?WaIntake
    {
        try {
            return TenantWaSetting::forMerchant((int) $account->merchant_id)->intakes() ? WaIntake::openFor($conversation->id) : null;
        } catch (\Throwable $e) {
            report($e);
            return null;
        }
    }

    /** One of the owner's questions from a customer with no chat order (bot on): the bot answers */
    private function questionStart(WaConversation $conversation, WaMessage $message): bool
    {
        try {
            return app(IntakeEngine::class)->questionStart($conversation, $message);
        } catch (\Throwable $e) {
            report($e);
            return false;
        }
    }

    /** A product question from a customer with no chat order (bot on): the catalogue answers */
    private function catalogueStart(WaConversation $conversation, WaMessage $message): bool
    {
        try {
            return app(IntakeEngine::class)->catalogueStart($conversation, $message);
        } catch (\Throwable $e) {
            report($e);
            return false;
        }
    }

    /** After-order mode: the bot stays with the customer until their chat order is finished */
    private function followUp(WaConversation $conversation, WaMessage $message): bool
    {
        try {
            return (bool) app(IntakeEngine::class)->followUpTake($conversation, $message);
        } catch (\Throwable $e) {
            report($e);
            return false;
        }
    }

    /** With the keyword switch on, an order word in the customer's text lets the model decide whether to start */
    private function intakeKeyword(WaAccount $account, WaConversation $conversation, WaMessage $message): void
    {
        try {
            $settings = TenantWaSetting::forMerchant((int) $account->merchant_id);
            if ($settings->intakes() && $settings->intake_keywords_enabled && $message->type === 'text' && $account->status === 'active'
                && $conversation->wa_id !== PhoneNumber::toWaId($settings->admin_wa_number)
                && TrackingKeywords::matches((string) $message->body, $settings->intakeKeywords())
                && !WaIntake::activeFor($conversation->id)) {
                CheckIntakeKeyword::dispatchAfterResponse($message->id);
            }
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /**
     * Replies the business sent from the WhatsApp Business app (coexistence): logged in the
     * customer's chat, and they answer that customer's open questions.
     */
    private function appReplies(WaAccount $account, array $echoes): void
    {
        foreach ($echoes as $e) {
            $waId = (string) ($e['to'] ?? '');
            $userId = self::userId($e['to_user_id'] ?? null);
            $phoneless = $waId === '' && $userId !== null;
            $waId = $phoneless ? self::userKey($userId) : $waId;
            if ($waId === '' || WaMessage::withoutGlobalScope(MerchantScope::class)->where('wamid', $e['id'] ?? '')->exists()) {
                continue;
            }
            $at   = $this->at($e['timestamp'] ?? null);
            $type = (string) ($e['type'] ?? 'unknown');

            $conversation = WaConversation::withoutGlobalScope(MerchantScope::class)->firstOrCreate(
                ['wa_account_id' => $account->id, 'wa_id' => $waId],
                ['merchant_id' => $account->merchant_id, 'user_id' => $userId,
                 'customer_id' => $phoneless ? null : $this->customerId((int) $account->merchant_id, $waId)],
            );
            $orders = $phoneless ? collect() : TrackingAutoReply::ordersOnTheWay((int) $account->merchant_id, $waId);
            $mediaId = ChatText::mediaId($type, $e);
            $echo = WaMessage::create([
                'merchant_id' => $account->merchant_id, 'wa_account_id' => $account->id, 'wa_conversation_id' => $conversation->id,
                'order_id' => $orders->count() === 1 ? $orders->first()->id : null, // shown in that order's WhatsApp log
                'direction' => 'outbound', 'event' => 'app_reply', 'type' => $type, 'wa_id' => $waId, 'user_id' => $userId, 'wamid' => $e['id'] ?? null,
                'body' => $e['text']['body'] ?? $e[$type]['caption'] ?? "[{$type}]",
                'payload' => $e, 'status' => 'sent', 'sent_at' => $at, 'media_status' => $mediaId ? 'pending' : null,
            ]);
            $conversation->update(['last_outbound_at' => $at, 'last_message_at' => $at]);
            $this->keepMedia($echo, $mediaId);
            $this->shadow(fn () => ShadowMode::linkReply($echo)); // the admin's real reply next to the bot's draft
            $this->shadow(fn () => app(\App\Services\WhatsApp\Outreach::class)->echo($echo)); // a follow-up / promo opened in Hontal, sent from the app
            if ($phoneless) {
                continue;
            }
            $conversation->resolveQuestions('app_reply');

            try {
                // Order via chat: "#order" starts the bot, "#bot" resumes it, "#stop" cancels; any other reply answers what came before it
                if ($intakeId = app(IntakeEngine::class)->appReply($conversation, $echo)) {
                    app(IntakeScheduler::class)->nudge(WaIntake::withoutGlobalScope(MerchantScope::class)->findOrFail($intakeId));
                }
            } catch (\Throwable $e) {
                report($e);
            }
        }
    }

    /** A copy of the photo, voice note or file is kept (Meta's copy expires) */
    private function keepMedia(WaMessage $message, ?string $mediaId): void
    {
        if (!$mediaId) {
            return;
        }
        try {
            DownloadWhatsAppMedia::dispatch($message->id);
        } catch (\Throwable $e) {
            report($e); // the message is stored either way
        }
    }

    /** Shadow mode never gets in the way of storing a message */
    private function shadow(callable $step): void
    {
        try {
            $step();
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /** Meta's business-scoped user ID ("ID.1234…"), when the webhook has one */
    private static function userId(mixed $value): ?string
    {
        $value = is_string($value) ? trim($value) : '';
        return $value !== '' ? mb_substr($value, 0, 140) : null;
    }

    /** A customer known only by user ID gets a fixed 32-character key in place of a phone number (never a number we could message) */
    private static function userKey(string $userId): string
    {
        return 'u' . substr(sha1($userId), 0, 31);
    }

    /** A Meta timestamp (Unix seconds) in the app's time zone; now when missing. */
    private function at(mixed $timestamp): Carbon
    {
        return is_numeric($timestamp)
            ? Carbon::createFromTimestamp((int) $timestamp)->setTimezone(config('app.timezone'))
            : now();
    }

    /** The merchant's customer with this WhatsApp number, if any */
    private function customerId(int $merchantId, string $waId): ?int
    {
        $candidates = Customer::withoutGlobalScope(MerchantScope::class)
            ->where('merchant_id', $merchantId)
            ->where('phone', 'like', '%' . substr($waId, -4))
            ->get(['id', 'phone']);
        return $candidates->first(fn ($c) => PhoneNumber::toWaId($c->phone) === $waId)?->id;
    }
}
