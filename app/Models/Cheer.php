<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Anfeuern für einen Tag. Hängt am Datum, nicht an der Einheit: eine
 * Neuberechnung legt Einheiten neu an, und die Zusage soll bleiben.
 */
class Cheer extends Model
{
    public const MAX = 140;

    protected $fillable = ['from_user_id', 'to_user_id', 'for_date', 'session_title', 'message', 'delivered_at'];

    protected $casts = ['for_date' => 'date', 'delivered_at' => 'datetime'];

    public function from() { return $this->belongsTo(User::class, 'from_user_id'); }
    public function to()   { return $this->belongsTo(User::class, 'to_user_id'); }
}
