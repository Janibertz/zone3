<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Was ein Empfänger getan hat: „Ich komme“ und/oder übernommen. */
class SessionShareAnswer extends Model
{
    protected $fillable = ['session_share_id', 'user_id', 'joining_at', 'taken_session_id'];

    protected $casts = ['joining_at' => 'datetime'];

    public function share() { return $this->belongsTo(SessionShare::class, 'session_share_id'); }
    public function user()  { return $this->belongsTo(User::class); }
    public function taken() { return $this->belongsTo(TrainingSession::class, 'taken_session_id'); }
}
