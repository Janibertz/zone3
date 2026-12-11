<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Das Wochenziel einer Crew und, nach dem Sonntag, ihr Ergebnis. */
class CrewWeek extends Model
{
    protected $fillable = ['crew_id', 'week_start', 'suggested_pct', 'target_pct', 'done', 'total', 'pct', 'reached', 'complete_ids', 'closed_at'];

    protected $casts = [
        'week_start'   => 'date',
        'reached'      => 'boolean',
        'complete_ids' => 'array',
        'closed_at'    => 'datetime',
    ];

    public function crew() { return $this->belongsTo(Crew::class); }
}
