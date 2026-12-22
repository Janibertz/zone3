<?php

namespace App\Services\Auth;

/**
 * Einmalcodes nach RFC 6238 (TOTP, SHA-1, 6 Ziffern, 30 Sekunden) — dasselbe
 * Verfahren wie Apple Passwörter, 1Password und Google Authenticator.
 *
 * Bewusst ohne Paket: die Rechnung ist eine HMAC-Zeile, und ein Paket mehr
 * wäre ein Paket mehr, das veraltet (siehe Sicherheitsprüfung 21.12.2026).
 */
class Totp
{
    public const DIGITS = 6;
    public const PERIOD = 30;

    /** Ein Schritt vor und zurück: Uhren gehen nie genau gleich. */
    public const WINDOW = 1;

    private const ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    /** 160 Bit, Base32 — so lesen es alle Authenticator-Apps. */
    public static function secret(): string
    {
        return self::base32(random_bytes(20));
    }

    /** Der Code für einen Zeitschritt. */
    public static function code(string $secret, int $step): string
    {
        $hash   = hash_hmac('sha1', pack('J', $step), self::unbase32($secret), true);
        $offset = ord($hash[19]) & 0x0F;
        $value  = ((ord($hash[$offset]) & 0x7F) << 24)
                | (ord($hash[$offset + 1]) << 16)
                | (ord($hash[$offset + 2]) << 8)
                | ord($hash[$offset + 3]);

        return str_pad((string) ($value % 10 ** self::DIGITS), self::DIGITS, '0', STR_PAD_LEFT);
    }

    public static function step(?int $time = null): int
    {
        return intdiv($time ?? now()->getTimestamp(), self::PERIOD);
    }

    /**
     * Prüft einen Code und gibt den Zeitschritt zurück, zu dem er passt.
     *
     * Ein Schritt, der nicht nach `$lastStep` liegt, zählt nicht: ein Code
     * lässt sich so nur einmal benutzen, auch wenn ihn jemand mitliest.
     */
    public static function verify(string $secret, string $code, ?int $lastStep = null, ?int $time = null): ?int
    {
        $code = preg_replace('/\D/', '', $code) ?? '';
        if (strlen($code) !== self::DIGITS) {
            return null;
        }

        $now = self::step($time);
        for ($step = $now - self::WINDOW; $step <= $now + self::WINDOW; $step++) {
            if ($lastStep !== null && $step <= $lastStep) {
                continue;
            }
            if (hash_equals(self::code($secret, $step), $code)) {
                return $step;
            }
        }

        return null;
    }

    /** otpauth-Adresse für den QR-Code. */
    public static function uri(string $secret, string $account, string $issuer = 'Zone3 Admin'): string
    {
        return 'otpauth://totp/'.rawurlencode($issuer.':'.$account)
            .'?secret='.$secret
            .'&issuer='.rawurlencode($issuer)
            .'&algorithm=SHA1&digits='.self::DIGITS.'&period='.self::PERIOD;
    }

    public static function base32(string $bytes): string
    {
        $bits = '';
        foreach (str_split($bytes) as $byte) {
            $bits .= str_pad(decbin(ord($byte)), 8, '0', STR_PAD_LEFT);
        }
        $out = '';
        foreach (str_split($bits, 5) as $chunk) {
            $out .= self::ALPHABET[bindec(str_pad($chunk, 5, '0'))];
        }

        return $out;
    }

    public static function unbase32(string $text): string
    {
        $text = strtoupper(preg_replace('/[\s=]/', '', $text) ?? '');
        $bits = '';
        foreach (str_split($text) as $char) {
            $pos = strpos(self::ALPHABET, $char);
            if ($pos === false) {
                continue;
            }
            $bits .= str_pad(decbin($pos), 5, '0', STR_PAD_LEFT);
        }
        $out = '';
        foreach (str_split($bits, 8) as $byte) {
            if (strlen($byte) === 8) {
                $out .= chr(bindec($byte));
            }
        }

        return $out;
    }
}
