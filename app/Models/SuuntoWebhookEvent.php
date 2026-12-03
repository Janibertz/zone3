<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Jeder Aufruf von Suunto, vor jeder Filterung — beantwortet „ruft Suunto überhaupt an?“. */
class SuuntoWebhookEvent extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['type', 'suunto_username', 'entity_id', 'outcome'];
}
