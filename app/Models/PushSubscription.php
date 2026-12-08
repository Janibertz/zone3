<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Ein Gerät, das Push bekommt. `kind = web`: Browser bzw. Homescreen-App
 * (VAPID, Schlüssel in public_key/auth_token). `kind = apns`: die iOS-App,
 * `endpoint` ist dann das Gerätetoken von Apple. `kind = fcm`: die
 * Android-App, `endpoint` ist das Registrierungstoken von Firebase.
 */
class PushSubscription extends Model
{
    public const KIND_WEB  = 'web';
    public const KIND_APNS = 'apns';
    public const KIND_FCM  = 'fcm';

    /** Die Apps (nicht Browser): eigener Versand statt Web-Push. */
    public const APP_KINDS = [self::KIND_APNS, self::KIND_FCM];

    protected $fillable = [
        'user_id',
        'kind',
        'endpoint',
        'public_key',
        'auth_token',
        'user_agent',
    ];

    protected $attributes = [
        'kind' => self::KIND_WEB,
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
