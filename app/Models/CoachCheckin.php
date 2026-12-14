<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Ein Anlass, zu dem sich der Coach von selbst gemeldet hat (Stufe 5).
 * Je Konto, Art und Bezug genau eine Zeile.
 */
class CoachCheckin extends Model
{
    /** Drei Tage ohne Training, obwohl der Plan etwas vorsah. Bezug: letzter Trainingstag. */
    public const KIND_QUIET = 'quiet';

    /** Zwei Tage vor einem Rennen. Bezug: das Event. */
    public const KIND_RACE = 'race';

    /** Eine harte Einheit ist verpasst, Vorschlag zum Nachholen. Bezug: die verpasste Einheit. */
    public const KIND_MISSED_HARD = 'missed_hard';

    public const STATUS_PENDING = 'pending';
    public const STATUS_SENT    = 'sent';
    public const STATUS_FAILED  = 'failed';

    /** So oft wird ein Anlass versucht, wenn das Modell keinen Text liefert. */
    public const MAX_ATTEMPTS = 3;

    protected $fillable = ['user_id', 'kind', 'ref', 'status', 'attempts', 'coach_message_id', 'recommendation_id', 'sent_at'];

    protected $casts = [
        'sent_at'  => 'datetime',
        'attempts' => 'integer',
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
