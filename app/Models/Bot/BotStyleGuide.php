<?php

namespace App\Models\Bot;

use Illuminate\Database\Eloquent\Model;

/** A merchant's style guide and handover rules (only the active version is used) */
class BotStyleGuide extends Model
{
    protected $table = 'bot_style_guides';

    protected $guarded = ['id'];

    protected $casts = ['content' => 'array', 'approved_at' => 'datetime'];
}
