<?php

namespace App\Services\Auth;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Zweiter Faktor für den Admin-Bereich (22.12.2026, Jan).
 *
 * Nur Admins, nur am Eingang zu /admin: die App bleibt für alle wie sie ist.
 * Nach einem gültigen Code gilt das Gerät `TRUST_DAYS` Tage — gemerkt in
 * einem verschlüsselten Cookie (Laravel verschlüsselt jedes Cookie), nicht in
 * der Session, die nach zwei Stunden endet. Das Cookie trägt einen
 * Fingerabdruck des Geheimnisses: wird der zweite Faktor zurückgesetzt, gilt
 * kein altes Gerät mehr.
 *
 * Abschaltbar nur für die Test-Suite (`auth.admin_mfa`, `ADMIN_MFA=false` in
 * phpunit.xml); ohne Eintrag ist er an.
 */
class AdminMfa
{
    public const COOKIE = 'zone3_admin_mfa';
    /** Seit 25.12.2026 30 Tage (Jan: zwölf Stunden fragten viel zu oft). */
    public const TRUST_DAYS = 30;
    public const RECOVERY_CODES = 8;

    /** Das Geheimnis, solange die Einrichtung noch nicht bestätigt ist. */
    public const PENDING_KEY = 'admin_mfa.pending_secret';
    public const INTENDED_KEY = 'admin_mfa.intended';
    public const NEW_CODES_KEY = 'admin_mfa.new_codes';

    public static function enabled(): bool
    {
        return (bool) config('auth.admin_mfa', true);
    }

    public static function isSetUp(User $user): bool
    {
        return $user->admin_mfa_confirmed_at !== null && filled($user->admin_mfa_secret);
    }

    /** Hat dieses Gerät in den letzten 30 Tagen einen Code eingegeben? */
    public static function trusted(Request $request, User $user): bool
    {
        if (! self::isSetUp($user)) {
            return false;
        }

        $raw = $request->cookie(self::COOKIE);
        $data = is_string($raw) ? json_decode($raw, true) : null;
        if (! is_array($data)) {
            return false;
        }

        return (int) ($data['u'] ?? 0) === $user->id
            && (int) ($data['until'] ?? 0) > now()->getTimestamp()
            && hash_equals(self::fingerprint($user), (string) ($data['f'] ?? ''));
    }

    /** Merkt das Gerät für 30 Tage. */
    public static function trust(User $user): void
    {
        $value = json_encode([
            'u'     => $user->id,
            'until' => now()->addDays(self::TRUST_DAYS)->getTimestamp(),
            'f'     => self::fingerprint($user),
        ]);

        Cookie::queue(Cookie::make(
            self::COOKIE, $value, self::TRUST_DAYS * 24 * 60,
            path: '/', secure: null, httpOnly: true, sameSite: 'lax',
        ));
    }

    /**
     * Prüft einen Code aus der Authenticator-App oder einen Notfall-Code.
     *
     * @return 'totp'|'recovery'|null
     */
    public static function check(User $user, string $input): ?string
    {
        if (! self::isSetUp($user)) {
            return null;
        }

        $step = Totp::verify($user->admin_mfa_secret, $input, $user->admin_mfa_last_step);
        if ($step !== null) {
            $user->forceFill(['admin_mfa_last_step' => $step])->save();

            return 'totp';
        }

        return self::useRecoveryCode($user, $input) ? 'recovery' : null;
    }

    /**
     * Schaltet den zweiten Faktor mit einem neuen Geheimnis scharf und gibt
     * die Notfall-Codes zurück — die einzige Gelegenheit, sie zu sehen.
     *
     * @return list<string>
     */
    public static function confirm(User $user, string $secret, int $step): array
    {
        $codes = self::freshCodes();

        $user->forceFill([
            'admin_mfa_secret'         => $secret,
            'admin_mfa_confirmed_at'   => now(),
            'admin_mfa_last_step'      => $step,
            'admin_mfa_recovery_codes' => array_map(fn ($c) => Hash::make(self::normalize($c)), $codes),
        ])->save();

        return $codes;
    }

    /** Für den Notfall (`admin:mfa-reset`): alles weg, beim nächsten Besuch neu einrichten. */
    public static function reset(User $user): void
    {
        $user->forceFill([
            'admin_mfa_secret'         => null,
            'admin_mfa_confirmed_at'   => null,
            'admin_mfa_last_step'      => null,
            'admin_mfa_recovery_codes' => null,
        ])->save();
    }

    public static function remainingRecoveryCodes(User $user): int
    {
        return count($user->admin_mfa_recovery_codes ?? []);
    }

    /** Für Log-Zeilen: wer, von wo — ohne Code. */
    public static function context(Request $request, User $user): array
    {
        return [
            'user_id' => $user->id,
            'ip'      => $request->ip(),
            'country' => $request->header('CF-IPCountry'),
            'agent'   => Str::limit((string) $request->userAgent(), 120),
        ];
    }

    public static function log(string $message, Request $request, User $user, array $extra = [], string $level = 'info'): void
    {
        Log::{$level}($message, self::context($request, $user) + $extra);
    }

    private static function useRecoveryCode(User $user, string $input): bool
    {
        $input = self::normalize($input);
        if (strlen($input) !== 10) {
            return false;
        }

        $hashes = $user->admin_mfa_recovery_codes ?? [];
        foreach ($hashes as $i => $hash) {
            if (Hash::check($input, $hash)) {
                unset($hashes[$i]);
                $user->forceFill(['admin_mfa_recovery_codes' => array_values($hashes)])->save();

                return true;
            }
        }

        return false;
    }

    /** @return list<string> */
    private static function freshCodes(): array
    {
        $alphabet = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';
        $codes = [];
        for ($i = 0; $i < self::RECOVERY_CODES; $i++) {
            $code = '';
            for ($j = 0; $j < 10; $j++) {
                $code .= $alphabet[random_int(0, strlen($alphabet) - 1)];
            }
            $codes[] = substr($code, 0, 5).'-'.substr($code, 5);
        }

        return $codes;
    }

    private static function normalize(string $code): string
    {
        return strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $code) ?? '');
    }

    private static function fingerprint(User $user): string
    {
        return substr(hash_hmac('sha256', $user->id.'|'.$user->admin_mfa_secret.'|'.$user->admin_mfa_confirmed_at, (string) config('app.key')), 0, 32);
    }
}
