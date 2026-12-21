<?php

namespace App\Models\Bot;

use Illuminate\Database\Eloquent\Model;

/** An anonymized example conversation the bot learns the merchant's way of answering from */
class BotExample extends Model
{
    protected $table = 'bot_examples';

    protected $guarded = ['id'];

    protected $casts = ['turns' => 'array', 'approved_at' => 'datetime'];
}
