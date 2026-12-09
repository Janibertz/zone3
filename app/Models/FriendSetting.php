<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Was ein Athlet seinen Freunden zeigt. Vorgaben: Jan, 09.12.2026. */
class FriendSetting extends Model
{
    protected $fillable = ['user_id', 'share_sessions', 'show_numbers', 'in_leaderboard', 'plan_default', 'seen_at'];

    protected $attributes = [
        'share_sessions' => true,
        'show_numbers'   => true,
        'in_leaderboard' => true,
        'plan_default'   => 'none',
    ];

    protected $casts = [
        'share_sessions' => 'boolean',
        'show_numbers'   => 'boolean',
        'in_leaderboard' => 'boolean',
        'seen_at'        => 'datetime',
    ];

    public function user() { return $this->belongsTo(User::class); }
}
