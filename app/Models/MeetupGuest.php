<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Wer ohne Konto bei einem offenen Lauf zugesagt hat: nur ein Vorname. */
class MeetupGuest extends Model
{
    protected $fillable = ['meetup_id', 'name', 'key'];

    protected $hidden = ['key'];

    public function meetup() { return $this->belongsTo(Meetup::class); }
}
