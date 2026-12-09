<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Ein Treffpunkt (Freunde, Paket B): Ort plus Zeit plus Einheit. Regeln in
 * {@see \App\Services\Friends\Meetups}.
 */
class Meetup extends Model
{
    public const TITLE_MAX = 120;
    public const PLACE_MAX = 80;

    /** So viele Freunde lassen sich zu einem Treffpunkt einladen. */
    public const MAX_INVITED = 30;

    /** So viele Gäste ohne Konto nimmt ein offener Lauf an. */
    public const MAX_GUESTS = 60;
    public const GUEST_NAME_MAX = 30;

    protected $fillable = [
        'host_id', 'training_session_id', 'title', 'type', 'sport_type', 'workout_variant', 'duration_min',
        'starts_at', 'place_name', 'lat', 'lng', 'is_open', 'open_token', 'cancelled_at', 'reminded_at',
        'reported_at', 'reported_by',
    ];

    protected $casts = [
        'starts_at'    => 'datetime',
        'cancelled_at' => 'datetime',
        'reminded_at'  => 'datetime',
        'reported_at'  => 'datetime',
        'is_open'      => 'boolean',
        'lat'          => 'float',
        'lng'          => 'float',
        'duration_min' => 'integer',
    ];

    protected $hidden = ['open_token'];

    public function host()         { return $this->belongsTo(User::class, 'host_id'); }
    public function session()      { return $this->belongsTo(TrainingSession::class, 'training_session_id'); }
    public function participants() { return $this->hasMany(MeetupParticipant::class); }
    public function guests()       { return $this->hasMany(MeetupGuest::class); }

    public function isCancelled(): bool
    {
        return $this->cancelled_at !== null;
    }

    /** Vorbei ist ein Treffpunkt drei Stunden nach dem Start. */
    public function isOver(): bool
    {
        return $this->starts_at->copy()->addHours(3)->isPast();
    }
}
