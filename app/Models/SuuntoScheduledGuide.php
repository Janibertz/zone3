<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Welche Einheit als welcher SuuntoPlus Guide in der Suunto-App steht. */
class SuuntoScheduledGuide extends Model
{
    protected $fillable = ['user_id', 'training_session_id', 'guide_id', 'planned_date', 'payload_hash'];

    protected function casts(): array
    {
        return ['planned_date' => 'date'];
    }
}
