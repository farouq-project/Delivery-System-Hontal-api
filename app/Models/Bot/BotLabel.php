<?php

namespace App\Models\Bot;

use Illuminate\Database\Eloquent\Model;

/** An exchange from a merchant's chats (customer message and the business's next reply), anonymized, with its intent */
class BotLabel extends Model
{
    protected $table = 'bot_labels';

    protected $guarded = ['id'];

    protected $casts = ['led_to_order' => 'boolean', 'held_out' => 'boolean', 'confidence' => 'float', 'sent_at' => 'datetime'];
}
