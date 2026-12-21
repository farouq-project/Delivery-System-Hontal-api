<?php

namespace App\Models\Bot;

use Illuminate\Database\Eloquent\Model;

/** A reply the bot drafted in shadow mode — never sent — next to the admin's real reply */
class BotShadowDraft extends Model
{
    protected $table = 'bot_shadow_drafts';

    protected $guarded = ['id'];

    protected $casts = ['handover' => 'boolean', 'similarity' => 'float', 'cost_usd' => 'float'];
}
