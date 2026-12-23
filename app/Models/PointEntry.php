<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Eine Gutschrift im Punktebuch, siehe `App\Services\Points\Points`. */
class PointEntry extends Model
{
    protected $fillable = ['user_id', 'key', 'kind', 'points', 'occurred_on', 'training_session_id', 'meta', 'seen_at'];

    protected $casts = [
        'occurred_on' => 'date',
        'meta'        => 'array',
        'seen_at'     => 'datetime',
        'points'      => 'integer',
    ];

    public function user() { return $this->belongsTo(User::class); }
    public function session() { return $this->belongsTo(TrainingSession::class, 'training_session_id'); }
}
