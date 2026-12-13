<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Wer zu einer Crew gehört, eingeladen ist oder angefragt hat. */
class CrewMember extends Model
{
    public const INVITED   = 'invited';
    public const REQUESTED = 'requested';
    public const ACTIVE    = 'active';

    protected $fillable = ['crew_id', 'user_id', 'status', 'invited_by', 'joined_at', 'chat_read_at', 'chat_notified_at', 'chat_muted'];

    protected $casts = ['joined_at' => 'datetime', 'chat_read_at' => 'datetime', 'chat_notified_at' => 'datetime', 'chat_muted' => 'boolean'];

    public function crew()    { return $this->belongsTo(Crew::class); }
    public function user()    { return $this->belongsTo(User::class); }
    public function inviter() { return $this->belongsTo(User::class, 'invited_by'); }
}
