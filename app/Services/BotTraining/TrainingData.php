<?php

namespace App\Services\BotTraining;

use App\Models\Bot\BotEvalSet;
use App\Models\Bot\BotExample;
use App\Models\Bot\BotLabel;
use App\Models\Bot\BotShadowDraft;
use App\Models\Customer;
use App\Models\Merchant;
use App\Models\WaContact;
use App\Models\WaConversation;
use App\Models\WaDataSetting;
use App\Models\WaHistoryMessage;
use App\Models\WaImportedMessage;
use App\Models\WaIntake;
use App\Models\WaMessage;
use App\Services\ChatData\ChatAnonymizer;
use App\Services\ChatData\ChatExporter;
use Carbon\Carbon;
use RuntimeException;

/**
 * One merchant's chats as exchanges for training its own bot: the customer's message (consecutive
 * messages together) and the business's next reply, anonymized, with how fast the reply came and
 * whether an order followed. Only with the merchant's consent; never mixed with another merchant.
 */
final class TrainingData
{
    /** Throws unless the merchant allowed Hontal to use its chats for its bot */
    public static function requireConsent(int $merchantId): void
    {
        if (!WaDataSetting::for($merchantId)->training_consent) {
            throw new RuntimeException('This merchant has not allowed Hontal to use its chats to improve its bot.');
        }
    }

    /** Adds the exchanges not labelled yet; existing labels keep their intent. Returns how many were added. */
    public function sync(int $merchantId, int $limit = 3000): int
    {
        self::requireConsent($merchantId);
        $known = BotLabel::where('merchant_id', $merchantId)->pluck('exchange_key')->flip();
        $rows = [];
        foreach ($this->exchanges($merchantId) as $x) {
            if (isset($known[$x['exchange_key']])) {
                continue;
            }
            $rows[] = $x + ['merchant_id' => $merchantId, 'created_at' => now(), 'updated_at' => now()];
            if (count($rows) >= $limit) {
                break;
            }
        }
        foreach (array_chunk($rows, 300) as $chunk) {
            BotLabel::insert($chunk);
        }
        return count($rows);
    }

    /** @return \Generator<int, array<string, mixed>> */
    public function exchanges(int $merchantId): \Generator
    {
        $anon = new ChatAnonymizer(array_filter([(string) Merchant::withoutGlobalScopes()->whereKey($merchantId)->value('company_name')]));
        yield from $this->live($merchantId, $anon);
        yield from $this->history($merchantId, $anon);
        yield from $this->imported($merchantId, $anon);
    }

    /** Everything Part C derived from a merchant's chats (kept: approved knowledge-base entries and style guide) */
    public static function forgetMerchant(int $merchantId): void
    {
        BotShadowDraft::where('merchant_id', $merchantId)->delete();
        BotEvalSet::where('merchant_id', $merchantId)->get()->each->delete();
        BotExample::where('merchant_id', $merchantId)->delete();
        BotLabel::where('merchant_id', $merchantId)->delete();
    }

    private function live(int $merchantId, ChatAnonymizer $anon): \Generator
    {
        $conversations = WaMessage::withoutGlobalScopes()->where('merchant_id', $merchantId)->whereNotNull('wa_conversation_id')
            ->distinct()->pluck('wa_conversation_id');
        foreach ($conversations as $cid) {
            $c = WaConversation::withoutGlobalScopes()->find($cid);
            $names = array_values(array_filter([$c?->profile_name,
                $c?->customer_id ? Customer::withoutGlobalScopes()->whereKey($c->customer_id)->value('customer_name') : null]));
            $orders = WaIntake::withoutGlobalScopes()->where('wa_conversation_id', $cid)->whereNotNull('order_id')->pluck('created_at');
            $messages = WaMessage::withoutGlobalScopes()->where('wa_conversation_id', $cid)->orderBy('id')->get();
            $turns = $messages->map(fn (WaMessage $m) => [
                'id' => $m->id, 'customer' => $m->direction === 'inbound', 'content' => $m->direction === 'inbound' ? $m->isContent() : true,
                'role' => ChatExporter::role($m), 'text' => ChatExporter::text($m), 'at' => $m->sent_at ?? $m->created_at,
            ])->all();
            yield from $this->pair('live', "live-{$cid}", $turns, $names, $anon,
                fn (Carbon $at) => $orders->contains(fn ($o) => $o && Carbon::parse($o)->between($at, $at->copy()->addHours(48))));
        }
    }

