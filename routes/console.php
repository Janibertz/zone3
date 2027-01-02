<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Check every minute: send wellbeing reminder to eligible users
Schedule::command('push:wellbeing-reminders')->everyMinute();

// Zur selben Minute: das Morgen-Briefing fuer alle mit Telegram. Es ersetzt
// dort die Erinnerung — push:wellbeing-reminders laesst diese Athleten aus.
Schedule::command('telegram:briefing')->everyMinute();
Schedule::command('maintenance:announce')->everyMinute();

// Live Activity „Heute steht an“: starten (6 h vor der üblichen Laufzeit),
// auf Erledigt stellen, beenden. Pusht nur, wenn sich etwas geändert hat.
Schedule::command('live-activities:tick')->everyMinute()->withoutOverlapping(10);

// Sonntagnacht: Wochenrückblick (Stufe 4 — Heute zeigt ihn Montag, der Coach liest die letzten 4)
Schedule::command('ai:weekly-review')->weeklyOn(0, '21:30');
// Danach räumt der Coach sein Gedächtnis auf (doppelt, veraltet; Stufe 4).
Schedule::command('coach:clean-memories')->weeklyOn(0, '22:30');

// Sonntag 18:00: an die Wochenabfrage erinnern. Der Command prueft selbst,
// ob sie bei dem Nutzer ueberhaupt noch aussteht. Bewusst am Abend — Montag
// frueh laeuft plan:auto-update, da ist die Antwort schon zu spaet.
Schedule::command('push:week-check')->weeklyOn(0, '18:00');
// Mit Vorschau kommt die Sonntagsfrage schon um 15 Uhr (Jan, 02.01.2027).
Schedule::command('push:week-check')->weeklyOn(0, '15:00');

// Die Zielpruefung laeuft vor der Wochenabfrage: die Woche zu planen hilft
// wenig, wenn das Ziel nicht mehr stimmt, auf das sie hinfuehrt. Zwei Stunden
// Abstand, damit nicht zwei Benachrichtigungen gleichzeitig ankommen.
Schedule::command('push:goal-check')->weeklyOn(0, '16:00');

// Sonntag 19:00: die kommende Woche schreiben. Eine Stunde nach der
// Verfuegbarkeitsabfrage — wer geantwortet hat, bekommt seine Woche mit der
// Antwort, wer nicht, bekommt sie nach dem Raster aus dem Profil. Der Lauf
// ist billig: hat sich nichts geaendert, wird das Modell nicht gefragt.
Schedule::command('plan:write-week')->weeklyOn(0, '19:00');

// Donnerstag 05:30: die Vorschau auf die nächste Woche (WeekPreview), ohne
// Modell. Hält den Stand fest, gegen den der Sonntag vergleicht.
Schedule::command('plan:preview-week')->weeklyOn(4, '05:30');

// Plan ohne Rennen: kurz nach Mitternacht den naechsten Block beginnen,
// damit plan:auto-update um 05:00 die Luecke sieht.
Schedule::command('plan:roll-blocks')->dailyAt('00:05');

// Vorschläge zu gestrigen Einheiten verfallen, sonst bleiben sie offen.
Schedule::command('recommendations:expire')->dailyAt('00:10');
// Freunde: Anfeuern kommt am Morgen der Einheit an.
Schedule::command('friends:deliver-cheers')->dailyAt('06:30');
// Triathlon T1: ein ausgefallener FTP-Test bekommt eine Erinnerung (Jan, 20.12.2026).
Schedule::command('triathlon:ftp-reminders')->dailyAt('18:00');
Schedule::command('friends:meetup-reminders')->everyFiveMinutes();
// Crew: am Sonntagabend schließt die Woche, sobald sie entschieden ist; was
// noch an offenen Einheiten hängt, am Montagmorgen.
Schedule::command('friends:crew-weeks')->weeklyOn(0, '20:00');
Schedule::command('friends:crew-weeks')->weeklyOn(1, '07:00');
// Punkte (Paket P1, nur Konten mit Vorschau): Netz für Wochenbonus und Crew-Ziel.
Schedule::command('points:sync')->hourlyAt(12)->withoutOverlapping(30);
// Crew-Chat: ungelesene Nachrichten melden, höchstens eine Mitteilung je Crew und Stunde.
Schedule::command('friends:crew-chat-notify')->everyMinute();

// Was gestern offen blieb, ist „verpasst“ (B10). Nach dem Verfall der Vorschläge.
Schedule::command('sessions:mark-missed')->dailyAt('00:15');
// Readiness: sobald die Werte der Nacht da sind, bei niedrigem Wert ein Vorschlag (seit 18.11.2026).
Schedule::command('readiness:check')->everyFifteenMinutes()->between('05:00', '14:00');

