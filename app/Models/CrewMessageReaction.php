<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Eine Reaktion auf eine Zeile im Crew-Chat. Dieselben fünf wie in der Timeline. */
class CrewMessageReaction extends Model
{
    protected $fillable = ['crew_message_id', 'user_id', 'kind'];

    public function message() { return $this->belongsTo(CrewMessage::class, 'crew_message_id'); }
    public function user()    { return $this->belongsTo(User::class); }
}
