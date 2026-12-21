<?php

namespace App\Models\Bot;

use Illuminate\Database\Eloquent\Model;

/** A pattern analysis of one merchant's chats */
class BotAnalysisRun extends Model
{
    protected $table = 'bot_analysis_runs';

    protected $guarded = ['id'];

    protected $casts = ['report' => 'array', 'cost_usd' => 'float'];
}
