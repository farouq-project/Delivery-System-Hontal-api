<?php

namespace App\Services\ChatData;

use App\Models\Customer;
use App\Models\WaContact;
use App\Models\WaConversation;
use App\Models\WaHistoryMessage;
use App\Models\WaImportedMessage;
use App\Models\WaMessage;
use Carbon\Carbon;
use Generator;

/**
 * One merchant's chats as rows, one per message, from live chats, the WhatsApp Business app
 * history sync and imported chat exports. Conversation IDs are Hontal's own (never a phone number);
 * with anonymization the text has placeholders instead of personal data (ChatAnonymizer).
 */
final class ChatExporter
{
    public const SOURCES = ['live', 'history', 'imported'];
    public const COLUMNS = ['conversation_id', 'source', 'timestamp_wib', 'direction', 'sender_role', 'message_type', 'text', 'media_ref', 'order_id'];

    /** Outbound events that are template messages */
    private const TEMPLATE_EVENTS = ['assigned', 'arriving', 'delivered', 'failed', 'failed_admin', 'inquiry_admin', 'test'];

    private ChatAnonymizer $anonymizer;

    /** @return Generator<int, array<string, mixed>> */
    public function rows(int $merchantId, Carbon $from, Carbon $to, array $sources, bool $anonymize): Generator
    {
        $sources = array_values(array_intersect(self::SOURCES, $sources));
        // A fresh anonymizer per export; the merchant's own name stays
        $this->anonymizer = new ChatAnonymizer(array_filter([(string) \App\Models\Merchant::withoutGlobalScopes()->whereKey($merchantId)->value('company_name')]));
        if (in_array('live', $sources, true)) {
            yield from $this->live($merchantId, $from, $to, $anonymize);
        }
        if (in_array('history', $sources, true)) {
            yield from $this->history($merchantId, $from, $to, $anonymize);
        }
        if (in_array('imported', $sources, true)) {
            yield from $this->imported($merchantId, $from, $to, $anonymize);
        }
    }

    public function count(int $merchantId, Carbon $from, Carbon $to, array $sources): int
    {
        $n = 0;
        if (in_array('live', $sources, true)) {
            $n += WaMessage::withoutGlobalScopes()->where('merchant_id', $merchantId)->whereBetween('created_at', [$from, $to])->count();
        }
        if (in_array('history', $sources, true)) {
            $n += WaHistoryMessage::withoutGlobalScopes()->where('merchant_id', $merchantId)->whereBetween('sent_at', [$from, $to])->count();
        }
        if (in_array('imported', $sources, true)) {
            $n += WaImportedMessage::where('merchant_id', $merchantId)->whereBetween('sent_at', [$from, $to])->count();
        }
        return $n;
    }

    /** Who sent a live message */
    public static function role(WaMessage $m): string
    {
        if ($m->direction === 'inbound') {
            return 'customer';
        }
        return match (true) {
            $m->event === 'app_reply' => 'admin_app',
            in_array($m->event, ['intake_bot', 'auto_reply'], true) => 'bot',
            $m->type === 'template' || in_array($m->event, self::TEMPLATE_EVENTS, true) => 'template',
            default => 'hontal',
        };
    }

    /** The full text of a live message (payload-based for inbound and app replies) */
    public static function text(WaMessage $m): string
    {
        return $m->direction === 'inbound' || $m->event === 'app_reply'
            ? ChatText::describe((string) $m->type, $m->payload, $m->body)
            : (string) $m->body;
    }

    private function live(int $merchantId, Carbon $from, Carbon $to, bool $anonymize): Generator
    {
        $names = [];
        $range = fn () => WaMessage::withoutGlobalScopes()->where('merchant_id', $merchantId)->whereBetween('created_at', [$from, $to]);
        // One conversation after the other, each in id order (lazyById pages on id alone, so it cannot sort by conversation)
        $conversations = $range()->distinct()->orderBy('wa_conversation_id')->pluck('wa_conversation_id');
        $all = (function () use ($range, $conversations) {
            foreach ($conversations as $cid) {
                yield from ($cid === null ? $range()->whereNull('wa_conversation_id') : $range()->where('wa_conversation_id', $cid))->lazyById(500);
            }
        })();
        foreach ($all as $m) {
            $conversation = 'live-' . ($m->wa_conversation_id ?? 'none');
            if ($anonymize && !array_key_exists($conversation, $names)) {
                $names[$conversation] = $this->liveNames($merchantId, $m->wa_conversation_id);
            }
            $text = self::text($m);
            $mediaId = ChatText::mediaId((string) $m->type, $m->payload);
            yield [
                'conversation_id' => $conversation, 'source' => 'live',
                'timestamp_wib' => $this->wib($m->sent_at ?? $m->created_at), 'direction' => $m->direction,
                'sender_role' => self::role($m), 'message_type' => (string) $m->type,
                'text' => $anonymize ? $this->anonymizer->anonymize($text, $conversation, $names[$conversation]) : $text,
                'media_ref' => $m->media_path ? 'file:' . $m->media_path : ($mediaId ? 'meta:' . $mediaId : null),
                'order_id' => $m->order_id,
            ];
        }
    }

