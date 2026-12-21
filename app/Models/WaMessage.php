<?php

namespace App\Models;

use App\Models\Scopes\MerchantScope;
use Illuminate\Database\Eloquent\Model;

class WaMessage extends Model
{
    /** Status order: a later webhook never moves a message backwards (read → delivered). */
    public const STATUS_RANK = ['queued' => 0, 'sent' => 1, 'delivered' => 2, 'read' => 3];

    protected static function booted(): void
    {
        static::addGlobalScope(new MerchantScope());
    }

    protected $fillable = [
        'merchant_id', 'wa_account_id', 'wa_conversation_id', 'order_id', 'wa_intake_id', 'direction', 'event', 'type',
        'template_name', 'wa_id', 'body', 'payload', 'wamid', 'status', 'error_code', 'error_message',
        'attempts', 'dedupe_key', 'sent_at', 'delivered_at', 'read_at', 'failed_at',
        'attention_reason', 'resolved_at', 'resolved_by', 'alert_message_id',
        'user_id', 'media_path', 'media_mime', 'media_size', 'media_status',
    ];

    protected $hidden = ['payload'];

    protected $casts = [
        'payload'      => 'array',
        'attempts'     => 'integer',
        'sent_at'      => 'datetime',
        'delivered_at' => 'datetime',
        'read_at'      => 'datetime',
        'failed_at'    => 'datetime',
        'resolved_at'  => 'datetime',
    ];

    /** A customer message the chat-order bot could not answer: it waits for an admin (see UnknownMessageReminders) */
    public const BOT_UNKNOWN = 'bot_unknown';

    /** Message types that carry a file the admin can open */
    public const MEDIA_TYPES = ['image', 'document', 'sticker', 'video'];

    /**
     * Events that say nothing to answer: a deleted message, a reaction, an edit, a type WhatsApp
     * does not support. Shown in the chat, never read by the bot nor counted as a question.
     */
    public const NON_CONTENT_TYPES = ['revoke', 'reaction', 'edit', 'unsupported', 'unknown', 'system', 'request_welcome', 'ephemeral', 'errors'];

    public function isContent(): bool
    {
        return !in_array((string) $this->type, self::NON_CONTENT_TYPES, true);
    }

    /** The wamid of the message a revoke deleted */
    public function revokedWamid(): ?string
    {
        return $this->type === 'revoke' ? (($this->payload ?? [])['revoke']['original_message_id'] ?? null) : null;
    }

    /**
     * What the message says for a person reading the chat: the tapped button's text instead of
     * "[interactive]", a caption or "Foto" for a photo, the shared place for a location.
     */
    public function displayText(): string
    {
        $p = $this->payload ?? [];
        $type = (string) $this->type;
        return match (true) {
            $type === 'interactive' && $this->direction === 'inbound' => (string) ($p['interactive']['button_reply']['title']
                ?? $p['interactive']['list_reply']['title'] ?? 'Tombol'),
            $type === 'button' && $this->direction === 'inbound' => (string) ($p['button']['text'] ?? $this->body),
            $type === 'location' && $this->direction === 'inbound' => '📍 Lokasi dibagikan' . (($p['location']['name'] ?? $p['location']['address'] ?? null)
                ? ': ' . ($p['location']['name'] ?? $p['location']['address']) : ''),
            $type === 'image' && $this->direction === 'inbound' => trim((string) ($p['image']['caption'] ?? '')) ?: '📷 Foto',
            $type === 'document' && $this->direction === 'inbound' => '📄 ' . ($p['document']['filename'] ?? 'Dokumen'),
            in_array($type, ['audio', 'voice'], true) => '🎤 Pesan suara',
            $type === 'sticker' => 'Stiker',
            $type === 'reaction' => (string) ($p['reaction']['emoji'] ?? 'Reaksi'),
            $type === 'revoke' => 'Pesan dihapus pelanggan',
            $type === 'edit' => 'Pesan diedit pelanggan',
            in_array($type, ['unsupported', 'unknown'], true) => 'Jenis pesan tidak didukung',
            default => (string) $this->body,
        };
    }

    public function order()
    {
        return $this->belongsTo(DeliveryOrder::class, 'order_id');
    }

    public function conversation()
    {
        return $this->belongsTo(WaConversation::class, 'wa_conversation_id');
    }
}
