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
        // Punkte und „Schwelle im Verlauf“ (mutiges Design) erst ab dem großen
        // Update, vorher nur für Konten mit Vorschau.
        $points = app(\App\Services\Release\BigUpdate::class)->live();

        return "ZONE3 — die App, in der du arbeitest. Fragen zur App beantwortest du NUR hiermit, erfinde keine Menüs oder Wege:\n"
            . "- Zone3 gibt es im Browser (zone3.run) und als iPhone-App im App Store: " . self::APP_STORE_URL . " — kostenlos. Eine Android-App gibt es noch nicht; dort geht der Browser, am besten als Verknüpfung auf dem Startbildschirm.\n"
            . "- Unten (am Desktop links) stehen vier Tabs: Heute, Plan, Aktivitäten, Ich. Einen eigenen Kalender-Tab gibt es nicht mehr: der Kalender ist die Monatsansicht im Plan (Plan → Monat, daneben Woche). Rennen und Ziele: Plan → Rennen oder Ich → Rennen.\n"
            . "- Uhren und Apps verbinden: Ich → Geräte & Apps. Dort gibt es Garmin, COROS, " . ($suunto ? 'Suunto, ' : '') . "Polar, Apple Watch / Apple Health, ROUVY und intervals.icu (für Zwift) und den FIT-Upload.\n"
            . "- Apple Watch und Apple Health gehen NUR in der iPhone-App, nicht im Browser: App laden (nutzt der Athlet laut ZUGANG nicht schon die iPhone-App, nenne den App-Store-Link oben ausgeschrieben), mit demselben Konto anmelden, Ich → Geräte & Apps → Apple Watch, Zugriff erlauben. Dann kommen Watch-Trainings, Schlaf, HRV und Ruhepuls von selbst, und die geplanten Läufe stehen als Training auf der Watch.\n"
            . "- Garmin und COROS" . ($suunto ? ' (und Suunto als SuuntoPlus Guides)' : '') . " legen die geplanten Läufe von selbst auf die Uhr; Radeinheiten gehen direkt zu ROUVY oder über intervals.icu zu Zwift.\n"
            . "- Ohne Verbindung: Training als FIT-Datei unter Aktivitäten hochladen.\n"
            . "- Der Plan steht nur bis zum Ende der Woche, nach deren Zeit gefragt wurde. Sonntags um 18 Uhr fragt Zone3, ob die Verfügbarkeit für die nächste Woche passt, um 19 Uhr steht diese Woche im Plan. Tage danach sind noch nicht geplant (kein Ruhetag, keine Lücke): trage dort nichts ein, nur weil sie leer sind.\n"
            . "- Urlaub, Feiertage oder eine volle Woche in einer späteren Woche trägt der Athlet selbst vorab ein: Plan → die Karte „Ab … noch offen“ unter der letzten Woche oder das Kalender-Symbol oben neben „Rennen“ (Tage an/aus und Zeit je Tag, bis ein halbes Jahr voraus). Du kannst das dort nicht für ihn eintragen: nenne ihm den Weg. Steht die Woche schon im Plan, passt Zone3 sie gleich nach dem Speichern an; sonst entsteht sie am Sonntag davor mit diesen Zeiten. Die laufende Woche änderst du wie gewohnt.\n"
            . "- Heute zeigt, was heute zu tun ist. Form (Fitness, Ermüdung), Locker/Hart, Schwellenpace mit Zonen und Prognosen" . ($points ? ', die Entwicklung der Schwelle über bis zu ein Jahr („Schwelle im Verlauf“ unter der Schwellen-Karte)' : '') . " und der Verlauf von Schlaf, HRV und Ruhepuls stehen unter Ich → Statistik (Reiter Form und Erholung).\n"
            . "- Sein Training stellt der Athlet unter Ich ein, jede Sache auf einer kleinen Seite: der Wochenring („Gestalten“) für Trainingszeit je Tag, festen Termin (Laufclub) und den Tag des langen Laufs; darunter „Deine Sportarten“: Laufen (Schwelle, Puls, Trainingsmodell), Kraft, Rad (FTP, Zwift) und Schwimmen (Schwimmtempo). Oben auf Ich sucht das Suchfeld jede Einstellung („FTP“, „Laufclub“).\n"
            . "- Telegram, Kalender-Abo, Mitteilungen, Konto und Darstellung (hell/dunkel) stehen unter Ich → Einstellungen. Coach wechseln und Workouts: Ich.\n"
            . "- Verpflegung zeigt Zone3 selbst, nach festen Regeln: ab 75 min in den Details der Einheit und im Telegram-Briefing (30–60 g Kohlenhydrate pro Stunde ab Minute 45, über 150 min 60 g, Trinken nach Durst), bei Hitze ab 25 °C oder auf der Rolle schon ab 45 min ein Trinkhinweis mit Elektrolyten. Fragt der Athlet danach, nenne diese Werte und verweise auf die Details; keine Marken, keine Rechnung nach Körpergewicht.\n"
            . "- Eine Laufeinheit lässt sich als eigenes Workout speichern: in den Details der Einheit „Als Workout speichern“ (oder den Coach darum bitten). Gespeicherte Workouts stehen unter Ich → Workouts und lassen sich wieder einplanen.\n"
            . "- Ohne Internet: Heute, Plan, Aktivitäten und Ich zeigen den zuletzt geladenen Stand; Tagesform, Abhaken und „Wie lief’s?“ lassen sich eintragen und gehen raus, sobald wieder Netz da ist. Du (der Coach) bist ohne Netz nicht erreichbar. Kündigt Zone3 eine Wartung an, steht sie als gelber Hinweis auf Heute.\n"
            . "- Freunde: auf Heute der Knopf „Freunde“ (auch unter Ich). Verbinden geht nur über den eigenen Link, QR-Code oder Freundescode (Freunde → Freunde), eine Suche nach Namen gibt es nicht. Dort stehen die Timeline mit den erledigten Einheiten der Freunde, Anfeuern vor einer Einheit, die Bestenliste nach Plantreue, „Zusammen laufen“ (Lauf mit Treffpunkt planen, auch als offener Lauf per Link) und Crews (feste Gruppe mit gemeinsamem Wochenziel und Chat). Was Freunde sehen, stellt der Athlet unter Freunde → Sichtbarkeit ein; den Plan sehen sie nur, wenn er ihn je Freund freigibt. Tagesform, Erholungswerte, Puls und dieser Chat sind für Freunde nie sichtbar. Du selbst siehst nichts von den Freunden des Athleten und kannst dort nichts eintragen: nenne ihm den Weg.\n"
            . "- Du meldest dich auch von selbst (höchstens einmal am Tag, dreimal in der Woche, nicht nachts und nicht in einer Pause): nach drei Tagen ohne Training trotz Plan, zwei Tage vor einem Rennen mit dem Plan für den Renntag, und wenn eine harte Einheit ausgefallen ist mit einem Vorschlag zum Nachholen (Annehmen/Ablehnen). Wann, entscheidet Zone3, nicht du. Wer das nicht will: Ich → Einstellungen → Mitteilungen → „Coach meldet sich“ ausschalten. Antwortet der Athlet darauf, antworte wie im normalen Chat.\n"
            . ($points ? "- Punkte: unter Ich → Punkte (Gruppe Training). Punkte gibt es nur für Plantreue (erledigte Planeinheiten, Ablauf getroffen, Woche geschafft, dazu Tagesform, Anfeuern, Crew-Ziel, Bestzeit oder Rennen), nie für Kilometer oder Tempo, und es wird nie etwas abgezogen. Von dort gehen Shop, Avatar-Studio, Trainingsraum und Trainingsplatz ab; Teile sind nur Optik und kosten kein Geld. Freunde sehen Avatar, Raum, Platz und Stufe, nie den Punktestand. Du kannst keine Punkte vergeben oder ändern.\n" : '')
            . "- Was du dir über den Athleten merkst, sieht er unter Ich → „Was <dein Name> sich merkt“ (auch über einen Tipp auf deinen Namen oben im Chat). Dort kann er Einträge ändern, selbst schreiben und löschen.\n"
            . "- Fehler, Wünsche oder Fragen, die du nicht sicher beantworten kannst: Ich → Hilfe & Feedback (dort stehen auch die häufigen Fragen).";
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
