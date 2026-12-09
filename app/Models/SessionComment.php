<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Ein kurzer Kommentar eines Freundes unter einer erledigten Einheit. */
class SessionComment extends Model
{
    public const MAX = 280;

    protected $fillable = ['training_session_id', 'user_id', 'body', 'reported_at', 'reported_by'];

    protected $casts = ['reported_at' => 'datetime'];

    public function user()    { return $this->belongsTo(User::class); }
    public function session() { return $this->belongsTo(TrainingSession::class, 'training_session_id'); }
}
