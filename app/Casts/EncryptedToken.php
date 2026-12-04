<?php

namespace App\Casts;

use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Crypt;

/**
 * Ein Zugangstoken, das verschlüsselt in der Datenbank steht.
 *
 * Anders als Laravels `encrypted` verträgt dieser Cast zwei Dinge:
 *
 *  · **einen leeren Wert** — die Spalten sind NOT NULL, und wer einen Dump
 *    lokal einspielt, leert die Tokens mit `''` (siehe CLAUDE.md). Ein leerer
 *    Text lässt sich nicht entschlüsseln; er bleibt leer.
 *  · **einen alten Klartext** — bis 04.12.2026 standen die Strava-Tokens
 *    unverschlüsselt da. Die Migration verschlüsselt den Bestand; eine Zeile,
 *    die sie nicht erreicht hat, wird trotzdem gelesen und beim nächsten
 *    Speichern verschlüsselt.
 */
class EncryptedToken implements CastsAttributes
{
    public function get(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        if ($value === null || $value === '') {
            return $value;
        }

        try {
            return Crypt::decryptString($value);
        } catch (DecryptException) {
            return $value;
        }
    }

    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        if ($value === null || $value === '') {
            return $value;
        }

        return Crypt::encryptString((string) $value);
    }
}
