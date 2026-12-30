<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Die geltende Schwellenpace eines Tages ({@see \App\Services\Run\ThresholdTrend::record()}):
 * eine Zeile je Konto und Tag, nur wenn sie sich geändert hat.
 */
class ThresholdSnapshot extends Model
{
    protected $fillable = ['user_id', 'date', 'pace_sec', 'source', 'label'];

    protected $casts = [
        'date'     => 'date',
        'pace_sec' => 'integer',
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