    private function history(int $merchantId, Carbon $from, Carbon $to, bool $anonymize): Generator
    {
        $names = [];
        $query = WaHistoryMessage::withoutGlobalScopes()->where('merchant_id', $merchantId)->whereBetween('sent_at', [$from, $to])
            ->orderBy('wa_account_id')->orderBy('wa_id')->orderBy('sent_at')->orderBy('id');
        foreach ($query->lazy(500) as $h) {
            $conversation = 'history-' . $h->wa_account_id . '-' . substr(sha1((string) $h->wa_id), 0, 10);
            if ($anonymize && !array_key_exists($conversation, $names)) {
                $names[$conversation] = WaContact::withoutGlobalScopes()->where('wa_account_id', $h->wa_account_id)->where('wa_id', $h->wa_id)
                    ->get(['full_name', 'first_name'])->flatMap(fn ($c) => [$c->full_name, $c->first_name])->filter()->values()->all();
            }
            $text = ChatText::describe((string) $h->type, $h->payload, $h->body);
            $mediaId = ChatText::mediaId((string) $h->type, $h->payload);
            yield [
                'conversation_id' => $conversation, 'source' => 'history', 'timestamp_wib' => $this->wib($h->sent_at),
                'direction' => $h->direction, 'sender_role' => $h->direction === 'inbound' ? 'customer' : 'admin_app',
                'message_type' => $h->type, 'text' => $anonymize ? $this->anonymizer->anonymize($text, $conversation, $names[$conversation]) : $text,
                'media_ref' => $h->media_path ? 'file:' . $h->media_path : ($mediaId ? 'meta:' . $mediaId : null), 'order_id' => null,
            ];
        }
    }

    private function imported(int $merchantId, Carbon $from, Carbon $to, bool $anonymize): Generator
    {
        $names = [];
        $query = WaImportedMessage::where('merchant_id', $merchantId)->whereBetween('sent_at', [$from, $to])
            ->orderBy('batch_id')->orderBy('thread')->orderBy('position');
        foreach ($query->lazy(500) as $i) {
            $conversation = 'import-' . $i->batch_id . '-' . substr(sha1($i->thread), 0, 10);
            if ($anonymize && !array_key_exists($conversation, $names)) {
                $names[$conversation] = array_values(array_unique(array_filter(array_merge([$i->thread],
                    WaImportedMessage::where('batch_id', $i->batch_id)->where('thread', $i->thread)->where('sender_role', 'customer')
                        ->distinct()->pluck('sender_name')->all()))));
            }
            yield [
                'conversation_id' => $conversation, 'source' => 'imported', 'timestamp_wib' => $this->wib($i->sent_at),
                'direction' => $i->sender_role === 'customer' ? 'inbound' : 'outbound',
                'sender_role' => match ($i->sender_role) { 'customer' => 'customer', 'system' => 'system', default => 'admin_app' },
                'message_type' => $i->type, 'text' => $anonymize ? $this->anonymizer->anonymize($i->body, $conversation, $names[$conversation]) : (string) $i->body,
                'media_ref' => $i->media_name ? 'import:' . $i->media_name : null, 'order_id' => null,
            ];
        }
    }

    /** Names Hontal knows for a live conversation: WhatsApp profile, customer record, saved contact */
    private function liveNames(int $merchantId, ?int $conversationId): array
    {
        $c = $conversationId ? WaConversation::withoutGlobalScopes()->find($conversationId) : null;
        if (!$c) {
            return [];
        }
        $names = [$c->profile_name];
        if ($c->customer_id) {
            $names[] = Customer::withoutGlobalScopes()->whereKey($c->customer_id)->value('customer_name');
        }
        $contact = WaContact::withoutGlobalScopes()->where('wa_account_id', $c->wa_account_id)->where('wa_id', $c->wa_id)->first();
        array_push($names, $contact?->full_name, $contact?->first_name);
        return array_values(array_unique(array_filter($names)));
    }

    private function wib(mixed $time): ?string
    {
        return $time ? Carbon::parse($time)->setTimezone('Asia/Jakarta')->format('Y-m-d H:i:s') : null;
    }
}