// Every day at 05:00: detect plan gaps and queue regeneration for athletes with upcoming races
Schedule::command('plan:auto-update')->dailyAt('05:00');

// 1st of each month at 09:00: send the previous month's running review (push + email)
Schedule::command('review:monthly')->monthlyOn(1, '09:00');

// Offizielle Garmin-Verbindung: Refresh-Tokens verfallen nach ~90 Tagen ohne
// Benutzung. Einmal am Tag erneuern haelt jede Verbindung am Leben, auch die
// eines Athleten, der gerade nicht trainiert.
Schedule::command('garmin:refresh-tokens')->dailyAt('04:30');
Schedule::command('garmin:prune-webhook-payloads')->dailyAt('04:40');

// Prompts und Antworten der KI enthalten Gesundheitswerte: nach 30 Tagen
// geleert, Kosten und Token bleiben (siehe PruneAiLogContent).
Schedule::command('ai:prune-logs')->dailyAt('04:45');
Schedule::command('coach:prune-memories')->dailyAt('04:50');

// Geplante Läufe folgen einer neuen Schwelle (ab 1,5 %, ohne KI): das
// nächtliche Netz für jeden Weg, auf dem sich der VDOT ändert — vor
// plan:auto-update, damit ein Neubau um 05:00 denselben Stand sieht.
Schedule::command('paces:refresh')->dailyAt('04:55');

// Verlauf der geltenden Schwelle (Statistik → Form): je Konto ein Eintrag,
// wenn sie sich geändert hat. Nach paces:refresh, derselbe Stand des VDOT.
Schedule::command('threshold:snapshot')->dailyAt('04:58');

// Coach Stufe 4 (Lernen): Einstellungsvorschläge aus Mustern montags, umgesetzt
// Sonntag vor plan:write-week (19:00) und nachts als Netz.
Schedule::command('coach:setting-proposals')->weeklyOn(1, '09:00');
Schedule::command('coach:setting-proposals --apply')->weeklyOn(0, '18:50');
Schedule::command('coach:setting-proposals --apply')->dailyAt('00:20');
// Coach Stufe 5: meldet sich von selbst (drei Tage still, Rennen, harte Einheit
// verpasst), stündlich 9–20 Uhr, Grenzen in CoachCheckins.
Schedule::command('coach:check-ins')->hourlyAt(7)->between('09:00', '20:59')->withoutOverlapping(30);

// Plan automatisch auf die Uhr (Training API): die naechsten 7 Tage. Der
// Beobachter auf den Einheiten ist der schnelle Weg; stuendlich ist das Netz
// darunter. Ein unveraenderter Plan kostet keinen Aufruf bei Garmin.
Schedule::command('garmin:sync-workouts')->hourly()->withoutOverlapping(120);

// Dasselbe fuer COROS (MCP): heute und morgen. Stuendlich, damit der neue Tag
// kurz nach Mitternacht auf der Uhr steht. Ohne Aenderung kein Aufruf.
Schedule::command('coros:sync-workouts')->hourly()->withoutOverlapping(120);
Schedule::command('coros:sync-health')->hourlyAt(20)->withoutOverlapping(120);
Schedule::command('coros:sync-activities')->everyFifteenMinutes()->withoutOverlapping(60);

// Polar AccessLink: der Webhook meldet Trainings in Sekunden, das hier ist das
// Netz. Erholungswerte (Schlaf, Nightly Recharge, VO2max) stuendlich per Abruf.
// polar:webhook haelt den einen Webhook des Clients eingerichtet — nicht in
// startup.sh, weil Polar beim Anlegen sofort einen PING schickt.
Schedule::command('polar:sync')->everyThirtyMinutes()->withoutOverlapping(60);
Schedule::command('polar:sync --health')->hourlyAt(25)->withoutOverlapping(120);
Schedule::command('polar:webhook')->hourlyAt(35)->withoutOverlapping(120);

// WHOOP: Webhook ist der schnelle Weg, das hier das Netz (und haelt den
// Refresh-Token frisch).
Schedule::command('whoop:sync')->everyThirtyMinutes()->withoutOverlapping(60);
Schedule::command('whoop:sync --health')->hourlyAt(40)->withoutOverlapping(120);

