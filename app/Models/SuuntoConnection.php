<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;

/**
 * Die Suunto-Verbindung eines Athleten (OAuth2, Access-Token 24 h, Refresh-Token).
 *
 * Tokens verschlüsselt und versteckt. Ohne Einwilligung gibt es keine
 * Verbindung (`ai_consent_at`, beim Verbinden gesetzt). `suunto_username`
 * ist der Benutzername aus dem Token; der Webhook nennt nur ihn.
 */
#[Hidden(['access_token', 'refresh_token'])]
class SuuntoConnection extends Model
{
    protected $fillable = [
        'user_id', 'suunto_username', 'access_token', 'refresh_token', 'expires_at', 'scopes',
        'ai_consent_at', 'device_name', 'activities_synced_at', 'health_synced_at', 'guides_synced_at',
        'last_error', 'last_error_at',
    ];

    protected function casts(): array
    {
        return [
            'access_token'         => 'encrypted',
            'refresh_token'        => 'encrypted',
            'expires_at'           => 'datetime',
            'ai_consent_at'        => 'datetime',
            'activities_synced_at' => 'datetime',
            'health_synced_at'     => 'datetime',
            'guides_synced_at'     => 'datetime',
            'last_error_at'        => 'datetime',
        ];
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function readsData(): bool
    {
        return $this->ai_consent_at !== null;
    }

    /** Was das Profil anzeigt — ohne Tokens. */
    public function summary(): array
    {
        return [
            'connected_at' => $this->created_at?->toIso8601String(),
            'synced_at'    => ($this->activities_synced_at ?? $this->health_synced_at)?->toIso8601String(),
            'device'       => $this->device_name,
            'error'        => $this->last_error,
        ];
    }
}
