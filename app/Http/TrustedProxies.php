<?php

namespace App\Http;

/**
 * Wem die App die Angabe X-Forwarded-For glaubt (22.12.2026).
 *
 * Vor zone3.run stehen zwei Proxys: Cloudflare, dann der Proxy von Coolify
 * im Docker-Netz. Mit `trustProxies('*')` vertraute Laravel nur dem letzten
 * (REMOTE_ADDR) und hielt deshalb die Adresse von Cloudflare für den
 * Besucher: Rate Limits zählten je Cloudflare-Knoten statt je Mensch, und
 * die Logs zeigten Cloudflare-Adressen.
 *
 * Vertraut wird jetzt dem privaten Netz (Coolify) und den Bereichen von
 * Cloudflare. Wer den Server direkt über seine IP anspricht, kommt mit
 * seiner echten Adresse an, auch wenn er selbst einen Header mitschickt:
 * gezählt wird von rechts bis zur ersten Adresse, der niemand vertraut.
 *
 * Quelle: https://www.cloudflare.com/ips-v4 und /ips-v6 (Stand 22.12.2026).
 * Ändert Cloudflare die Liste, kommen Besucher aus dem neuen Bereich mit
 * einer Cloudflare-Adresse an (wie vorher) — nichts bricht, es wird nur
 * ungenauer.
 */
class TrustedProxies
{
    public const PRIVATE = [
        '127.0.0.1/8',
        '10.0.0.0/8',
        '172.16.0.0/12',
        '192.168.0.0/16',
        '::1/128',
        'fc00::/7',
    ];

    public const CLOUDFLARE = [
        '173.245.48.0/20',
        '103.21.244.0/22',
        '103.22.200.0/22',
        '103.31.4.0/22',
        '141.101.64.0/18',
        '108.162.192.0/18',
        '190.93.240.0/20',
        '188.114.96.0/20',
        '197.234.240.0/22',
        '198.41.128.0/17',
        '162.158.0.0/15',
        '104.16.0.0/13',
        '104.24.0.0/14',
        '172.64.0.0/13',
        '131.0.72.0/22',
        '2400:cb00::/32',
        '2606:4700::/32',
        '2803:f800::/32',
        '2405:b500::/32',
        '2405:8100::/32',
        '2a06:98c0::/29',
        '2c0f:f248::/32',
    ];

    public static function all(): array
    {
        return [...self::PRIVATE, ...self::CLOUDFLARE];
    }
}