    private function history(int $merchantId, ChatAnonymizer $anon): \Generator
    {
        $threads = WaHistoryMessage::withoutGlobalScopes()->where('merchant_id', $merchantId)->select(['wa_account_id', 'wa_id'])->distinct()->get();
        foreach ($threads as $t) {
            $names = WaContact::withoutGlobalScopes()->where('wa_account_id', $t->wa_account_id)->where('wa_id', $t->wa_id)
                ->get(['full_name', 'first_name'])->flatMap(fn ($c) => [$c->full_name, $c->first_name])->filter()->values()->all();
            $turns = WaHistoryMessage::withoutGlobalScopes()->where('merchant_id', $merchantId)->where('wa_account_id', $t->wa_account_id)
                ->where('wa_id', $t->wa_id)->orderBy('sent_at')->orderBy('id')->get()
                ->map(fn ($h) => ['id' => $h->id, 'customer' => $h->direction === 'inbound', 'content' => $h->type !== 'reaction',
                    'role' => 'admin_app', 'text' => \App\Services\ChatData\ChatText::describe((string) $h->type, $h->payload, $h->body), 'at' => $h->sent_at])->all();
            yield from $this->pair('history', 'history-' . $t->wa_account_id . '-' . substr(sha1((string) $t->wa_id), 0, 10), $turns, $names, $anon, null);
        }
    }

    private function imported(int $merchantId, ChatAnonymizer $anon): \Generator
    {
        $threads = WaImportedMessage::where('merchant_id', $merchantId)->select(['batch_id', 'thread'])->distinct()->get();
        foreach ($threads as $t) {
            $rows = WaImportedMessage::where('batch_id', $t->batch_id)->where('thread', $t->thread)->orderBy('position')->get();
            $names = array_values(array_unique(array_filter(array_merge([$t->thread], $rows->where('sender_role', 'customer')->pluck('sender_name')->all()))));
            $turns = $rows->where('sender_role', '!=', 'system')->map(fn ($i) => ['id' => $i->id, 'customer' => $i->sender_role === 'customer',
                'content' => $i->type !== 'deleted', 'role' => 'admin_app', 'text' => (string) $i->body, 'at' => $i->sent_at])->values()->all();
            yield from $this->pair('imported', 'import-' . $t->batch_id . '-' . substr(sha1($t->thread), 0, 10), $turns, $names, $anon, null);
        }
    }

    /**
     * Customer messages in a row, then the business's next reply (template notifications are not replies).
     *
     * @param list<array{id: int, customer: bool, content: bool, role: string, text: string, at: mixed}> $turns
     */
    private function pair(string $source, string $conversation, array $turns, array $names, ChatAnonymizer $anon, ?callable $ordered): \Generator
    {
        $burst = [];
        foreach ($turns as $turn) {
            if ($turn['customer']) {
                if ($turn['content'] && trim($turn['text']) !== '') {
                    $burst[] = $turn;
                }
                continue;
            }
            if (!$burst || $turn['role'] === 'template') {
                continue;
            }
            $first = $burst[0];
            $at = $first['at'] ? Carbon::parse($first['at']) : null;
            $replyAt = $turn['at'] ? Carbon::parse($turn['at']) : null;
            yield [
                'exchange_key' => "{$source}:{$first['id']}", 'source' => $source,
                'customer_text' => mb_substr($anon->anonymize(implode("\n", array_column($burst, 'text')), $conversation, $names), 0, 4000),
                'reply_text' => mb_substr($anon->anonymize($turn['text'], $conversation, $names), 0, 4000), 'reply_role' => $turn['role'],
                'reply_seconds' => $at && $replyAt && $replyAt->gte($at) ? (int) $at->diffInSeconds($replyAt) : null,
                'led_to_order' => $ordered && $at ? $ordered($at) : null, 'sent_at' => $at,
            ];
            $burst = [];
        }
    }
}