// Suunto: Webhook ist der schnelle Weg (Trainings, Schlaf, Ressourcen), das
// hier das Netz. Sparsam, weil die Developer API 200 Aufrufe pro Woche
// erlaubt; Guides kosten nur bei einer Änderung einen Aufruf.
Schedule::command('suunto:sync')->cron('10 */4 * * *')->withoutOverlapping(60);
Schedule::command('suunto:sync --health')->twiceDaily(7, 19)->withoutOverlapping(120);
Schedule::command('suunto:sync --guides')->hourlyAt(50)->withoutOverlapping(60);

// intervals.icu (nur Zwift): Kalender stuendlich (unveraendert = kein Aufruf),
// Fahrten alle zwei Stunden als Netz unter dem Webhook. Kontingent 100/Tag/Athlet.
Schedule::command('intervals:sync')->hourlyAt(45)->withoutOverlapping(120);
Schedule::command('intervals:sync --activities')->cron('50 */2 * * *')->withoutOverlapping(180);

// ROUVY (Indoor-Rad): Workouts stuendlich (unveraendert = kein Aufruf), Fahrten
// alle zwei Stunden als Netz unter dem Webhook.
Schedule::command('rouvy:sync')->hourlyAt(55)->withoutOverlapping(120);
Schedule::command('rouvy:sync --activities')->cron('5 */2 * * *')->withoutOverlapping(180);

// Jede Minute: laufende LiveTrack-Sitzungen abfragen. Der Command prueft
// selbst, ob ueberhaupt eine Sitzung im Zeitfenster liegt.
// Instagram: Beiträge aus resources/content/instagram selbst veröffentlichen,
// Token wöchentlich verlängern (gilt 60 Tage).
Schedule::command('instagram:publish')->everyMinute()->withoutOverlapping(10);
Schedule::command('instagram:refresh-token')->weeklyOn(3, '04:50');

Schedule::command('livetrack:poll')->everyMinute()->withoutOverlapping(10);

// Strava-Aktivitaeten abholen, unabhaengig vom Webhook.
//
// Der Webhook war der EINZIGE automatische Weg. Faellt Stravas Zustellung
// aus, merkt es niemand — sechs Tage lang kam nichts an, waehrend die
// Subscription gueltig war und der Endpunkt in 0,35 s mit 200 antwortete.
// Der Webhook bleibt der schnelle Weg; das hier ist das Netz darunter.
// Alle fuenfzehn Minuten. Waehrend der Webhook ausfiel, lief das hier alle
// fuenf — da war es der einzige Weg. Jetzt traegt die Zustellung wieder und
// eine Aktivitaet ist in einer Sekunde da; der Abgleich ist reine
// Rueckversicherung und darf entsprechend selten laufen.
//
// Die Rechnung: ein Listenaufruf je Konto und Durchlauf. Bei vier Konten
// sind das 4 je 15 Minuten (Limit 200) und 384 am Tag (Limit 2000).
//
// Die Sperre gegen Ueberlappen laeuft nach 60 min ab, nicht nach Laravels
// Vorgabe von 24 h: am 22.11.2026 kam der Lauf um 19:00 nie zum Ende (Prozess
// vermutlich beendet, ohne die Sperre freizugeben), und weil die Sperre im
// Datenbank-Cache liegt, ueberlebte sie und blockierte jeden weiteren Lauf
// bis zum naechsten Abend. Dasselbe gilt fuer alle haeufigen Befehle oben;
// `startup.sh` raeumt alte Sperren ausserdem bei jedem Start ab.
Schedule::command('strava:sync')->everyFifteenMinutes()->withoutOverlapping(60);

/*
 * Beobachtung des eigenen Betriebs.
 *
 * `perf:watch` prueft Queues, fehlgeschlagene Jobs und ob die
 * Hintergrundarbeit ueberhaupt gelaufen ist, und schickt den Admins eine
 * Push-Nachricht, wenn etwas kippt. Die Abklingzeit steckt in
 * `perf_alerts`, damit derselbe Befund nicht mehrfach auf dem Telefon
 * landet.
 *
 * Einmal taeglich, nicht alle 15 Minuten. Die Befunde, die der Waechter
 * findet, aendern sich nicht im Viertelstundentakt: eine stauende Queue
 * und ein ausgefallener Import sind Zustaende von Stunden. 96 Laeufe am
 * Tag erzeugten nur Last und beantworteten dieselbe Frage.
 *
 * Es kann seinen EIGENEN Ausfall nicht melden — laeuft der Scheduler nicht,
 * laeuft auch der Waechter nicht. Diese Frage beantwortet die Systemseite
 * beim Aufruf.
 */
Schedule::command('perf:watch')->dailyAt('07:30')->withoutOverlapping();
