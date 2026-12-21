<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A message from an imported WhatsApp chat export */
class WaImportedMessage extends Model
{
    public $timestamps = false;

    protected $fillable = ['batch_id', 'merchant_id', 'thread', 'position', 'sent_at', 'sender_role', 'sender_name', 'type', 'body', 'media_name', 'created_at'];

    protected $casts = ['sent_at' => 'datetime', 'created_at' => 'datetime'];
}
