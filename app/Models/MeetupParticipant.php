<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Wer zu einem Treffpunkt eingeladen ist und was er geantwortet hat. */
class MeetupParticipant extends Model
{
    public const ANSWERS = ['yes', 'maybe', 'no'];

    protected $fillable = ['meetup_id', 'user_id', 'role', 'answer', 'invited', 'arrived_at', 'joined_session_id', 'joined_as', 'before'];

    protected $casts = [
        'invited'    => 'boolean',
        'arrived_at' => 'datetime',
        'before'     => 'array',
    ];

    public function meetup()  { return $this->belongsTo(Meetup::class); }
    public function user()    { return $this->belongsTo(User::class); }
    public function joined()  { return $this->belongsTo(TrainingSession::class, 'joined_session_id'); }

    public function isHost(): bool
    {
        return $this->role === 'host';
    }
}
