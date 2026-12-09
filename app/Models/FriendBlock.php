<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class FriendBlock extends Model
{
    protected $fillable = ['user_id', 'blocked_id'];

    public function blocked() { return $this->belongsTo(User::class, 'blocked_id'); }
}
