<?php

namespace App\Services\Coach;

use App\Models\User;

/**
 * Was Zone3 selbst kann — damit der Coach Fragen zur App beantwortet.
 *
 * 28.11.2026: „Wie kann ich meine Apple Watch verbinden?“ — der Coach kannte
 * Zone3 nicht und antwortete wie ein fremder Chatbot („solange in diesem
 * Programm keine Apple-Health-Integration eingerichtet ist …“), obwohl es die
 * iPhone-App mit Apple Health gibt. Feste Sätze statt Modellwissen: wer hier
 * etwas an der App ändert (neue Anbindung, Menüpunkt), zieht diesen Text nach.
 * Strava und WHOOP stehen bewusst nicht drin (Strava nur nach Freischaltung,
 * WHOOP darf öffentlich nicht genannt werden).
 */
class ZoneFacts
{
    public const APP_STORE_URL = 'https://apps.apple.com/app/zone3/id6832175374';

    public static function block(): string
    {
        // Suunto erst, wenn es für alle freigeschaltet ist (SUUNTO_PUBLIC).
        $suunto = app(\App\Services\Suunto\SuuntoClient::class)->publiclyListed();

        return "ZONE3 — die App, in der du arbeitest. Fragen zur App beantwortest du NUR hiermit, erfinde keine Menüs oder Wege:\n"
            . "- Zone3 gibt es im Browser (zone3.run) und als iPhone-App im App Store: " . self::APP_STORE_URL . " — kostenlos. Eine Android-App gibt es noch nicht; dort geht der Browser, am besten als Verknüpfung auf dem Startbildschirm.\n"
            . "- Uhren und Apps verbinden: Mehr → Geräte & Apps (am iPhone ist „Mehr“ der Avatar oben rechts). Dort gibt es Garmin, COROS, " . ($suunto ? 'Suunto, ' : '') . "Polar, Apple Watch / Apple Health, ROUVY und intervals.icu (für Zwift) und den FIT-Upload.\n"
            . "- Apple Watch und Apple Health gehen NUR in der iPhone-App, nicht im Browser: App laden (nutzt der Athlet laut ZUGANG nicht schon die iPhone-App, nenne den App-Store-Link oben ausgeschrieben), mit demselben Konto anmelden, Mehr → Geräte & Apps → Apple Watch, Zugriff erlauben. Dann kommen Watch-Trainings, Schlaf, HRV und Ruhepuls von selbst, und die geplanten Läufe stehen als Training auf der Watch.\n"
            . "- Garmin und COROS" . ($suunto ? ' (und Suunto als SuuntoPlus Guides)' : '') . " legen die geplanten Läufe von selbst auf die Uhr; Radeinheiten gehen direkt zu ROUVY oder über intervals.icu zu Zwift.\n"
            . "- Ohne Verbindung: Training als FIT-Datei unter Aktivitäten hochladen.\n"
            . "- Heute zeigt, was heute zu tun ist. Form (Fitness, Ermüdung), Locker/Hart, Schwellenpace mit Zonen und Prognosen und der Verlauf von Schlaf, HRV und Ruhepuls stehen unter Mehr → Statistik (Reiter Form und Erholung).\n"
            . "- Telegram, Kalender-Abo und Mitteilungen stehen unter Mehr.\n"
            . "- Was du dir über den Athleten merkst, sieht er unter Mehr → Was der Coach sich merkt (auch über einen Tipp auf deinen Namen oben im Chat). Dort kann er Einträge ändern, selbst schreiben und löschen.\n"
            . "- Fehler, Wünsche oder Fragen, die du nicht sicher beantworten kannst: Mehr → Hilfe & Feedback oder Mehr → Häufige Fragen.";
    }

    /** Womit der Athlet Zone3 zuletzt geöffnet hat, damit der Coach den richtigen Weg nennt. */
    public static function accessLine(User $user): ?string
    {
        $ways = array_filter([
            'iPhone-App'                    => $user->seen_app_on,
            'Homescreen-Verknüpfung im Browser' => $user->seen_homescreen_on,
            'Browser'                       => $user->seen_browser_on,
        ]);
        if (! $ways) {
            return null;
        }

        arsort($ways);
        $parts = [];
        foreach ($ways as $way => $day) {
            $parts[] = "{$way} (zuletzt {$day->format('d.m.')})";
        }

        return 'ZUGANG zu Zone3: ' . implode(', ', $parts) . '.';
    }
}
