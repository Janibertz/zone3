<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Facades\Log;

/**
 * Die Adresse, an die Zone3 einen Web-Push schickt, kommt aus dem Browser.
 * Ohne Prüfung könnte ein angemeldeter Athlet jede Adresse eintragen, und der
 * Server riefe sie bei jeder Mitteilung auf — auch interne (SSRF).
 *
 * Erlaubt ist nur https zu den Push-Diensten der Browser. Ein unbekannter
 * Dienst wird abgelehnt und geloggt; dann gehört er hier in die Liste.
 */
class PushEndpoint implements ValidationRule
{
    /** Hosts der Push-Dienste: exakt oder als Endung (mit führendem Punkt). */
    public const HOSTS = [
        'fcm.googleapis.com',            // Chrome, Edge (Android), Samsung, Opera, Brave
        'android.googleapis.com',        // alte Chrome-Abos
        '.push.services.mozilla.com',    // Firefox
        '.push.apple.com',               // Safari, iOS-Homescreen
        '.notify.windows.com',           // Edge (Windows)
    ];

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || ! self::allows($value)) {
            Log::warning('Push-Anmeldung abgelehnt: unbekannter Push-Dienst', [
                'host' => is_string($value) ? parse_url($value, PHP_URL_HOST) : null,
            ]);

            $fail('Dieser Browser benutzt einen Push-Dienst, den Zone3 nicht kennt.');
        }
    }

    public static function allows(string $url): bool
    {
        if (strlen($url) > 512) {
            return false;
        }

        $parts = parse_url($url);

        if (! $parts || ($parts['scheme'] ?? null) !== 'https' || empty($parts['host'])) {
            return false;
        }

        // Kein Zugang mit Benutzer oder eigenem Port: beides braucht kein Push-Dienst.
        if (isset($parts['user']) || isset($parts['pass']) || (isset($parts['port']) && $parts['port'] !== 443)) {
            return false;
        }

        $host = strtolower($parts['host']);

        foreach (self::HOSTS as $allowed) {
            if ($allowed[0] === '.' ? str_ends_with($host, $allowed) : $host === $allowed) {
                return true;
            }
        }

        return false;
    }
}
