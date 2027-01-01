<?php

namespace App\Services\Mail;

use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\Mime\Address;

/**
 * Adressen ohne Postfach bekommen keine Mail (seit 02.12.2026). Das
 * Demo-Konto für Apples Prüfung (demo@zone3.run) hat keins: wer auf dem Login
 * „Link per E-Mail" mit dieser Adresse wählte, löste bei mailbox.org ein
 * 550 aus, und die Rückläufer landeten bei Jan. Zentral am Versand statt an
 * jeder Mail, damit auch künftige Mails (Monatsrückblick, Newsletter,
 * Passwort vergessen …) abgedeckt sind. Der Prüfer meldet sich mit Passwort an.
 */
class SuppressedRecipients
{
    /** Adressen aus `demo:create`, `dev:create` und `testdev:create`. */
    public const ADDRESSES = [
        'demo@zone3.run',
        \App\Console\Commands\CreateDevUser::EMAIL,
        \App\Console\Commands\CreateTestDevUser::EMAIL,
    ];

    /** Ganze Domains ohne Postfach (.test ist reserviert). */
    public const DOMAINS = ['zone3.test'];

    public static function blocks(string $address): bool
    {
        $address = Str::lower(trim($address));

        return in_array($address, self::ADDRESSES, true)
            || in_array(Str::after($address, '@'), self::DOMAINS, true);
    }

    /**
     * Streicht gesperrte Empfänger; bleibt keiner übrig, fällt die Mail aus
     * (false hält den Versand an).
     */
    public function handle(MessageSending $event): ?bool
    {
        $message = $event->message;
        $dropped = [];

        foreach (['to' => 'getTo', 'cc' => 'getCc', 'bcc' => 'getBcc'] as $set => $get) {
            $all  = $message->{$get}();
            $keep = array_filter($all, fn (Address $a) => ! self::blocks($a->getAddress()));
            if (count($keep) === count($all)) {
                continue;
            }
            foreach (array_diff_key($all, $keep) as $a) {
                $dropped[] = $a->getAddress();
            }
            $message->{$set}(...array_values($keep));
        }

        if ($dropped === []) {
            return null;
        }

        $left = $message->getTo() || $message->getCc() || $message->getBcc();
        Log::info('Mail an Adresse ohne Postfach unterdrückt', [
            'to'      => $dropped,
            'subject' => $message->getSubject(),
            'sent'    => $left,
        ]);

        return $left ? null : false;
    }
}
