<?php

namespace App\Models\Bot;

use Illuminate\Database\Eloquent\Model;

/** A knowledge-base entry of one merchant (versions share entry_key; only active ones reach a bot) */
class BotKbEntry extends Model
{
    protected $table = 'bot_kb_entries';

    protected $guarded = ['id'];

    protected $casts = ['questions' => 'array', 'price_warning' => 'boolean', 'approved_at' => 'datetime'];
}
