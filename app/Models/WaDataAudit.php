<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Who exported, imported, analysed or deleted which merchant's chats, and how */
class WaDataAudit extends Model
{
    public $timestamps = false;

    protected $fillable = ['merchant_id', 'user_id', 'actor_role', 'action', 'purpose', 'details', 'ip', 'created_at'];

    protected $casts = ['details' => 'array', 'created_at' => 'datetime'];

    public static function record(?int $merchantId, ?User $user, string $action, ?string $purpose = null, array $details = []): self
    {
        return static::create([
            'merchant_id' => $merchantId, 'user_id' => $user?->id, 'actor_role' => $user?->role, 'action' => $action,
            'purpose' => $purpose, 'details' => $details, 'ip' => request()?->ip(), 'created_at' => now(),
        ]);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
