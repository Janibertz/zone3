<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Eine geteilte Einheit (Jan, 14.12.2026). Regeln in
 * {@see \App\Services\Friends\SessionShares}.
 */
class SessionShare extends Model
{
    public const PLAN    = 'plan';
    public const DONE    = 'done';
    public const WORKOUT = 'workout';

    protected $fillable = [
        'user_id', 'training_session_id', 'workout_id', 'kind', 'token', 'snapshot',
        'show_paces', 'challenge', 'public', 'join_offered', 'meet_time', 'meet_place',
    ];

    protected $casts = [
        'snapshot'   => 'array',
        'show_paces' => 'boolean',
        'challenge'  => 'boolean',
        'public'     => 'boolean',
        'join_offered' => 'boolean',
    ];

    /** Uhrzeit und Treffpunkt, wenn Mitlaufen angeboten ist. */
    public function meet(): ?array
    {
        if (! $this->join_offered) {
            return null;
        }

        return ['time' => $this->meet_time, 'place' => $this->meet_place];
    }

    public function user()    { return $this->belongsTo(User::class); }
    public function session() { return $this->belongsTo(TrainingSession::class, 'training_session_id'); }
    public function workout() { return $this->belongsTo(Workout::class); }
    public function targets() { return $this->hasMany(SessionShareTarget::class); }
    public function answers() { return $this->hasMany(SessionShareAnswer::class); }
}
