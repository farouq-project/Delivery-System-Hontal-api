<?php

namespace App\Models\Bot;

use Illuminate\Database\Eloquent\Model;

/** A held-out test set of a merchant's customer messages */
class BotEvalSet extends Model
{
    protected $table = 'bot_eval_sets';

    protected $guarded = ['id'];

    protected $casts = [];
}
