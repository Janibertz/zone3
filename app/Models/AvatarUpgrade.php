<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Eine gekaufte Stufe eines Avatar-Teils (Punkte, Paket P3). */
class AvatarUpgrade extends Model
{
    protected $fillable = ['user_id', 'item', 'tier', 'price_paid'];

    protected $casts = ['tier' => 'integer', 'price_paid' => 'integer'];
}
