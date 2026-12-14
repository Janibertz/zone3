<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Eine Zeile im Crew-Chat: eine Nachricht eines Mitglieds (`text`) oder eine
 * automatische Zeile von Zone3 (`system`). Regeln in
 * {@see \App\Services\Friends\CrewChat}.
 */
class CrewMessage extends Model
{
    public const TEXT   = 'text';
    public const SYSTEM = 'system';

    public const MAX = 280;

    protected $fillable = [
        'crew_id', 'kind', 'user_id', 'body', 'event', 'event_key', 'subject_id',
        'training_session_id', 'session_share_id', 'reported_at', 'reported_by',
    ];

    protected $casts = ['reported_at' => 'datetime'];

    public function crew()      { return $this->belongsTo(Crew::class); }
    public function user()      { return $this->belongsTo(User::class); }
    public function subject()   { return $this->belongsTo(User::class, 'subject_id'); }
    public function session()   { return $this->belongsTo(TrainingSession::class, 'training_session_id'); }
    public function reactions() { return $this->hasMany(CrewMessageReaction::class); }
    public function share()     { return $this->belongsTo(SessionShare::class, 'session_share_id'); }

    public function isText(): bool
    {
        return $this->kind === self::TEXT;
    }
}
