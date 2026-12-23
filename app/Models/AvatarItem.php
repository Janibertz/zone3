<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Ein Teil, das ein Athlet für seinen Avatar gekauft oder verdient hat. */
class AvatarItem extends Model
{
    public const SOURCE_BUY  = 'buy';
    public const SOURCE_EARN = 'earn';

    protected $fillable = ['user_id', 'item', 'source', 'price_paid'];

    protected $casts = ['price_paid' => 'integer'];
}
