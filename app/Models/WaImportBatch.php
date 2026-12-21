<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One upload of WhatsApp "Export chat" files for a merchant, kept apart from live chats */
class WaImportBatch extends Model
{
    protected $fillable = ['merchant_id', 'uploaded_by', 'purpose', 'files', 'chat_title', 'business_senders', 'date_order', 'counts', 'first_at', 'last_at'];

    protected $casts = ['files' => 'array', 'business_senders' => 'array', 'counts' => 'array', 'first_at' => 'datetime', 'last_at' => 'datetime'];

    public function messages()
    {
        return $this->hasMany(WaImportedMessage::class, 'batch_id');
    }
}
