<?php

namespace App\Services\Content;

/**
 * Häufige Fragen (/faq). Antworten dürfen einfaches HTML tragen (Links, <strong>);
 * für das strukturierte FAQPage-Markup wird es entfernt.
 *
 * Was hier über Daten steht, muss zur Datenschutzseite passen (Privacy.vue).
 * Wer dort etwas ändert, liest diese Antworten mit. WHOOP steht hier bewusst
 * nicht: ohne schriftliche Zustimmung keine öffentliche Aussage (API Terms 5.2).
 */
class Faq
{
    /** Ko-fi, wie `resources/js/donate.js`. */
    public const DONATE_URL = 'https://ko-fi.com/zone3run';

    public static function groups(): array
    {
        // Suunto erst, wenn es für alle freigeschaltet ist (SUUNTO_PUBLIC).
        $suunto = app(\App\Services\Suunto\SuuntoClient::class)->publiclyListed();

        $groups = [
            [
                'id' => 'zone3',
                'title' => 'Zone3',
                'items' => [
                    ['q' => 'Was ist Zone3?',
                     'a' => 'Ein Trainingscoach fürs Laufen. Zone3 baut dir einen Plan für dein Ziel aus deinen eigenen Läufen, deiner Zeit und deiner Form, und passt ihn an, wenn das Leben dazwischenkommt. Der Coach wertet deine Einheiten aus und antwortet dir im Chat oder über Telegram.'],
                    ['q' => 'Für wen ist Zone3 gedacht?',
                     'a' => 'Für alle, die regelmäßig laufen wollen: von den ersten 5 km bis zur neuen Bestzeit im Halbmarathon oder Marathon. Der Plan richtet sich nach dem, was du heute kannst und wie viel Zeit du hast, nicht nach einer Tabelle.'],
                    ['q' => 'Was kostet Zone3?',
                     'a' => 'Zone3 ist ein junges Projekt und zurzeit kostenlos. Ein Abo kann später kommen. Wenn es so weit ist, sagen wir das offen und vorher an.'],
                    // Nur im Browser: in den Apps blendet layout.blade.php die Frage aus
                    // (Apple und Google erlauben Spenden in Apps nur Gemeinnützigen).
                    ['q' => 'Kann ich Zone3 unterstützen?', 'web_only' => true,
                     'a' => 'Gern, freiwillig und ohne Gegenleistung. Zone3 ist ein privates Projekt, und die KI des Coaches und der Server kosten jeden Monat Geld. Über <a href="'.self::DONATE_URL.'" target="_blank" rel="noopener noreferrer">Ko-fi</a> kannst du einen Kaffee spendieren, das hilft, die Kosten zu decken. Alle Funktionen bleiben für alle gleich, ob mit oder ohne Spende.'],
                    ['q' => 'Wie komme ich rein?',
                     'a' => 'Über <a href="/login?ref=faq">zone3.run</a> mit Apple oder mit einem Link an deine E-Mail-Adresse, ein Passwort brauchst du nicht. Danach geht es direkt los.'],
                    ['q' => 'Gibt es eine App?',
                     'a' => 'Zone3 läuft im Browser. Auf dem Handy legst du es auf den Homescreen und nutzt es wie eine App. Fürs iPhone gibt es die Zone3-App im <a href="https://apps.apple.com/app/zone3/id6832175374" target="_blank" rel="noopener noreferrer">App Store</a>, sie bringt Apple Health, die Apple Watch und Widgets mit.'],
                ],
            ],
            [
                'id' => 'training',
                'title' => 'Training und Plan',
                'items' => [
                    ['q' => 'Wie entsteht mein Plan?',
                     'a' => 'Aus deinen Läufen der letzten Wochen, deinem Ziel und den Tagen, an denen du Zeit hast. Wie die Woche aussieht, legen feste Trainingsregeln fest: wie viel du steigern darfst, wann eine leichtere Woche kommt, wie lang der lange Lauf wird. Die KI wählt darin die passenden Einheiten aus und erklärt sie. Was sie schreibt, prüft Zone3 gegen diese Regeln, bevor es in deinen Plan kommt.'],
                    ['q' => 'Brauche ich ein Rennen als Ziel?',
                     'a' => 'Nein. Ohne Rennen wählst du eine Richtung: schneller werden über 5 oder 10 km, fit bleiben oder wieder anfangen. Zone3 plant dann in Blöcken von zwölf Wochen, auf Wunsch mit einem 5-km-Test am Ende. Trägst du später ein Rennen ein, übernimmt der Rennplan ab dem nächsten Montag.'],
                    ['q' => 'Was passiert, wenn ich krank bin oder keine Zeit habe?',
                     'a' => 'Sag es dem Coach oder trag es in deiner Tagesform ein. Krank heißt Ruhetag, danach steigst du behutsam wieder ein. Fällt eine Einheit aus, rechnet Zone3 die Woche neu. Wie viel Zeit du hast, kannst du jede Woche neu angeben.'],
                    ['q' => 'Ändert der Coach meinen Plan einfach?',
                     'a' => 'Nur, wenn du ihn darum bittest. Hat er selbst eine Idee, zum Beispiel nach einer schlechten Nacht, schlägt er sie vor, und du nimmst sie an oder lehnst sie ab.'],
                    ['q' => 'Merkt sich der Coach, was ich ihm erzähle?',
                     'a' => 'Ja, was länger gilt: Vorlieben wie „nie aufs Laufband“, Beschwerden wie ein zwickendes Knie oder Umstände wie eine Dienstreise. Jeden Eintrag zeigt er dir im Chat. Unter Ich → Was dein Coach sich merkt (die Zeile trägt seinen Namen) siehst du alles, kannst es ändern, selbst etwas eintragen oder löschen, und gelöscht ist sofort weg. Eine Beschwerde gilt 14 Tage, danach fragt er einmal nach. Krankheit, Pausen und Zielzeiten trägt er dort ein, wo sie hingehören, nicht ins Gedächtnis. Einmal in der Woche räumt er doppelte und überholte Einträge selbst auf.'],
                    ['q' => 'Lernt der Coach aus meinen Wochen?',
                     'a' => 'Ja. Sonntagabend schreibt er einen Wochenrückblick, den du Montag auf Heute siehst; die letzten vier liest er im Chat mit, sodass er weiß, was zuletzt los war. Dazu erkennt Zone3 Muster in deinen Daten, etwa einen Wochentag, an dem das Training oft ausfällt, zu schnelle lockere Läufe oder gekürzte lange Läufe. Daraus kann höchstens einmal in der Woche ein Vorschlag werden, zum Beispiel einen Tag aus deiner Trainingswoche zu nehmen. Er gilt ab dem nächsten Montag und nur, wenn du ihn annimmst. Die Rückblicke kannst du unter Ich → Was dein Coach sich merkt löschen.'],
                    ['q' => 'Meldet sich der Coach auch von selbst?',
                     'a' => 'Ja, in drei Fällen: wenn drei Tage lang kein Training kam, obwohl etwas geplant war (dann fragt er, ob alles okay ist), zwei Tage vor einem Rennen (mit dem Plan für den Renntag) und wenn eine harte Einheit ausgefallen ist (dann schlägt er vor, sie später in der Woche statt eines lockeren Laufs nachzuholen, du nimmst an oder lehnst ab). Höchstens einmal am Tag und dreimal in der Woche, nicht nachts und nicht in einer Trainingspause. Er ändert dabei nichts von selbst. Ausschalten kannst du es unter Ich → Einstellungen → Mitteilungen → „Coach meldet sich“.'],
                    ['q' => 'Sagt mir Zone3, was ich unterwegs essen und trinken soll?',
                     'a' => 'Ab 75 Minuten steht in den Details der Einheit und im Telegram-Briefing, wie viel Kohlenhydrate pro Stunde sinnvoll sind (30 bis 60 g ab Minute 45, bei über zweieinhalb Stunden 60 g) und dass du nach Durst trinkst. Ist es heiß (ab 25 Grad laut Vorhersage für deinen Ort) oder fährst du auf der Rolle, kommt ein Hinweis zum Trinken mit Elektrolyten dazu, schon ab 45 Minuten. Darunter steht nichts. Das sind feste Regeln ohne KI, ohne Körpergewicht und ohne Markenempfehlung.'],
                    ['q' => 'Geht Zone3 auch ohne Internet?',
                     'a' => 'Zum Ansehen ja: Heute, Plan, Aktivitäten und Ich zeigen den zuletzt geladenen Stand, oben bzw. unten steht „Offline“ mit der Uhrzeit. Tagesform, abgehakte Einheiten und „Wie lief’s?“ kannst du auch ohne Netz eintragen, sie bleiben auf deinem Gerät und gehen von selbst raus, sobald du wieder online bist. Coach-Chat und Änderungen am Plan brauchen Internet. In der iPhone-App geht das ab der nächsten App-Version.'],
                    ['q' => 'Geht es auch ohne Uhr?',
                     'a' => 'Ja. Plan, Coach und Tagesform funktionieren auch so, erledigte Einheiten hakst du im Plan ab. Ältere Läufe kannst du als FIT-Datei hochladen. Mit einer Uhr wird es genauer, weil Zone3 dann Pace, Puls und Erholung sieht.'],
                ],
            ],
            [
                'id' => 'freunde',
                'title' => 'Freunde',
                'items' => [
                    ['q' => 'Kann ich mit Freunden trainieren?',
                     'a' => 'Ja. Über den Knopf „Freunde“ auf Heute verbindest du dich mit anderen, die Zone3 nutzen. Ihr seht gegenseitig, was ihr erledigt habt, könnt reagieren, kurz kommentieren und euch vor einer Einheit anfeuern. Die Anfeuerung kommt am Morgen der Einheit an. In der Bestenliste zählt die Plantreue, also wie viel vom eigenen Plan jemand geschafft hat, nicht das Tempo.'],
                    ['q' => 'Wie verbinde ich mich mit jemandem?',
                     'a' => 'Unter Freunde → Freunde findest du deinen Link, einen QR-Code und deinen Freundescode. Schick den Link weiter, lass den QR-Code scannen oder gib den Code durch. Wer ihn öffnet und „Verbinden“ drückt, ist mit dir verbunden. Eine Suche nach Namen gibt es bewusst nicht: niemand findet dich, dem du den Link nicht gegeben hast. Trennen und blockieren kannst du jederzeit.'],
                    ['q' => 'Was sehen meine Freunde von mir?',
                     'a' => 'Deinen Namen, dein Profilbild und deine erledigten Einheiten mit Art, Strecke, Zeit und Tempo. Das Teilen, die Zahlen und die Bestenliste kannst du unter Freunde → Sichtbarkeit abschalten, einzelne Einheiten auch. Deinen Plan sehen Freunde nur, wenn du ihn je Freund freigibst; die Vorgabe ist „Nichts“. Nie sichtbar sind Tagesform, Erholungswerte, Puls, die Strecke auf der Karte, deine Gespräche mit dem Coach und der Grund einer Pause.'],
                    ['q' => 'Können wir zusammen laufen?',
                     'a' => 'Ja. Mit „Zusammen laufen“ planst du einen Lauf mit Tag, Uhrzeit und Treffpunkt und lädst Freunde ein. Wer zusagt, bekommt die Einheit mit seinen eigenen Tempi in den Plan; sagt er wieder ab, steht der Plan wie vorher da. Auf dem Treffpunkt steht ein gemeinsamer lockerer Tempobereich, nie das Tempo eines Einzelnen. Als offener Lauf bekommt er einen Link, über den auch Leute ohne Konto mit ihrem Vornamen zusagen können.'],
                    ['q' => 'Was ist eine Crew?',
                     'a' => 'Eine feste Gruppe aus 3 bis 12 Freunden mit einem gemeinsamen Wochenziel: wie viel Prozent ihrer geplanten Einheiten die Crew zusammen schafft. Kilometer und Tempo spielen keine Rolle, und wer krank ist oder pausiert, zählt nicht gegen die Crew. Jede Crew hat einen Chat für kurze Nachrichten. Gründen und beitreten kannst du unter Freunde → Crew.'],
                ],
            ],
            // Punkte erst ab dem großen Update (`big_update`, BigUpdate::live()):
            // vorher sieht sie nur, wer die Vorschau hat.
            [
                'id' => 'punkte',
                'title' => 'Punkte',
                'items' => [
                    ['q' => 'Wofür gibt es Punkte?', 'big_update' => true,
                     'a' => 'Für Plantreue, nie für Kilometer oder Tempo: für jede erledigte Einheit aus deinem Plan, mehr, wenn du den Ablauf triffst, und einen Bonus, wenn du jede geplante Einheit einer Woche schaffst. Dazu Punkte für die Tagesform, fürs Anfeuern, für gemeinsame Läufe und das Crew-Ziel, ein paar für eine Einheit ohne Plan (höchstens eine am Tag) und viele für eine Bestzeit oder ein Rennen. Abgezogen wird nie: krank, Pause oder eine ausgelassene Einheit bringen nichts und nehmen nichts. Gezählt wird ab dem 1. Dezember 2026. Deine Punkte stehen unter Ich → Punkte.'],
                    ['q' => 'Was mache ich mit den Punkten? Kostet etwas Geld?', 'big_update' => true,
                     'a' => 'Mit Punkten holst du dir im Shop Teile für deinen Avatar, richtest deinen Trainingsraum und deinen Trainingsplatz ein und verbesserst dein wichtigstes Teil (Laufschuhe, Laufräder, Schwimmanzug) in Stufen, alles unter Ich → Punkte. Das ist reine Optik und ändert nichts am Training. Punkte lassen sich nicht mit Geld kaufen, nicht auszahlen und nicht übertragen. Ausgeben senkt deine Stufe nie, Stufen sinken überhaupt nie.'],
                    ['q' => 'Was sehen meine Freunde davon?', 'big_update' => true,
                     'a' => 'Freunde und deine Crews sehen deinen Avatar, deinen Raum, deinen Platz und ab Stufe 5 deine Stufe als Startnummer, dazu, was du neu geholt hast. Deinen Punktestand sieht nur du.'],
                ],
            ],
            [
                'id' => 'geraete',
                'title' => 'Uhren und Apps',
                'items' => [
                    ['q' => 'Welche Uhren und Apps funktionieren?',
                     'a' => ($suunto ? 'Garmin, COROS, Suunto und Polar' : 'Garmin, COROS und Polar') . ', die Apple Watch und Apple Health über die iPhone-App, Zwift über intervals.icu und jede Uhr, die FIT-Dateien schreibt. Den Coach erreichst du auch über Telegram, deinen Plan kannst du als Kalender abonnieren.'],
                    ['q' => 'Kommen die Einheiten auf meine Uhr?',
                     'a' => 'Bei Garmin automatisch für die nächsten sieben Tage, bei COROS für heute und morgen' . ($suunto ? ', bei Suunto als SuuntoPlus Guides für die nächsten sieben Tage' : '') . ', auf der Apple Watch über die iPhone-App. Radeinheiten landen über intervals.icu in Zwift, ROUVY oder MyWhoosh. Polar liefert nur Daten an Zone3, Einheiten kann Zone3 dort nicht hinschicken.'],
                    ['q' => 'Wie kommen meine Radeinheiten in Zwift, ROUVY oder MyWhoosh?',
                     'a' => 'Über intervals.icu, das alle drei Apps beliefert. So geht es: 1. Leg dir ein kostenloses Konto bei <a href="https://intervals.icu" target="_blank" rel="noopener noreferrer">intervals.icu</a> an. 2. Verbinde dort in den Einstellungen deine Rad-App und schalte das Hochladen geplanter Workouts ein. 3. Verbinde in Zone3 unter <a href="/mehr/geraete">Ich → Geräte &amp; Apps</a> intervals.icu, dort steht auch die Anleitung. Ab dann legt Zone3 jede Radeinheit sieben Tage voraus in deinen intervals-Kalender, und du findest sie in deiner Rad-App bei den Workouts des Tages. Nach der Fahrt kommt sie zurück und hakt die Einheit ab.'],
                    // ROUVY direkt erst, wenn die App bei ROUVY eingerichtet ist.
                    ...(app(\App\Services\Rouvy\RouvyClient::class)->configured() ? [
                        ['q' => 'Geht ROUVY auch ohne intervals.icu?',
                         'a' => 'Ja. Verbinde ROUVY unter <a href="/mehr/geraete">Ich → Geräte &amp; Apps</a> direkt. Zone3 legt dann jede Radeinheit sieben Tage voraus in deine ROUVY-Workouts, mit dem Tag, an dem sie geplant ist. Nach der Fahrt kommt sie zurück und hakt die Einheit ab.'],
                    ] : []),
                ],
            ],
            [
                'id' => 'daten',
                'title' => 'Deine Daten',
                'items' => [
                    ['q' => 'Welche Daten liest Zone3?',
                     'a' => 'Was es für deinen Plan braucht: deine Trainings (Strecke, Dauer, Pace, Puls, Runden) und, wenn du es erlaubst, deine Erholung von der Uhr (Schlaf, HRV, Ruhepuls). Dazu deine Angaben im Profil, deine Tagesform und deine Nachrichten an den Coach. Zyklusdaten, Gewicht und Kontakte liest Zone3 nie.'],
                    ['q' => 'Wozu braucht Zone3 meine Gesundheitswerte?',
                     'a' => 'Damit der Plan zu deinem Körper passt. Sinkt deine HRV über Tage oder steigt dein Ruhepuls, schlägt der Coach eher eine leichtere Einheit vor oder zieht die Entlastungswoche vor. Gesundheitswerte überträgt Zone3 nur mit deiner ausdrücklichen Einwilligung beim Verbinden.'],
                    ['q' => 'Wer bekommt meine Daten?',
                     'a' => 'Für Plan, Auswertungen und Antworten des Coachs schickt Zone3 den Ausschnitt deiner Daten, den die Aufgabe braucht, an OpenAI. OpenAI verarbeitet sie in unserem Auftrag, dafür gibt es einen Vertrag nach Art. 28 DSGVO. E-Mail-Adresse und Passwort gehen nicht mit. Die übrigen Dienste, etwa die Uhrenhersteller, die du selbst verbindest, stehen vollständig in der <a href="/privacy">Datenschutzerklärung</a>.'],
                    ['q' => 'Trainiert OpenAI seine KI mit meinen Daten?',
                     'a' => 'Nein. Zone3 hat das Teilen von Daten mit OpenAI zu Trainingszwecken abgeschaltet. Deine Daten werden weder von uns noch von OpenAI zum Training von KI-Modellen verwendet.'],
                    ['q' => 'Wo liegen meine Daten?',
                     'a' => 'Auf einem Server von netcup in Deutschland. Dort laufen Anwendung und Datenbank.'],
                    ['q' => 'Verkauft Zone3 Daten oder zeigt Werbung?',
                     'a' => 'Nein. Keine Werbung, kein Verkauf von Daten, keine Tracking- oder Analysedienste. Andere Nutzer sehen deine Trainings nicht, außer du teilst selbst etwas, etwa einen Live-Tracking-Link oder ein Workout.'],
                    ['q' => 'Wie trenne ich eine Uhr oder nehme meine Einwilligung zurück?',
                     'a' => 'Unter Ich → Geräte & Apps tippst du die Uhr oder App an und trennst sie mit einem Tipp. Damit endet auch deine Einwilligung, und Zone3 löscht die Erholungswerte, die von dort kamen. Ob übernommene Trainings bleiben, hängt vom Anbieter ab, das steht in der <a href="/privacy">Datenschutzerklärung</a>.'],
                    ['q' => 'Wie lösche ich mein Konto?',
                     'a' => 'Unter Ich → Einstellungen → Konto → Konto löschen. Alle deine Daten werden sofort und endgültig gelöscht, auch die Protokolle der KI-Anfragen. Verbundene Uhren meldet Zone3 vorher ab. Übrig bleibt nur eine Zeile ohne Namen und Mail: wann gelöscht wurde, von wem, und dein Grund, falls du freiwillig einen angibst.'],
                ],
            ],
        ];

        // `big_update`: erst ab dem großen Update, auch nicht im FAQPage-Markup.
        // Anders als `web_only` (Blade blendet nur in den Apps aus) fehlt die
        // Frage vorher ganz.
        $live = app(\App\Services\Release\BigUpdate::class)->live();
        $groups = array_map(fn (array $group) => [
            ...$group,
            'items' => array_values(array_filter($group['items'], fn (array $item) => $live || empty($item['big_update']))),
        ], $groups);

        return array_values(array_filter($groups, fn (array $group) => $group['items'] !== []));
    }

    /** schema.org FAQPage für Suchmaschinen. */
    public static function structuredData(): array
    {
        $entities = [];
        foreach (self::groups() as $group) {
            foreach ($group['items'] as $item) {
                $entities[] = [
                    '@type' => 'Question',
                    'name' => $item['q'],
                    'acceptedAnswer' => ['@type' => 'Answer', 'text' => strip_tags($item['a'])],
                ];
            }
        }

        return ['@context' => 'https://schema.org', '@type' => 'FAQPage', 'mainEntity' => $entities, 'inLanguage' => 'de'];
    }
}
