<?php

namespace App\Models\Bot;

use Illuminate\Database\Eloquent\Model;

/** The bot's answer to one test message, and how a Hontal admin rated it */
class BotEvalResult extends Model
{
    protected $table = 'bot_eval_results';

    protected $guarded = ['id'];

    protected $casts = ['handover' => 'boolean', 'rated_at' => 'datetime'];
}
