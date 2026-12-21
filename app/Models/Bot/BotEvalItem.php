<?php

namespace App\Models\Bot;

use Illuminate\Database\Eloquent\Model;

/** One test message (anonymized) with the reply the business gave */
class BotEvalItem extends Model
{
    protected $table = 'bot_eval_items';

    protected $guarded = ['id'];

    protected $casts = [];
}
