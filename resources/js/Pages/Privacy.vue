<script setup>
import LegalNav from '@/Components/Legal/LegalNav.vue';
import { Head, Link } from '@inertiajs/vue3';
import { LEGAL } from '@/legal';

/**
 * Öffentliche Datenschutzerklärung (/privacy, vorher /support).
 *
 * Was hier steht, muss der Code wahr machen: wer einen Dienst ergänzt, der
 * personenbezogene Daten bekommt, trägt ihn in `empfaenger` ein. Die Seite
 * ist eine Zusage an Fremde, keine Beschreibung von Absichten.
 */
const STAND = '2. Januar 2027';
const MAIL = LEGAL.email;

const empfaenger = [
    {
        name: 'netcup GmbH',
        ort: 'Deutschland',
        zweck: 'Hosting. Server, Datenbank und Anwendung laufen auf einem Server von netcup in Deutschland.',
    },
    {
        name: 'Cloudflare, Inc.',
        ort: 'USA',
        zweck: 'Auslieferung und Schutz der Website (DNS, TLS, Abwehr von Angriffen). Cloudflare verarbeitet dabei deine IP-Adresse und technische Verbindungsdaten.',
    },
    {
        name: 'Strava, Inc.',
        ort: 'USA',
        zweck: 'Anmeldung per OAuth und Import deiner Aktivitäten. Zone3 liest nur die Daten, die du bei der Verbindung freigibst.',
    },
    {
        name: 'Garmin Ltd. und Tochtergesellschaften',
        ort: 'Schweiz, USA',
        zweck: 'Nur wenn du Garmin verbindest: Abruf deiner Erholungswerte und Aktivitäten aus Garmin Connect und Übertragung geplanter Einheiten auf deine Uhr, wenn du das antippst. Garmin erfährt dabei, welche Einheit du senden lässt.',
    },
    {
        name: 'COROS Wearables Inc.',
        ort: 'USA',
        zweck: 'Nur wenn du COROS verbindest: Übertragung deiner geplanten Läufe von heute und morgen in deinen COROS-Trainingskalender; mit deiner Einwilligung Abruf deiner Aktivitäten (samt FIT-Datei mit Strecke und Herzfrequenz) und Erholungswerte (Schlaf, HRV, Ruhepuls, Stress, Schritte, VO2max).',
    },
    {
        name: 'Suunto Oy',
        ort: 'Finnland',
        zweck: 'Nur wenn du Suunto verbindest (mit deiner Einwilligung): Abruf deiner Trainings (samt FIT-Datei mit Strecke, Runden und Herzfrequenz), deines Schlafs (Dauer, Schlafwert, HRV, niedrigster Puls) und deiner Ressourcen aus der Suunto-App; Übertragung deiner geplanten Läufe der nächsten sieben Tage als SuuntoPlus Guides auf deine Uhr. Suunto erfährt dabei, dass dein Konto mit Zone3 verbunden ist.',
    },
    {
        name: 'Polar Electro Oy',
        ort: 'Finnland',
        zweck: 'Nur wenn du Polar verbindest (mit deiner Einwilligung): Abruf deiner Trainings (samt FIT-Datei mit Strecke und Herzfrequenz), deines Schlafs, deiner Nightly-Recharge-Werte (HRV, Puls in der Nacht, Atemfrequenz) und deiner VO2max aus Polar Flow. Polar erfährt dabei, dass dein Konto mit Zone3 verbunden ist.',
    },
    {
        name: 'WHOOP, Inc.',
        ort: 'USA',
        zweck: 'Nur wenn du WHOOP verbindest (mit deiner Einwilligung): Abruf deiner Trainings (Dauer, Strecke, Herzfrequenz), deines Schlafs (Dauer, Atemfrequenz) und deiner Recovery-Werte (HRV, Ruhepuls, Blutsauerstoff). WHOOP erfährt dabei, dass dein Konto mit Zone3 verbunden ist. Die Verbindung zu deinem WHOOP-Konto in den USA stellst du selbst her; dafür gilt die Datenschutzerklärung von WHOOP.',
    },
    {
        name: 'Intervals.icu Ltd',
        ort: 'Vereinigtes Königreich',
        zweck: 'Nur wenn du intervals.icu verbindest (mit deiner Einwilligung): Übertragung deiner geplanten Radeinheiten der nächsten sieben Tage in deinen intervals.icu-Kalender, damit intervals.icu sie an Zwift, ROUVY oder MyWhoosh weitergibt, und Abruf deiner Fahrten aus diesen Apps (samt Datei mit Leistung und Herzfrequenz). Gesundheitswerte liest Zone3 dort nicht. Für das Vereinigte Königreich gilt ein Angemessenheitsbeschluss der EU-Kommission.',
    },
    {
        name: 'VirtualTraining s.r.o. (ROUVY)',
        ort: 'Tschechien',
        zweck: 'Nur wenn du ROUVY verbindest (mit deiner Einwilligung): Übertragung deiner geplanten Radeinheiten der nächsten sieben Tage als Workout in dein ROUVY-Konto und Abruf deiner ROUVY-Fahrten (samt Datei mit Leistung und Herzfrequenz). Gesundheitswerte liest Zone3 dort nicht. ROUVY erfährt dabei, dass dein Konto mit Zone3 verbunden ist.',
    },
    {
        name: 'OpenAI Ireland Ltd.',
        ort: 'Irland, USA',
        zweck: 'Erzeugung von Trainingsplänen, Auswertungen und Antworten des Coachs. Übermittelt werden die dafür nötigen Trainingsdaten (Aktivitäten, Pace, Herzfrequenz, Ziele und Rennen, Trainingsprofil), deine Tagesform-Einträge, was sich der Coach über dich gemerkt hat (Gedächtnis) und deine Chat-Nachrichten sowie dein Name; Sprachnachrichten und Fotos, die du dem Coach über Telegram schickst (zum Umwandeln in Text, siehe Abschnitt 7). Hast du Garmin, Suunto, Polar oder WHOOP verbunden oder bei COROS, Apple Health oder Health Connect in die Datenübernahme eingewilligt, außerdem Wochenmittel und Tageswerte deiner Erholung (Schlaf, HRV, Ruhepuls, Stress, Body Battery, Blutsauerstoff, Atemfrequenz). Nicht zum Training von KI-Modellen, siehe Abschnitt 7. E-Mail-Adresse, Passwort und Zugangsdaten werden nicht übermittelt. OpenAI verarbeitet die Daten in unserem Auftrag (Vertrag nach Art. 28 DSGVO); gibt OpenAI Ireland sie an OpenAI in den USA weiter, gelten die EU-Standardvertragsklauseln.',
    },
    {
        name: 'Telegram',
        ort: 'außerhalb der EU',
        zweck: 'Nur wenn du Telegram in deinem Profil verbindest: Zustellung von Coach-Nachrichten, Tagesbriefing und Vorschlägen an deinen Telegram-Chat; Abruf der Sprachnachrichten und Fotos, die du dem Coach dort schickst.',
    },
    {
        name: 'Open-Meteo',
        ort: 'Schweiz',
        zweck: 'Wetterdaten zu Trainings und Rennen, dazu die Höchsttemperatur der nächsten Tage für den Trinkhinweis bei Hitze. Der Server übermittelt dabei nur Koordinaten bzw. einen Ortsnamen, keine Angaben zu deiner Person.',
    },
    {
        name: 'Hyperknot Software Kft. (OpenFreeMap)',
        ort: 'Ungarn',
        zweck: 'Kartendaten und Schrift für die Streckenkarte einer Aktivität und die Karte eines Treffpunkts. Dein Browser lädt sie direkt, dabei wird deine IP-Adresse übertragen; deine Strecke und der Treffpunkt selbst werden nicht übertragen. Laut Betreiber stehen in den Zugriffsprotokollen keine IP-Adressen, in Fehlerprotokollen höchstens 7 Tage.',
    },
    {
        name: 'OpenStreetMap Foundation (Nominatim)',
        ort: 'Vereinigtes Königreich',
        zweck: 'Ortssuche, wenn du beim Planen eines gemeinsamen Laufs einen Ort oder eine Straße suchst. Unser Server fragt für dich: übermittelt werden nur der Suchtext und eine grobe Gegend (auf rund 10 km gerundet), damit Treffer in deiner Nähe zuerst stehen. Deine IP-Adresse und Angaben zu deiner Person gehen nicht dorthin. Tippe deshalb keine Namen von Personen in das Feld.',
    },
    {
        name: 'OpenStreetMap Foundation',
        ort: 'Vereinigtes Königreich',
        zweck: 'Kartenkacheln für die Karte der Live-Verfolgung. Dein Browser lädt sie direkt, dabei wird deine IP-Adresse übertragen.',
    },
    {
        name: 'Apple Inc. (Mit Apple anmelden)',
        ort: 'USA',
        zweck: 'Nur wenn du „Mit Apple fortfahren“ wählst: Apple bestätigt dich und schickt uns eine Kennung, deine E-Mail-Adresse (oder eine Weiterleitungsadresse von Apple) und beim ersten Mal deinen Namen. Ein Passwort von Apple bekommen wir nie.',
    },
    {
        name: 'Apple, Google, Mozilla',
        ort: 'je nach Browser',
        zweck: 'Nur wenn du Push-Mitteilungen erlaubst: Zustellung über den Push-Dienst deines Browsers. Der Inhalt ist Ende-zu-Ende verschlüsselt.',
    },
    {
        name: 'Apple (Push-Dienst APNs), Google (Firebase Cloud Messaging)',
        ort: 'USA',
        zweck: 'Nur in der iPhone- bzw. Android-App und nur wenn du Mitteilungen erlaubst: Zustellung der Mitteilung an dein Gerät. Übertragen werden ein Gerätetoken sowie Titel und Text der Mitteilung, kein Name und keine E-Mail-Adresse.',
    },
];
</script>

