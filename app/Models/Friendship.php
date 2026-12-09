<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Eine Richtung einer Freundschaft: `plan_level` sagt, was `user_id` dem
 * `friend_id` vom Plan zeigt. Jede Freundschaft hat zwei Zeilen
 * ({@see \App\Services\Friends\Friends::connect()}).
 */
class Friendship extends Model
{
    public const LEVELS = ['none', 'week', 'full'];

    protected $fillable = ['user_id', 'friend_id', 'plan_level'];

    public function user()   { return $this->belongsTo(User::class); }
    public function friend() { return $this->belongsTo(User::class, 'friend_id'); }
}
