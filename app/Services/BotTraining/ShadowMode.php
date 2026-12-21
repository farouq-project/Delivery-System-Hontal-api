<?php

namespace App\Services\BotTraining;

use App\Jobs\DraftShadowReply;
use App\Models\Bot\BotShadowDraft;
use App\Models\Customer;
use App\Models\Merchant;
use App\Models\WaConversation;
use App\Models\WaDataSetting;
use App\Models\WaMessage;
use App\Services\ChatData\ChatAnonymizer;
use App\Services\ChatData\ChatExporter;

/**
 * Shadow mode (per merchant, default OFF, needs consent): for each customer text message the bot
 * drafts a reply from the merchant's approved knowledge base and stores it next to the admin's real
 * reply. The draft is NEVER sent: this class has no way to send, and the job only writes a row.
 */
final class ShadowMode
{
    public function __construct(private readonly BotResponder $responder) {}

    /** From the webhook: queue a draft for a customer text message when the merchant's shadow mode is on */
    public static function consider(WaMessage $message): void
    {
        if ($message->direction !== 'inbound' || $message->type !== 'text') {
            return;
        }
        $settings = WaDataSetting::for((int) $message->merchant_id);
        if ($settings->shadow_mode && $settings->training_consent) {
            DraftShadowReply::dispatch($message->id);
        }
    }

    /** Drafts (never sends) the bot's reply to one customer message */
    public function draft(int $messageId): ?BotShadowDraft
    {
        $message = WaMessage::withoutGlobalScopes()->find($messageId);
        if (!$message || BotShadowDraft::where('wa_message_id', $messageId)->exists()) {
            return null;
        }
        $merchantId = (int) $message->merchant_id;
        $settings = WaDataSetting::for($merchantId);
        if (!$settings->shadow_mode || !$settings->training_consent) {
            return null;
        }
        [$anon, $names] = $this->anonymizer($message);
        $conversation = 'live-' . $message->wa_conversation_id;
        $history = WaMessage::withoutGlobalScopes()->where('wa_conversation_id', $message->wa_conversation_id)->where('id', '<', $message->id)
            ->latest('id')->limit(6)->get()->reverse()->values()
            ->map(fn (WaMessage $m) => ['role' => $m->direction === 'inbound' ? 'customer' : 'shop', 'text' => $anon->anonymize(ChatExporter::text($m), $conversation, $names)])->all();
        $text = $anon->anonymize(ChatExporter::text($message), $conversation, $names);

        $draft = new BotShadowDraft(['merchant_id' => $merchantId, 'wa_message_id' => $message->id, 'wa_conversation_id' => $message->wa_conversation_id, 'customer_text' => $text]);
        try {
            $r = $this->responder->respond($merchantId, $text, $history);
            $draft->fill(['draft' => $r['reply'], 'handover' => $r['handover'], 'cost_usd' => $r['cost']]);
        } catch (\Throwable $e) {
            $draft->error = mb_substr($e->getMessage(), 0, 300);
        }
        $draft->save();
        return $draft;
    }

    /** From the webhook: an admin's reply from the WhatsApp Business app goes next to the open draft of that chat */
    public static function linkReply(WaMessage $reply): void
    {
        $draft = BotShadowDraft::where('merchant_id', $reply->merchant_id)->where('wa_conversation_id', $reply->wa_conversation_id)
            ->whereNull('admin_message_id')->where('created_at', '>=', now()->subDay())->latest('id')->first();
        if (!$draft) {
            return;
        }
        [$anon, $names] = (new self(app(BotResponder::class)))->anonymizer($reply);
        $text = $anon->anonymize(ChatExporter::text($reply), 'live-' . $reply->wa_conversation_id, $names);
        $draft->update(['admin_message_id' => $reply->id, 'admin_text' => $text, 'similarity' => $draft->draft ? self::similarity($draft->draft, $text) : null]);
    }

    /** Word overlap (Jaccard) between the draft and the admin's reply, placeholders ignored */
    public static function similarity(string $a, string $b): float
    {
        $words = fn (string $t) => array_unique(array_filter(preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower(preg_replace('/\[[A-Z_0-9]+\]/', ' ', $t))) ?: [],
            fn ($w) => mb_strlen($w) >= 2));
        $x = $words($a);
        $y = $words($b);
        $union = count(array_unique(array_merge($x, $y)));
        return $union ? round(count(array_intersect($x, $y)) / $union, 3) : 0.0;
    }

    /** How often the drafts matched or were as good as the admin's replies */
    public static function report(int $merchantId): array
    {
        $drafts = BotShadowDraft::where('merchant_id', $merchantId)->get();
        $linked = $drafts->whereNotNull('admin_message_id');
        $rated = $drafts->whereNotNull('rating');
        return [
            'drafts' => $drafts->count(), 'with_admin_reply' => $linked->count(),
            'avg_similarity' => $linked->whereNotNull('similarity')->avg('similarity') !== null ? round($linked->whereNotNull('similarity')->avg('similarity'), 3) : null,
            'similar_share' => $linked->count() ? round($linked->where('similarity', '>=', 0.5)->count() / $linked->count(), 3) : null,
            'handover_share' => $drafts->count() ? round($drafts->where('handover', true)->count() / $drafts->count(), 3) : null,
            'rated' => $rated->count(), 'as_good_share' => $rated->count() ? round($rated->whereIn('rating', ['as_good', 'better'])->count() / $rated->count(), 3) : null,
            'cost_usd' => round((float) $drafts->sum('cost_usd'), 5), 'errors' => $drafts->whereNotNull('error')->count(),
        ];
    }

    /** @return array{0: ChatAnonymizer, 1: list<string>} */
    private function anonymizer(WaMessage $message): array
    {
        $c = WaConversation::withoutGlobalScopes()->find($message->wa_conversation_id);
        $names = array_values(array_filter([$c?->profile_name,
            $c?->customer_id ? Customer::withoutGlobalScopes()->whereKey($c->customer_id)->value('customer_name') : null]));
        return [new ChatAnonymizer(array_filter([(string) Merchant::withoutGlobalScopes()->whereKey($message->merchant_id)->value('company_name')])), $names];
    }
}