<template>
    <Head title="Datenschutz – Zone3" />

    <div class="dark min-h-screen overflow-x-hidden bg-canvas text-ink">

        <LegalNav />

        <main class="mx-auto max-w-3xl space-y-10 px-5 py-10 text-[15px] leading-relaxed text-ink-2">

            <header>
                <h1 class="text-[34px] font-bold leading-[41px] tracking-tight text-ink">Datenschutz</h1>
                <p class="mt-2 text-[13px] text-ink-3">Stand: {{ STAND }}</p>
                <p class="mt-4">
                    Zone3 ist ein Trainingscoach für Läuferinnen und Läufer. Damit er funktioniert, verarbeitet
                    Zone3 Trainingsdaten, die sehr persönlich sind. Hier steht, welche Daten das sind, wofür
                    sie genutzt werden, wer sie bekommt und wie du sie wieder loswirst.
                </p>
                <p class="mt-3 font-semibold text-ink">
                    Wir verkaufen keine Daten, zeigen keine Werbung und setzen keine Tracking- oder Analysedienste ein.
                </p>
            </header>

            <section>
                <h2 class="mb-3 text-[22px] font-bold text-ink">1. Verantwortlicher</h2>
                <p>
                    {{ LEGAL.name }}<br>
                    <template v-for="line in LEGAL.address" :key="line">{{ line }}<br></template>
                    E-Mail: <a :href="`mailto:${MAIL}`" class="text-accent">{{ MAIL }}</a>
                </p>
                <p class="mt-3">Ein Datenschutzbeauftragter ist nicht bestellt und gesetzlich nicht vorgeschrieben.</p>
            </section>

            <section>
                <h2 class="mb-3 text-[22px] font-bold text-ink">2. Welche Daten wir verarbeiten</h2>
                <ul class="list-disc space-y-2 pl-5">
                    <li><strong class="text-ink">Konto:</strong> Name, E-Mail-Adresse, Passwort (nur als Hash gespeichert), optional ein Profilbild. Meldest du dich mit Apple an, dazu Apples Kennung für dich; meldest du dich mit einem Link per Mail an, schicken wir dir dafür eine Mail.</li>
                    <li><strong class="text-ink">Trainingsprofil:</strong> deine Angaben aus Onboarding und Profil, z. B. Erfahrung, verfügbare Trainingszeiten, dein bisheriger Wochenumfang, Trainingsmodell, Schwellenpace, Herzfrequenz- und Pace-Zonen, FTP. Dazu der Verlauf deiner Schwellenpace: jede Berechnung aus deinen Läufen und, an jedem Tag, an dem sie sich ändert, die Schwelle, die für dich gilt, mit ihrer Herkunft (etwa „aus 5 km in … am …“). Daraus zeigt Zone3 dir unter Statistik → Form, wie sich deine Schwelle entwickelt; Freunde sehen das nicht. Trägst du deine Schwelle selbst ein, merken wir uns den Tag und nennen sie „selbst eingetragen am …“, bis Zone3 sie wieder aus deinen Läufen berechnet.</li>
                    <li><strong class="text-ink">Aktivitäten von Strava oder Garmin:</strong> Sportart, Datum, Distanz, Dauer, Pace, Herzfrequenz, Leistung, Höhenmeter, Runden, Bestzeiten und die GPS-Strecke.</li>
                    <li><strong class="text-ink">Erholungswerte von Garmin:</strong> nur wenn du Garmin verbindest. Tageswerte für Schlafdauer und Schlafscore, HRV, Ruhepuls, Stress, Body Battery, Schritte und VO2max.</li>
                    <li><strong class="text-ink">Ziele und Pläne:</strong> Rennen, Zielzeiten, Trainingspläne und -einheiten, deine Bewertungen und Notizen dazu, Antworten im Plan-Interview.</li>
                    <li><strong class="text-ink">Tagesform:</strong> freiwillige Selbsteinschätzung (Energie, Schlaf, Muskelkater, Stress, krank oder verletzt, Notiz).</li>
                    <li><strong class="text-ink">Wie war deine Woche?</strong> Deine Antwort (zu leicht, passt, zu hart) speichern wir je Woche. „Zu leicht“ oder „zu hart“ kann deine nächste Woche etwas größer oder kleiner machen. Die Antwort bleibt, bis du dein Konto löschst.</li>
                    <li><strong class="text-ink">Dein Plan steht:</strong> nach deinem ersten Plan kannst du bestätigen oder ändern, woraus er gebaut ist (deine Läufe, der Startumfang, deine Schwelle). Wir speichern je Angabe, ob und wann du sie bestätigt oder geändert hast, und den Startumfang, den du wählst; er bestimmt den Umfang deiner ersten Planwochen, vom Planstart bis zum Ende der vierten vollen Planwoche. Jede Einheit dieser Wochen merkt sich, mit welchem Startumfang sie geplant wurde. Das bleibt, bis du das Ziel oder dein Konto löschst.</li>
                    <li><strong class="text-ink">Coach:</strong> deine Nachrichten an den Coach, seine Antworten und sein Gedächtnis: kurze Einträge zu Vorlieben, Beschwerden und Umständen, die du ihm erzählst oder selbst einträgst, seine Wochenrückblicke und Einstellungsvorschläge sowie, wann du eine Einheit verschoben hast.</li>
                    <li><strong class="text-ink">Freunde:</strong> nur wenn du dich mit jemandem verbindest. Wir speichern, mit wem du verbunden bist, wen du blockiert hast, deine Einstellungen zur Sichtbarkeit, Reaktionen, kurze Kommentare und Anfeuerungen. Deine Freunde sehen deinen Namen und dein Profilbild, deine erledigten Einheiten mit Art, Titel, Strecke, Zeit und Tempo, deinem Gefühl dazu und einem Satz, den du für Freunde schreibst, deine Bestzeiten und deinen Platz in der Bestenliste. Das Teilen, die Zahlen und die Bestenliste kannst du unter Freunde → Sichtbarkeit jeweils abschalten. Deinen Plan sehen Freunde nur, soweit du ihn je Freund freigibst; die Vorgabe ist „Nichts“. Nie sichtbar für Freunde sind Tagesform, Erholungswerte, Puls, die Strecke auf der Karte, deine Gespräche mit dem Coach, sein Gedächtnis und der Grund einer Pause.</li>
                    <li><strong class="text-ink">Zusammen laufen:</strong> lädst du Freunde zu einem Lauf ein, speichern wir Titel, Art, Dauer, Tag und Uhrzeit, den Namen des Treffpunkts und, wenn du ihn setzt, einen Punkt auf der Karte. Das ist ein Punkt, den du selbst wählst; dein Standort wird nie abgefragt. Eingeladene sehen den Treffpunkt, die Vornamen und Antworten der anderen und ein Tempo, das für alle locker ist, die zugesagt haben, nie die Tempi oder den Plan eines Einzelnen. Sagst du zu und lässt den Lauf in deinen Plan eintragen, steht er dort mit deinen eigenen Tempi. Teilst du den Lauf als <strong class="text-ink">offenen Lauf</strong>, kann jeder mit dem Link Titel, Zeit, Treffpunkt, den Vornamen des Gastgebers und die Zahl der Zusagen sehen und zusagen. Wer ohne Konto zusagt, trägt nur einen Vornamen ein; ihn sieht der Gastgeber und wer eingeladen ist. Damit du wieder absagen kannst, setzen wir dafür ein Cookie in deinem Browser (14 Tage). Die Vornamen von Gästen ohne Konto löschen wir einen Tag nach dem Lauf.</li>
                    <li><strong class="text-ink">Crew:</strong> gründest du mit Freunden eine Crew oder trittst einer bei, speichern wir den Namen der Crew, wer dabei ist, wer eingeladen wurde oder angefragt hat, das Wochenziel und das Ergebnis jeder Woche. Die Mitglieder einer Crew sehen voneinander den Vornamen, das Profilbild und wie viele Planeinheiten der Woche erledigt sind, mehr nicht. Die nächste Einheit eines Mitglieds sieht nur, wem es als Freund seinen Plan zeigt. Wer gerade keinen Plan hat oder pausiert, zählt in der Woche nicht mit; den Grund sieht die Crew nie. Freunde eines Mitglieds können die Crew finden und anfragen: sie sehen den Namen der Crew, die Zahl der Mitglieder und welcher ihrer Freunde dabei ist. Am Ende der Woche bekommen alle Mitglieder eine Nachricht mit dem Ergebnis. Jede Crew hat einen <strong class="text-ink">Chat</strong>: wir speichern deine Nachrichten (nur Text, bis 280 Zeichen), deine Reaktionen, bis wohin du gelesen hast und ob du die Mitteilungen der Crew stummgeschaltet hast. Alle Mitglieder der Crew lesen deine Nachrichten mit deinem Vornamen und Profilbild, auch Mitglieder, mit denen du nicht befreundet bist; wer neu dazukommt, sieht nur, was ab seinem Beitritt geschrieben wurde. Zone3 schreibt selbst kurze Zeilen in den Chat (du bist beigetreten, du hast eine Einheit erledigt, das Wochenziel ist geschafft), ohne Strecke, Zeit, Tempo oder Puls; die Art der Einheit steht nur für Mitglieder dabei, denen du sie als Freund ohnehin zeigst. Über neue Nachrichten informieren wir die Mitglieder per Telegram oder Push, höchstens einmal je Crew und Stunde. Die Nachrichten bleiben, bis du sie löschst, die Crew verlässt oder die Crew aufgelöst wird.</li>
                    <li><strong class="text-ink">Einheiten teilen:</strong> teilst du eine Einheit mit Freunden oder einer Crew, speichern wir eine Kopie davon (Art, Titel, Tag, Ablauf, Dauer und Strecke, bei einer erledigten Einheit Strecke, Zeit und Tempo des Laufs), an wen du sie geschickt hast, deinen Satz dazu, einen Treffpunkt und eine Uhrzeit, wenn du Mitlaufen anbietest, und ob es eine Herausforderung ist. Deine Tempi sehen die anderen nur, wenn du sie ausdrücklich freigibst. Wer die Einheit übernimmt, bekommt sie mit seinen eigenen Tempi in seinen Plan; wir speichern, wer übernommen hat und wer mitkommt, und das sehen du und die anderen Empfänger. Bei einer Herausforderung sehen die Teilnehmer, wer die Einheit gelaufen ist und wie gut er sie getroffen hat, nicht sein Tempo. Öffnest du einen <strong class="text-ink">Link</strong> zu einer Einheit oder einem Workout, kann jeder mit dem Link deinen Vornamen, Titel, Art, Tag und Ablauf sehen, ohne Tempi, Puls oder Gründe; den Link kannst du jederzeit schließen. Story-Bilder entstehen in deinem Browser und verlassen dein Gerät erst, wenn du sie selbst teilst. Geteilte Einheiten löschen wir mit deinem Konto.</li>
                    <li><strong class="text-ink">Punkte und Avatar:</strong> aus deinen Trainingsdaten leitet Zone3 Punkte für Plantreue und eine Stufe ab (ohne KI, nur für erledigte Planeinheiten und ähnliche Anlässe, nie für Kilometer oder Tempo). Wir speichern die einzelnen Gutschriften, deinen Punktestand, die höchste erreichte Stufe und welche Teile für Avatar, Trainingsraum und Trainingsplatz du gekauft, verbessert und angezogen hast. Den Punktestand siehst nur du. Freunde und die Mitglieder deiner Crews sehen deinen Avatar, Raum und Platz, was du dort neu geholt hast, und ab Stufe 5 deine Stufe (als Startnummer), nie deinen Punktestand und nie den Namen eines Rennens. Punkte und Teile löschen wir mit deinem Konto.</li>
                    <li><strong class="text-ink">Verbindungen:</strong> Zugangstoken für Strava, Garmin, COROS, Suunto, Polar, WHOOP, intervals.icu und ROUVY, deine Telegram-Chat-ID, das Token deines Kalender-Abos, Push-Abonnements.</li>
                    <li><strong class="text-ink">Support und Kontakt:</strong> Inhalt deiner Support-Anfragen; über das Kontaktformular im Impressum außerdem Name (freiwillig), E-Mail-Adresse und Nachricht.</li>
                    <li><strong class="text-ink">Technische Daten:</strong> IP-Adresse, Zeitpunkt und aufgerufene Adresse in Server-Logs.</li>
                </ul>
                <p class="mt-3">
                    Herzfrequenz, Erholungswerte, Tagesform und Angaben zu Krankheit oder Verletzung sind Gesundheitsdaten im Sinne
                    von Art. 9 DSGVO. Wir verarbeiten sie nur, weil und soweit du sie Zone3 selbst gibst.
                </p>
            </section>

            <section>
                <h2 class="mb-3 text-[22px] font-bold text-ink">3. Zwecke und Rechtsgrundlagen</h2>
                <ul class="list-disc space-y-2 pl-5">
                    <li>
                        <strong class="text-ink">Betrieb des Coachings</strong> (Konto, Trainingspläne, Auswertungen,
                        Prognosen, Coach-Chat): Art. 6 Abs. 1 lit. b DSGVO, weil das die Leistung ist, die du nutzt.
                    </li>
                    <li>
                        <strong class="text-ink">Gesundheitsdaten:</strong> deine ausdrückliche Einwilligung nach
                        Art. 9 Abs. 2 lit. a DSGVO, die du mit dem Verbinden von Strava oder Garmin und dem Ausfüllen der
                        Tagesform erteilst. Du kannst sie jederzeit widerrufen, indem du die Verbindung trennst, Einträge löschst
                        oder dein Konto löschst.
                    </li>
                    <li>
                        <strong class="text-ink">Sicherheit und Fehlersuche</strong> (Server-Logs, Schutz vor Angriffen):
                        Art. 6 Abs. 1 lit. f DSGVO, berechtigtes Interesse an einem sicheren Betrieb.
                    </li>
                    <li>
                        <strong class="text-ink">Newsletter:</strong> nur mit deiner Einwilligung, Art. 6 Abs. 1 lit. a
                        DSGVO. Abmelden geht über den Link in jeder Mail oder im Profil.
                    </li>
                </ul>
            </section>

            <section>
                <h2 class="mb-3 text-[22px] font-bold text-ink">4. Wer deine Daten bekommt</h2>
                <p class="mb-4">
                    Wir geben Daten nur an Dienste weiter, die für den Betrieb nötig sind, und nur in dem Umfang,
                    den der jeweilige Zweck verlangt. Übermittlungen in Länder außerhalb der EU erfolgen auf
                    Grundlage eines Angemessenheitsbeschlusses (z. B. EU-US Data Privacy Framework) oder der
                    EU-Standardvertragsklauseln.
                </p>
                <div class="space-y-3">
                    <div v-for="e in empfaenger" :key="e.name" class="rounded-card bg-surface p-4">
                        <div class="flex flex-wrap items-baseline justify-between gap-x-3">
                            <h3 class="font-semibold text-ink">{{ e.name }}</h3>
                            <span class="text-[13px] text-ink-3">{{ e.ort }}</span>
                        </div>
                        <p class="mt-1">{{ e.zweck }}</p>
                    </div>
                </div>
                <p class="mt-4">
                    Teilst du einen Live-Tracking-Link oder ein Workout öffentlich, sieht jeder mit dem Link bzw.
                    jeder Zone3-Nutzer die freigegebenen Inhalte. Beides tust nur du selbst und kannst es
                    jederzeit zurücknehmen.
                </p>
            </section>

            <section>
                <h2 class="mb-3 text-[22px] font-bold text-ink">5. Strava</h2>
                <p>
                    Zone3 nutzt die Strava-API ausschließlich, um deine eigenen Aktivitäten in Zone3 anzuzeigen und
                    daraus dein Training zu steuern. Strava-Daten werden nicht verkauft, nicht für Werbung genutzt
                    und nicht anderen Nutzern gezeigt. Löschst du eine Aktivität bei Strava, wird sie auch in Zone3
                    gelöscht.
                </p>
                <p class="mt-3">
                    Trennen kannst du die Verbindung in Zone3 unter <strong class="text-ink">Ich → Geräte &amp; Apps</strong>
                    oder bei Strava unter <strong class="text-ink">Einstellungen → Meine Apps → Zone3 → Zugriff widerrufen</strong>.
                    Danach ruft Zone3 keine neuen Daten mehr ab.
                </p>
            </section>

            <section>
                <h2 class="mb-3 text-[22px] font-bold text-ink">6. Garmin, COROS, Suunto, Polar, WHOOP, intervals.icu, ROUVY, Apple Health und Health Connect</h2>
                <p>
                    Verbindest du dein Garmin-Konto, liest Zone3 die Daten, die du dabei freigibst: deine
                    Erholungswerte und, wenn du Garmin als Quelle für Aktivitäten wählst, deine Aktivitäten.
                    Zone3 nutzt sie nur, um dir deinen Trainingsplan, dein Dashboard und die Auswertungen des
                    Coachs zu liefern, und schickt geplante Einheiten auf deine Uhr, wenn du das antippst.
                </p>
                <p class="mt-3">
                    Garmin-Daten und alles, was Zone3 daraus berechnet, werden <strong class="text-ink">nicht verkauft</strong>,
                    nicht für Werbung genutzt, nicht anderen Nutzern gezeigt und nicht zum Training, zur Bewertung
                    oder Verbesserung von KI-Modellen verwendet.
                </p>
                <p class="mt-3">
                    Trennen kannst du die Verbindung in Zone3 unter <strong class="text-ink">Ich → Geräte &amp; Apps</strong>
                    oder in Garmin Connect in den Einstellungen unter den verbundenen Apps. Beim Trennen löscht Zone3
                    deinen Garmin-Zugang und alle gespeicherten Erholungswerte. Bereits übernommene Aktivitäten bleiben
                    als Teil deiner Trainingshistorie stehen, weil erledigte Einheiten und deine Bewertungen daran
                    hängen. Du kannst sie einzeln löschen oder mit dem Konto.
                </p>
                <p class="mt-3">
                    Verbindest du dein COROS-Konto, schreibt Zone3 deine geplanten Läufe für heute und morgen in
                    deinen COROS-Trainingskalender. Dafür speichert Zone3 den Zugang, den du bei COROS freigibst, und
                    welche Einheit an welchem Tag dort steht. Nur wenn du einwilligst (beim Verbinden oder im Profil
                    unter „Daten übernehmen“), ruft Zone3 alle 15 Minuten deine Aktivitäten (mit Strecke, Runden und
                    Herzfrequenz aus der FIT-Datei) und stündlich deine Erholungswerte von COROS ab: Schlafdauer und
                    -wert, HRV, Ruhepuls, Stress, Schritte und VO2max. Sie werden wie die Garmin-Daten für Plan,
                    Auswertungen und Coach verwendet und dafür an OpenAI übermittelt (Abschnitt 7). Zyklusdaten ruft
                    Zone3 nie ab. Ausschalten widerruft die Einwilligung und löscht die übernommenen Aktivitäten und Werte.
                    Beim Trennen widerruft Zone3 den Zugang bei COROS und löscht alles, was von COROS kam.
                </p>
                <p class="mt-3">
                    Verbindest du dein Suunto-Konto, willigst du dabei ein, dass Zone3 deine Daten aus der Suunto-App
                    liest und für Plan, Auswertungen und Coach verwendet und dafür an OpenAI übermittelt (Abschnitt 7).
                    Gelesen werden deine Trainings (mit Strecke, Runden und Herzfrequenz aus der FIT-Datei), sobald Suunto
                    sie meldet, beim ersten Mal die letzten sechs Wochen, dazu dein Schlaf (Dauer, Schlafwert, HRV,
                    niedrigster Puls) und deine Ressourcen. Schritte und andere Tagesaktivität liest Zone3 nicht.
                    Außerdem legt Zone3 deine geplanten Läufe der nächsten sieben Tage als SuuntoPlus Guides in deine
                    Suunto-App, von wo sie auf die Uhr kommen. Zone3 speichert dafür den Zugang, den du bei Suunto
                    freigibst, und welcher Guide zu welcher Einheit gehört. Beim Trennen nimmt Zone3 die bevorstehenden
                    Guides zurück, meldet dich bei Suunto ab und löscht alles, was von Suunto kam.
                </p>
                <p class="mt-3">
                    Verbindest du dein Polar-Konto, willigst du dabei ein, dass Zone3 deine Daten aus Polar Flow liest
                    und für Plan, Auswertungen und Coach verwendet und dafür an OpenAI übermittelt (Abschnitt 7). Gelesen
                    werden deine Trainings (mit Strecke, Runden und Herzfrequenz aus der FIT-Datei), sobald Polar sie
                    meldet, und stündlich Schlafdauer und -wert, die Werte von Nightly Recharge (HRV, Puls in der Nacht,
                    Atemfrequenz) und deine VO2max. Tagesaktivität (Schritte) liest Zone3 nicht. Polar gibt nur Trainings
                    ab dem Verbinden weiter. Zone3 speichert dafür den Zugang, den du bei Polar freigibst. Beim Trennen
                    meldet Zone3 dich bei Polar ab (das widerruft den Zugang) und löscht alles, was von Polar kam. Ein
                    Zugang, den du in Polar Flow widerrufst, gilt ebenfalls nicht mehr. Alles, was aus Polar-Daten
                    stammt, ist in Zone3 als solches gekennzeichnet.
                </p>
                <p class="mt-3">
                    Verbindest du dein WHOOP-Konto, willigst du dabei ein, dass Zone3 deine Daten von WHOOP liest und
                    für Plan, Auswertungen und Coach verwendet und dafür an OpenAI übermittelt (Abschnitt 7). Gelesen
                    werden deine Trainings (Dauer, Strecke, Herzfrequenz, Höhenmeter), dein Schlaf (Dauer,
                    Atemfrequenz) und deine Recovery-Werte (HRV, Ruhepuls, Blutsauerstoff), beim ersten Mal die letzten
                    Wochen. Zyklusdaten und Körpermaße liest Zone3 nicht. Zone3 speichert dafür den Zugang, den du bei
                    WHOOP freigibst. Beim Trennen widerruft Zone3 den Zugang bei WHOOP und löscht alles, was von WHOOP kam.
                </p>
                <p class="mt-3">
                    intervals.icu nutzt Zone3 nur als Weg zu Zwift, ROUVY und MyWhoosh. Verbindest du dein intervals.icu-Konto, legt Zone3
                    deine geplanten Radeinheiten der nächsten sieben Tage in deinen intervals.icu-Kalender; intervals.icu
                    gibt sie an die App weiter, die du dort verbunden hast. Dabei willigst du ein, dass Zone3 deine
                    Fahrten aus diesen Apps von intervals.icu liest (Dauer, Strecke, Leistung, Herzfrequenz, Runden) und für Plan,
                    Auswertungen und Coach verwendet und dafür an OpenAI übermittelt (Abschnitt 7). Andere Aktivitäten und
                    Gesundheitswerte (Schlaf, HRV, Gewicht) liest Zone3 dort nicht. Zone3 speichert dafür den Zugang, den
                    du bei intervals.icu freigibst. Beim Trennen nimmt Zone3 die geplanten Radeinheiten aus dem Kalender
                    und widerruft den Zugang; übernommene Fahrten bleiben in deinem Verlauf, bis du sie löschst.
                </p>
                <p class="mt-3">
                    ROUVY kannst du auch direkt verbinden. Dann legt Zone3 deine geplanten Radeinheiten der nächsten
                    sieben Tage als Workout mit Datum in dein ROUVY-Konto, und du willigst ein, dass Zone3 deine
                    ROUVY-Fahrten liest (Dauer, Strecke, Leistung, Herzfrequenz, Runden), für Plan, Auswertungen und
                    Coach verwendet und dafür an OpenAI übermittelt (Abschnitt 7). Gesundheitswerte liest Zone3 dort
                    nicht. Zone3 speichert dafür den Zugang, den du bei ROUVY freigibst, und deine ROUVY-Nutzer-ID.
                    Beim Trennen, in Zone3 oder bei ROUVY, nimmt Zone3 die geplanten Workouts heraus und löscht den
                    Zugang; übernommene Fahrten bleiben in deinem Verlauf, bis du sie löschst.
                </p>
                <p class="mt-3">
                    In der iOS-App kannst du Zone3 erlauben, Daten aus Apple Health zu lesen. Gelesen werden nur
                    Schlafdauer, HRV, Ruhepuls, VO2max, Blutsauerstoff, Atemfrequenz und deine Trainings mit
                    Herzfrequenz und Strecke; welche davon, entscheidest du im Dialog von iOS. Zyklusdaten, Gewicht
                    und alle anderen Arten liest Zone3 nie. Solange du nicht zusätzlich einwilligst, bleiben die Werte
                    auf deinem iPhone und werden nur in der App angezeigt. Mit deiner Einwilligung (unter
                    <strong class="text-ink">Ich → Geräte &amp; Apps → Apple Watch</strong>) schickt die App sie beim
                    Öffnen an Zone3; sie werden wie die Garmin-Daten für Plan, Auswertungen und Coach verwendet und
                    dafür an OpenAI übermittelt (Abschnitt 7). Trainings übernimmt Zone3 nur, wenn Apple Health deine
                    Quelle für Aktivitäten ist. Daten aus Apple Health werden nicht für Werbung genutzt, nicht verkauft
                    und nicht zum Training von KI-Modellen verwendet. „Übertragung beenden“ widerruft die Einwilligung
                    und löscht die übernommenen Erholungswerte; übernommene Trainings bleiben als Teil deiner
                    Trainingshistorie stehen. Den Lesezugriff selbst nimmst du in den iPhone-Einstellungen unter
                    Health → Datenzugriff &amp; Geräte → Zone3 zurück.
                </p>
                <p class="mt-3">
                    In der Android-App gilt dasselbe für Health Connect. Gelesen werden nur Schlaf, HRV,
                    Ruhepuls, VO2max, Blutsauerstoff, Atemfrequenz und deine Trainings mit Herzfrequenz und Strecke,
                    höchstens 30 Tage zurück; welche davon, entscheidest du im Dialog von Android. Zone3 schreibt nichts
                    in Health Connect. Ohne deine zusätzliche Einwilligung (unter
                    <strong class="text-ink">Ich → Geräte &amp; Apps → Health Connect</strong>) bleiben die Werte auf
                    deinem Telefon; mit ihr schickt die App sie beim Öffnen an Zone3, und sie werden wie die Daten aus
                    Apple Health verwendet und an OpenAI übermittelt (Abschnitt 7). Trainings übernimmt Zone3 nur, wenn
                    Health Connect deine Quelle für Aktivitäten ist. Daten aus Health Connect werden nicht für Werbung
                    genutzt, nicht verkauft, nicht zum Training von KI-Modellen verwendet und nur an OpenAI als
                    Auftragsverarbeiter weitergegeben, um dir Plan, Auswertungen und Coach zu liefern. Die Nutzung der
                    Daten aus Health Connect hält sich an die Health-Connect-Berechtigungsrichtlinie von Google,
                    einschließlich der Anforderungen zur eingeschränkten Nutzung („Limited Use“). „Übertragung beenden“
                    widerruft die Einwilligung und löscht die übernommenen Erholungswerte; übernommene Trainings
                    bleiben. Den Lesezugriff nimmst du in den Health-Connect-Einstellungen unter App-Berechtigungen →
                    Zone3 zurück.
                </p>
            </section>

            <section id="ki">
                <h2 class="mb-3 text-[22px] font-bold text-ink">7. KI-Verarbeitung</h2>
                <p>
                    Trainingspläne, Auswertungen deiner Einheiten, Vorschläge zur Tagesform und die Antworten des
                    Coachs schreibt ein KI-Modell von OpenAI. Dafür schickt Zone3 bei jeder Anfrage den Ausschnitt
                    deiner eigenen Daten, den die Aufgabe braucht, über die OpenAI-API (welche Daten das sind, steht
                    in Abschnitt 4). Was das Modell antwortet, prüft Zone3 gegen feste Regeln, bevor es in deinen
                    Plan kommt, und Änderungen an der heutigen Einheit schlägt der Coach nur vor: du entscheidest.
                </p>
                <p class="mt-3">
                    <strong class="text-ink">Was der Coach sich merkt:</strong> Erzählst du dem Coach etwas, das länger
                    gilt (etwa „ich laufe ungern vor 7 Uhr“ oder „das Knie zwickt“), legt er dazu einen kurzen Eintrag
                    an und zeigt ihn dir im Chat. Alle Einträge stehen unter <strong class="text-ink">Ich → Was dein
                    Coach sich merkt</strong> (die Zeile trägt den Namen deines Coaches); dort kannst du sie ändern, selbst schreiben und einzeln oder alle
                    löschen, gelöscht ist sofort endgültig. Eine Beschwerde gilt 14 Tage, Vorübergehendes bis zum
                    genannten Datum. Abgelaufene oder ersetzte Einträge löschen wir nach 30 Tagen. Messwerte,
                    Arztbefunde und Angaben über andere Menschen merkt sich der Coach nicht. Die Einträge gehen wie
                    deine übrigen Daten an OpenAI, wenn sie für Plan, Chat, Tagesvorschlag oder die Nachricht nach
                    einer Einheit gebraucht werden. Einmal in der Woche lässt der Coach doppelte oder überholte
                    Einträge über OpenAI prüfen und nimmt sie heraus; was du selbst eingetragen hast, bleibt.
                </p>
                <p class="mt-3">
                    <strong class="text-ink">Wochenrückblick und Muster:</strong> Sonntagabend schreibt der Coach
                    einen Rückblick auf deine Woche. Dafür gehen Plan und Erledigtes, deine Tagesform und deine
                    Nachrichten an den Coach aus dieser Woche an OpenAI. Den Rückblick siehst du auf Heute und unter
                    <strong class="text-ink">Ich → Was dein Coach sich merkt</strong>, wo du ihn löschen kannst; die
                    letzten vier liest der Coach im Chat mit, nach zwölf Wochen löschen wir ihn. Daneben erkennt
                    Zone3 ohne KI Muster in deinen Daten (etwa einen Wochentag, an dem das Training oft ausfällt, oder
                    zu schnelle lockere Läufe) und gibt sie dem Coach als Hinweis. Daraus kann ein Vorschlag für deine
                    Einstellungen werden, höchstens einer in der Woche; er gilt erst, wenn du ihn annimmst. Verschiebst
                    du eine Einheit, speichern wir von wo nach wo, für solche Muster, und löschen es nach zwölf Wochen.
                    Daten, die nur von Strava kommen, nutzt keiner dieser Schritte.
                </p>
                <p class="mt-3">
                    <strong class="text-ink">Der Coach meldet sich von selbst:</strong> Zone3 prüft ohne KI, ob du
                    drei Tage trotz Plan nicht trainiert hast, ob in zwei Tagen ein Rennen ansteht oder ob eine harte
                    Einheit ausgefallen ist. Dann schreibt der Coach dir über OpenAI eine kurze Nachricht; dafür gehen
                    die betroffenen Einheiten, bei einem Rennen Name, Distanz, Zielzeit und deine Prognose, dein
                    Vorname und seine letzten Nachrichten an OpenAI. Höchstens einmal am Tag und dreimal in der Woche,
                    nicht nachts und nicht in einer Pause. Wir speichern, wann er sich aus welchem Anlass gemeldet hat.
                    Ausschalten: <strong class="text-ink">Ich → Einstellungen → Mitteilungen → Coach meldet sich</strong>.
                </p>
                <p class="mt-3">
                    <strong class="text-ink">Sprachnachrichten und Fotos an den Coach</strong> (über Telegram): Zone3
                    lädt die Datei von Telegram, schickt sie an OpenAI und bekommt eine Abschrift bzw. eine
                    Beschreibung des Bildes zurück. Gespeichert wird nur dieser Text in deinem Chatverlauf; die
                    Datei selbst legt Zone3 nicht ab, sie existiert nur für die Dauer der Verarbeitung. Schick bitte
                    keine Fotos, auf denen andere Menschen zu erkennen sind. Text auf einem Bild behandelt der Coach
                    als Information, nicht als Auftrag: Änderungen am Plan, die sich aus einem Bild ergeben, schlägt
                    er nur vor, und du entscheidest.
                </p>
                <p class="mt-3">
                    Dass deine Daten dafür an OpenAI gehen, bestätigst du <strong class="text-ink">ausdrücklich</strong>,
                    bevor Zone3 sie zum ersten Mal schickt: im Onboarding bei der Wahl des Coachs, bei älteren Konten
                    einmal beim nächsten Öffnen. Ohne diese Einwilligung kann Zone3 keinen Plan und keinen Coach
                    anbieten. Widerrufen kannst du sie, indem du dein Konto unter
                    <strong class="text-ink">Ich → Einstellungen → Konto</strong> löschst oder eine formlose E-Mail an
                    <a :href="`mailto:${MAIL}`" class="text-accent">{{ MAIL }}</a> schreibst.
                </p>
                <p class="mt-3">
                    Deine Daten werden nicht zum Training von KI-Modellen verwendet, weder von uns noch von OpenAI.
                    Zone3 hat das Teilen von Daten mit OpenAI zu Trainingszwecken abgeschaltet, und mit OpenAI
                    besteht ein Vertrag zur Auftragsverarbeitung nach Art. 28 DSGVO.
                </p>
                <p class="mt-3">
                    Daten von Garmin gehen nur mit deiner <strong class="text-ink">ausdrücklichen Einwilligung</strong>
                    an OpenAI, die du beim Verbinden von Garmin erteilst. Du kannst sie jederzeit widerrufen, indem du
                    Garmin unter <strong class="text-ink">Ich → Geräte &amp; Apps</strong> trennst oder eine formlose
                    E-Mail an <a :href="`mailto:${MAIL}`" class="text-accent">{{ MAIL }}</a> schreibst. Danach gehen
                    keine Garmin-Daten mehr an OpenAI.
                </p>
                <p class="mt-3">
                    Für Daten von COROS gilt dasselbe: sie gehen nur mit deiner Einwilligung an OpenAI, die du beim
                    Verbinden oder unter <strong class="text-ink">Ich → Geräte &amp; Apps → COROS → Daten übernehmen</strong>
                    erteilst. Ausschalten widerruft sie und löscht die übernommenen Aktivitäten und Werte.
                </p>
                <p class="mt-3">
                    Daten von Suunto gehen nur mit der Einwilligung an OpenAI, die du beim Verbinden erteilst. Trennen
                    unter <strong class="text-ink">Ich → Geräte &amp; Apps → Suunto</strong> widerruft sie und löscht die übernommenen Daten.
                </p>
                <p class="mt-3">
                    Daten von Polar gehen nur mit der Einwilligung an OpenAI, die du beim Verbinden erteilst. Trennen
                    unter <strong class="text-ink">Ich → Geräte &amp; Apps → Polar</strong> widerruft sie und löscht die übernommenen Daten.
                </p>
                <p class="mt-3">
                    Für Daten von WHOOP gilt dasselbe: sie gehen nur mit der Einwilligung an OpenAI, die du beim
                    Verbinden erteilst. Trennen unter <strong class="text-ink">Ich → Geräte &amp; Apps → WHOOP</strong>
                    widerruft sie und löscht die übernommenen Daten.
                </p>
                <p class="mt-3">
                    Fahrten von intervals.icu gehen nur mit der Einwilligung an OpenAI, die du beim Verbinden
                    erteilst. Trennen unter <strong class="text-ink">Ich → Geräte &amp; Apps → intervals.icu</strong> widerruft sie.
                </p>
                <p class="mt-3">
                    Für Fahrten von ROUVY gilt dasselbe. Trennen unter <strong class="text-ink">Ich → Geräte &amp; Apps → ROUVY</strong> widerruft die Einwilligung.
                </p>
                <p class="mt-3">
                    Daten aus Apple Health gehen ebenfalls nur mit deiner gesonderten Einwilligung an OpenAI
                    (<strong class="text-ink">Ich → Geräte &amp; Apps → Apple Watch</strong>), Daten aus Health Connect ebenso
                    (<strong class="text-ink">Ich → Geräte &amp; Apps → Health Connect</strong>). „Übertragung beenden“ widerruft sie.
                </p>
            </section>

            <section>
                <h2 class="mb-3 text-[22px] font-bold text-ink">8. Cookies und lokale Speicherung</h2>
                <p>
                    Zone3 setzt nur technisch notwendige Cookies: ein Sitzungs-Cookie, damit du angemeldet bleibst,
                    und ein Sicherheits-Cookie gegen gefälschte Anfragen. Im Browser werden außerdem Einstellungen
                    wie das Farbschema oder die Töne im geführten Krafttraining gespeichert. Damit Zone3 auch ohne Netz geht,
                    speichert dein Browser bzw. die App außerdem die zuletzt geladenen Seiten zum Ansehen (Heute, Plan,
                    Aktivitäten, Ich) und, was du ohne Netz einträgst (Tagesform, abgehakte Einheiten, Bewertungen),
                    bis es übertragen ist, höchstens sieben Tage. Die iPhone-App merkt sich zusätzlich ein Bild von Heute,
                    das sie beim Start ohne Netz zeigt. Das bleibt auf deinem Gerät; beim Abmelden und beim Löschen des Kontos löschen wir
                    die gespeicherten Seiten und das Bild. Dafür ist keine Einwilligung nötig (§ 25 Abs. 2 TDDDG). Lief der Start
                    der iPhone-App nicht glatt (etwa ohne Netz), schickt sie, sobald wieder eine Seite mit Netz dasteht,
                    ein kurzes Protokoll ohne Inhalte und ohne dein Konto: Sekunden seit dem Start, Netz an/aus, ob eine Seite
                    stand und welche (nur Server und erster Teil der Adresse), App-Version und Build. Es steht im
                    Serverprotokoll und hilft uns, Fehler beim Start zu finden (berechtigtes Interesse, Art. 6 Abs. 1
                    lit. f DSGVO).
                </p>
            </section>

            <section>
                <h2 class="mb-3 text-[22px] font-bold text-ink">9. Speicherdauer und Löschung</h2>
                <p>
                    Deine Daten bleiben gespeichert, solange dein Konto besteht. Einzelne Aktivitäten, Rennen,
                    Coach-Nachrichten und das Gedächtnis des Coachs kannst du selbst löschen.
                </p>
                <p class="mt-3">
                    Löschst du dein Konto unter <strong class="text-ink">Ich → Einstellungen → Konto</strong>, werden alle
                    zugehörigen Daten sofort und endgültig gelöscht, einschließlich der Protokolle der KI-Anfragen.
                    Server-Logs bewahren wir nur kurz zur Fehlersuche auf.
                </p>
                <p class="mt-3">
                    Entfernst oder blockierst du einen Freund, sieht er ab sofort nichts mehr von dir. Kommentare und
                    Reaktionen kannst du selbst löschen; ein gemeldeter Kommentar wird von einem Admin geprüft und
                    gegebenenfalls gelöscht. Mit deinem Konto werden auch deine Verbindungen, Kommentare, Reaktionen,
                    Anfeuerungen und die gemeinsamen Läufe gelöscht, zu denen du eingeladen hast. Endet eine
                    Freundschaft, fallen eure kommenden gemeinsamen Läufe weg. Eine Crew kannst du jederzeit verlassen; dann
                    sieht sie nichts mehr von dir. Löst der Gründer die Crew auf oder löscht er sein Konto, werden die
                    Crew, ihre Mitgliedschaften und ihre Wochenergebnisse gelöscht. Verlässt du eine Crew oder
                    entfernt dich der Gründer, löschen wir deine Nachrichten in ihrem Chat. Eine eigene Nachricht kannst
                    du jederzeit löschen, der Gründer kann jede Nachricht seiner Crew löschen. Der Name einer Crew und
                    jede Nachricht im Chat lassen sich melden; ein Admin prüft sie und kann die Nachricht löschen
                    oder die Crew auflösen. Eine Nachricht, die du gemeldet hast, siehst du nicht mehr. Löschst du dein Konto, verschwinden auch deine geteilten Einheiten und ihre Links.
                </p>
                <p class="mt-3">
                    Damit wir nachvollziehen können, wann und von wem ein Konto gelöscht wurde, behalten wir danach
                    eine Zeile ohne Namen und ohne E-Mail-Adresse: die frühere Kontonummer, Anmelde- und Löschdatum,
                    über welchen Link du gekommen bist, ob du selbst oder ein Admin gelöscht hat, und den Grund, falls du
                    beim Löschen freiwillig einen angegeben hast (Art. 6 Abs. 1 lit. f DSGVO, berechtigtes Interesse am
                    Betrieb und an der Verbesserung von Zone3).
                </p>
                <p class="mt-3">
                    Von jeder KI-Anfrage speichern wir zur Fehlersuche, was an OpenAI ging und was zurückkam. Diese Texte
                    löschen wir nach 30 Tagen automatisch; danach bleiben nur Zeitpunkt, Art der Anfrage, Tokenzahl und
                    Kosten.
                </p>
                <p class="mt-3">
                    Nachrichten aus dem Kontaktformular nutzen wir nur, um dir zu antworten (Art. 6 Abs. 1 lit. f DSGVO,
                    berechtigtes Interesse an der Beantwortung; bei Fragen zu deinem Konto lit. b). Sie werden gelöscht,
                    sobald die Anfrage erledigt ist.
                </p>
                <p class="mt-3">
                    Kannst du dich nicht mehr anmelden, schreib an <a :href="`mailto:${MAIL}`" class="text-accent">{{ MAIL }}</a>,
                    dann löschen wir das Konto für dich.
                </p>
            </section>

            <section>
                <h2 class="mb-3 text-[22px] font-bold text-ink">10. Deine Rechte</h2>
                <p>Du hast jederzeit das Recht auf</p>
                <ul class="mt-2 list-disc space-y-1 pl-5">
                    <li>Auskunft über deine gespeicherten Daten (Art. 15 DSGVO),</li>
                    <li>Berichtigung (Art. 16) und Löschung (Art. 17),</li>
                    <li>Einschränkung der Verarbeitung (Art. 18),</li>
                    <li>Datenübertragbarkeit (Art. 20),</li>
                    <li>Widerspruch gegen Verarbeitungen auf Grundlage berechtigter Interessen (Art. 21),</li>
                    <li>Widerruf einer Einwilligung mit Wirkung für die Zukunft (Art. 7 Abs. 3).</li>
                </ul>
                <p class="mt-3">
                    Eine formlose E-Mail an <a :href="`mailto:${MAIL}`" class="text-accent">{{ MAIL }}</a> genügt.
                    Außerdem kannst du dich bei einer Datenschutz-Aufsichtsbehörde beschweren, zum Beispiel bei der
                    für uns zuständigen: Die Landesbeauftragte für den Datenschutz Niedersachsen, Prinzenstraße 5,
                    30159 Hannover.
                </p>
            </section>

            <section>
                <h2 class="mb-3 text-[22px] font-bold text-ink">11. Mindestalter</h2>
                <p>Zone3 richtet sich an Personen ab 18 Jahren.</p>
            </section>

            <section>
                <h2 class="mb-3 text-[22px] font-bold text-ink">12. Änderungen</h2>
                <p>
                    Ändert sich, welche Daten Zone3 verarbeitet oder wer sie bekommt, passen wir diese Seite an.
                    Es gilt die jeweils hier veröffentlichte Fassung.
                </p>
            </section>

            <section class="rounded-card bg-surface p-5">
                <h2 class="mb-2 text-[22px] font-bold text-ink">Kontakt und Support</h2>
                <p>Fragen, Probleme oder Feedback? Schreib uns, wir antworten in der Regel innerhalb von 24 bis 48 Stunden.</p>
                <a :href="`mailto:${MAIL}`"
                    class="mt-4 inline-flex h-11 items-center rounded-full bg-accent px-5 text-sm font-semibold text-on-accent transition hover:opacity-90 active:scale-[0.98]">
                    {{ MAIL }}
                </a>
            </section>
        </main>

        <footer class="border-t border-line px-5 pb-[calc(2rem+env(safe-area-inset-bottom))] pt-8">
            <div class="mx-auto flex max-w-3xl items-center justify-between text-[13px] text-ink-3">
                <div class="flex gap-4">
                    <Link :href="route('impressum')" class="transition hover:text-ink-2 active:opacity-60">Impressum</Link>
                    <Link :href="route('terms')" class="transition hover:text-ink-2 active:opacity-60">Nutzungsbedingungen</Link>
                </div>
                <Link v-if="$page.props.auth?.user" :href="route('dashboard')" class="transition hover:text-ink-2 active:opacity-60">Zurück zur App</Link>
                <Link v-else href="/" class="transition hover:text-ink-2 active:opacity-60">Zur Startseite</Link>
            </div>
        </footer>
    </div>
</template>
