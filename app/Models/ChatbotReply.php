<?php

namespace App\Models;

use App\Models\Scopes\MerchantScope;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One of a merchant's own chatbot texts: a standard reply (text_key) or a custom question
 * (phrases + reply). The bot uses the live version; pending_* is the owner's change waiting for
 * Hontal's approval (see ChatbotReplyService).
 */
class ChatbotReply extends Model
{
    public const STANDARD = 'standard';
    public const QUESTION = 'question';

    protected static function booted(): void
    {
        static::addGlobalScope(new MerchantScope());
    }

    protected $fillable = [
        'merchant_id', 'kind', 'text_key', 'is_live', 'title', 'phrases', 'reply', 'enabled',
        'pending_action', 'pending_title', 'pending_phrases', 'pending_reply', 'submitted_by', 'submitted_at',
        'last_decision', 'review_note', 'reviewed_by', 'reviewed_at',
    ];

    protected $casts = [
        'is_live'         => 'boolean',
        'enabled'         => 'boolean',
        'phrases'         => 'array',
        'pending_phrases' => 'array',
        'submitted_at'    => 'datetime',
        'reviewed_at'     => 'datetime',
    ];

    public function merchant(): BelongsTo
    {
        return $this->belongsTo(Merchant::class)->withoutGlobalScopes();
    }

    public function submitter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submitted_by');
    }

    public function isPending(): bool
    {
        return $this->pending_action !== null;
    }
}
