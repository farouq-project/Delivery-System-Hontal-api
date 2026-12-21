<?php

namespace App\Models;

use App\Models\Scopes\MerchantScope;
use App\Services\WhatsApp\Pleasantries;
use App\Services\WhatsApp\TrackingKeywords;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

class WaConversation extends Model
{
    protected static function booted(): void
    {
        static::addGlobalScope(new MerchantScope());
    }

    protected $fillable = [
        'merchant_id', 'wa_account_id', 'wa_id', 'user_id', 'customer_id', 'profile_name',
        'last_inbound_at', 'last_outbound_at', 'last_message_at', 'unread_count',
        'needs_attention', 'attention_reason', 'attention_at', 'unanswered_since', 'unanswered_alerted_at', 'handled_at',
    ];

    protected $casts = [
        'last_inbound_at'  => 'datetime',
        'last_outbound_at' => 'datetime',
        'last_message_at'  => 'datetime',
        'unread_count'     => 'integer',
        'needs_attention'  => 'boolean',
        'attention_at'     => 'datetime',
        'unanswered_since' => 'datetime',
        'unanswered_alerted_at' => 'datetime',
        'handled_at'       => 'datetime',
    ];

    /** Free-form text is allowed within 24 hours of the customer's last message. */
    public function windowOpen(): bool
    {
        return $this->last_inbound_at !== null && $this->last_inbound_at->gt(now()->subDay());
    }

    /**
     * The customer was answered: closes their open questions and ends the unanswered stretch
     * (no unanswered-message alert follows). $by: auto_reply | admin | app_reply | reply.
     * Returns how many questions were open.
     */
    public function resolveQuestions(string $by): int
    {
        $open = WaMessage::withoutGlobalScope(MerchantScope::class)
            ->where('wa_conversation_id', $this->id)
            ->whereNotNull('attention_reason')
            ->whereNull('resolved_at');
        // The bot answering something else does not answer a message it could not (an admin must)
        $bot = $by === 'intake';
        $resolved = (clone $open)->when($bot, fn ($q) => $q->where('attention_reason', '<>', WaMessage::BOT_UNKNOWN))
            ->update(['resolved_at' => now(), 'resolved_by' => $by]);
        if ($bot && (clone $open)->where('attention_reason', WaMessage::BOT_UNKNOWN)->exists()) {
            return $resolved; // still waiting for an admin
        }
        if ($resolved || $this->needs_attention || $this->unanswered_since || $this->unanswered_alerted_at) {
            $this->update(['needs_attention' => false, 'unanswered_since' => null, 'unanswered_alerted_at' => null]);
        }
        return $resolved;
    }

    /**
     * "Mark handled": the admin dealt with everything the customer wrote so far. Closes the open
     * questions, and the chat-order bot never reads anything from before this moment.
     */
    public function markHandled(): void
    {
        $this->resolveQuestions('admin');
        $this->update(['unread_count' => 0, 'handled_at' => now()]);
    }

    /**
     * Waiting for a reply since (null when answered or marked handled), from the chat's last few
     * messages (oldest first). An order notification after the customer's messages answers them
     * only when they asked where the order is.
     *
     * @param Collection<int, WaMessage> $recent
     */
    public function waitingSince(Collection $recent): ?Carbon
    {
        $content = $recent->filter(fn (WaMessage $m) => $m->isContent())->values();
        $last = $content->last();
        $since = $this->unanswered_since ?? ($last?->direction === 'inbound' ? $this->last_inbound_at : null);
        if (!$since && $last && in_array($last->event, TenantWaSetting::EVENTS, true)) {
            $answered = $content->filter(fn (WaMessage $m) => $m->direction === 'outbound' && !in_array($m->event, TenantWaSetting::EVENTS, true))->keys()->last() ?? -1;
            $keywords = $this->statusKeywords();
            $since = $content->filter(fn (WaMessage $m, int $k) => $k > $answered && $m->direction === 'inbound'
                && Pleasantries::needsReply((string) $m->type, $m->body) && !TrackingKeywords::matches((string) $m->body, $keywords))
                ->first()?->created_at;
        }
        return $since && $this->handled_at && $this->handled_at->gte($since) ? null : $since;
    }

    /**
     * The "assigned" notification went out: the customer's waiting "sudah sampai mana?" questions
     * are answered. Their open questions close; the unanswered stretch ends when nothing else in it
     * needs a reply.
     */
    public function resolveStatusQuestions(): void
    {
        $keywords = $this->statusKeywords();
        $isStatus = fn (WaMessage $m) => $m->type === 'text' && TrackingKeywords::matches((string) $m->body, $keywords);
        $open = WaMessage::withoutGlobalScope(MerchantScope::class)->where('wa_conversation_id', $this->id)->where('direction', 'inbound')
            ->whereNotNull('attention_reason')->whereNull('resolved_at')->get();
        $status = $open->filter($isStatus);
        if ($status->isNotEmpty()) {
            WaMessage::withoutGlobalScope(MerchantScope::class)->whereIn('id', $status->pluck('id'))->update(['resolved_at' => now(), 'resolved_by' => 'notification']);
        }
        $stillOpen = $open->count() > $status->count();
        $waiting = $this->unanswered_since ? WaMessage::withoutGlobalScope(MerchantScope::class)->where('wa_conversation_id', $this->id)
            ->where('direction', 'inbound')->where('created_at', '>=', $this->unanswered_since)->get()
            ->filter(fn (WaMessage $m) => $m->isContent() && Pleasantries::needsReply((string) $m->type, $m->body)) : collect();
        if ($this->unanswered_since && $waiting->every($isStatus)) {
            $this->update(['unanswered_since' => null, 'unanswered_alerted_at' => null] + ($stillOpen ? [] : ['needs_attention' => false]));
        } elseif (!$stillOpen && $status->isNotEmpty() && !$this->unanswered_since) {
            $this->update(['needs_attention' => false]);
        }
    }

    /** What counts as "where is my order?" for this merchant */
    private function statusKeywords(): array
    {
        return array_values(array_unique(array_merge(TenantWaSetting::forMerchant((int) $this->merchant_id)->keywords(), TrackingKeywords::STATUS)));
    }

    public function messages()
    {
        return $this->hasMany(WaMessage::class);
    }

    public function customer()
    {
        return $this->belongsTo(Customer::class);
    }
}
