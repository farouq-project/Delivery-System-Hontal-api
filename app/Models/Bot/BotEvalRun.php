<?php

namespace App\Models\Bot;

use Illuminate\Database\Eloquent\Model;

/** An offline run of the bot over a test set */
class BotEvalRun extends Model
{
    protected $table = 'bot_eval_runs';

    protected $guarded = ['id'];

    protected $casts = ['kb_snapshot' => 'array', 'include_drafts' => 'boolean', 'cost_usd' => 'float'];
}
