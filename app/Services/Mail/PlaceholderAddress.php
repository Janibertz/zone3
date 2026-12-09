<?php

namespace App\Services\Mail;

use Illuminate\Support\Str;

/**
 * Adressen, die erkennbar ausgedacht sind (seit 09.12.2026). Auf dem Login
 * kann jeder bei „Link per E-Mail“ irgendetwas eintippen; Zone3 schickte den
 * Link an test@gmail.com, Gmail lehnte später ab, und der Rückläufer landete
 * bei Jan. Solche Adressen bekommen keinen Link, sondern einen Hinweis.
 *
 * Bewusst nur das Offensichtliche: eine erfundene, aber plausible Adresse
 * (lena.mueller83@gmail.com) erkennt keine Regel, und eine echte darf nie
 * hängen bleiben.
 */
class PlaceholderAddress
{
    /** Domains ohne echtes Postfach oder reine Beispiel-Domains. */
    public const DOMAINS = [
        'example.com', 'example.org', 'example.net', 'example.de',
        'test.com', 'test.de', 'test.org', 'test.net',
        'domain.com', 'domain.de', 'beispiel.de', 'muster.de', 'mustermann.de',
        'localhost',
    ];

    /** Endungen, die nach RFC 2606 nie zugestellt werden. */
    public const TLDS = ['test', 'example', 'invalid', 'localhost', 'local'];

    /** Vorderer Teil, der auf keiner Domain ein echtes Postfach meint. */
    private const LOCAL_PATTERN = '/^(test|tester|testing|testuser|testaccount|asdf|asd|qwe|qwer|qwert|qwertz|qwerty|abc|abcd|foo|bar|foobar|dummy|fake|max\.?mustermann|mustermann|erika\.?mustermann|xxx|aaa|123)\d*$/';

    public static function is(string $address): bool
    {
        $address = Str::lower(trim($address));
        if (! str_contains($address, '@')) {
            return false;
        }

        $local  = Str::beforeLast($address, '@');
        $domain = Str::afterLast($address, '@');

        return in_array($domain, self::DOMAINS, true)
            || in_array(Str::afterLast($domain, '.'), self::TLDS, true)
            || preg_match(self::LOCAL_PATTERN, $local) === 1;
    }
}
