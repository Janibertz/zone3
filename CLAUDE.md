# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## Commands

```bash
# Development (runs Laravel + queue + logs + Vite concurrently)
composer dev

# Build frontend
npm run build

# Run tests
composer test          # clears config cache, then PHPUnit
php artisan test --filter TestName   # single test
```

**Browser-Tests** (seit 15.11.2026, `tests/e2e`, Playwright): `npm run e2e` legt eine frische SQLite-Datenbank (`database/e2e.sqlite`) mit dem Testkonto an (`php artisan testdev:create`, `testdev@zone3.test` / `testdev-passwort`, nicht in der Produktion) und klickt die Kernseiten am iPhone 14 und am Desktop durch. Jeder Test schlägt fehl bei einem JS-Fehler, einem Konsolenfehler oder einer Antwort ab 500. Vorher `npm run build`. Das Konto ist **bewusst nicht** das Demo-Konto für Apples Prüfung (`demo:create`, Jan) — es baut den Plan zwar über denselben Befehl, heißt aber anders und hat eigene Läufe und eine Coach-Nachricht. `tests/e2e/env.sh` leert jeden Schlüssel (OpenAI, Telegram, Garmin …), Jobs bleiben ohne Worker in der Tabelle; eine lokale `.env` mit echten Schlüsseln schadet also nicht. Auf GitHub läuft das als eigener Workflow **„Browser-Tests“** (`.github/workflows/e2e.yml`) neben CI: rot heißt Warnung per GitHub-Benachrichtigung, **kein** Deploy-Stopp (Jan). Screenshots aller Seiten hängen als Artefakt `playwright-report` am Lauf. Eine neue Kernseite bekommt einen Test in `tests/e2e/smoke.spec.js`; Texte mit `visible()` suchen, weil Seitenleiste und Tab-Leiste beide im DOM stehen.

**Ein Test mit festen Daten braucht eine feste Gegenwart.** `LongRunLadderTest` rechnete mit `RACE_DAY = 2026-09-27` und reichte `TODAY` an den Dienst durch — die Prüfung „liegt das Rennen in der Zukunft" fragte aber weiter die echte Uhr. Am 02.10.2026 war der Renntag vorbei, `LongRunPlanService::forEvent()` lieferte `null`, und **elf Tests fielen auf einmal um, ohne dass jemand Code angefasst hatte**. `Carbon::setTestNow()` in `setUp()`, zurückgesetzt in `tearDown()`. Wer feste Daten verwendet und die Uhr laufen lässt, schreibt eine Zeitbombe mit Datumsstempel.

**Tests never talk to the network.** `Tests\TestCase::setUp()` calls `Http::preventStrayRequests()`, and it is there for a reason: `QUEUE_CONNECTION` is `sync` under test, so every `dispatch` runs immediately — a test that imported an activity ran `GenerateSessionReviewJob`, which calls OpenAI with the live key. `Http::fake()` with a URL pattern does **not** catch that; anything not matching the pattern goes out for real. The only visible sign was two tests taking four seconds instead of twenty milliseconds. A test that needs a call fakes it explicitly.

## Local development

Laragon's MySQL is the local database. Import a Coolify dump into `zone3`, point `.env` at it, and **null the live tokens immediately** — a production dump carries working Strava and Garmin credentials:

```sql
UPDATE strava_accounts SET access_token='', refresh_token='';
UPDATE users SET password='', remember_token=NULL;
DELETE FROM garmin_connections;  -- verschluesselte Tokens; ein leerer String liesse sich nicht entschluesseln
UPDATE push_subscriptions SET public_key='', auth_token='';
```

Local and production run the same schema; `php artisan migrate` after importing an older dump.

Develop and verify against the local copy, then push to `main`. Two things only real data can answer: `plan_revisions.corrections` (what the validator keeps having to fix) and `ai_logs.full_prompt` / `full_response` (what the model actually returns for a given prompt). Reading the prompt tells you what *should* go wrong; these tell you what does.

`.env` holds a live `OPENAI_API_KEY`. Any command that reaches a generator spends real money — mock `OpenAIClient` when you only need the prompt.

## Deployment

Deploy via **GitHub → Coolify** (push to `main` branch triggers deploy, ~2 minutes). No local dev server and no local database — `startup.sh` is the container entry point and handles migrations, seeding, cache, queue worker and scheduler automatically.

**One queue worker**, consuming `default,imports`. Everything that talks to OpenAI runs there — plan generation (30-70 s, sometimes minutes), reviews, threshold pace, predictions — with `--timeout=1800`. `imports` is in the list only to drain anything left over from the reverted webhook rework; nothing writes to it any more.

The queue worker and scheduler both run as background loops inside the same container process (not systemd/supervisor). **The scheduler is `schedule:work`, not `schedule:run; sleep 60`** — that loop took 60 s plus run time per round, drifted, and every so often skipped a whole minute; a `dailyAt` command then simply did not run that day (04.11.2026: round at 04:29:59, next at 04:31, `garmin:refresh-tokens` missing, `perf:watch` reported it as overdue). Reading the container log: `schedule:run` lines carry Berlin time, `php artisan serve` lines UTC — an hour apart for the same second. The PHP dev server (`php artisan serve`) is the web process — **single-threaded by default**, so any slow synchronous request blocks the whole site. Heavy work (every OpenAI call) belongs in a queued job; the controller starts it and the frontend polls a status endpoint. `PHP_CLI_SERVER_WORKERS=8` in `startup.sh` is a safety net, not a substitute — and it only works with `serve --no-reload`. Without the flag Laravel logs `Unable to respect the PHP_CLI_SERVER_WORKERS … Only creating a single server`, and until 04.11.2026 that is exactly what production ran: one process.

## Architecture

**Zone3** is an AI-powered endurance training platform: Laravel 13 + Vue 3 + Inertia.js. Users connect Strava, set race goals, and get AI-generated training plans. OpenAI drives plan generation, threshold pace calculation, coach chat, and daily messaging.

Strava delivers **all** activity types. Counting and display are multi-sport (fixed filter: Alle · Laufen · Rad · Schwimmen); **plan generation is running-first** — threshold pace, weekly volume and the long-run ladder all filter `type = 'Run'`. The one exception is the bike (Zwift): it can replace easy runs and one interval session per week (see „Rad / Zwift"). Swim is not planned.

**Mobile first.** Zone3 is used as a PWA from the iPhone home screen; desktop is explicitly secondary. Anything pinned to a screen edge needs the safe-area utilities in `resources/css/app.css` (`pt-safe-banner`, `pt-mobile-header`, `pb-safe-tabbar`, `pb-safe-sheet`). In standalone mode there is no browser chrome — `top-0` really does sit under the Dynamic Island.

### Die Plattformschicht — was eine Webseite von einer App unterscheidet

Am 09.10.2026 gegen Emil Kowalskis `mobile-native`-Regeln geprüft (`.agents/skills/`). Safe areas, `-webkit-tap-highlight-color`, `touch-action: manipulation` und 16px-Felder waren schon richtig. Fünf Lücken waren es nicht:

- **`future.hoverOnlyWhenSupported: true`** in `tailwind.config.js`. Berührung kennt kein Hover, also fälscht der Browser eines: der erste Tipp setzt `:hover` und **lässt es stehen**, bis woanders getippt wird — ein Knopf mit `hover:scale-105` bleibt nach dem Antippen vergrößert. Zone3 hatte **44 Hover-Utilities** (346 Verwendungen in 60 Dateien), alle ungegatet. Eine Zeile legt sie hinter `@media (hover:hover) and (pointer:fine)`. Tailwind setzt beide Bedingungen; `(pointer: fine)` schließt Stylus-Geräte aus, die Hover behaupten. Druckfeedback läuft unabhängig über `:active`.
- **Zoom ist wieder erlaubt.** Hier stand `maximum-scale=1, user-scalable=no` mit der Begründung „Zone3 ist eine App" plus dem Zusatz, iOS ignoriere es ohnehin. Der Zusatz stimmt — iOS Safari missachtet beides seit iOS 10 absichtlich, damit Pinch-Zoom als Bedienhilfe bleibt. Android Chrome hält sich daran. Die Zeile hatte also auf der Hauptplattform keine Wirkung und auf der anderen nur die, jemandem das Vergrößern zu verbieten. Die Ursache des Zoom-Sprungs ist unabhängig behoben (16px unter 640px).
- **`theme-color` war die Markenfarbe.** `#6366f1` Indigo, während die Seite `#f9fafb`/`#09090e` ist. `useDarkMode.js::apply()` korrigierte es — aber erst wenn Vue läuft, und beim Start vom Homescreen ist genau der erste Frame der, in dem man die Statusleiste ansieht. Das Theme-Skript steht jetzt **hinter** dem Meta-Tag und setzt es synchron mit der `dark`-Klasse. Drei Stellen müssen dieselben Farben benutzen: Blade, Skript, `useDarkMode.js`.
- **`user-select: none` + `-webkit-touch-callout: none` auf Bedienelementen.** Langdruck markierte die Beschriftung eines Knopfs; bei Links kam das Teilen-Menü. Nur auf Bedienelemente — Paces, Fehlermeldungen und Adressen muss man kopieren können, `user-select: none` auf `body` wäre ein Defekt.
- **`-webkit-text-size-adjust: 100%`** gegen Schriftvergrößerung im Querformat, und **`overscroll-behavior-y` auch auf `html`** (auf iOS kommt der Überzug vom Wurzelelement, nicht von `body`).

**Zwei Dinge bewusst NICHT angefasst:**

- **`overscroll-behavior` bleibt auf der y-Achse.** Die Regel legt `overscroll-behavior: none` nahe; auf x genommen verschwindet unter Android Chrome die Zurück-Wischgeste. Das Symptom betrifft Pull-to-Refresh und den senkrechten Überzug — dort gehört die Sperre hin, nicht weiter.
- **Die 19 × `min-h-screen` (= `100vh`) bleiben.** Die Regel sagt `100dvh` für eine App-Hülle, und das gilt, wenn unten etwas angeheftet ist. Zone3s Tabbar ist `fixed inset-x-0 bottom-0` mit `pb-safe-tabbar` — sie sitzt am Viewport, nicht an der Hülle, also kostet `100vh` hier höchstens etwas Scrollhöhe. 19 Stellen ohne Gerät zu ändern wäre Churn ohne nachweisbaren Gewinn.

**Was ein Gerät braucht:** Keine dieser Korrekturen lässt sich in Chromes Geräteemulation nachweisen — klebendes Hover, der Tap-Highlight, der Zoom-Sprung, Overscroll und die Statusleiste sind Verhalten echter Hardware. Verifiziert ist, dass die Deklarationen im Build und im gerenderten `<head>` ankommen. Ob das klebende Hover weg ist, sagt dir erst das iPhone.

### Optik — Apple-nativ (seit 15.10.2026)

Die enduco-Richtung (weiße Karten, Indigo, Ambient-Wash) ist nach zwei Monaten Benutzung durchgefallen: *wirkt nicht wie eine App, zu blass, die Zahlen gehen unter, jede Seite sieht anders aus*. Neue Richtung, vorher als Mockup abgenommen: **iOS Health/Fitness**.

- **Farben sind die iOS-Systemfarben** in `resources/css/app.css` (`--z-*`), wo sie Kontrast halten, sonst deren dunklere Varianten (Blau `#0071E3` statt `#007AFF`, weil Weiß auf `#007AFF` nur 4,0:1 hat). Grund `#F2F2F7` / `#000000`, Karten `#FFF` / `#1C1C1E`, **kein Schatten, kein Rahmen**. `form` (pink) und `fitness` (lila) sind Kennzahl-Farben wie in Health: die Farbe sitzt auf dem **Label**, die Zahl bleibt schwarz.
- **Inter mit optischer Größe** (seit 28.10.2026, aus den Story-Slides; vorher Systemschrift): selbst gehostet über `@fontsource-variable/inter/opsz.css`, kein Google-Server. Ab etwa 32 px nimmt der Browser von selbst den Display-Schnitt. `font-rounded` heißt weiter so, ist aber jetzt Inter mit `tabular-nums` statt SF Pro Rounded. Kennzahlen groß, Einheit klein und grau daneben. Large Titles extra fett mit `tracking-[-0.035em]`.
- **Trainingskarten wie die Story-Karte** (Jan: „Man sieht auf den ersten Blick was einen erwartet ohne viel Text"): Typ farbig oben, Titel, drei große Zahlen, darunter die Abschnitte als Zeilen mit Farbbalken (`stepRows()` in `useSessionTypes.js`). **Keine Beschreibung auf der Karte** — die steht in den Details. Auf der Planseite öffnet die ganze Karte die Details; „Eigenes Workout", „Kein Training", „Löschen" und „AI Reset" stehen dort statt als Knopfreihe unter jeder Karte.
- **Typo-Skala nach iOS:** Large Title 34/41 für Hauptseiten (`PageHeader`, Datum als `eyebrow` darüber), Title 1 28 für Detailseiten, Abschnitte 22 fett (`SectionHeader`), Fließtext 17/15, Fußnoten 13. Keine gesperrten 10px-Versalien als Labels.
- **Aktionen neben Überschriften** sind `AppButton variant="plain"` — Akzent-Text, keine graue Pille. `primary` ist Akzent gefüllt, nicht mehr schwarz.
- **Leisten** oben und unten sind Material (`bg-*/80 backdrop-blur-xl`). Tabs: Heute · Plan · Kalender · Aktivitäten · Mehr. Profil ist der Avatar oben rechts, Abmelden und „Hilfe & Feedback" stehen auf der Mehr-Seite — der schwebende Hilfe-Knopf ist weg (Android-Muster, lag auf Text).
- **Schwebende Leiste mit Coach-Knopf (seit 10.11.2026,** Jan nach einem Video einer anderen Lauf-App, Mockup „Zone3 Ideen aus Kotcha“): am Telefon vier Tabs (Heute · Plan · Kalender · Aktivitäten) in einer Pille über dem Home-Indikator (`bottom-floating-tabbar`), daneben ein runder Akzent-Knopf, der den Coach-Chat öffnet. **„Mehr“ ist der Avatar oben rechts**; der Coach-Knopf in der Kopfleiste ist weg. Am Desktop bleibt die Seitenleiste mit Mehr. **Geräte & Apps** sind Kacheln (`Components/Settings/DeviceTiles.vue`) auf einer eigenen Seite `/mehr/geraete` (`More/Devices.vue`), auf Mehr nur eine Zeile unter Verbindungen mit der Zahl der verbundenen (Jan: Kacheln mitten in der Liste wirkten unstimmig; Stand aus `MoreController::deviceStatus()`, Apple-Logik in `useDeviceStatus.js`): eigene Uhr-Zeichnungen mit dem offiziellen Logo darunter (seit 04.12.2026, siehe „Herstellerlogos“), **keine Produktfotos**; Apple Watch und Apple Health sind eine Kachel (das eine legt den Plan auf die Uhr, das andere liest — kein Zusammenhang). Die Kacheln springen zu den Ankern `conn-garmin|coros|apple|strava` im Profil, die FIT-Kachel zu den Aktivitäten.
- **Redesign nach Mockups (28.10.2026, Canvas „Zone3 App-Redesign“, von Jan abgenommen), Paket 1 von 3:** „Heute“ ohne Begrüßungskarte und ohne täglichen KI-Spruch (die Karte erscheint nur noch für eine Bestzeit oder die fehlende Tagesform, das Wetter steht in der Datumszeile); Woche als Punktleiste aus `weekPlan` (Typfarbe, voll = erledigt, Ring = heute) mit gelaufenen gegen geplante Laufkilometer; Aktivitäten als gruppierte Liste; die Module „Monat“, „Neues Ziel“ und „Streak · Form · Tagesform“ sind weg. Planseite: großer Titel, Aktualisieren als Symbol, oben Phase (`PeriodizationService::segments()`) und Prognose, darunter Wochen mit Summe und Tage als kompakte Zeilen; alles Weitere in den Details, die Aktionen dort als gruppierte Liste. **Zahlen auf Deutsch** (`toLocaleString('de-DE')`: 10,5 km, 1.160 m) und Zeiten wie eine Uhr (46:22). Paket 2 siehe unten, Paket 3 (Rest) folgt.
- **Paket 2 von 3 (28.10.2026):** Zahlen formatiert jetzt `Composables/useFormat.js` (`fmtNum`, `clock`, `speedOf`, `distanceOf`) — neue Seiten benutzen das statt eigener Formatierer. **Aktivitäten** nach Wochen gruppiert, Filter nach Sportart-Gruppe (`StatisticsController::SPORT_TYPES`, der alte `type=Run` traf keine Trail-/Laufbandläufe), Seiten werden angehängt (`Inertia::merge`), die Wochensumme rechnet der Server über die ganze Woche. **Aktivität:** Karte oben, drei große Zahlen, Coach-Review, Runden als Balken in Zonenfarbe (Z1 grau, Z2 grün, Z3 blau, Z4 orange, Z5 rot), Zeit je Zone als Band. **Kalender:** ein Punkt je Tag in Typfarbe (voll = erledigt), Phasenstreifen aus `segments()`, ein Tagesbereich statt zwei; erledigte Einheiten kommen jetzt mit (sie färben den Tag), an Tagen mit Aktivität zeigt der Tag die Aktivität. **Statistik:** Woche/Monat/Jahr, Hauptzahl gegen den vorigen Zeitraum **bis zum selben Tag**, Pace unter „Alle“ nur über Läufe, Locker/Hart aus `IntensityDistributionService`, Bestzeiten über alle Zeit. Pace-Trend und „Höhepunkte“ sind dabei weggefallen.
- **Paket 3 von 3 (28.10.2026):** **Mehr** ist eine Seite (`/mehr`, `MoreController`) statt eines Sheets: iOS-Einstellungsliste, rechts grau der Stand (VDOT, verbunden/aus, Erinnerungszeit), die Zeilen führen per `/profile?section=…` direkt in den Abschnitt (Zurück führt dann nach Mehr). Der Mehr-Tab bleibt auf allem aktiv, was von dort aus erreicht wird (`MORE_ROUTES` im Layout). **Rennen:** das Rennen des aktiven Plans (sonst das nächste) groß mit Countdown, Ziel, Prognose (`RacePredictionService::forVdot`, ohne Modellaufruf) und Zielpace, darunter „Danach" und „Gelaufen" (mit Ergebnis gegen Ziel); Bearbeiten und Löschen nur noch im Detail-Sheet, der A/B/C-Filter ist weg. **Workouts:** Karte mit Typ, zwei Zahlen und Strukturband in Zonenfarben, Aktionen per Tipp im Sheet; im Band zählen Strecken mit 5:00/km als Zeit, sonst drückten Meter die Minuten weg. **Builder:** Abbrechen · Titel · Sichern, Zusammenfassung mit Band oben, Abschnitte als Zeilen (Tipp klappt den Editor auf), „Abschnitt hinzufügen" als Liste. **Interview** als Vollbild ohne Tab-Leiste, Weiter unten fest. **Tagesform:** zehn Segmente je Skala statt Schieberegler — die Skala bleibt 1–10, so steht sie in der Datenbank und in den Prompts. **Coach-Chat** wie Nachrichten (seit 11.11.2026, Mockup „Zone3 Coach-Chat wie iMessage“, Jan): am iPhone Vollbild, am Desktop Panel rechts. Der Kopf (Zurück, Avatar mittig, Tipp = Verlauf/Gemerktes löschen) bleibt bei offener Tastatur stehen — `syncViewport()` legt das Panel auf `visualViewport`, weil Safari und WKWebView die Seite sonst hochschieben. Blasen mit Spitze und Gruppen (Spitze nur an der letzten, ausgeschnitten mit `--chat-bg`), Uhrzeit als Zeile ab 30 min Abstand, je Nachricht per Wischen nach links bzw. Hover; „Zugestellt“, drei Punkte, „Neue Nachricht“ statt Sprung beim Lesen weiter oben. Vorschläge als Blase mit Annehmen/Ablehnen, Entscheidung und Änderungen des Coaches als graue Systemzeilen. Fragen hinter dem Plus-Knopf, offen nur im leeren Chat. Return = neue Zeile am Telefon, Enter sendet am Desktop. Was der Coach von sich aus ändern will, schlägt er vor (siehe „Eigene Ideen sind Vorschläge“).
- `theme-color` steht weiterhin an drei Stellen (Blade-Meta, Blade-Skript, `useDarkMode.js`) plus `public/manifest.json` — alle vier auf `#f2f2f7` / `#000000`.

### Momente mit Foto (seit 09.11.2026)

Jan nach dem neuen Anmeldebildschirm: „Ich will mit mehr Emotionen arbeiten.“ Mockups im Canvas „Zone3 Momente mit Emotion“, abgenommen. **Fotos nur an Momenten, nicht im Alltag**: Heute, Plan und Kalender bleiben Zahlen zuerst.

- **Rennen:** das Zielrennen als Foto-Karte (`public/images/moments/rennen.jpg`) mit großem Countdown und Fortschritt „Woche X von Y · Phase“ (`EventController::progress()`, Planstart aus `PeriodizationService::planBegan()`, nur mit Plan).
- **Neue Bestzeit:** Vollbild `Components/Moments/PersonalRecordMoment.vue` auf Heute, solange `pending_pr_activity_id` steht; Schließen = „gesehen“ wie vorher. Daten aus `BestEffortService::celebration()`: die längste geschlagene Distanz gegen die Bestzeit **vor** diesem Lauf; eine erste Zeit ist keine Bestzeit. Die Coach-Nachricht steht darunter, wenn sie schon da ist.
- **Story-Bild:** `Composables/useStoryImage.js` zeichnet 1080 × 1920 im Browser (Canvas, kein Server, kein Modell) und teilt per Web-Share mit Datei, sonst Download. Ob das Teilen aus der iOS-App heraus klappt, ist ungeprüft.
- **Startseite:** Foto im Aufmacher und hinter „Mitmachen“ (`feld.jpg`), Apple Watch / Apple Health neben Garmin und COROS — Apple Watch als Name, Apple Health mit dem Abzeichen „Works with Apple Health“ (seit 04.12.2026).
- Fotos von Unsplash (Unsplash-Lizenz, keine Namensnennung nötig), lokal gespeichert, ohne erkennbare Gesichter im Vordergrund und ohne Marken. Ein Foto mit Logo (361°) hat Jan geschickt, es ist bewusst nicht drin.
- **Woche geschafft** und **Rennen gelaufen** (Mockups 4 und 3): Vollbilder auf Heute aus `App\Services\Moments\MomentService`, ohne Modellaufruf, Hülle `Components/Moments/MomentScreen.vue`. Die Woche: jede Planeinheit (ohne Ruhetage, mindestens zwei) der letzten Woche erledigt, mit Punkten je Tag, Laufkilometern, Serie und einem Satz zur neuen Woche aus `PeriodizationService::forWeek()`. Das Rennen: in den sieben Tagen danach, sobald der Lauf da ist (an der Renneinheit, sonst der längste Lauf des Tages ab 90 % der Distanz); Zeit = `elapsed_time` gegen die Zielzeit. Immer nur ein Moment, Bestzeit vor Rennen vor Woche. Gesehen merkt sich das Konto (`users.moment_week_seen`, `moment_race_seen`, `POST /moments/seen`).
- **Noch kein Plan** (`Plan/Start.vue`, Foto `beine.jpg`) und der **Onboarding-Start** sind Fotomomente; die **Planseite** zeigt die Rennkarte mit Foto, Countdown und „Woche X von Y“ (`PeriodizationService::progress()`, vor einem späteren Start „Plan startet in N Tagen“).
- **Ideen aus dem Kotcha-Onboarding (10.11.2026, Jan: B, E, F):** **B** der Coach antwortet im Onboarding schon beim Eintragen (Ziel: Zielpace und Wochen bis zum Start; Verfügbarkeit: was die Woche trägt), feste Regeln in `Composables/useOnboardingFeedback.js`, kein Modellaufruf. **E** die Planseite zeigt den Planbau Schritt für Schritt (`Components/Plan/PlanBuildSteps.vue`): `GenerateEventTrainingPlanJob` meldet echte Stationen mit Zahlen aus dem Kontext über `App\Services\PlanBuildProgress` (Cache, `form` → `weeks` → `model` → `check` → `save`), `generate-status` liefert sie mit; nichts läuft nach der Uhr. **F** Teilen-Knopf auf der Rennkarte der Planseite, dasselbe Story-Bild (`useStoryImage.js`) mit Zielzeit, Tagen, Planwoche und Prognose.
- **„Als Nächstes“ und „Lauf teilen“ (10.11.2026, Mockup „Zone3 Kacheln und Lauf teilen“, Jan: „alles rein“):** auf Heute „Als Nächstes“ (`Components/Plan/UpcomingSessions.vue`) mit den nächsten geplanten Einheiten als wischbare Kacheln (ohne Ruhetage, ab morgen, höchstens 6 in 14 Tagen, `today.next` aus `TodayView`), die nächste harte Einheit mit Rand; Tipp öffnet die Details auf der Planseite (`?open=`). Auf der Aktivitätsseite „Teilen“ → `Components/Share/ShareRunSheet.vue`, gezeichnet von `Composables/useRunStory.js` im Browser: Foto (Vorlage oder **eigenes Foto, verlässt das Gerät nicht**), Route (Start und Ziel um 200 m gekürzt), Zahlen (hell, Zeit je Zone), Sticker (transparentes PNG). Eigenes Foto und „Kopieren“ → Instagram-Sticker hat Jan am 10.11. am iPhone bestätigt.
- **Mehr Leben auf Heute und im Plan (10.11.2026, Mockup „Zone3 mit mehr Leben“, Jan: „Das gefällt mir!!!! Übernehmen!“).** Jan fand App und Desktop „kalt, ohne Emotionen“. Damit ist die Regel „Fotos nur an Momenten“ für **Heute** aufgehoben: jede Planeinheit von heute steht als Foto-Aufmacher (`Components/Today/TodayHero.vue`, Foto je Typ aus `Composables/useMomentPhotos.js`: Tempo Straße, Intervall verwischte Läufer, locker Feld, lang Weg, Rennen Startfeld, Ruhetag Buch und Tasse, Kraft/Rumpf/Mobilität Studio, Rad (`sport_type` Ride/VirtualRide) Spinning-Rad vor rotem Bildschirm — seit 11.11.2026, Jan; Schwimmen (`sport_type` Swim) leeres Becken mit Paddles — seit 12.11.2026, Jan, oben abgeschnitten wegen adidas-Bannern, steht über `activityPhoto()` auch oben auf einer Schwimm-Aktivität ohne Strecke und ist dort die Teilen-Vorlage statt des Läufers; im Kraftfoto bleiben die Gerätemarken bewusst stehen, beim Rad sind die Schilder abgeschnitten. Das iOS-Widget hat eigene Fotos und kennt die neuen noch nicht), Typ als farbiger Chip, drei Zahlen, Ablauf als Band in Zonenfarben (`stepBand()` in `useSessionTypes.js`). Daneben (am Telefon darunter) **Rennkarte** mit Countdown (`RaceCard.vue`, auch für offene Ziele) und **ein Satz vom Coach** (`CoachLine.vue`) — beides aus `App\Services\Today\TodayExtras`, **ohne Modellaufruf**: zuerst gleicher Puls bei gleichem Tempo vor 3–6 Wochen (nur ein Rückgang von 3 bis 15 Schlägen, nur Straßenläufe, siehe Paket 5), sonst die Woche in Kilometern, sonst der Countdown. Die **Woche** sind farbige Säulen (Höhe = geplante Minuten, voll = erledigt, blass = geplant), neues Modul **„Zuletzt“**: die letzte Einheit der letzten 14 Tage (`TodayExtras::lastActivity()`, `LastActivityCard.vue`) — mit Strecke als leuchtende Route auf Dunkel (Pfad von `TodayExtras::sketch()` aus `Polyline::decode()`), ohne Strecke (Laufband, Zwift, Becken, Kraft) mit dem Foto der Einheit über `heroPhoto()` (Typ der verknüpften Planeinheit, sonst der Sport). Seit 17.11.2026 auch Rad, Schwimmen und Kraft (Jan); Gehen, Wandern und Yoga nicht. Zahlen je Sport aus `useFormat.js` (Strecke + Tempo, ohne Strecke Dauer + Sätze, dazu Puls). „Als Nächstes“ sind Fotokacheln, seit 11.11.2026 auch Kraft/Rumpf/Mobilität (Studiofoto, Jan). **Planseite am Desktop** (`Components/Plan/PlanDesktopOverview.vue`, unter `lg` unsichtbar): Fotoband mit Phasensatz, Ziel/Prognose/Tage und Phasenstreifen, „Diese Woche“ als sieben Karten (erledigt = ganz in Typfarbe, geplant = weiß mit Farbkante), „Die nächsten Wochen“ als gestapelte Balken; die Liste darunter heißt dort „Alle Einheiten“ und bleibt für Ziehen, Wischen und Details. Am Telefon bleibt die Rennkarte mit Foto. **Woche und Wochenbalken auch am Telefon** (seit 12.11.2026, Jan): `Components/Plan/PlanWeeksOverview.vue` steht im Desktop-Überblick und am Telefon unter der Rennkarte. Jeder Balkenabschnitt erklärt sich per Hover (Maus, Klick öffnet die Details) bzw. Antippen (Blase, zweites Tippen öffnet), darunter eine Legende nur mit den vorkommenden Farben. In Balken und Kacheln hat jede Farbe eine Bedeutung: Kraft/Rumpf/Mobilität grau, Alternativtraining (Rad, Schwimmen) lila gestreift — sonst glichen sie Tempo bzw. langem Lauf. Das Foto `lang.jpg` ist eine Kopie von `login/hero.jpg`. **Nachgezogen am selben Tag** (Jan: „Wenn du Mockups planst, dann bitte auch so umsetzen“): der Aufmacher steht auch **vor einem späteren Planstart** und für den **Vorschlag des Coaches** (`TodayView`: Planeinheit → eingeplante Einheit, sonst holt die Seite den Vorschlag; Knöpfe Einplanen/Leichter/Schwerer im Foto). Am Telefon reicht das Foto **randlos bis unter die Statusleiste** (`AuthenticatedLayout` mit `immersive`, die Kopfleiste blendet erst nach dem Foto ein), Datum, „Heute“ und Avatar stehen im Foto. Reihenfolge fest (seit 04.12.2026 siehe „Heute zeigt sechs Blöcke“). Der Coach-Satz sagt „Diese Woche steht“ nur, wenn der Plan die Woche bis Sonntag kennt. Vergleichsbilder Mockup/App in `heute-mockup/` der Projektdateien.
- **Slider auf Heute (17.11.2026, Jan, Mockup „Heute mit Slidern“):** der Aufmacher zeigt **alle Einheiten von heute**, geplant oder nicht (`TodayView`: übrige Einheiten des Tages plus Aktivitäten ohne Planeinheit über `TodayExtras::todayActivitySlides()`, ohne Gehen/Wandern/Yoga), offene zuerst, dann erledigte; eine Einheit, die nicht von heute ist, hinten. Erledigte zeigen die gemessenen Zahlen (`TodayExtras::withMeasured()`) und mit Route die Strecke auf Dunkel wie unter „Zuletzt“, ungeplante Läufe heißen im Chip „Laufen“. „Zuletzt“ sind die letzten 5 Aktivitäten egal wie alt (`lastActivities`, `recentActivities()`), die nächste Karte ragt herein, ältere als eine Woche tragen „Di 20.10.“. Beides über `Components/UI/SnapSlider.vue` (Scroll-Snap, Punkte bzw. `peek`, Pfeile nur mit Maus); eine einzige Folie zeigt weder Punkte noch Pfeile.
- **Einheiten als Höhenprofil, Soll/Ist (25.11.2026, Mockup „Zone3 Einheiten mit Profil und Soll/Ist“, Jan: „Geil so umsetzen!“, ausdrücklich nicht im Look der Vorlage).** `Components/UI/StepProfile.vue` zeichnet den Ablauf: Breite = Dauer, Höhe = Zone (`ZONE_HEIGHT` 0,3/0,45/0,65/0,85/1 in `useSessionTypes.js`, `stepProfile()` auf `stepBand()`), Farbe = Zone; `tone` zone/hero/light, `total` für zwei Profile auf einem Maßstab. Steht auf den Wochenkacheln (`PlanWeeksOverview`), in den Zeilen der Planseite (Telefon unter dem Titel, Desktop eigene Spalte), im Aufmacher (`TodayHero`, ersetzt das flache Band) und im Coach-Vorschlag auf Heute als vorher/neu: `coachRecommendation.before_steps`/`after_steps`, `after_steps` aus `SessionRecommendation::previewSteps()` — derselbe `fillSession()` wie `accept()`, auf einer Kopie, ohne Speichern (der gezeigte Ablauf ist genau der, der nach dem Annehmen gilt). **Soll und Ist** auf der Aktivitätsseite (`execution` aus `App\Services\Run\WorkoutExecution`, nur für eine geplante, verknüpfte Laufeinheit mit Schritten, kein Modell): Zuordnung **nur 1:1 über die Runden** (gleich viele Runden wie aufgefaltete Abschnitte, eine winzige Schlussrunde unter 60 s/200 m fällt weg; eine Einheit aus einem Abschnitt gegen die ganze Aktivität), sonst kein Soll/Ist — Autolap je km gibt also keins. Block im Pace-Bereich (Einzelpace ±5 % wie Garmin/Apple) = 100, je Sekunde zu langsam −8, **zu schnell erst ab 10 s und dann halb** (−4 je Sekunde, Status `quick` „etwas schneller“ ohne Abzug; Jan 01.12.2026, nur Belastungsblöcke), kürzer gelaufen zählt anteilig; gesamt Belastung nach Dauer 80 %, Ein-/Auslaufen 20 % (kostet nur, wenn > 10 s zu schnell). Der Wert steht **nicht** in der Coach-Nachricht. Tests: `WorkoutExecutionTest`. **Etappe 4 (25.11.2026, Jan):** Messpunkte alle 2 s in `activity_streams` (`StreamSampler`, spaltenweise `t`/`d`/`v`/`hr`/`alt`, keine GPS-Punkte), aus Garmin-Details und jeder FIT-Datei (COROS, Polar, Upload, intervals.icu, ROUVY) — Importer legen sie unter `ActivityStreamStore::KEY` in die Attribute, `ActivityImportService::store()` nimmt sie heraus; die erste Uhr-Quelle bleibt, **Strava nie**. Runden gelten nur, wenn jede ungefähr so lang ist wie ihr Abschnitt (Strecke ±25 %, Zeit ±35 %, `fits()`) — sonst (Autolap) legt `lapsFromStream()` die Abschnitte der Reihe nach auf die Messpunkte (`method = stream`), ein offener Abschnitt verhindert das. **Gemessen wird Laufzeit, nicht Uhrzeit** (01.12.2026, Sören mit COROS: Uhr im Einlaufen 18 min angehalten, Auslaufen nach 7 statt 15 min gestoppt — Zone3 verwarf die Uhr-Runden, legte die Blöcke nach Uhrzeit auf die Messpunkte und landete im Einlaufen, Score 20 statt ~100): `fits()` nimmt `moving_time` (Timer), Ein-/Auslaufen dürfen 20–300 % ihres Plans dauern (`EASY_FIT`), fehlt nur die letzte Runde (nach dem letzten Block gestoppt), zählt das Auslaufen als nicht gelaufen, und `lapsFromStream()` überspringt Lücken über 15 s in den Messpunkten (`activeTime()`, `PAUSE_GAP_SECONDS`). Die Fenster im Verlauf bleiben auf der Uhrzeit. Nachsehen: `/diagnose/activities/{id}` (Runden, Pausen, Soll/Ist). **Verlauf** auf der Aktivitätsseite (`Components/Activity/ActivityChart.vue`, `App\Services\Run\ActivityChart`): Pace (20 s geglättet)/Puls/Höhe, Zielband je Abschnitt aus `execution.windows`, gestrichelt die letzte erledigte Einheit mit demselben `workout_variant` (mit Messpunkten). Nicht in Prompts.
- **„Wie lief's?“ verlangt keine Bewertung** (Jan, 09.11.2026): × je Zeile, „Alle überspringen“, `training_sessions.rating_skipped_at`.

### Ratgeber und Blog (seit 11.11.2026)

Jan: „Ratgeber und Blog über Neuerungen von Zone3“. `/ratgeber` und `/blog` („Neu in Zone3“), je Liste und Beitrag, plus `/sitemap.xml` (in `robots.txt` eingetragen). **Blade statt Inertia** (`resources/views/content/`, eigener Vite-Eingang `resources/js/content.js` nur mit Schrift und `app.css`): zone3.run rendert Vue nur im Browser, und der Text soll im ersten HTML stehen. Ein Beitrag ist eine Markdown-Datei `resources/content/<ratgeber|blog>/<slug>.md` mit Kopf (`title`, `description`, `date`, `image`, `image_alt`) — kein Admin, Beiträge kommen per Commit. Ein Datum in der Zukunft hält ihn zurück. `App\Services\Content\Articles` liest (HTML im Markdown wird entfernt), `ArticleController` zeigt, Fließtext über `.z-prose` in `app.css`. Jeder Beitrag endet mit „Jetzt mitmachen“ auf `/login?ref=ratgeber|blog`, damit die Anmeldequelle zählt. Strava wird dort wie überall in der Werbung nicht genannt.

**FAQ** (`/faq`, seit 15.11.2026, Jan): dieselbe Blade-Hülle, Fragen und Antworten in `App\Services\Content\Faq` (mit FAQPage-JSON-LD), verlinkt aus Startseite, Login, Mehr (als echtes `<a>`, kein Inertia-Link), Onboarding-Schritt „Verbindungen“ (`#daten`) und Sitemap; Warteliste darf sie lesen. **Die Daten-Antworten müssen zu `Privacy.vue` passen** — wer dort etwas ändert, liest die FAQ mit. Kosten: „zurzeit kostenlos, ein Abo kann später kommen, wir sagen es offen an“ (Jan). WHOOP steht dort nicht (API Terms 5.2).

### Spenden über Ko-fi (seit 22.11.2026)

Jan, ohne Gewerbe: freiwillige Spenden für KI- und Serverkosten über `https://ko-fi.com/zone3run` (`resources/js/donate.js`, in PHP `Faq::DONATE_URL`). „Zone3 unterstützen“ steht auf Mehr (Gruppe Zone3), im Fuß der Startseite und als FAQ-Frage — **nur im Browser und in der Homescreen-App**. Apple und Google erlauben Spenden in Apps nur Gemeinnützigen; `isNativeApp()` blendet die Links aus, auf den Blade-Seiten setzt `layout.blade.php` die Klasse `native-app` und versteckt alles mit `data-web-only` (FAQ-Eintrag mit `web_only`). Spenden schalten nichts frei.

### Sprache und Fehlerseiten (seit 03.11.2026)

Bis zum Usability-Befund gab es kein `lang/`, und `APP_LOCALE` stand auf `en`: Login und jede Validierung meldeten sich auf Englisch („The age field is required.“). Jetzt liegen `lang/de/{auth,passwords,pagination,validation}.php` im Repo, `config/app.php` hat `de` als Vorgabe und `phpunit.xml` setzt es für die Tests. **In Coolify muss `APP_LOCALE=de` stehen**, sonst gewinnt die Umgebung. Feldnamen stehen in `validation.attributes` als Hauptwort („Alter fehlt.“); ein neues Formularfeld bekommt dort einen Eintrag, sonst steht der Spaltenname in der Meldung.

`resources/views/errors/` ersetzt Laravels englische Fehlerseiten (401–503) durch eine Karte im App-Stil mit „Zu Heute“. Bewusst ohne Vite: eine 500 kann gerade daran liegen, dass der Build fehlt.

### Impressum und Kontaktformular (seit 09.11.2026)

`/impressum` (öffentlich, auch für Konten auf der Warteliste) mit Kontaktformular als zweitem Kontaktweg nach § 5 DDG (Jans Wahl statt Telefonnummer). **Die Anschrift ist eine c/o-Adresse von „Dein Impressum“**, nicht Jans Wohnadresse; der Anbieter hat schriftlich bestätigt, dass sie für Website, App, Instagram und die Händleradresse im Apple-Developer-Konto gilt und Zustellungen nach § 171 ZPO annimmt. Name, Anschrift und Mail stehen **nur** in `resources/js/legal.js` — Impressum und Datenschutz lesen beide daraus. Die Wohnadresse kommt nirgends mehr hin. Nachrichten landen in `contact_messages`, die Mail geht an die Impressums-Adresse (`services.contact.address`, `CONTACT_MAIL_ADDRESS`, Vorgabe jan.anders@zone3.run — nicht an die Konto-Adressen der Admins), Reply-To = Absender; die Admins bekommen Push, Liste unter `/admin/contact`; erledigte werden dort gelöscht (so steht es in /privacy). Honigtopf-Feld `website`, `throttle:5,10`.

### Schwelle aus dem VDOT, Zone als Spanne (seit 03.11.2026)

**Die Schwelle, die der Athlet sieht, kommt aus dem VDOT** (Jan: „Überall die aus dem VDOT mit der Quelle“). `RunnerProfile::thresholdDisplay()` liefert Pace, Herkunft („aus 5 km in … am …“) und die gemessene, wenn sie abweicht, dazu `sources` (jede Quelle mit ihrer Schwelle, die geltende markiert). Heute, Mehr und Profil zeigen diese Zahl; **die Push nach einer Neuberechnung (`CalculateThresholdPaceJob::pushBody()`) nennt ebenfalls die geltende Zahl mit Quelle und kommt nur, wenn sich diese ändert** (seit 17.11.2026, vorher meldete sie die gemessene, auch wenn sie nicht galt); `threshold_speed` bleibt die gemessene Eingabe und eine der drei VDOT-Quellen. Vorher standen drei Schwellen nebeneinander (gemessen 4:35, Zonen aus dem VDOT, Tempolauf).

**Zone einer Einheit = Spanne der Belastungsabschnitte** (`zoneSpan()` in `useSessionTypes.js`): ein langer Lauf mit Renntempo ist „Zone 2–4“, nicht „Zone 2“. Abschnitte tragen die Zonenfarbe (`ZONE_BAR`, dieselbe wie bei den Runden), die große Pace oben ist die des härtesten Abschnitts. Der Uhr-Knopf in den Details richtet sich nach der Verbindung (`auth.garminSync`): mit Garmin-Abgleich steht dort „Steht automatisch auf deiner Garmin-Uhr“, ohne Garmin die Apple Watch und „Garmin-Uhr verbinden“. Das Athletenprofil hat **einen** Sichern-Knopf, der nur sichert, was sich geändert hat.

### Logo „Zone3." (seit 29.10.2026)

Von Jan aus drei Richtungen gewählt: eine **3 aus zwei Laufbahn-Kurven** mit **blauem Punkt** — derselbe Punkt wie in „unter 90." auf der Startseite. Die Wortmarke ist „Zone3." in Inter Display ExtraBold, Punkt in Akzentblau. **Das Logo steht immer allein**; „Der Coach, der mitläuft." ist der Slogan für Posts und Stories, kein Claim am Logo (Entscheidung von Jan).

- `Components/Brand/ZoneIcon.vue` (Kachel, `tone="admin"` = rot) und `Components/Brand/Wordmark.vue` (Pfade, Buchstaben `currentColor`, Punkt `fill-accent`). Größe über die Höhe. Keine „Z3"-Kacheln mehr nachbauen.
- `resources/brand/` hält die SVG-Quellen (Icons schwarz/blau/hell, randlos und gerundet, Zeichen, Wortmarke, Querversion). Die Wortmarke ist **in Pfade umgewandelt** — nicht als `<text>` zurückbauen, sonst hängt sie an der geladenen Schrift.
- **Die PNGs in `public/` sind fest eingecheckt**, nicht mehr erzeugt: `icons/icon-192|512.png` (Manifest, `any` und `maskable` — das Zeichen liegt in der 80-%-Sicherheitszone), `icons/apple-touch-icon.png` (180), `icons/badge-72.png` (nur weiße Form auf Transparenz — Android wertet beim Badge nur den Alphakanal aus), `favicon.svg` + `favicon.ico`, `brand/zone3-wortmarke-weiss@2x.png` (Mail-Kopf; Mail-Programme können kein SVG). Das frühere `pwa:icons` zeichnete mit GD Balken und hätte die Dateien bei jedem Deploy überschrieben; es ist weg. Wer das Icon ändert, rendert die PNGs aus `resources/brand/` neu (Chromium, randlos, ohne Transparenz) und erhöht `CACHE_NAME` in `public/sw.js`.

### Herstellerlogos (seit 04.12.2026)

Jan: „Logos bei allen, damit es einheitlich ist“ (Suunto verlangt es vertraglich), Mockup „Zone3 Herstellerlogos“ abgenommen. **`Components/Brand/PartnerLogo.vue`** (`brand`, `height`) ist die eine Stelle; Dateien in `public/images/brands/`, je `<marke>.svg` und `<marke>-dark.svg` (dieselbe Datei mit weißer Schrift, Markenfarben bleiben; MyWhoosh als PNG mit Slogan, intervals.icu nur das Zeichen mit dem Namen daneben, Apple nur das Abzeichen „Works with Apple Health“). Die Originale liegen in den Projektdateien unter `logos/original/`.

- **Wo:** Geräte & Apps (Logo statt Schriftzug unter der Zeichnung), Profil → Verbindungen und Onboarding-Schritt „Verbindungen“ (Logo statt Quadrat und Name), Startseite „Funktioniert mit“, Aktivitätsseite „Daten von [Logo]“.
- **Ohne Logo:** Strava (wird nicht beworben), Telegram und FIT-Datei (Funktionen), Apple Watch (Apple erlaubt nur das Health-Abzeichen), „In Garmin Connect ansehen“ (Name von Garmins App). **Polar auf der Startseite nur als Name** (§7.3, bis zur schriftlichen Zustimmung), WHOOP dort gar nicht (5.2).
- Eine neue Anbindung bekommt ihr Logo an denselben Stellen (Eintrag in `BRANDS` im Component).

### Desktop (seit 03.11.2026)

Die Seitenleiste zeigt **genau die fünf Tabs** (Heute · Plan · Kalender · Aktivitäten · Mehr, `sideNavItems` im Layout) — vorher war sie eine andere App mit „Profil“, „Aktiver Plan“ und Live-Verfolgung oben. `AppSheet` kennt `dialog`: am Desktop ein mittiger Dialog statt der Seitenleiste rechts, für Rückfragen und kurze Formulare (ConfirmSheet, Tagesform, Kein Training, Einplanen, Deine Woche, Garmin senden, Zuschneiden). Details bleiben rechts. Eine Seitenleiste ohne `tall` hatte am Desktop `max-h-[90dvh]` und hing oben abgeschnitten. Die Tagesform startet ohne Vorauswahl; gespeichert wird erst, wenn alle fünf Skalen angetippt sind.

### Bewegung — drei Kurven, und wann welche gilt

Am 09.10.2026 gegen `emil-design-eng` geprüft. Hier geht es um die Schicht über dem visuellen System.

Die eingebauten CSS-Kurven sind zu weich — ihnen fehlt der Anschub, der eine Bewegung absichtlich wirken lässt. In `tailwind.config.js` stehen jetzt drei, und die Wahl ist eine Entscheidungsfrage, keine Geschmacksfrage:

| Kurve | Klasse | Wann |
|---|---|---|
| `cubic-bezier(0.32, 0.72, 0, 1)` | `ease-sheet` | Sheets und Panels, die aus dem Bildrand kommen (iOS-Drawer-Kurve) |
| `cubic-bezier(0.23, 1, 0.32, 1)` | `ease-out-strong` | Alles, was **auftritt oder verschwindet** — und alles, womit das System auf eine Eingabe **antwortet** (Zurückschnappen nach einem Wischer) |
| `cubic-bezier(0.77, 0, 0.175, 1)` | `ease-in-out-strong` | Elemente, die sich **auf** dem Schirm bewegen oder umformen (aufklappende Chevrons) |

**`ease-in` gehört nie in eine UI-Animation**, und das war der häufigste Fehler: 8 Austritts-Übergänge (AppSheet, Dropdown, CoachSlideOver, beide Layouts, Live/Show) liefen darauf. `ease-in` verzögert den Anfang — genau den Augenblick, auf den gesehen wird — und lässt dieselben 200 ms langsamer wirken. Austritte sind jetzt `ease-out-strong`, Eintritte ebenfalls (die eingebauten `ease-out` waren zu weich).

**47 × `transition-all` ersetzt**, und zwar in zwei Sorten:

- **9 Balken und Säulen**, bei denen die Größe *der Zweck* ist, bekommen genau ihre Eigenschaft: `transition-[width]`, `transition-[height,opacity]`, `transition-[transform,opacity]`. Hier ist das Animieren von `width`/`height` richtig, nicht versehentlich.
- **38 Knöpfe, Navigationseinträge und Vue-Transitions** bekommen das blanke `transition`. Tailwinds blankes `transition` deckt genau die Menge ab, die gebraucht wird — Farbe, Hintergrund, Rahmen, `opacity`, `box-shadow`, `transform`, `filter` — und lässt Layout-Eigenschaften **außen**. Das ist der lesbare Weg zu „keine Layout-Animation" ohne eine Klammerliste pro Knopf.

**`prefers-reduced-motion` war gar nicht behandelt.** Jetzt ja, und zwar nach der Regel „weniger und sanfter, nicht keine": `transition-property` wird auf Deckkraft, Farbe und Schatten zurückgeschnitten, Keyframes werden **einzeln** entschieden (`animate-spin` 36× bleibt — ein Ladeanzeiger muss sich drehen, sonst sieht die App eingefroren aus; `animate-pulse` arbeitet über Deckkraft; `animate-bounce` ist Dekoration und geht).

**Der naheliegende Fehler, den du hier nicht machen darfst:** `transform: none !important` im Reduced-Motion-Block. `AppSheet` versteckt sich mit `translate-y-full`, Zentrierungen laufen über `-translate-x-1/2` — das Sheet wäre dauerhaft sichtbar und mittige Elemente verrutschen. Richtig ist, `transform` nur aus der *Transition* zu nehmen: dann springt das Element auf seinen Endwert, kein Weg, keine Bewegung, aber der Zustand stimmt.

**Druckfeedback**, zwei Lücken geschlossen: der Zurück-Link in `PageHeader` und „Trennen" in `GarminSendSheet` hatten nur `hover:` — und Hover liegt seit demselben Tag hinter `@media (hover: hover)`, auf dem iPhone blieb dort also **gar nichts** übrig. Wer keine Rückmeldung bekommt, tippt ein zweites Mal.

**Nicht gemacht und warum:** kein Stagger auf den Dashboard-Listen. Die Regel knüpft Animation an die Häufigkeit — was man zehnmal am Tag sieht, wird reduziert, nicht verziert. Das Dashboard ist der Einstieg und wird am häufigsten geöffnet; eine Kaskade würde es langsamer *fühlen* lassen. Dauern über 300 ms sind ebenfalls geblieben, wo sie berechtigt sind: Ring-Füllung (`duration-500` auf `stroke-dasharray`), Live-Fortschrittsbalken (`duration-1000 ease-linear` — konstante Bewegung gehört auf `linear`).

### Key Data Flow

1. User creates an **Event** (race date + distance + target time)
2. `GenerateEventTrainingPlanJob` builds a **TrainingPlan** → list of **TrainingSessions**
3. Strava activities are auto-imported via webhook → matched to planned sessions
4. Daily **Wellbeing** check-ins trigger `RecommendForWellbeingJob` — the coach *proposes* a change to today's session; the athlete accepts or declines
5. **Dashboard** shows today's session, race prediction, weekly AI review

### Models & Relationships

```
User → RunnerProfile (threshold_speed, pace_zones JSON, heart_rate_zones JSON, coach_notes)
     → Events → TrainingPlans → TrainingSessions
     → Activities (from Strava) → BestEfforts
     → Coach (personality prompt for OpenAI)
     → WellbeingEntries · GarminDailyMetrics
     → PlanRevisions · PushSubscriptions
```

`TrainingSession.status`: `planned` → `completed` / `skipped` / `missed` (verpasst, siehe „Verpasst“)
`TrainingSession.pinned_at`: set by the athlete via coach chat — survives regeneration (see below).

Match sessions by date with `whereDate('planned_date', …)`, never `where(...)`. MySQL stores a bare `2026-08-27` for a `date` column, SQLite (the test connection) stores `2026-08-27 00:00:00` — an equality comparison silently matches nothing under the test suite while working in production.

## The plan pipeline

This is the core of the app and the part with the most hard-won rules. Do not treat it as one AI call.

```
PlanContextBuilder            gathers everything, in one place for both jobs
  ├─ ReturnToRunService::forPlan()   comeback step after illness/injury/exhaustion
  ├─ TrainingPaceService             pace table + target race pace + verdict vs. current form
  ├─ WeeklyVolumeService             6 weeks of volume + level before a break + binding ceiling (+8 %/load week)
  ├─ LongRunPlanService              the long-run ladder, computed backwards from race day
  ├─ GarminHealthSummary             7-day averages vs. 60-day baseline
  └─ WeeklyPatternService::build()   the weekly skeleton — which slot on which day
        ↓
TrainingPlanGenerator          fills the skeleton in; the skeleton itself is binding
        ↓
TrainingPlanValidator          enforces the rules against whatever the model returned,
                               then builds each run's steps from RunWorkouts
        ↓
PlanRevisionRecorder           stores diff + corrections → visible in the plan page's "Verlauf"
```

**Rules the validator enforces** (a model that violates them gets corrected, and the correction is recorded):

- **One running session per day.** A second run is removed, not downgraded. Strength/core/mobility may sit next to a run. This rule also holds in the coach chat.
- The skeleton's `type` per day is binding; a missing slot is restored, a wrong run type is *replaced* (never appended — that produced the second run).
- Per-slot duration caps (a comeback session capped at 30 min beats the day's 120-minute budget).
- The long run's distance comes from the ladder, with a 10 % tolerance for round numbers.
- Days outside the window, past the race, or already finalized are dropped.

**A local copy of production makes this measurable.** Laragon's MySQL is already installed; import a Coolify dump into `zone3` and point `.env` at it. Null the live tokens right after import (`strava_accounts.access_token/refresh_token`, `garmin_connections`, `push_subscriptions.*`) so nothing can hit the real accounts. Then `plan_revisions.corrections` and `ai_logs.full_prompt/full_response` answer what no amount of reading the prompt can: what the model actually does. Two bugs were found that way in minutes — the revision diff reporting untouched days as deleted, and the ladder prescribing a long run longer than the day it lands on.

**Where corrections show up:** `plan_revisions.corrections`, rendered in the plan page's "Verlauf" — the fastest way to judge whether prompt changes landed. `Log::info('Plan validator corrected the AI output')` carries the same list.

### Der Ablauf kommt aus dem Katalog, nicht vom Modell (seit 29.10.2026)

Gemeldet: in der Planliste „Tempolauf 10,7 km", in den Details 12 km. Die Abschnitte entstanden erst beim Öffnen der Details in einem zweiten KI-Aufruf (`session_steps`), der die Struktur aus der Beschreibung las — nur ganze Minuten, aufgefülltes Auslaufen, und die Uhr bekam einen einzigen Block, solange niemand die Details geöffnet hatte. Entscheidung von Jan: **der Ablauf ist PHP, die KI wählt nur den Baustein und schreibt Titel und Begründung.**

- `App\Services\Run\RunWorkouts` ist der Katalog (`VARIANTS` je Typ, `NORWEGIAN_VARIANTS` je Rolle am/pm/single/fast). Bausteine statt Freitext, wie bei `BikeWorkouts`. Schritte in derselben Form wie Builder und Rad, mit `distance_m` bei einer Strecke.
- **Das Gerüst sagt, was erlaubt ist** (`variantsFor()`): beim langen Lauf entscheidet die Leiter, ob ein Renntempo-Abschnitt dazugehört, der Katalog nur, wie er aussieht; der Wiedereinstieg hat keine Wahl. Wo es eine Wahl gibt, listet der Prompt sie am Slot; das Modell gibt `workout` zurück. Fehlt die Wahl oder ist sie nicht erlaubt, nimmt `pick()` die Grundform (`PLAIN_VARIANTS`: locker, lang_locker) oder sonst den am längsten nicht gelaufenen Baustein.
- **32 Bausteine statt 12** (29.10.2026, Jan: „Die Intervalle sind mir viel zu wenig … So wiederholen sich zu schnell die Einheiten"; Katalog im Dokument „Workout-Katalog erweitern"). Fahrtspiel, Bergsprints, Bergintervalle, 400/1200 m, Pyramiden, 30/30, 4×4, Over-Under, Wechseltempo, Zielrenntempo-Blöcke, 30-min-Test, drei Arten langer Lauf.
  - **Phase** (`PHASES`, am Slot als `phase`): Grundlage ohne Bahn — dort wechselt die eine harte Einheit wochenweise (gerade ISO-Woche Intervall) zwischen Schwelle und Fahrtspiel/Bergintervallen; Taper nur kurze Reize (400 m, 30/30); Zielrenntempo ab der Spitze. Ein Radintervall gibt es in der Grundlage nicht. Bleibt nach dem Filter nichts, gilt die ungefilterte Liste.
  - **Rotation** (`fresh()`, `ROTATION_DAYS = 21`): was in den drei Wochen vor dem Fenster lief (`PlanContextBuilder::workoutHistory()`, ausgelassene zählen nicht) oder im selben Fenster schon gewählt wurde (Validator, nach Datum), fällt aus der Auswahl — die Grundform nie. Coach-Chat und Tagesform kennen keine Rotation: wer „heute Bergsprints" sagt, bekommt sie.
  - **Hang** (`runner_profiles.hills_available`, Profil → Trainingsmodell, Standard an): ohne gibt es keine `HILL_VARIANTS`. Bergabschnitte tragen keine Pace, nur Zone 5 — am Hang sagt die Pace nichts; die Uhr bekommt sie ohne Pace-Alarm.
  - Bergsprints und Lauf-ABC zählen als locker (wie Steigerungen) und verbrauchen keine Hartzeit.
- **Der Hauptteil ist `hard_min`** aus dem Gerüst (80/20 bzw. norwegische Anteile) und passt in die Dauer — die Einheit wird nie länger, Ein- und Auslaufen schrumpfen zuerst (bis 5 min). Pausen bei Strecken-Intervallen sind Strecken (400 m), bei Zeit-Intervallen Zeiten.
- `TrainingPlanValidator::buildStructures()` baut den Ablauf am Ende der Prüfung; Dauer, Distanz, Pace und Zone der Einheit kommen **aus den Abschnitten**. `PlanContextBuilder` legt dafür die Paces ins Gerüst. Gespeichert wird die Variante als `training_sessions.workout_variant`.
- **Die Beschreibung trägt Zweck und Gefühl, keine Zahlen** — die stehen in den Abschnitten. Ab 90 min ein Satz zur Verpflegung. **Der Prompt allein reicht nicht** (gemeldet direkt nach dem Umbau: links „2×12:30 bei exakt 4:20, zusammen 55 min", rechts 25 min am Stück): `SessionText::clean()` streicht jeden Satz mit Minuten, Strecken, Paces oder Wiederholungen, im Validator und in `SessionStructure::apply()`. Bleibt nichts, gilt `RunWorkouts::PURPOSE` des Bausteins. Eine Zielzeit ohne Einheit („dein Weg zur 1:25") bleibt stehen. Der frühere Satz „Hauptteil höchstens X min (80/20)" in der Beschreibung ist weg — der gekürzte Hauptteil steht im Ablauf.
- Alte Einheiten: `guessVariant()` liest den Baustein aus dem alten Text („2×12:30" → Blöcke), und `PlanDeltaService` behandelt einen ungepinnten Lauf mit Zahlen im Text als veraltet, damit die nächste Neuberechnung ihn neu schreibt.
- **Außerhalb des Plans** baut `SessionStructure::apply()` denselben Ablauf: Coach-Chat (Werkzeuge nehmen `workout` statt `pace_target`/`zone`; eine eigene Struktur wie „8×400 m" gibt es nur über den Builder; nennt der Athlet ein Tempo für locker, ersetzt `easy_pace` die lockeren Paces im Ablauf, `hard_pace` alle harten (Schwelle, Intervalle, Renntempo; Ein-/Auslaufen und Pausen bleiben), auch in einem angenommenen Vorschlag — seit 13.11.2026, vorher bestätigte der Coach „6 bis 6:30“ und die Abschnitte blieben beim VDOT), Tagesform-Vorschlag und Coach-Vorschlag (der Vorschlag zeigt schon die Zahlen, die nach dem Annehmen gelten), „härter/leichter". Verschieben behält den Ablauf.
- `GET /training-sessions/{id}/steps` ruft **kein Modell** mehr: einer älteren Einheit ohne Schritte baut der Katalog sie beim Öffnen. Der Admin-Knopf „KI-Inhalte neu erzeugen" ist weg.
- **`php artisan sessions:rebuild-steps`** (`--user`, `--dry-run`) baut den Bestand einmal nach, ohne KI. Gepinnte Einheiten bleiben — dahinter kann ein geteiltes Workout mit eigener Struktur stehen, und das sieht man der Zeile nicht an. `--pinned` (seit 04.12.2026) nimmt gepinnte Läufe mit Katalog-Baustein mit, solange der neue Ablauf dieselben Abschnitte hat — dann ändert sich nur die Pace; gebraucht, wenn sich der VDOT nach einem Fehler deutlich verschiebt (der Coach hatte die Läufe gepinnt, die Tempi darin stammten trotzdem aus dem falschen Wert). Ein offenes Ein-/Auslaufen bleibt.
- Ohne VDOT haben die Abschnitte keine Pace; dann bleibt die Distanz, die da war.
- **Offenes Ein-/Auslaufen** (seit 22.11.2026, Jan: „das Warmup will ich durch die Lap-Taste beenden"): Coach-Werkzeuge nehmen `open_warmup`/`open_cooldown`; `SessionStructure::withOpenEnds()` ersetzt Ein-/Auslaufen durch einen Abschnitt mit `open: true`, ohne Dauer und Strecke. Garmin (`OPEN`), COROS (`targetType 4`) und Apple Watch (kein Ziel) machen daraus einen Abschnitt bis zur Rundentaste. **Gezählt wird nur, was feststeht** (Jan): Dauer und Distanz der Einheit ohne die offenen Teile; im Band steht ein offener Abschnitt wie 10 min, angezeigt „bis Lap-Taste“. Ein Neuaufbau (`apply()` ohne Angabe, Vorschlag annehmen) behält offene Enden. Die Werkzeug-Antwort nennt den eingetragenen Ablauf (`stepsLine()`), und der Coach darf nur den bestätigen — vorher sagte er ein Einlaufen per Lap-Taste zu, das es nicht gab.
- **Der feste Termin (Laufclub) bekommt keinen Ablauf** (Jan, 30.10.2026: „jede Woche vom Laufclub ein anderes Intervall"). `TrainingSession::isFixedAppointment()` (dieselbe Regel wie `GarminWorkoutSync`): der Validator überspringt ihn, `SessionStructure::apply()` baut dort nur mit ausdrücklichem Baustein (Coach-Chat), der Steps-Endpunkt antwortet „Den Ablauf gibt dein Termin vor." und löscht einen früher gebauten Ablauf, der Prompt verlangt keinen. Die Migration `2026_10_30_120000` hat die alten Abläufe an geplanten Terminen geleert.

### „Tagesform", nicht „Wellbeing"

Seit 25.10.2026 heißt der tägliche Check-in in allem, was ein Mensch liest, **Tagesform** — Oberfläche, Push, Admin und die Prompts (sonst schreibt der Coach das alte Wort zurück). „Health" war im Gespräch und wurde verworfen: auf dem iPhone heißt so Apple Health, und dort erwartet man Messwerte, keine Selbsteinschätzung. **Code, Tabelle, Routen und Klassen bleiben `wellbeing`** — ein Umbenennen dort kostet Migrationen und bringt dem Athleten nichts. Bewusst keine Messwertfelder (Ruhepuls, HRV): der Check-in soll in 30 Sekunden gehen und niemanden abschrecken.

### The coach proposes, the athlete decides

`AdjustPlanForWellbeingJob` used to rewrite today's session outright — type, title, description, distance, duration, pace, zone, intensity. Reported: *"Der Coach passt die Trainingseinheit automatisch an das Wellbeing an … der Athlet darf selber entscheiden ob die Empfehlung des Coaches angenommen oder abgelehnt werden soll."* Someone who had geared up for a threshold session and found twenty easy minutes instead experienced their plan as something that happened *to* them.

`RecommendForWellbeingJob` now writes a `SessionRecommendation` instead: `before`, `after`, a one-sentence `reason`, status `pending`. The dashboard shows it with both sides and two buttons. Nothing touches the plan until the athlete says so.

- **Accepting** applies `after` and sets `pinned_at` — the same mechanism the coach chat uses, so a regeneration cannot quietly discard the athlete's decision. `steps` and `nutrition_tips` are cleared; they described the old session.
- **Declining** leaves the plan untouched and closes the recommendation.
- **No card when nothing really changes.** The model rewrites the description almost every time; comparing only type, intensity, zone and the numbers (5 % tolerance) keeps a daily "nothing to see here" card off the dashboard. A warning that always shows is one nobody reads.
- A second check-in the same day **expires** the open recommendation — two open decisions cannot both be answered.
- **Heute sagt den Ausgang** (seit 04.12.2026, Jan): nach dem Speichern steht „… prüft deine heutige Einheit…“; der Job schreibt `pending`/`changed`/`unchanged`/`failed` in den Cache (`RecommendForWellbeingJob::status()`, eine Stunde), `GET /api/wellbeing/{entry}/check` liefert ihn, die Seite fragt alle 2 s (höchstens 90 s) und sagt „Passt so“ bzw. lädt den Vorschlag. Der Aufruf `adjust_session` läuft mit Konto (`forUser`), steht in den KI-Logs des Athleten und zählt in sein Budget.
- **Tagesform ändern = neu prüfen** (seit 04.12.2026, Jan): unter „Körper“ öffnet ein Tipp auf die Tagesform (mit Uhr eine eigene Kachel `tagesformTile()` hinter der Readiness, ohne Uhr die vier Tagesform-Kacheln) das Formular mit den gespeicherten Werten. Jedes Speichern startet `RecommendForWellbeingJob::start()`: ein offener Tagesform-Vorschlag von heute verfällt **vorher**, auch wenn die neue Prüfung „passt so“ sagt. Derselbe Weg im Admin: Werkzeuge → „Tagesform-Prüfung neu starten“ (`admin.users.recheck-wellbeing`). `GET /api/wellbeing/today` liefert ohne Eintrag `{}` — vorher einen erfundenen mit lauter 5en, und das Formular startete damit vorausgefüllt. Tests: `WellbeingRecheckTest`.
- **Härter nur aus dem Code** (seit 04.12.2026, Jan: „Wenn die Erholung super ist, warum kommt keine stärkere Einheit?“). `App\Services\Wellbeing\HarderProposal` schlägt statt eines geplanten lockeren Laufs (ab 30 min, nicht gepinnt, kein Termin) eine harte Einheit vor, **ohne Modellaufruf**: Tagesform Energie ≥ 8, Schlaf ≥ 7, Muskelkater ≤ 3, Stress ≤ 4, keine Krankheitsnotiz, keine Auffälligkeit der Uhr, Readiness (Morgenwert) ≥ 75 oder keine; nicht neben einer harten Einheit gestern/morgen, nicht ≤ 3 Tage vor einem Rennen, nicht in Taper/Rennwoche, Renn-Erholung oder Wiedereinstieg, nicht im norwegischen Modell. Schwelle, außer in der Woche steht schon eine (dann Intervalle), Baustein nach Phase, Hang und Rotation, Dauer wie geplant. Eine zweite harte Einheit in der Woche ist in Ordnung, weil es ein Vorschlag ist (Jan). Das Modell darf nur gleich oder leichter: sagt es „härter“, gilt die Einheit, wie sie ist (`isHarder()`).
- **Nach Krankheit einige Tage nichts Härteres** (Jan, 04.12.2026): so viele Tage, wie die Krankheit dauerte, mindestens 3, höchstens 7 (`HarderProposal::blockedUntil()`). Zählt die letzte Krankheitspause (`runner_profiles.illness_pause_from`/`_until`, gesetzt von `RunnerProfile::startPause()`/`endPause()`, wenn der Grund nach Krankheit klingt — `looksIll()`; bleibt nach dem Ende der Pause stehen) und die letzte zusammenhängende Strecke „krank“/„verletzt“ in der Tagesform. Abschwächen bleibt erlaubt. Tests: `HarderProposalTest`.
- **Kein Tagesvorschlag neben einer Einheit** (seit 04.12.2026): `AIController::todayFor()` ruft kein Modell, wenn heute eine Einheit vorn steht (`TrainingToday::leadSession()`) oder ein Plan ohne späteren Start läuft — dieselbe Regel wie `TodayView` auf Heute. Vorher lief der Aufruf bei jedem Öffnen ohne Planwissen und schrieb unsichtbare Vorschläge (Jan: 6 × 800 m neben 30 min locker). Was ohne Modell feststeht (Pause, krank, keine Zeit, Renn-Erholung) kommt weiter davor. Tests: `TodayCheckWithPlanTest`.
- **Vorbei ist vorbei** (seit 14.11.2026): `accept()` wendet nur auf eine geplante Einheit ab heute an, sonst verfällt der Vorschlag (ein alter Telegram-Knopf schrieb sonst eine vergangene Einheit um). `recommendations:expire` um 00:10 lässt offene Vorschläge zu vergangenen, erledigten oder gelöschten Einheiten verfallen. Im Vergleich zählt ein Feld, das das Modell nicht nennt, nicht als Änderung, und die Zone nur bei Läufen.

**Kein Garmin-Abruf mehr beim Speichern.** Der lief über den alten Login und ist mit ihm weggefallen (Schritt 6). Die Werte kommen per Push, sobald die Uhr synchronisiert; wer vorher eincheckt, bekommt den Vorschlag auf dem Stand, der da ist.

### Krank ist krank, Pause ist Pause

Gemeldet am 25.10.2026: Wellbeing „krank", Notiz „Weisheitszahn-OP" — die Tagesempfehlung lautete „Sehr lockerer Wiedereinstieg, 3,5 km". Im Coach-Chat „zwei Wochen Laufpause" gesagt; der Coach verstand es, merkte es sich als Notiz, und die Empfehlung blieb.

Drei Ursachen an drei Stellen: `generateTodayRecommendation()` bekam aus dem Wellbeing nur Energie, Schlaf, Muskelkater und Stress — **weder `is_sick` noch die Notiz**. `ReturnToRunService::statusFor()` sah „krank, seitdem kein Lauf" und meldete am Tag der OP **Wiedereinstieg Stufe 1**, und der Prompt sagte dazu „MUSS easy_run". Und eine Notiz (`remember_user_fact`) **wirkt auf nichts**: sie steht im Chat-Kontext, nicht im Plan.

- **Krank/verletzt oder pausiert → Ruhetag ohne KI.** `AIController::restRecommendation()` greift vor dem Cache und vor dem Modell. Eine Entscheidung, die feststeht, gehört nicht in einen Prompt.
- **Die Pause ist ein Zeitraum, keine Notiz:** `runner_profiles.training_paused_from` (seit 04.12.2026, siehe „Pausentage heißen Pause“) + `training_paused_until` + `training_pause_reason`, gesetzt über das Coach-Werkzeug `pause_training` (und `end_training_pause`). Es überspringt die geplanten Einheiten bis dahin und leert die Caches — auch wenn nichts übersprungen wurde, denn ohne Plan blieb die gespeicherte Laufempfehlung sonst stehen.
- **Das Gerüst kennt die Pause:** `PlanContextBuilder::build()` trägt die Pausentage als `available = false` in die Overrides ein. Sonst schrieb spätestens `plan:write-week` am Sonntag Einheiten in die Pause.
- **Kein Wiedereinstieg während der Pause oder am Kranktag** — `statusFor()` liefert dann null. Danach beginnt er von selbst über die Lauflücke.
- Die **Wellbeing-Notiz** steht jetzt in beiden Prompts (Tagesempfehlung und Vorschlag zur Planeinheit).

### Shared workouts — the athlete swaps today's session

Reported: *"Ich hatte 30 Min Zone2 auf dem Plan, ich habe aber Bock auf Intervalle."* The plan says what is sensible; the day's form sometimes says otherwise, and the only answer used to be "do it or don't".

**Dashboard → Einheit tauschen** lists workouts other athletes have shared, grouped by run type. Picking one opens a **detail view first** — full description, every section with repetitions, duration, pace and zone, and the totals — and only then offers to take it. Choosing a session you cannot read is a blind buy, and it lands in the plan. From there it applies to today's session. The session is replaced, `steps` come straight from the workout, and it gets `pinned_at` — the athlete chose it, so a regeneration must not discard it.

This deliberately reuses the existing workout builder instead of adding a curated template table beside it. The reason it works at all is a decision already made in the builder: **its blocks carry `pace_zone`, not fixed paces.** A shared workout is therefore athlete-independent by construction — `WorkoutPaceResolver` turns zones into seconds from *this* runner's VDOT (`Vdot::ZONE_TARGET` — zone 4 is T, zone 5 is I). A test asserts two athletes get different paces from the same workout.

**Eine Strecke bleibt eine Strecke.** `WorkoutPaceResolver` rechnete
distanzbasierte Abschnitte in Minuten um und verwarf die Meter danach — der
Schritt-Vertrag hatte kein Streckenfeld. Aus „500 m schnell" wurde „2 min",
also aus einer Ansage eine Schätzung. Die Schritte tragen jetzt `distance_m`,
und überall, wo ein Abschnitt angezeigt wird, steht die Strecke vorn und die
geschätzte Dauer daneben (`stepAmount()` in `useSessionTypes.js` ist die
einzige Stelle, die das formatiert). Auch die Uhr bekommt bei einer
Streckenvorgabe `meters` statt `duration_sec`, sonst endet die Runde nach der
geschätzten Zeit statt nach 500 m. Die Gesamtstrecke kommt aus den Metern
selbst und nicht mehr über die schon gerundeten Minuten zurück — 5×1000 m
ergaben so 5,2 km.

Denselben Tausch gibt es zweimal: auf dem Dashboard („Einheit tauschen") und
auf der Planseite („Eigenes Workout"). Die Planseite setzte `steps => null`
und liess die Struktur vom Modell neu erfinden. Beide Wege benutzen jetzt den
Resolver, pinnen die Einheit und löschen die Verpflegungstipps der alten.

The rules around sharing:

- **Only the creator publishes** (`workouts.toggle-public`), and only the creator can edit. Nobody edits someone else's workout.
- **An admin can only withdraw a sharing** (`/admin/workouts`), never change or delete it. The workout disappears from everyone else's picker and stays with its creator, with the reason shown next to it — a silent disappearance would be worse than a "no".
- **Re-publishing clears the admin's note**, or it would stand there permanently after it stopped applying.

### Am Renntag wird gelaufen, nicht trainiert

Gemeldet: *"Ich habe nächste Woche am Freitag ein 5k Rennen und am Sonntag ein 24km Wattlauf … ich soll aber an beiden Tagen Trainings laufen … es wird an dem jeweiligen Tag gar nicht berücksichtigt."* Im Plan stand am 5-km-Renntag ein **Tempolauf 8,2 km**, am Tag des 24,6-km-Wattlaufs ein **Langer Lauf 24 km**. Der Donnerstag davor war korrekt ein Ruhetag mit der Begründung "Ruhe vor Rennwochenende" — das Modell wusste also Bescheid.

**Wieder eine doppelte Wahrheit über denselben Tag.** `PlanContextBuilder::otherEvents()` gab die anderen Rennen **nur in den Prompt** ("an diesen Tagen KEIN Training — type=rest"); `WeeklyPatternService::build()` bekam sie nie. Das Modell hielt sich an den Prompt und lieferte einen Ruhetag — und `TrainingPlanValidator::restoreMissingSlots()` sah, dass die Einheit aus dem Gerüst fehlt, und **ersetzte den Ruhetag durch sie** ("Ein Ruhetag an einem belegten Tag wird ersetzt"). Das Gerüst ist bindend, und es kannte das Rennen nicht.

Nachweisbar ohne einen einzigen Modellaufruf: Gerüst bauen, eine Modellantwort mit `rest` an den Renntagen durch den echten Validator schicken, Korrekturen lesen — `2026-09-18: tempo_run fehlte (stand als Ruhetag) → eingesetzt`.

**Ein Rennen ist jetzt ein fester Termin im Gerüst.** Das ist kein neuer Mechanismus, sondern der vorhandene: `fixed` gab es schon für den Laufclub — zuerst gelegt, verbraucht die Zeit die er dauert, nichts wird danebengeplant.

- Der Renntag bekommt `type = race_prep` mit dem **Rennnamen** als Label — dieselbe Konvention, die der Renntag des Zielrennens schon hatte.
- Er **schlägt das Wochenraster** (wer läuft, hat an dem Tag Zeit) und einen **Vereinstermin** (der fällt aus).
- Er zählt **immer als hart**, auch ein langes Rennen.
- Ab `RACE_COUNTS_AS_LONG_RUN_KM` (15 km) **ersetzt er den langen Lauf der Woche** — sonst plante das Gerüst neben dem 24-km-Rennen noch einen Longrun.
- Seine **echten Kilometer** gehen ins Wochenbudget, nicht die Minuten aus dem Wochenraster: 24,6 km, nicht "die 60 Minuten, die zufällig im Profil stehen".
- Der Validator setzt an einem Renntag als Notnagel **das Rennen** ein, keine Ersatzeinheit.
- Im Wiedereinstieg wird ein Rennen **nicht entschärft** — die Leiter kann eine Einheit abschwächen, aber kein Rennen.

`Event::race_km` liefert die Distanz als Zahl (`distance_label` liest sich gut, rechnet aber nicht) und holt die Standarddistanzen aus `RacePredictionService::ANCHORS` — dort stehen sie schon, und genau an dieser Sorte Zweitkopie ist die Rennprognose einmal auseinandergelaufen.

Sechs der acht Tests in `RaceDayInPlanTest` fallen mit dem alten Code um; zwei sind Wächter ("ohne Rennen ändert sich nichts") und bestehen erwartungsgemäß beidseitig.

**Nachtrag — das Zielrennen war ausgenommen, und die Zielzeit fehlte.** Gemeldet: *"Ich habe den Sportcheck lauf mit ziel 20 min angeben im plan steht aber 27 min … Jetzt steht für den Berlin Marathon ein Langer lauf von 9km an obwohl dort mein Rennen stattfindet."* Drei Fehler an derselben Stelle:

1. **Das Zielrennen des Plans fehlte im Gerüst.** Die Rennen kamen aus `otherEvents()`, und die Methode schliesst per `id != $event->id` genau das eine Rennen aus, um das der Plan gebaut wird. Am Marathon-Renntag stand deshalb weiter „Langer Lauf, 9 km" — während der ganze Taper davor darauf zulief. Es gibt jetzt `PlanContextBuilder::races()`, das **alle** Rennen im Fenster liefert; `otherEvents()` bleibt daneben stehen, weil es einen Prompt-Abschnitt über die *anderen* Rennen füttert.
2. **Die eingetragene Zielzeit wurde von einer Schätzung übersteuert.** Am 5-km-Renntag stand „27 min" — 5 km in der Zonenpace. Schlimmer als die Zahl war die Folge: das Modell pacte den 5er im Marathon-Renntempo (5:19 statt 4:00). `Event::target_minutes` und `target_pace_seconds` liefern die Vorgabe als Zahl; das Gerüst nimmt sie vor jeder Schätzung, und ohne Eintrag (Wattlauf) bleibt es bei der Schätzung.
3. **Der Validator kürzte den Marathon auf das Tagesbudget.** Sonntags stehen 180 Minuten im Wochenraster, also machte `enforceSlotCaps()` aus 42,195 km brav „33,8 km in 180 min". Ein Zeitbudget ist eine Aussage über *Trainings*tage — ein Rennen dauert, was es dauert. `enforceSlotCaps()` und `enforceDailyBudget()` überspringen Renntage.

Merkhilfe für den nächsten Fix an dieser Stelle: **wer „Rennen" sagt, muss auch das eigene meinen.**

### `/plan-interview` — das Gespräch vor dem nächsten Block

Gewünscht: *"Vielleicht wäre ein kurzes Interview nicht schlecht damit sich der Plan perfekt einstellen kann."*

**Der Entwurf entscheidet sich daran, was NICHT gefragt wird.** Zone3 kennt 132 Aktivitäten, 150 Wellbeing-Einträge, 95 Garmin-Tage, 128 bewertete Einheiten, Schwellenpace und Zonen. Eine Frage nach dem Wochenumfang wäre nicht nur überflüssig — sie baut eine zweite Wahrheit neben die Daten, und genau daran hat dieses Projekt mehrfach Tage verloren. Gefragt wird nur, was die Datenbank nicht hergibt:

| Schritt | Warum die Daten es nicht beantworten |
|---|---|
| **Rückblick** auf das letzte Rennen | Von acht vergangenen Rennen hatte **keines** ein Ergebnis |
| **Warum Einheiten ausfielen** | Die App sieht `skipped`, nie den Grund — bei 34 % Quote |
| **Zeit ab jetzt** | Das Wochenraster steht seit dem Onboarding |
| **Ausrichtung** | Rennen, Grundlage, Wiedereinstieg oder Form halten |
| **Freitext** | Alles, wofür es kein Feld gibt |

Jeder Schritt zeigt zuerst die Antwort der Datenbank, der Athlet korrigiert nur. Beim Rückblick schlägt die Strava-Aktivität vom Renntag die Zeit vor — bestätigen muss er sie trotzdem, denn eine Trainingsrunde am selben Tag sähe genauso aus.

**Die Antworten sind keine Prompt-Dekoration.** `PlanInterviewService::apply()` schreibt sie dorthin, wo sie wirken:

- **Wochenraster** ← Tage und Minuten. Der stärkste Hebel aufs Gerüst; `rebuildGrid()` streicht den kürzesten Tag zuerst und lässt längere Tage (den Sonntag) in Ruhe.
- **Rennbilanz** ← Zeit und Bewertung landen auf dem `TrainingPlan`. Damit läuft `pastPlanResults()` zum ersten Mal nicht leer: die Methode filtert auf `overall_rating`, und das wurde nie gesetzt. Der Mechanismus war immer da, nur ungefüttert.
- **Umfangsdeckel** ← `volumeFactor()` (Körper 0,80 · Zeit 0,85 · Motivation 0,90). `WeeklyVolumeService` schreibt die letzten Wochen fort — richtig, solange sie gelaufen *wurden*. Wer sagt „ich hatte keine Zeit", bekommt sonst denselben Umfang noch einmal, der schon beim letzten Mal nicht in die Woche passte.
- **Coach-Notizen** ← nur, was sich nicht strukturieren lässt.

Die Umfangskorrektur sitzt in `PlanContextBuilder::applyInterviewToVolume()` und nicht im Gerüst, weil derselbe `$volume` danach an **zwei** Stellen geht: ins Gerüst (bindend) und in den Prompt-Abschnitt (erklärend). Zwei getrennte Korrekturen wären wieder die doppelte Wahrheit.

**Der Einstieg ist „Plan erstellen"** — unter Events und auf der Planseite, sobald kein Plan aktiv ist. Das Interview kommt **bei jedem neuen Plan** (Entscheidung von Jan, 25.10.2026); das frühere Durchwinken nach einem Interview in den letzten acht Wochen ist weg, denn damit fehlte genau die Frage nach dem Startdatum. Danach geht es mit `?generate=1` zur Planseite, und der Bau startet von selbst — die Prüfungen (anderer aktiver Plan, Rennen vorbei) stehen dort schon. „Plan aktualisieren" bei einem laufenden Plan bleibt ein direkter Neubau ohne Interview. Steht das **Rennen bereits fest**, entfällt die Frage nach dem Ziel — aus fünf Schritten werden vier.

**Planstart:** Im Schritt „Zeit" fragt das Interview „Ab wann soll der Plan starten?" (`events.plan_start_date`, null = sofort; heute wird nicht gespeichert, sonst stünde morgen ein vergangenes Datum da). **Vor dem Start steht nichts im Plan.** `Event::planStartsOn()` ist die einzige Stelle, die den ersten Plantag bestimmt, und drei Stellen rechnen davon: `PlanContextBuilder` (Fenster und Gerüst), `TrainingPlanGenerator` (Tagesliste im Prompt) und `plan:auto-update` — das sah ab heute gerechnet vor einem späteren Start nur Lücken und hätte alle zwölf Stunden neu gebaut. Was **gelaufen wurde** (Umfang, Intensität) misst weiter bis heute; die Wochen bis zum Start sind noch nicht gelaufen und wären sonst null.

**`flash` wurde nie geteilt.** Beim Prüfen der Quittung fiel auf, dass `HandleInertiaRequests::share()` kein `flash` enthält — während **20 Controller** `->with('success', …)` setzen und **14 Vue-Seiten** `props.flash` lesen. Jede Bestätigung der ganzen Anwendung ist seit jeher still verschluckt worden: „Freigabe zurückgenommen", „Plan-Lücken geschlossen", „Messwerte verworfen". Gemeldet hat es niemand, weil eine fehlende Meldung wie eine Aktion ohne Nachricht aussieht und nicht wie ein Fehler. Jetzt als Closure geteilt, damit die Session erst beim Rendern gelesen wird.

**Feste Termine vor dem Planstart** (15.11.2026, Jan): Kalender und Widget zeigen den Laufclub auch ohne Plan oder vor dem Planstart, als Eintrag ohne Ablauf (`App\Services\Plan\FixedAppointment::unplanned()`, Status `appointment` im Kalender, nicht an Tagen mit Lauf oder Ruhetag). Seit 16.11.2026 auch in „Als Nächstes“ (ab morgen, Tipp → Kalender) und auf der Planseite (Diese Woche, Wochenbalken, Liste): dort ohne Details, nicht verschieb- oder löschbar. Der Tagesvorschlag kennt den Termin von heute und morgen (`tomorrow_fixed`: am Vortag nichts Hartes). `FixedAppointment::on()` ist die eine Regel, wann der Termin gilt: **nur ein gesperrter Tag streicht ihn, eine andere Dauer nicht** (Gerüst, Garmin, Tagesvorschlag). „Deine Woche“ speichert nur Tage, die vom Raster abweichen.

**Bis zum Planstart überbrückt der Tagesvorschlag** (09.11.2026, Jan: Plan ab 30.11., „ich bekomme aber keine täglichen Vorschläge mehr“). `User::planStartsLater()` sagt, ob der aktive Plan erst später beginnt; ohne Planeinheit heute zeigt „Heute“ dann denselben Vorschlag wie ohne Plan (`today.bridge`), und der Prompt bekommt eine Zeile `PLANSTART` (Form halten, Umfang nicht steigern). Eine Planeinheit heute (etwa vom Coach) geht vor.

**Ein Interview altert.** Nach acht Wochen liefert `forPlan()` nichts mehr — es beschreibt dann einen anderen Athleten, und ab da zählen die Daten allein. Jedes Feld ist optional: ein halb beantwortetes Interview ist mehr wert als eines, das an einem Pflichtfeld abgebrochen wurde.

### Plan ohne Rennen (seit 10.11.2026)

Jans Entscheidungen: drei Ausrichtungen (**Grundlage aufbauen**, **Schneller werden** auf 5 oder 10 km, **Form halten**), **Blöcke zu 12 Wochen im 3:1**, am Blockende ein **5-km-Test, abschaltbar**, danach der **nächste Block von selbst**; ein später eingetragenes Rennen **übernimmt ab dem nächsten Montag**.

- **Kein eigener Plantyp, sondern ein Event** mit `goal_type = open` (`open_focus`, `open_test`, `block_number`). `event_date` ist das **Ende des laufenden Blocks** (Sonntag), `race_distance` die Distanz für Leiter und Gerüst (10 km, beim schneller Werden die gewählte), `race_km` 5 (der Test). So laufen Fenster, Leiter, Gerüst und Validator unverändert. `Event::openAttributes()` ist die eine Stelle, die ein solches Ziel anlegt (Onboarding, Rennen-Seite).
- **Periodisierung** (`PeriodizationService::openWeek()`): Woche im Block modulo 12 ab `openBlockStart()`, jede vierte Entlastung, Woche 12 mit Test = „Testwoche" (Phase `race_week`, Umfang 70 %), ohne Test Entlastung. Phase je Ausrichtung: schneller = 4 Wochen Grundlage, 4 Aufbau, dann Spitze; halten = Aufbau; Grundlage = Grundlage. „Form halten" steigert den Umfang nicht (`progressionPct()`), die Leiter bleibt beim bisher längsten Lauf.
- **Der Test ist ein Renntag im Gerüst** (`PlanContextBuilder::races()`: nur das eigene offene Ziel und nur mit Test, Name „5-km-Test"). Ohne Test endet der Block ohne Renntag. Überall sonst sind offene Ziele **keine Rennen**: `Event::races()` filtert sie aus Rennliste im Coach-Chat, Tagesempfehlung, Dashboard, Kalender-Abo, Zielprüfung, Momente, Umfang (`WeeklyVolumeService`) und Interview-Rückblick. Der Coach bekommt stattdessen eine Zeile `ZIEL OHNE RENNEN` (`CoachChatService::openGoalLine()`).
- **Blockwechsel:** `plan:roll-blocks` um 00:05 (und vor `plan:auto-update`, `plan:write-week`, der Rennen-Seite und der Planseite) rückt `event_date` um 12 Wochen und zählt `block_number` hoch — **nur mit aktivem Plan**. Danach sieht `plan:auto-update` die Lücke und schreibt weiter.
- **Übergabe an ein Rennen** (`App\Services\Plan\OpenGoalHandover`): ein offener Plan sperrt „Plan erstellen" nicht. Beim Erstellen setzt der Controller den Start des Rennens auf frühestens nächsten Montag (das Interview bietet nichts Früheres an); erst wenn der Rennplan steht, schaltet der Job den offenen Plan ab, die laufende Woche bleibt als gepinnte Einheiten ohne Plan, alles ab Montag fällt weg, das offene Ziel endet am Sonntag ohne Test.
- Ein späterer Start im Interview verschiebt das Ende des ersten Blocks mit (solange kein Plan läuft). Prognose auf der Planseite ist die für 5 km; der KI-Prognosetext läuft nicht.

### When the plan may change (and when it may not)

A regeneration deletes every `planned` session and has the model invent them again. The model is not deterministic, so **every regeneration is a fresh roll of the dice** — rest days vanished, a threshold run became twenty easy minutes. Two of the seven triggers were "the athlete did what the plan said", the worst possible reason to redraw a plan.

`RegeneratePlanJob` now takes a **reason**, and the reason decides two things: whether the 6-hour debounce applies, and how far into the near future the run may reach.

| Reason | Debounce | Freeze | Dispatched from |
|---|---|---|---|
| `REASON_MANUAL` | bypassed | none | plan page button |
| `REASON_SKIP` | bypassed | none | session skipped |
| `REASON_AVAILABILITY` | bypassed | none | weekly availability answered |
| `REASON_WELLBEING` | bypassed | none | illness / exhaustion |
| `REASON_WEEKLY` | bypassed | none | `plan:write-week`, Sunday 19:00 |
| `REASON_THRESHOLD` | applies | 3 days | threshold pace moved ≥ 1.5 % |
| `REASON_GAP` | applies | 3 days | `plan:auto-update` |
| `REASON_AUTO` | applies | 3 days | unplanned Strava activity |

**Freeze** (`FREEZE_DAYS = 3`) means sessions in that window survive the delete, get re-linked to the new plan, and are skipped when the new sessions are written. The athlete arranges their week around these days; an automatic run must not rewrite them. Anything the athlete asked for themselves freezes nothing.

**Completing a session dispatches nothing.** Neither does a Strava import that matches a planned session. What they add flows into the next scheduled regeneration through the context.

### The weekly rhythm

`plan:write-week` runs **Sunday 19:00** — an hour after `push:week-check` asks for availability. Whoever answered gets their week built on that answer; whoever didn't gets it from the profile grid. Then the week stands until the athlete changes something. `--force` runs it off-schedule; without it the command only fires on Sunday or Monday.

**Das Fenster plant ganze Wochen** (seit 14.11.2026, Jan: „Fenster bis Sonntag"). `Event::planWindowEnd()` ist die einzige Stelle: mindestens `PLAN_HORIZON_DAYS` (14) ab dem Planstart, dann bis zum Sonntag, höchstens bis zum Renntag — also 14 bis 20 Tage. Gerüst, Prompt und `plan:auto-update` lesen davon. Vorher endete das Fenster nach 14 Tagen mitten in der Woche: die angeschnittene Woche bekam einen eigenen langen Lauf (So lang, Mo wieder lang) und eine volle harte Einheit, die der Validator täglich zurückkürzte, und weil das Ende jeden Tag weiterrückte, rechnete jeder Plan jeden Morgen neu. Jetzt springt das Ende einmal die Woche (dienstags). Für den **Anfang** gilt dasselbe in die andere Richtung: was vor dem ersten Plantag in derselben Woche erledigt wurde, zählt (`PlanContextBuilder::weekSoFar()`): ein langer Lauf heißt keinen zweiten, harte Einheiten verbrauchen ihren Platz. Gezählt wird nur `completed`.

`REASON_WEEKLY` freezes nothing: this is the agreed moment at which the week *may* change, and a freeze would block exactly the days it exists to write. It stays cheap because partial regeneration skips the model entirely when nothing is stale, and its push says "Deine Woche steht" rather than "wurde neu berechnet".

### Partial regeneration

The skeleton is deterministic — it follows from availability, race distance, comeback step and the long-run ladder, none of which drift on their own. `PlanDeltaService::split()` compares it against the sessions already in the database and returns `keep` / `stale`:

- day carries the slot types the skeleton wants (optional second slots may be missing) → **keep**
- skeleton says rest and a rest sits there → **keep**
- long run more than 10 % off the ladder's target → **stale**
- day empty, wrong type, or something extra → **stale**

Frozen days always count as kept. **If `stale` is empty the job returns without calling the model at all** — previously it ran even when the answer had to be the same.

Otherwise kept days are marked `kept` in the skeleton (dropped from the day list, ignored by the validator's `dropUnknownDates` / `fillMissingDays` / slot restoration) and passed to the prompt as `keptSessions`: "steht bereits und bleibt unverändert — nicht zurückgeben". The model sees the whole week but only writes the open days, and only those get deleted and recreated.

### No day may end up empty

Twice a day in the plan held nothing at all — 31 Aug and 3 Sep. The app showed a hole mid-week. Both days were in the skeleton, and for both the revision history dutifully reported a change.

**The history could not catch it, because it was written before the sessions were persisted.** `PlanRevisionRecorder::record()` diffed `sessionsBefore` against `$aiSessions` — note that this is the *validated* plan, not the raw model answer, so it was closer to the truth than it first appears. What it could not see is everything that happens **after**: the creation loop skips dates it considers taken, and `sealGaps()` adds rest days. That is where "Ruhetag → Lockerer Lauf" came from for a day that never held a session.

Both plan jobs now record **after** writing and diff against what is actually in the database (`RegeneratePlanJob::writtenPlan()`). This removes the second source rather than adding another rule for it. `diff()` still accepts `untouchedDates`, but neither job passes it any more: with the real state on both sides, kept days match by themselves — and a kept day whose session vanished now shows up as removed, which is exactly the signal that was missing.

Worth knowing for anyone writing a test here: the divergence is narrow and hard to construct. Two attempts at a regression test passed with the old code too, because the validator had already reconciled the difference. The change is right by construction, not because a test proves the old behaviour wrong.

Several switches can drop a day, each defensible on its own: the model may omit it, the validator only fills a missing day when it is neither `finalized` nor `kept`, and the creation loop skips dates it considers taken. Rather than harden each switch, `RegeneratePlanJob::sealGaps()` looks at what actually landed: any skeleton day with **no session at all** (any plan, any status) gets a rest day and a `Log::warning`. A rest day is the honest filler — an invented workout would be worse than the admission that nothing is planned.

It queries by range with `whereDate`, not `whereIn` with date strings: under SQLite the latter matches nothing, and the guard would have papered the whole week with rest days. The test caught exactly that.

Worth knowing: when the model omits a day the **validator already restores the skeleton's slot with the right type** — `sealGaps` is the last line of defence for the `finalized` / `kept` paths it skips, not the normal route.

**A day can also be emptied outside a regeneration.** The reported case: the athlete skipped Wednesday for lack of time, the regeneration moved that session to Thursday, then he told the coach he could manage Wednesday after all — and the coach moved it back. `move_training_session` sets `planned_date` and saves; nobody looked at what stayed behind, and Thursday became a hole. `sealGaps()` cannot catch this, because no regeneration runs. `CoachChatService::sealVacatedDay()` closes the day where it is emptied — after a move and after a delete — and only when nothing else is left on it.

### The weekly volume drives the skeleton

This was the most consequential contradiction in the prompt. The skeleton filled days by **availability** and wrote "max. 120 min" per day; the model read that as an instruction. Two sections above, the volume block said, as binding: "der Wochenumfang darf 35,2 km NICHT überschreiten". For a real case that meant five sessions totalling 383 minutes — about 71 km — against a 35.2 km ceiling. No answer satisfies both. The model had to break one, and which one it broke it decided anew every time.

`WeeklyPatternService::applyVolumeBudget()` now runs after the long-run ladder:

- the long run's km come from the ladder and are subtracted first
- a fixed appointment consumes the time it actually takes (the athlete goes either way)
- what remains is shared across the other run slots, each with a **minimum** (`MIN_MINUTES_PER_TYPE`: 45 min for quality, 30 for easy)
- if the budget cannot carry them all, the easy runs get **shorter** first (down to `MIN_USEFUL_RUN_MINUTES`); only if even that does not fit is the least important dropped (reverse `PRIORITIES`), and never below `MIN_RUNS_PER_WEEK` (4) runs. A week that falls below five runs that way turns its second hard session easy instead (seit 30.10.2026, vorher: drei Läufe mit Substanz statt fünf)
- a day that loses its only slot becomes `rest`, never an open day
- availability stays a **ceiling**, never a target

Each run slot then carries `target_km` / `target_min`, and the prompt says `— Ziel 8.1 km (~45 min)` next to `hoechstens max. 120 min`. The validator pulls a session back when it deviates more than 30 % (10 % for the long run, which comes from the ladder).

The ceiling grows by `WeeklyVolumeService::MAX_PROGRESSION_PCT` per week across the window; flat would starve week two, whose long run is longer.

### 80/20 gilt im Gerüst, nicht nur im Prompt

Gemeldet im Sub-90-Check: in einer knappen Woche strich `budgetWeek()` beim Halbmarathon zuerst den **lockeren Lauf** — `easy_run` stand in `PRIORITIES` hinten. Übrig blieben langer Lauf, Tempolauf und Intervalle, während der Prompt 80/20 verlangte.

- `planWeek()` erlaubt eine **zweite harte Einheit erst ab fünf Einheiten** (`SECOND_HARD_FROM_SESSIONS`). Bei vier Läufen wären zwei harte die Hälfte der Woche; der freie Platz geht an einen lockeren Lauf.
- `leastImportant()` streicht den **letzten lockeren Lauf nie, solange eine harte Einheit offen ist**. Die Zielreihenfolge gilt sonst weiter.
- Der lange Lauf zählt dabei nicht als hart, obwohl er beim HM ein Renntempo-Finish hat.

**Die Phase hängt an der Distanz.** `Event::training_phase` (heute `PeriodizationService::phaseOn()`) sagte für jedes Rennen „≤ 14 Tage Race Week" — beim Halbmarathon setzt die Leiter genau dort den längsten Lauf. Jetzt: Race Week = letzte 7 Tage, Taper = `LongRunPlanService::taperDays()` (die einzige Quelle), davor je 6 Wochen Peak und Build. In der Rennwoche bleibt ein kurzer Renntempo-Reiz erlaubt — Taper heißt Umfang runter, Intensität halten.

**Intervall-Pace** kommt seit dem 25.10.2026 aus dem VDOT (I = 97,5–100 %, R = 105 %, siehe unten). Vorher reichte der Intervallbereich bis T + 4 s, also langsamer als die Schwelle.

### Periodisierung und 80/20 nach Zeit (seit 25.10.2026)

**Die Entlastungswoche kam nie an.** Die Leiter der langen Läufe zählte ihre Entlastung ab heute: jede dritte Woche ab dem Planungstag. Ein rollierender 14-Tage-Plan, der jeden Sonntag neu ansetzt, sieht immer nur Woche 1 und 2 — die dritte lag jedes Mal knapp hinter dem Fenster. Und der Umfangsblock im Prompt bat um „jede dritte bis vierte Woche Entlastung", ohne dass das Gerüst davon wusste.

`PeriodizationService` hängt jede Woche fest an den Renntag:

| Frage | Antwort | Wer liest |
|---|---|---|
| Phase | Base → Build → Peak → Taper → Race Week (Grenzen wie bisher, Taper aus `LongRunPlanService::taperDays()`) | Gerüst, Prompt, `Event::training_phase` |
| Entlastung | 3:1, **vom längsten Lauf rückwärts** gezählt — die Peak-Woche ist immer Belastung | Leiter (langer Lauf × 0,7), Gerüst (Laufumfang × 0,5 seit 30.10.2026, vorher 0,75; eine harte Einheit) |
| Umfang | Taper: 85 % / 70 %, Rennwoche 50 % | `applyVolumeBudget()`, Deckel im Prompt |
| Harte Einheiten | Base nur Schwelle/Steigerung (keine Intervalle) und eine; sonst zwei, Rennwoche eine | `planWeek()` |

Die Taper-Grenze ist `PeriodizationService::peakWeek()` — **eine** Definition, die auch die Leiter benutzt. Lägen beide Grenzen einen Tag auseinander, stünde der längste Lauf in einer Taperwoche. `Event::training_phase` rechnet nach Tagen (Anzeige: „Race Week" sind die letzten sieben Tage), der Plan nach Wochen; die Grenzen sind dieselben Konstanten.

**80/20 zählt doppelt** (Entscheidung von Jan): die Regel nach Einheiten bleibt (`SECOND_HARD_FROM_SESSIONS`), dazu höchstens **20 % der Laufminuten hart**. Hart heißt: der Hauptteil einer harten Einheit plus der Renntempo-Abschnitt des langen Laufs. Ein- und Auslaufen sind locker, Rennen zählen nicht (ein Marathon wäre allein 180 harte Minuten).

- `WeeklyPatternService::applyEightyTwenty()` gibt jeder harten Einheit `hard_min` (Richtwert Tempo 25, Intervall 20, Steigerung 15 min). Was der lange Lauf im Renntempo und ein fester harter Termin verbrauchen, geht vorher ab. Reicht der Rest nicht für zehn Minuten je Hauptteil, wird die **unwichtigste harte Einheit locker** (`eighty_twenty` am Slot) — eine halbe Intervalleinheit setzt keinen Reiz, ermüdet aber.
- Das Modell gibt `hard_min` mit zurück. `TrainingPlanValidator::enforceEightyTwenty()` setzt einen Hauptteil über dem Gerüst zurück und kürzt danach die Woche anteilig, falls sie insgesamt über 20 % liegt. Gekürzt wird `hard_min`, nicht die Dauer, und die Beschreibung bekommt den Satz, der gilt („Hauptteil höchstens 18 min (80/20)") — das Modell hat vielleicht „3×10 min" hineingeschrieben. `hard_min` wird nicht gespeichert; der Satz in der Beschreibung ist, was die Schritte-Erzeugung später sieht.
- Fehlt `hard_min` in der Antwort, gilt der Wert aus dem Gerüst. Sonst wäre eine vergessene Zahl ein Verstoß.

**Was tatsächlich gelaufen wurde:** `IntensityDistributionService` misst die letzten vier Wochen nach Pace, Runde für Runde aus den Strava-Laps; hart ist alles ab Zone 3 (74 % VO2max). Karte „Locker / Hart" in der Statistik (Reiter Form, bis 04.12.2026 auf Heute), und im Plan-Prompt mit der Anweisung, lockere Läufe ausdrücklich langsam anzusagen, sobald mehr als 25 % hart waren. Pace kennt keine Steigung — für einen einzelnen Lauf taugt die Zahl nicht, über vier Wochen gleicht es sich aus.

**Tests mit festen Fenstern brauchen ein festes Rennen.** `WeeklyPatternTest` baute das Gerüst ab dem 17.08.2026, legte das Rennen aber auf `now() + 60 Tage`. Solange die Phase egal war, fiel das nicht auf; mit Periodisierung lag das Fenster plötzlich in der Grundlage, und das Intervall fehlte. Das Rennen hängt jetzt am selben Datum wie das Fenster. Die Suite lief vor dem Merge an neun verschiedenen Tagen (Mo–So und zwei spätere Daten) grün.

### Norwegisches Modell — Doppel-Schwelle (seit 25.10.2026)

Der Athlet wählt sein Trainingsmodell selbst (Onboarding, Profil → Athletenprofil). Jans Entscheidungen:

- **Jeder darf**, mit Hinweis statt Sperre: `TrainingModelService::norwegianReadiness()` begründet eine Warnung unter 2 Jahren Erfahrung oder 40 km/Woche (Strava-Median).
- **Woche:** zwei Tage Doppel-Schwelle (morgens z. B. 5×6 min, abends 10×1000 m, beides knapp unter der Schwelle), eine kurze schnelle Einheit am Wochenende, ein **lockerer** langer Lauf (kein Renntempo-Abschnitt), sonst locker.
- **Statt 80/20:** höchstens 25 % der Laufminuten Sub-Schwelle, höchstens 5 % schneller als die Schwelle.
- **Kontrolle ohne Laktat:** Pace T + 5–15 s (`TrainingPaceService::SUB_THRESHOLD_SEC`, `paces['sub_threshold']`) und Puls höchstens Schwellen-HF − 5 (`PlanContextBuilder::SUB_THRESHOLD_HR_MARGIN`).
- **Ein Wechsel wirkt ab dem nächsten Montag**, solange ein Plan läuft (`training_model_next` / `_next_from`, `RunnerProfile::trainingModelOn()`); ohne Plan sofort. Das Datum entscheidet, kein Kommando — `PlanContextBuilder` fragt das Modell am ersten Tag des Fensters.

**Zwei Läufe an einem Tag sind hier die Regel, nicht der Fehler.** „Ein Lauf pro Tag" steht an fünf Stellen (Validator zweimal, Gerüst-Prompt, Plan-Prompt zweimal), und jede kennt jetzt genau eine Ausnahme: einen Tag, an dem das Gerüst zwei Slots mit `double = am|pm` trägt. Dort erlaubt `runsAllowed()` zwei Läufe und zwei harte Einheiten. Doppelt wird nur an einem Tag mit **Abendfenster** (`weekly_availability.*.second_min` ≥ 30, im Wochenraster unter „+ Abends"); ohne bleibt eine Einzel-Schwelle im Tagesfenster.

- **Morgen und Abend unterscheidet `part`**, nicht der Typ — beide sind `tempo_run`. Das Modell gibt `part` zurück; fehlt es, vergibt `assignParts()` es in Antwortreihenfolge. Jede typbezogene Prüfung (`slotFor()`, `belongsTo()`) paart über `part`, sonst bekäme der Abend das Ziel des Morgens. Gespeichert wird die Reihenfolge als `sort_order` (morgens vor abends); `PlanDeltaService` vergleicht in derselben Reihenfolge.
- **Sub-Schwelle ist `controlled`:** sie hält Abstand zu anderen harten Einheiten, verlangt aber **keinen Ruhetag danach** (`assignFreeDays()`) — nach der Doppel-Schwelle folgt ein lockerer Lauf. Ein Ruhetag pro Woche bleibt.
- **Phase:** Grundlage und Entlastungswoche ein Schwellentag ohne schnelle Einheit, Rennwoche eine Einzel-Schwelle, sonst zwei Tage plus schnell. Ein fester harter Termin ersetzt die schnelle Einheit.
- **Knappe Woche:** zuerst fällt die Abend-Hälfte (im Budget und in den Anteilen), der Morgen bleibt als Einzel-Schwelle (`normalizeDoubles()`).
- **Tagesbudget** an einem Doppel-Tag = Tagesfenster + Abendfenster.
- Die Dashboard-Karte zeigt nach erledigtem Morgen den Abend; „Locker / Hart" warnt im norwegischen Modell erst ab 35 % (`TOO_HARD_PCT_NORWEGIAN`), weil Sub-Schwelle nach Pace als hart zählt.

**Coach-Chat und Telegram kennen die Ausnahme** (`CoachDoubleDayTest`). Beide Hälften tragen `tempo_run`, also trifft eine Typ-Suche immer den Morgen; die Werkzeuge nehmen deshalb `part` (am/pm) und lösen die Hälfte über `sort_order` auf (`plannedRunsOn()`, `runHalf()`).

- `create_training_session` an einem Doppel-Tag **ohne `part` ändert nichts** und sagt dem Modell, es solle eine Hälfte nennen — eine dritte Einheit gibt es nicht, und Raten hiesse, die falsche zu überschreiben. Mit `part` wird genau diese Hälfte ersetzt.
- Aus einer Einzel-Schwelle macht `create` mit `part` eine Doppel-Schwelle nur unter denselben Bedingungen wie das Gerüst (`doubleAllowedOn()`: norwegisch an dem Datum **und** Abendfenster ≥ 30 min). Sonst gilt weiter „ersetzt statt verdoppelt".
- `move` **ohne `part` nimmt beide Hälften mit** („die Doppel-Schwelle lieber Mittwoch"); am Zieltag fallen **alle** Läufe weg, nicht nur der erste.
- Der Kontext markiert die Hälften („morgens"/„abends", `HEUTE ABENDS`), sonst plant der Coach den Abend im Gespräch weg.
- Das Telegram-Briefing zeigte schon beide Läufe, aber zweimal als „Heute:" — jetzt „Morgens:" / „Abends:".

### Die erste Woche nach einer Pause (seit 30.10.2026)

Gemeldet von Jan: HM am 11.04.2027, Ziel 1:25, Planstart 30.11. nach OP-Pause, Do gesperrt, Di Laufclub. Im Plan standen Mo bis Mi Ruhetag, ein lockerer Lauf und am Sonntag **20 km mit 6 km in 4:01** — für Jan das Tempo einer 5-km-Bestzeit. Der Prompt war nicht schuld; das Gerüst gab es so vor. Nachgebaut ohne Modellaufruf, Regression in `FirstPlanWeekTest`.

- **Ein Rennen ist kein längster Lauf** (Entscheidung von Jan). `WeeklyVolumeService` zählt es in den Wochenumfang, aber nicht in `longest_run` — erkannt an einer `race_prep`-Einheit oder am Datum eines eingetragenen Rennens. Der Berlin-Marathon (42,5 km) setzte die Leiter sonst sofort auf ihre Spitze.
- **Der lange Lauf ist höchstens 30 % der Woche** (`LongRunPlanService::MAX_SHARE_OF_WEEK`). Die Leiter bekommt den Wochendeckel als zweite Grenze, mit derselben Steigerung wie das Gerüst; nie unter eine Stunde. Vorher kannte sie nur den längsten Lauf: 20 km bei 36 km Deckel, und `budgetWeek()` strich den Rest.
- **Renntempo nach Phase:** Grundlage keins, Aufbau 15 % des langen Laufs, Spitze 30 % (`RACE_PACE_SHARE`).
- **Renntempo von der Form zum Ziel:** `PlanContextBuilder::rampRacePace()` legt je Slot `race_pace` fest — Prognose aus dem VDOT zu Beginn von Aufbau + Spitze (12 Wochen vor dem längsten Lauf), das Ziel in dessen Woche. `RunWorkouts::forSlot()` nimmt es statt `target_pace`. Das Ziel ist immer das unter Rennen eingetragene (Jan).
- **Wiedereinstieg:** Folgt auf einen Tag ein fester Termin, bleibt der Tag frei und der Termin nimmt die Stufe auf — vorher überschrieb der Pflicht-Ruhetag nach Stufe 1 den Laufclub. Stufen streicht das Budget nicht mehr; sie verbrauchen ihre Höchstdauer.
- **Höchstens zwei Tage ohne Lauf am Stück**, solange es anders geht: `spreadRuns()` verschiebt nach dem Budget einen lockeren Lauf, der an einem anderen klebt, in die Mitte der längsten Lücke.

**Der Plan-Prompt ist kurz** (seit 30.10.2026). Jans Prompt hatte rund 26.000 Zeichen und widersprach sich selbst: „kein Long Run" (Wiedereinstieg) neben 20 km (Leiter), „TSB frisch → Umfang erhöhen" neben der Pause, drei Zielzeiten. Das Modell wählt seit dem Katalog nur Baustein, Titel und Beschreibung — also bekommt es nur noch: Rennen mit Zielzeit (die unter Rennen eingetragene gilt, Entscheidung von Jan), Ziel gegen Form in einem Satz, Periodisierung, Tagesform/Garmin, Notizen der letzten acht Wochen (höchstens zehn, ohne Doppelte), Wiedereinstieg, das Gerüst und die Regeln. Gestrichen sind Tempotabelle, Laufliste, Umfang, Leiter, TSB, Rennergebnisse, Bewertungen, Distanzfokus und die alte Rennregel — das alles setzt der Code durch, und jede zweite Fassung im Prompt war eine Gelegenheit zum Widerspruch. Die Bausteine stehen je Tag nur mit Namen, die Beschreibung einmal in einer Legende. Der Backyard-Prompt ist unverändert. `PlanGenerationSmokeTest::test_the_plan_prompt_leaves_the_numbers_to_the_skeleton` hält es fest.

**Der Plan entsteht aus Verfügbarkeit, Kraft und Rad** (30.10.2026, Jans Entscheidungen nach dem ersten neuen Plan; `PlanFromAvailabilityTest`):

- **Wiedereinstieg nur in einem laufenden Plan**, den Krankheit oder Verletzung unterbricht. `PlanContextBuilder` verwirft ihn, wenn das Fenster nach heute beginnt oder der Auslöser eine Lauflücke ohne Krankheit ist (`break`). Vorher sah das Gerüst am 30.10. „verletzt am 26.10." und schrieb Stufe 1–4 in Jans erste Dezemberwoche, mit Schwelle am Sonntag. Die Dashboard-Karte (`statusFor()`) ist davon unberührt.
- **Erste Entlastung frühestens nach drei Belastungswochen** ab Planstart (`PeriodizationService::LOAD_WEEKS_BEFORE_FIRST_RECOVERY`). Planstart ist `plan_start_date`, sonst die früheste Einheit des Rennens — nicht `planStartsOn()`, das rückt täglich auf heute vor. Eine solche Woche fällt aus, der Rhythmus danach bleibt.
- **Entlastung nach Ermüdung vorziehen:** `FatigueCheck` zählt vier Signale der letzten sieben Tage (HRV unter Schnitt − Streuung, Ruhepuls ≥ +5, Energie ≤ 4, Muskelkater ≥ 7); ab zwei wird die nächste Woche Entlastung und als `events.early_recovery_week` gespeichert — eine Neuberechnung nimmt sie nicht zurück, wenn die Werte sich erholen. Nicht in Taper, Rennwoche, Spitzenwoche, höchstens einmal in vier Wochen; die nächste Rhythmus-Entlastung innerhalb von drei Wochen fällt aus. Gute Werte streichen keine Entlastung.
- **Umfang wie im Coach-Plan** (30.10.2026, Jans Mats-Plan als Vorbild, `CoachLikeVolumeTest`): `WeeklyVolumeService::level()` ist der beste Vier-Wochen-Schnitt der letzten zwölf Wochen (ohne Rennen); der Deckel startet bei mindestens `LEVEL_START_SHARE` (60 %) davon — nach Marathon und OP war der Schnitt der letzten sechs Wochen 21 km, und das Budget strich Läufe, deren Tage dann Kraft und Rad füllten. Steigerung 8 % (`MAX_PROGRESSION_PCT`), im Gerüst **nur über Belastungswochen** gezählt. Die Zahl der Läufe kommt aus der Verfügbarkeit (siehe „The weekly volume drives the skeleton"), Entlastung halbiert das Laufen.
- **Kraft so oft wie eingestellt** (`strength_days_per_week`, vorher nirgends gelesen). `WeeklyPatternService::applyStrength()` läuft nach der Laufwoche und **vor dem Rad** (sonst belegte die zusätzliche Fahrt den einzigen Tag mit Restzeit), setzt feste (nicht optionale) `strength`-Slots: zuerst freie verfügbare Tage (bis 45 min), dann neben einen lockeren Lauf, zuletzt hinter eine harte Einheit (je bis 30 min Restzeit). Nie am Tag vor langem Lauf oder harter Einheit, nicht in der Rennwoche, nicht ≤ 3 Tage vor einem Rennen, nicht in Stufe 1–2 eines Wiedereinstiegs; zwei Krafttage nicht nebeneinander, solange es anders geht. Optionale Kraft-Ergänzungen weichen der festen Zahl.


### Erholung nach dem Rennen (seit 13.11.2026)

Idee 4 aus der Ideenliste, Jans Antworten vom 13.11.2026. Vorher lief der Plan am Tag nach dem Rennen weiter, als wäre nichts gewesen. `App\Services\Plan\RaceRecovery` legt die Tage danach fest, im Gerüst und nicht im Prompt:

- **Länge nach Daniels:** rund ein lockerer Tag je 3 km (`lengthFor()`): 5 km 2 Tage, 10 km 3, HM 7, Marathon 14, höchstens 21. Tag 1 ist Ruhetag, ab 21 km die ersten zwei. **C-Rennen halbe Dauer**, ein Ruhetag. Der **5-km-Test** im Plan ohne Rennen zählt wie ein 5-km-Rennen.
- **Zustände je Tag:** `rest` (im Gerüst `available = false`, auch der Vereinstermin fällt aus), `short` bis zur Hälfte (Läufe höchstens 30 min, kein langer Lauf, keine Kraft), danach `easy` (normale Länge, langer Lauf erlaubt, aber ohne Renntempo). **Keine harte Einheit** in der ganzen Zeit, ein fester harter Termin fällt aus; die Bausteine sind nur `locker`/`lang_locker` (`RunWorkouts::variantsFor()` mit `recovery` am Slot). `pickDay()` meidet die Tage, `applyRaceRecovery()` macht locker, was trotzdem dort landet (Norwegisch, Wiedereinstieg; die Abend-Hälfte fällt weg), `capRecoveryRuns()` kürzt nach dem Budget.
- **Ermüdung verlängert** (`FatigueCheck`, 2 von 4 Signalen): bis zu drei lockere Tage mehr, nur für eine Erholung, die gerade läuft. Verkürzt wird nie.
- **Auch Rennen vor dem Fenster zählen** (`racesAround()`: Events und `race_prep`-Einheiten bis 24 Tage zurück) — nach dem Zielrennen beginnt der nächste Plan mit dem Rest der Erholung, und der Test bleibt sichtbar, obwohl `plan:roll-blocks` das Datum des offenen Ziels weiterschiebt.
- **Tagesvorschlag ohne Plan:** `AIController::todayFor()` gibt in der Erholung ohne Modellaufruf einen Ruhetag oder einen lockeren Lauf aus dem Katalog (30 min kurz, sonst 45, höchstens das Tagesfenster).
- Tests: `RaceRecoveryTest`.

### Erholungsquellen — eine Rangfolge, eine Zeile je Quelle (seit 04.12.2026, Paket 4)

Befund B12 der Plattform-Analyse: alle Uhren schrieben in **eine** Zeile je Tag (`garmin_daily_metrics`), `source` zeigte nur den letzten Schreiber. Verband jemand eine zweite Uhr, standen Werte zweier Geräte in einer Zeile; beim Trennen (gelöscht wird nach `source`) blieben fremde Werte stehen, und Garmin trennen löschte alles, auch was eine andere Uhr geschrieben hatte. Die Rangfolge stand als Kette „nicht, wenn Garmin … und nicht, wenn COROS …“ in fünf Importern, in `User` und in der Dashboard-Route.

- **`App\Services\Health\HealthSources`** ist die eine Stelle: `ORDER` (Garmin → COROS → Suunto → WHOOP → Polar → Apple Health), `leading($user)` (die Quelle, die gilt), `reads($user, $source)` (nur die führende schreibt), `watch()`, `label()`. Jeder Importer fragt `reads()`; `User::receivesHealthMetrics()` / `receivesWatchHealthMetrics()` lesen daraus. **Eine neue Anbindung mit Erholungswerten bekommt dort ihren Eintrag** (`ORDER`, `LABELS`, `delivers()`), sonst nirgends.
- **Eine Tageszeile je Quelle:** eindeutig ist (user_id, date, source), `source` ist nie leer (Zeilen ohne Quelle stammten aus der Zeit vor COROS und sind `garmin`). Geschrieben wird über `GarminDailyMetric::rowFor($userId, $date, $source)`, gelöscht mit `where('source', …)` — jede Quelle fasst nur ihre Zeilen an.
- **Gelesen wird über `GarminDailyMetric::leading()`**: je Tag die Zeile der ranghöchsten Quelle, die an dem Tag Werte hat. Ältere Tage einer rangniederen Quelle zählen weiter (wie bisher) — nur nie zwei Zeilen für denselben Tag. Ohne den Scope lesen nur die Importer, das Trennen, `/diagnose` (zeigt jede Zeile mit Quelle) und `readiness:check`.
- Was vor dem 04.12.2026 in eine gemeinsame Zeile geschrieben wurde, lässt sich nicht mehr trennen; in der Produktion gab es am 04.12. kein Konto mit zwei Quellen.
- Tests: `HealthSourcesTest` (hält auch eigene Ketten und Abfragen ohne `leading()` draußen). Die Migration `2026_12_04_210000` ist gegen MySQL 8.4 geprobt (der neue Index kommt vor dem Löschen des alten, sonst fehlt dem Fremdschlüssel auf `user_id` der Index).

### Readiness — Zone3s eigene Trainingsbereitschaft (seit 18.11.2026)

Jan: Garmin zeigte Trainingsbereitschaft 1 und empfahl Ruhetag, Zone3 schlug einen lockeren Lauf vor. Zwei Ursachen: der **Tagesvorschlag ohne Planeinheit** (`AIController::todayFor()`) und der **Coach-Chat** sahen die Werte der Uhr gar nicht, nur die Tagesform. Beide bekommen jetzt `GarminHealthSummary::forDay()` und die Readiness. Garmins Wert selbst kommt über keine API (Health API 1.2.2, Activity API 2.0 durchsucht), COROS' `queryRecoveryStatus` lieferte „Unknown“.

- **`App\Services\Readiness\ReadinessService::forDay()`**, 1–100, ohne Modell, für **alle Uhren gleich** (auch bei WHOOP gilt dieser Wert, nicht dessen Recovery — Jan). Teile mit Gewicht: HRV gegen Normalbereich 30, Schlaf (heute 70 %, drei Nächte davor 30 %) 25, Belastung ATL/CTL 20, Ruhepuls 15, Tagesform 10. Was fehlt, fällt aus der Gewichtung. **Ohne Wert der Uhr von heute keine Readiness**; vor der Tagesform wird schon gerechnet (Jan). Krank/verletzt deckelt auf 10, **zwei klare Warnsignale** (HRV, Ruhepuls, Belastung) auf 24 — guter Schlaf wiegt sie nicht auf (Jan, 18.11.2026, nach Garmin 1 gegen Zone3 47). Die Belastung zählt erst ab vier Wochen Uhr-Daten, vorher nur, wenn die akute Last mindestens doppelt so hoch ist wie die gewohnte (ab ATL 15). CTL und ATL beginnen bei 0 und werden deshalb durch den Anteil geteilt, den sie seit dem ersten Trainingstag erreicht haben können (`loadUntilYesterday()`, Anlaufkorrektur; 27.11.2026: nach einem Monat Garmin war die CTL nur halb so groß, und jede normale Woche galt als Überlastung). Punkte = 75 + 75 × (CTL − ATL) / CTL, ein Warnsignal erst ab ACWR 1,5 (Jan, 27.11.2026: vorher schon ab 1,25, mitten im normalen Aufbau). Stufen wie Garmin: 1–24 schlecht, 25–49 niedrig, 50–74 mäßig, 75–94 hoch, 95+ optimal.
- **Belastung nur aus Uhr-Aktivitäten** (`TrainingLoadService::calculate(withoutStrava: true)`) — der Wert steht in Prompts (Strava §5.3).
- **Der Coach schlägt vor, der Athlet entscheidet** (Jan): `readiness:check` (alle 15 min, 05–14 Uhr, `ReadinessProposal`) legt unter 25 einen Ruhetag, bei 25–49 statt einer harten Einheit einen lockeren Lauf als `SessionRecommendation` (`source = readiness`) an — höchstens einer je Einheit und Tag, Rennen und Kraft nie. Telegram über den Observer, sonst Push. Ohne Planeinheit wird der **Tagesvorschlag** unter 25 ein Ruhetag ohne Modell (`readiness_rest`), mit „Trotzdem trainieren“ (`adjust harder` → `readiness_declined`, gilt bis morgen). Der gespeicherte Vorschlag merkt sich `readiness_level` und wird bei einer anderen Stufe neu geschrieben.
- **Angezeigt** als erste Kachel unter „Körper“ (`readinessTile()` in `useRecoveryGauges.js`), oben im Telegram-Briefing, im Widget (`WidgetPayload.readiness`, Chip im Foto) und in der Live Activity (`readiness`/`readinessTone` im `content-state`, optional — alte Builds ignorieren es). Ton `sky` heißt in Swift `info`.
- **Über den Tag** (seit 26.11.2026, Jan: „er kann ja steigen oder auch fallen“, angezeigt wird nur der aktuelle Wert): `forDay()` ist der aktuelle Wert, `morning()` der Morgenwert (Belastung bis gestern, Verlauf aus `TrainingLoadService::calculate()['history']`). Der aktuelle zieht ab: jede Einheit von heute ab ihrem Ende `TSS × 0,35` (höchstens 30, am Tag 40), in 12 h zur Hälfte erholt (`TrainingLoadService::sessionsOn()`); mit Garmin `(Hoch − Stand) × 0,2` der Body Battery (höchstens 15, nur wenn der Stand höchstens 6 h alt ist; liegt er nach der Einheit, zählt das Training halb). Lädt die Body Battery wieder, steigt der Wert. `body_battery_now`/`_at` = letzter Punkt aus `stressDetails` (ein älterer Teil überschreibt ihn nicht). **Morgenwert** nehmen `readiness:check`, der Tagesvorschlag (`AIController::todayFor()`) und `RecommendForWellbeingJob` — der Plan ändert sich nicht von selbst; Kachel, Widget, Live Activity, Telegram und Coach-Chat (auch `get_health`) den aktuellen, **kein Push** bei einem Abfall. Andere Uhren: nur das Training bewegt den Wert (COROS-Stressverlauf und WHOOP-Strain folgen ggf.). Die Teile stehen in `today`; `/diagnose/users/{id}` zeigt `readiness_morning` und `garmin_pushes` (wann Garmin schickt). Gewichte sind ungeeicht, Jan vergleicht mit Garmin.
- **Polar Nightly Recharge** (1–6) steht in `garmin_daily_metrics.recharge_status`, nur im Prompt und Briefing, nicht in der Readiness.
- Tests: `ReadinessTest`.

### One verdict on the goal, not two

`TrainingPaceService` judged the goal from threshold pace ("Das Ziel passt zur heutigen Form"); `LongRunPlanService` judged it from the ladder ("Mit dieser Vorbereitung ist die Zielzeit unwahrscheinlich"). Both landed in the same prompt as fact, with no precedence, and the model picked one at random for the description.

`TrainingPaceService::combinedVerdict()` is now the only place that answers it, and it takes the ladder into account: speed and endurance are two preconditions, and a ladder that cannot reach the required peak overrides a flattering pace comparison. `LongRunPlanService` states the km shortfall as a finding and says nothing about the goal.

**The weekly overview is derived from the days**, not from `planWeek`'s return — that runs before the budget drops slots, so the overview used to name sessions the day list no longer had.

### Die Zielprüfung auf Heute fragt dieselbe Leiter (seit 04.12.2026)

Gemeldet aus der Design-Prüfung (Jan: „Go“): Ziel 1:45, Form für 1:42:58, und der gefüllte Knopf der Karte hieß „Ziel 1:50“ — ein langsameres Ziel, obwohl das Tempo passt. `GoalCheckService` maß die Ausdauer nur am Stand von heute (Wochenumfang und längster Lauf unter 70 % → langsamer vorschlagen) und wusste nichts davon, dass der Plan sie aufbaut. Jetzt:

- **Die Ausdauer misst gegen den Plan.** Ist der Umfang heute dünn, fragt die Prüfung `PlanContextBuilder::longRunLadder()` — dieselbe Leiter mit denselben Eingaben wie der Planbau (Umfang mit Interview-Korrektur, Pace des langen Laufs, längster Tag, ab Planstart). Vier Zustände (`base()`): `solid` (trägt heute), `building` (Leiter erreicht ihr Ziel rechtzeitig), `day` (der längste Trainingstag ist zu kurz: `ideal_peak_km` unter `free_peak_km`), `weeks` (die Wochen reichen nicht). Eine eigene Rechnung daneben wäre die zweite Wahrheit.
- **Urteile:** `too_ambitious` (Form mehr als 8 s/km langsamer als das Ziel), `pace_ok_base_thin` (Tempo passt, Ausdauer `day`/`weeks`), `too_conservative`, neu `base_building` (Tempo passt, der Plan baut auf): grün „Ziel passt“, **einmal je Ziel** (nie mehr nach einer Bestätigung), **kein Push**.
- **Der gefüllte Knopf schlägt nie ein langsameres Ziel vor, wenn die Form das Ziel trägt.** Bei `pace_ok_base_thin` heißt er „1:45 behalten“, das Anpassen steht daneben. Der Server liefert die Karte fertig: `status` (Ton, Label), `headline`, `rows` (Tempo, Umfang mit Ton), `primary`/`secondary`/`link` (`action` = `edit` oder `confirm`). `Dashboard.vue` zeichnet nur.
- **Der Vorschlag rechnet mit der Ausdauer am Renntag** (langer Lauf der Leiter gegen `free_peak_km`), nicht mit der von heute: Jan bekam nach der OP-Pause bei einer Form für 1:34:54 „Ziel 1:40“ vorgeschlagen. Eine Prognose, wie viel schneller jemand bis zum Rennen wird, gibt es **nicht** — der Vorschlag ist die heutige Form (auf fünf Minuten gerundet) plus Aufschlag für fehlende Ausdauer.
- **Nicht am ersten Tag:** ein Ziel wird erst sieben Tage nach dem Anlegen geprüft (`events.created_at`) und erst ab drei Läufen in den sechs Wochen des Umfangs.
- Die Zahlen im Text sind die der Leiter („der lange Lauf wächst auf 20 km“), nie geschätzte. Tests: `GoalCheckTest` (feste Gegenwart, weil die Leiter an Wochengrenzen hängt).

### Rest days are binding

Free days used to be written into the prompt as `type="rest" ODER lockere Einheit` — the model decided, differently on every run. `WeeklyPatternService::assignFreeDays()` decides now: the day after a hard session is rest, every week has at least one, everything else becomes an easy run. The validator enforces it. A test asserts that building the skeleton twice yields the same thing.

### Sports are separated on two fields

Everything that was neither a run nor strength used to be stored as `type = 'easy_run'`. The coach reviewed a swim as a run, a 1.5 km swim polluted the pace baseline and the weekly running volume, and — worst — the load calculation rated every activity by *running pace*.

Separation now hangs on **two** fields, deliberately:

| Field | Meaning |
|---|---|
| `type` | what kind of training — `easy_run`, `interval`, `strength`, **`cross_training`** |
| `sport_type` | what it was done with — Strava's sport, `NULL` = running |

`isRun()` requires both to agree (`RUN_TYPES` ∧ `RUN_SPORTS`), so a legacy row with `easy_run` + `Ride` still fails the check. `runsOnly()` is the query scope. `sportLabel()` gives the German name; controllers expose it as `sport_label` (null for runs).

A cross-training session still gets a review — it just gets the right one: the sport is named, running pace and zones are off limits, swim distance is reported in metres, and the framing is "Alternativtraining, KEINE Abweichung vom Laufplan" rather than "ungeplant".

**Reviews are written once and then stand.** A migration repairs the session, never the text that was already written about it. `review:rewrite` clears `coach_review`/`reviewed_at` and re-dispatches the job (`--user`, `--session`, `--cross`, `--days`, `--yes`) — it costs one model call per session and posts a fresh chat message, so it is deliberately manual.

**`TrainingLoadService` computes TSS per sport.** Pace-based rTSS is running-only. A bike moves faster than a human runs, so the intensity factor pinned at its 1.5 ceiling: a 25-minute ride scored 94 TSS against 64 for a 10 km run, and 40 minutes of swimming scored 6. CTL/ATL/TSB — and with them the "Form" line in the plan prompt — were wrong for anyone who cross-trains. Other sports use heart rate (comparable across sports; speed is not), falling back to duration.

### Pinned sessions

Both plan jobs delete `status = 'planned'` sessions before writing the new plan. Sessions the athlete set through the coach chat carry `pinned_at` and are **excluded from that cleanup**, then re-linked to the new plan (the plan page loads only sessions of the active plan — without re-linking they would silently vanish). Their day counts as taken for the skeleton, and the prompt names them so the model plans *around* them instead of next to them.

### Return to run

`ReturnToRunService` is the single source for "is this athlete coming back from something". `statusFor()` feeds the dashboard card, `forPlan()` feeds both the skeleton and the plan prompt. Before that they had separate detections and contradicted each other inside the same prompt — the skeleton demanded a tempo run on the day the safety rule demanded 30 easy minutes, and the model satisfied both by planning two runs.

### Pace formatting

**`App\Services\PaceFormat` is the only place that turns a number into `M:SS`.** It used to exist in twenty-three copies across controllers, jobs and services, and they did not agree: most truncated, the coach review rounded. The same run read 5:59 on one page and 6:00 on another.

| Method | Input | Rounding |
|---|---|---|
| `fromSeconds()` | seconds per km | round — the canonical one |
| `fromSpeed()` | m/s (Strava) | round |
| `fromMinutes()` | decimal minutes (`threshold_speed`, 5.5 = 5:30) | round |
| `target()` | seconds per km of a **goal** | **floor** |
| `hms()` | seconds | — |

`target()` is not cosmetic. 3:30 over 42.195 km is 298.6 s/km: rounded that reads 4:59, and running it lands on 3:30:22 — the goal missed. Floored it reads 4:58 → 3:29:36. A measured pace describes, a target pace instructs.

Always round once on whole seconds, then split. Truncating the minute while rounding the second produced "5:00" for a six-minute pace.

Total times (`3:26:21`, `1:35 Std`) stay out of this class — different quantity, different presentation.

### VDOT — eine Zahl für Tempi, Zonen und Prognose (seit 25.10.2026)

Vorher hingen alle Tempos an festen Faktoren auf die Schwellenpace (5 km = T × 0,90, Marathon = T × 1,12, locker = T + 46 bis 81 s). Bei T = 4:15 sagte Zone3 für 5 km 19:08 voraus (Daniels: 19:56) und für den Marathon 3:20:51 (3:10:39). Ein fester Sekundenabstand bedeutet ausserdem für einen 3:30-Läufer etwas anderes als für einen 6:00-Läufer.

Drei Klassen, eine Richtung:

| Klasse | Aufgabe |
|---|---|
| `Vdot` | reine Mathematik: Daniels/Gilbert-Formeln, Zonen- und Trainingsintensitäten als Anteil am VO2max |
| `VdotService::forProfile()` | **woher** der VDOT kommt — die einzige Stelle, die das entscheidet |
| `RunnerProfile::vdot()` / `vdotInfo()` | der Zugang für alle anderen, pro Instanz gemerkt |

**Quelle (Entscheidung von Jan):** Schwellenpace und Strava-Bestzeiten der letzten 6 Wochen (5 km, 10 km, HM, Marathon — nicht 1 km, die Formel gilt ab ~1,5 km) werden je in einen VDOT umgerechnet, **der höhere gilt**. Eine Bestzeit ist eine Untergrenze der Form; eine langsame Teilstrecke aus einem lockeren Lauf drückt deshalb nichts nach unten. **Seit 27.10.2026 ist Garmins VO2max die dritte Quelle** (Entscheidung von Jan): der neueste Wert der letzten sechs Wochen aus den User Metrics, gleichrangig, es gilt der höchste. Garmin schätzt anders als Daniels — ein zu optimistischer Wert macht alle Tempi schneller; die Herkunft steht im `label` (Profil → Laufzonen, Coach-Kontext). **Seit 17.11.2026 zählt die VO2max der Uhr nur, wenn es keine gemessene Schwelle gibt** (Jan: Garmin 51 → 4:11 angezeigt, Läufe und Garmins eigene Laktatschwelle sagten beide 4:21; die Health API liefert die Laktatschwelle nicht). Sie steht weiter in `candidates`/`ignored` und unter „Prognosen & Verlauf“ → „Woher die Schwelle kommt“ (`thresholdDisplay()['sources']`). Bestzeiten zählen neben der Messung wie bisher. Ohne Messung kann die Rechnung aus den eigenen Läufen die Uhr schlagen (seit 04.12.2026, siehe „Eigene Läufe schlagen die Uhr“).

Daran hängt alles, was ein Tempo nennt: `RacePredictionService::forVdot()` (Dashboard, Planseite, Prognose-Job, `GoalCheckService`), `TrainingPaceService` (E 59–74 %, T 88 %, I 97,5–100 %, R 105 %, M aus der Marathonprognose), die Pace-Zonen und `WorkoutPaceResolver` (Zonenziel aus `Vdot::ZONE_TARGET`: Zone 4 = T, Zone 5 = I — nicht die Bandmitte).

**`pace_zones` wird nicht mehr gelesen, sondern berechnet.** Ein Accessor auf `RunnerProfile` liefert die Zonen aus dem VDOT; die Spalte zählt nur noch ohne VDOT. Gespeichert wurde an drei Stellen, gelesen an fünf — und mit den Bestzeiten als zweiter Quelle wäre der gespeicherte Wert nach jedem schnellen Lauf veraltet. Dabei fiel auf, dass der Coach-Chat die Zonen über `min`/`max` las, die es nie gab: er sah seit jeher leere Zonen.

`RacePredictionConsistencyTest` prüft gegen Daniels' Tabelle (VDOT 40–70, 0,2 % Toleranz). Der Wert bleibt ungerundet, bis er angezeigt wird — aus einem auf eine Stelle gerundeten VDOT käme T um eine Sekunde neben der gemessenen Schwelle heraus.

**Eine Bestzeit, die nicht stimmen kann, zählt nicht** (seit 04.12.2026, Befund B9 der Plattform-Analyse). Der höchste VDOT gewinnt, also hebt **eine** falsche Bestzeit sechs Wochen lang jedes Tempo (03.12.2026: Apples doppelte Streckenreihe, VDOT 134). `BestEffortService::implausible()` ist die eine Regel: schneller als 2:23/km, ab 5 km ein VDOT über 85, der Abschnitt länger als sein Lauf (3 % Luft), ab 5 km mehr als 1,6-mal so schnell wie der ganze Lauf im Schnitt. `syncFromActivityData()` speichert so eine Bestzeit nicht (Warnung „Bestzeit verworfen“ — keine Bestzeiten-Seite, kein Jubel), `VdotService` zählt eine früher gespeicherte nicht. **Bewusst kein Vergleich mit der bisherigen Form:** ein echtes Rennen lag 14 % über der gespeicherten Schwelle (12.08.2026), und genau das soll die Tempi heben. Ein GPS-Sprung von wenigen hundert Metern fällt durch das Netz. Vor dem Scharfschalten lief die Regel lesend über den Bestand (`best_efforts_rejected` in `/diagnose/thresholds`): kein Treffer bei 16 Konten. Tests: `BestEffortPlausibilityTest`.

### Threshold Pace Calculation

`CalculateThresholdPaceJob` → `AthleteProfileService::calculateThresholdPaceWithAI()`:
- Sends recent Strava runs with pace, HR, distance, duration
- AI returns `{"threshold_pace":"M:SS"}` JSON
- Stored as `RunnerProfile.threshold_speed` (float minutes/km, e.g. 5.5 = 5:30/km)
- While calculating: `threshold_pace_calculating = true` flag shown in UI
- **Hoechstens einmal pro Woche** (`ActivityImportService::THRESHOLD_RECALC_DAYS`, seit 28.10.2026, vorher 24 h) — ein Testlauf rechnet sofort. Laeuft auf dem mittleren Modell ueber Flex.

**Gerechnete Schwelle im Schattenbetrieb** (seit 04.12.2026, Paket 3 Etappe 2; Jan: rechnen statt Modell, aber erst nach einem Vergleich an echten Daten umschalten). `App\Services\Run\ThresholdEstimate::forUser()` rechnet aus den Straßenläufen der letzten 42 Tage zwei Werte, immer gleich und mit Herkunft: **Leistung** (der zusammenhängende Abschnitt ab 10 min mit dem höchsten VDOT, aus aufeinanderfolgenden Runden, dem ganzen Lauf oder den gespeicherten Bestzeiten, nach Uhrzeit — eine Untergrenze) und **Puls** (`Vdot::fromHeartRate()`: Sauerstoffbedarf des Tempos geteilt durch den Anteil, den der Puls nach Daniels' Tabelle anzeigt; Runden ab Minute 8 bis 75, 70–97 % des Maximalpulses, je Lauf nach Zeit gemittelt, Median über mindestens drei Läufe). Maximalpuls = Profil, außer die Uhr hat im letzten Jahr mehr gemessen (zweithöchster Wert). Vorschlag = der höhere von beiden. Runden schneller als 2:23/km und VDOT außerhalb 20–85 zählen nicht. **Im Produkt liest sie nur `VdotService`, wenn sie der VO2max der Uhr deutlich widerspricht (nächster Absatz)** — sonst nur `GET /diagnose/thresholds` (`?days=` und `?at=` nur zum Vergleichen; `ThresholdComparison`: je Konto Modell, Rechnung, Bestzeit, Uhr, gelaufene Rennen, alles als Schwellenpace). **Entschieden (Jan, 04.12.2026, Doc „Schwelle: Modell gegen Rechnung“): das Modell bleibt**, die Rechnung läuft als Kontrolle mit. An sechs gelaufenen Rennen war sie nicht genauer: mit hartem Lauf im Fenster ±5 s, ohne bis 26 s zu langsam (sie sieht keine Intervalle), der Pulswert schwankt. Gegenprobe wiederholen, wenn mehr Konten Rennen gelaufen sind. Tests: `ThresholdEstimateTest`.

**Eigene Läufe schlagen die Uhr** (seit 04.12.2026, Jan). Ohne gemessene Schwelle galt die VO2max der Uhr allein; bei zwei Konten mit Apple Health stand die Schwelle damit zwei Minuten pro Kilometer vor dem, was ihre Läufe zeigen (5:45 gegen gerechnete 7:42, eine Athletin an den Coach: „Die Läufe müssen langsamer oder?“). `VdotService::forProfile()`: **keine gemessene Schwelle, mindestens drei Straßenläufe in sechs Wochen (`OWN_RUNS_MIN`), und die Uhr mehr als 45 s/km schneller als die gerechnete Schwelle (`WATCH_GAP_SECONDS`)** → vierte Quelle `runs` (Wert und Herkunft aus `ThresholdEstimate`, „aus 4,2 km in 24:15 am 09.11.“ bzw. „aus Puls und Tempo von N Läufen“), die Uhr steht unter `ignored` („zählt nicht, deine Läufe zeigen deutlich weniger“). Ein schneller Lauf hebt die Rechnung sofort; liegt sie wieder innerhalb von 45 s, gilt die Uhr. Mit gemessener Schwelle ändert sich nichts, die Rechnung wird dann gar nicht gefragt. `VdotService` lädt das Konto dafür selbst (`User::find`), nie über `$profile->user` — die Relation bliebe am Profil hängen und ginge mit ihm ans Frontend. Die Migration `2026_12_04_150000` hat bei den Betroffenen die geplanten Läufe ab heute neu gebaut (`sessions:rebuild-steps --pinned`). Ändert sich der VDOT sonst, folgen die geplanten Läufe über `PaceRefresh` (nächster Absatz). Tests: `OwnRunsBeatWatchTest`.

**Geplante Läufe folgen einer neuen Schwelle** (seit 04.12.2026, Jan). Eine Neuberechnung lässt jeden Tag stehen, der zum Gerüst passt, samt seinen Tempi; am 04.12.2026 standen bei drei Konten Läufe aus zwei Ständen nebeneinander (ein lockerer in 5:10–6:12, der nächste in 4:53–5:52). Jetzt:

- **Jeder Abschnitt aus dem Katalog trägt `pace_key`** (`App\Services\Run\PaceKeys`): den Namen seines Tempos in der Tabelle (`easy`, `threshold`, `interval` …) oder eine Rechnung darauf (`threshold+10`, `threshold-8`, `interval.slow`, `long~marathon`, `easy>threshold:2:8`). `RunWorkouts` rechnet seine abgeleiteten Tempi über `PaceKeys::resolve()` — eine Formel, nicht zwei. **Ein neuer Baustein holt sein Tempo über `$this->at($p, 'key')`**, sonst folgt er nie; `PaceRefreshTest::test_every_pace_in_the_catalog_knows_where_it_comes_from` schlägt an.
- **Ohne Schlüssel bleibt ein Tempo, wie es ist:** ein Wunsch-Tempo aus dem Coach-Chat (`easy_pace`/`hard_pace`, `SessionStructure::apply()` nennt die überschriebenen Einträge als `fixed`), das Renntempo der Woche (`race_pace` am Slot, `forSlot()`), ein Builder-Workout.
- **`App\Services\Run\PaceRefresh::forUser()`** ist die eine Stelle, die nachzieht, ohne Modell: geplante Läufe ab heute, jeder Abschnitt neu aus der heutigen Tabelle. **Der Ablauf bleibt** — ein Abschnitt nach Zeit behält seine Dauer (die Strecke folgt), einer nach Strecke seine Meter (die geschätzte Dauer folgt). Gespeichert wird mit Beobachtern, also bekommen die Uhren die Einheit neu.
- **Erst ab 1,5 %** (`MIN_SHIFT`) Änderung der geltenden Schwellenpace, gemessen am VDOT, auf dem die geplanten Einheiten zuletzt standen (`runner_profiles.paces_vdot`, verborgen) — nicht am Vortag, kleine Schritte summieren sich. Darunter bekäme jede Uhr nach jedem Lauf alles neu.
- **Auslöser:** `paces:refresh` um 04:55 für jeden mit geplanten Läufen (fängt jeden Weg, auf dem sich der VDOT bewegt: Bestzeit kommt oder fällt aus den sechs Wochen, Uhr, Profil von Hand) und sofort am Ende von `CalculateThresholdPaceJob`. `--user`, `--force`.
- **Bestand:** die Migration `2026_12_04_170000` hat den geplanten Läufen ab heute Schlüssel gegeben (`PaceRefresh::backfill()`: nur wo Tempo, Art und Zone genau zu einem Schlüssel des Bausteins passen) und sie auf den heutigen Stand gezogen. Für ungepinnte Einheiten aus einem älteren Stand sucht `builtWith()` den VDOT, mit dem **alle** ihre Tempi aufgehen; hinter einem Pin wird nicht gesucht (dort kann ein Wunsch stehen).
- `sessions:rebuild-steps` baut weiter den ganzen Ablauf neu (und verliert dabei `hard_min`, Renntempo-Kilometer und Rampe aus dem Gerüst) — für einen neuen VDOT ist `paces:refresh` der richtige Weg.
- Tests: `PaceRefreshTest`.

## OpenAI Integration (`app/Services/AI/`)

`OpenAIService` no longer exists — it was 2786 lines of transport plus twenty-two prompt builders. Now:

| Class | Responsibility |
|---|---|
| `OpenAIClient` | transport only: model choice, timeout, `ai_logs` entry, error handling |
| `TrainingPlanGenerator` | `event_plan` — the big prompt, standard and backyard variants |
| `CoachChatService` | chat + the tools the coach may use on the plan |
| `SessionContentService` | session review, wellbeing adjustment, backyard steps (run steps come from `Run\RunWorkouts`) |
| `CoachingTextService` | reviews, race texts |
| `AthleteProfileService` | threshold pace |
| `TalksToOpenAI` | trait that injects the client |

**Three-model setup (seit 28.10.2026):**
- `OPENAI_MODEL` (default `gpt-5.6-sol`) — `$ai->main()`: nur noch event_plan (und der tote `chatWithCoach()`)
- `OPENAI_MODEL_MID` (default `gpt-5.6-terra`) — `$ai->mid()`: coach_chat, threshold_pace
- `OPENAI_MODEL_MINI` (default `gpt-5.6-luna`) — `$ai->mini()`: everything short

Listenpreise je 1M Token (Stand 10/2026): Astra 10/50 $, **Sol 4/20 $** (laut mehreren Quellen Aktion bis ~21.11.2026, danach 5/30 $ — dann `AiLog::RATES_USD_PER_MTOK` nachziehen), Terra 2/12 $, **Luna 0,20/1,20 $**. Gecachte Eingabe kostet ein Zehntel, Flex die Haelfte. Der Plan bleibt auf Sol: er ist die schwerste Aufgabe der App, und jede Modellschwaeche landet als Validator-Korrektur. Der Coach-Chat laeuft ohnehin mit `reasoning_effort: none`, also ohne das, wofuer Sol den Aufpreis nimmt; zurueck auf Sol geht es mit `OPENAI_MODEL_MID=gpt-5.6-sol`.

**Seit 28.10.2026 kostet jeder Aufruf echtes Geld.** Bis dahin war das Konto im Programm *complimentary daily tokens* („Share inputs and outputs with OpenAI" unter Data controls) und bezahlte mit Daten — darunter Garmin-Gesundheitsdaten aller Athleten (DSGVO Art. 9). Jan hat das Teilen abgeschaltet. Das Guthaben ist begrenzt (bis 20 $ im Monat, Auto-Reload aus), das Projekt hat ein hartes Monatslimit von 15 $ auf der Plattform, und **bei 0 $ hoert die API auf zu antworten — dann steht jede KI-Funktion still.**

**Die Kostenbremsen im Client** (`OpenAIClient`, getestet in `OpenAICostControlTest`):

- **Flex fuer alles im Hintergrund** (`chat(..., background: true)`, `service_tier: flex`): event_plan, threshold_pace, session_review, weekly_review, race_prediction_text, coach_pr. Gleiches Modell, halber Preis, langsamer. Lehnt Flex mit 429 ab (keine Kapazitaet) oder laeuft das doppelte Zeitlimit ab, folgt **ein** Versuch auf Standard. Die Job-Timeouts sind darauf ausgelegt (2 × HTTP-Zeitlimit + 1 ×). Was ein Athlet im Browser abwartet, bleibt auf Standard. Abschalten: `OPENAI_FLEX=false`.
- **Tagesbudget in Euro** aus `ai_logs.cost_eur`: `OPENAI_BUDGET_DAILY_EUR` (1,00, alle zusammen — faengt eine Schleife ab, auch im Plan) und `OPENAI_BUDGET_USER_DAILY_EUR` (Vorgabe 1,00 pro Athlet über **alle** KI-Aufrufe — Chat, Reviews, Vorschläge, Schwelle, Sprache/Bild; der Plan zählt mit, wird aber **nie gesperrt**: er laeuft meist ohne Zutun des Athleten). Ist es voll, bekommt der Athlet **einmal am Tag** Bescheid, über Telegram, sonst Push (`OpenAIClient::notifyBudgetReached()`, Jan 22.11.2026). **Pro Athlet im Admin** (`/admin/users/{id}` → KI-Aktivität) stehen beide Grenzen nebeneinander: Anfragen (`ai_daily_limit`) und Euro (`users.ai_daily_budget_eur`, leer = Vorgabe, 0 = unbegrenzt). Bis 06.11.2026 stand dort nur die Anzahl — Jan setzte sie hoch, und Telegram meldete weiter „Kontingent aufgebraucht“, weil das Euro-Budget sperrte. Der Admin zeigt jetzt, welche Grenze greift (`OpenAIClient::chatBlockReason()`); Telegram sagt bei Notbremse/Budget für alle nicht mehr „dein Kontingent“. Ein gebremster Aufruf schreibt eine `ai_logs`-Zeile mit `status = skipped`; `isRateLimited()` (Chat, Telegram) kennt die Budgets.
- **Die Euro-Grenzen stehen im Admin unter Einstellungen** (seit 22.11.2026, Jan): `app_settings.openai_budget_daily_eur` / `openai_budget_user_daily_eur` schlagen die beiden Umgebungsvariablen (`OpenAIClient::dailyBudgetEur()`, `userDefaultBudgetEur()`). Die Migration `2026_11_22_090000` hat das Tagesbudget für alle auf **5 €** gesetzt, `2026_11_22_100000` die Vorgabe je Athlet auf **1 €**.
- **Inhaltsfilter (`invalid_prompt`)** (seit 22.11.2026): OpenAI lehnte eine harmlose Coach-Frage mit HTTP 400 „flagged as potentially violating our usage policy“ ab. Der Coach-Chat versucht es dann zweimal entschärft (ohne Verlauf, dann auch ohne Athletendaten, nur solange kein Werkzeug lief) und sagt sonst `CoachChatService::FLAGGED_REPLY`; geloggt als Warnung, nicht als Fehler (kein Sofort-Push). Bei jedem fehlgeschlagenen Werkzeug-Aufruf stehen in `ai_logs.full_prompt` alle Nachrichten (JSON) und in `full_response` OpenAIs Antwort — vorher nur die Frage. `CoachFlaggedPromptTest`.
- **Notbremse:** antwortet OpenAI mit `insufficient_quota` oder `*_spend_limit_exceeded`, pausieren alle Aufrufe 60 min (`OpenAIClient::BLOCK_KEY` im Cache), und die Admins bekommen sofort einen Push. Ein gewoehnliches 429 (Ratenlimit) zieht sie nicht. `perf:watch` meldet gebremste Aufrufe der letzten 24 h.
- **Prompts und Antworten bleiben 30 Tage** (seit 17.11.2026, Jan): `ai:prune-logs` (04:45, `PruneAiLogContent`) leert `full_prompt`, `full_response` und beide Vorschauen älterer Zeilen — sie tragen Gesundheitswerte. Token, Kosten, Modell und Status bleiben für Budgets und Admin. Steht so in /privacy und in der Antwort an Zepp (Vertrag 13.1). Wer einem Modellfehler nachgeht, hat also 30 Tage.
- `ai_logs` traegt `cached_tokens`, `reasoning_tokens` und `service_tier`; `calculateCost()` rechnet Cache und Flex ein. Ohne diese Spalten laesst sich keine Sparmassnahme nachmessen.
- **Auftragsverarbeitung (DPA) mit OpenAI seit 13.11.2026**, abgeschlossen von Jan als Privatperson mit OpenAI Ireland Ltd. (EWR-Kunde; Weitergabe in die USA über SCCs). Das PDF liegt in den Projektdateien unter `openai-dpa/`. Es ist COROS' erste Bedingung für KI auf COROS-Daten. Schedule 1 sagt „keine sensiblen Daten vorgesehen“ — das ist OpenAIs nicht verhandelbares Standardformular; die Rechtsgrundlage für Gesundheitsdaten bleibt die ausdrückliche Einwilligung (Art. 9 Abs. 2 lit. a).
- Die KI-Zusammenfassung im Admin-Changelog ist weg (Jan, 28.10.2026): jeder Push auf `main` kostete einen Aufruf fuer einen Text, den die Commits schon erzaehlen.

**`AiLog::calculateCost()` kannte lange nur GPT-4o-Preise** und fiel fuer alles andere still darauf zurueck. Gelaufen ist seit Monaten gpt-5.5 — jede Euro-Zahl im AI-Log war mit den Preisen eines Modells gerechnet, das gar nicht im Einsatz war. Ausloeser war der exakte Schluesselvergleich: konfiguriert war `gpt-5.5-2026-04-23`, in der Tabelle stand nicht einmal `gpt-5.5`. Die Suche streift jetzt einen Datumsanhang ab, und ein wirklich unbekanntes Modell kostet 0 **und schreibt eine Warnung** — eine sichtbare Luecke statt einer erfundenen Zahl.

**Critical quirks for gpt-5.5 (reasoning model):**
- `temperature` is NOT supported — do not pass it
- Uses `max_completion_tokens`; internal reasoning tokens eat into the budget, so use at least 700 even for short answers, and **≥ 16000 for a full plan** (too low returns an empty completion with `finish_reason: length`)
- All calls are logged to `ai_logs` (21 call types; `AiLog::$call_type_label` gives the German name, unlabelled types fall through to the raw key)

Calls go through `$this->ai->chat(string $callType, array $messages, float $temperature, int $maxTokens, int $timeout = 30, ?string $model = null)`, or `chatWithTools()` for the coach chat. `systemPrompt()` prepends the coaching philosophy and the selected coach's personality.

**Eine Lesestelle für JSON, und eine unlesbare Antwort steht im KI-Log** (seit 04.12.2026, Paket 3 Etappe 3). Wer eine Modellantwort als JSON liest, liest sie über `OpenAIClient::jsonObject()` / `jsonArray()` — `CoachingTextService` und `MemoryCleanup` hatten eigene `json_decode`. Lässt sich die Antwort nicht lesen, setzt der Client die `ai_logs`-Zeile des Aufrufs auf `status = error` mit `OpenAIClient::UNREADABLE` (Kosten bleiben); vorher stand das nur als Warnung in einer Logdatei, die jeder Deploy leert. **Bewusst keine Structured Outputs (`response_format`):** in den gespeicherten Antworten der letzten 30 Tage waren 72 von 72 sauberes JSON (Plan 43, Review 25, Vorschläge 4), ein neues Antwortformat ließe sich ohne echten Aufruf nicht prüfen und träfe zuerst den Plan. Tauchen `UNREADABLE`-Zeilen auf, ist das der Anlass, es neu zu bewerten. Tests: `UnreadableAnswerTest` (hält auch eigene `json_decode` neben `->chat(` draußen).

**Function-Tools und Reasoning gehen in Chat Completions nicht zusammen.** Nach dem Wechsel auf gpt-5.6 antwortete der Coach-Chat mit HTTP 400:

```
Function tools with reasoning_effort are not supported for gpt-5.6-sol in
/v1/chat/completions. To use function tools, use /v1/responses or set
reasoning_effort to 'none'.
```

Das Modell bringt ein Standard-Reasoning mit, und der Tool-Pfad vertraegt das nicht. `OpenAIClient::chatWithTools()` sendet deshalb `reasoning_effort => 'none'`; `chat()` ohne Tools bleibt unveraendert und darf denken. Der saubere Weg waere `/v1/responses`, wo beides zusammen geht — anderes Request- und Antwortformat, also ein eigener Umbau.

Aufgefallen ist das **nur, weil der Modellwechsel von Hand nachgeprueft wurde**. Der Fehler betrifft ausschliesslich den einen Pfad mit Tools: ein einfacher Testaufruf lief durch, und ohne den Klick in den Coach-Chat waere es nachts um 05:00 im Plan-Job passiert. `OpenAIClientRequestTest` haelt die Zeile jetzt fest.

### Kein Modell hinter GET, jeder Aufruf unter einem Konto (seit 04.12.2026, Paket 3 Etappe 1)

Befund B13 der Plattform-Analyse: Tagesvorschlag, Rennstrategie und Rennanalyse riefen das Modell aus einer **GET**-Route — ein Prefetch oder ein Abrufer genügte, um Geld auszugeben. Und die Schwellenberechnung lief ohne `forUser()`: sie stand in den KI-Logs ohne Athlet und zählte in kein Tagesbudget.

- **GET liest, POST erzeugt.** `GET ai.recommendation.today`, `events.plan.strategy` und `events.plan.analysis` liefern nur, was gespeichert ist oder ohne Modell feststeht (Pause, krank, keine Zeit, Renn-Erholung, Readiness-Ruhetag, die Splits der Strategie), und melden sonst `pending: true`. Die Seite schickt dann **einen** POST auf dieselbe Adresse (`ai.recommendation.generate`, `events.plan.strategy.generate`, `events.plan.analysis.generate`), der schreibt. `AIController::todayFor(generate: false)` ist der lesende Weg; Live Activity (`ensureSuggestion()`) und alles andere im Server rufen weiter mit `generate = true`. Eine noch offene Seite mit altem JS bekommt so kein 405, nur bis zum Neuladen keinen neuen Text.
- **Wer eine Route baut, die ein Modell rufen kann, baut sie als POST** und legt in `NoModelBehindGetTest` einen Fall an (`Http::assertNothingSent()` auf dem GET).
- **Schwelle unter dem Konto:** `CalculateThresholdPaceJob` ruft `forUser($this->userId)`; der Aufruf steht beim Athleten und respektiert sein Budget (ist es voll, bleibt die alte Schwelle). Wer `chat()` aufruft, setzt vorher `forUser()`.
- **Weg:** `GET /api/ai/daily-message` samt `CoachingTextService::generateDailyMessage()` (der tägliche KI-Spruch ist seit 28.10.2026 nicht mehr auf Heute), `AthleteProfileService::calculatePaceZonesWithAI()` und `estimateProfileFromRaceData()` (ohne Aufrufer; die Zonen kommen aus dem VDOT). Seit Paket 5 schreibt niemand mehr in `daily_message`/`daily_message_date`; die Spalten hat die Migration `2026_12_04_230000` gelöscht (eigener Schritt nach dem Code, damit der Container, der während der Migration noch läuft, sie nicht mehr anfasst).

### Der neue Coach, Stufe 0 und 1 (seit 22.11.2026)

Konzept „Coach-Chat neu: Konzept für einen lernenden KI-Trainer“ (Claude Doc), Jans Go für Stufe 0 und 1. Die weiteren Stufen (Werkzeuge mit Probe und Prüfer, Gedächtnis, Lernen, proaktiv) folgen.

- **Keine Strava-Daten im Coach-Chat** (Policy §5.3, Jan: Strava bleibt in der Plattform, der Coach beachtet es nicht). `Activity::withoutStravaOnly()` filtert jede Aktivitätsabfrage im Kontext (gleiche Regel wie `TrainingLoadService`), eine mit einer Strava-only-Aktivität erledigte Einheit steht ohne Zahlen da (`Activity::isStravaOnly()`). Reviews, Plan und Schwellenpace sind davon noch nicht erfasst.
- **Responses API mit Reasoning** (`/v1/responses`, `reasoning.effort` aus `OPENAI_COACH_REASONING`, Vorgabe `low`, `store: false`, verschlüsseltes Reasoning geht zwischen den Schritten zurück). `OpenAIClient::chatWithTools()` übersetzt hin (`responsesPayload()`) und zurück (`normalizeResponses()` in die Form von Chat Completions), die Schleife in `CoachChatService` bleibt dieselbe. **Lehnt `/v1/responses` mit 400/404/422 ab** (nicht Inhaltsfilter, nicht Geld), fällt derselbe Aufruf einmal auf Chat Completions zurück (Log „Responses API abgelehnt“). **Notausgang:** `app_settings.coach_engine = chat` (oder `OPENAI_COACH_ENGINE=chat`) zurück auf Chat Completions ohne Reasoning. `phpunit.xml` setzt `chat`, weil die Coach-Tests `/v1/chat/completions` fälschen; den neuen Weg prüft `CoachStageOneTest`.
- **Alle Einheiten von heute mit ID** im Kontext (`sessionLine()`), nicht nur die erste — am 22.11. stand dort nur der erledigte Longrun, und das zusätzliche Rad galt als „schon absolviert“. „Nächste 7 Tage“ tragen ebenfalls IDs und den Sport.
- **Verlauf mit Protokoll:** `CoachMessage::forHistory()` hängt an jede frühere Antwort `[Zone3-Protokoll: Eingetragen wurde: …]` bzw. „nichts geändert“ — vorher bestätigte sich das Modell mit seinen eigenen Zusagen.
- **`coach_turns`:** eine Zeile je Nachricht (Weg, Schritte, Werkzeuge, Änderungen, Nachhaken, Rückfall, Kosten aus `ai_logs`, Dauer), kein Text. Steht in `/diagnose/users/{id}`.
- **Evals** (`tests/CoachEval`, nicht in `composer test`): jedes Szenario in `scenarios/` legt einen erfundenen Athleten an, schickt die Nachricht über `CoachReplyJob` an das echte Modell und prüft die Datenbank. `COACH_EVAL_OPENAI_KEY=… php artisan test tests/CoachEval` (`COACH_EVAL_REPEAT`, `COACH_EVAL_ONLY`), Bericht in `storage/app/coach-eval/`. Workflow **„Coach-Evals“** **nur montags und per Hand** (Jan, 04.12.2026; Actions → Coach-Evals → Run workflow, `only`/`repeat` als Eingaben), braucht das Secret `COACH_EVAL_OPENAI_KEY`. Bis dahin startete er bei jedem Push, der den Coach berührte: 9 Läufe in vier Tagen, je 87 echte Gespräche, rund 0,50 € je Lauf — Jan bekam die Kostenmail von OpenAI. **Wer am Coach etwas ändert, startet den Lauf danach selbst von Hand**; ein Push löst ihn nicht mehr aus. **Kein Fix am Coach ohne neues Szenario.** Erster Lauf mit Schlüssel am 01.12.2026: 64 von 72, nachgeschärft (Rat ist kein Auftrag, „zusätzlich“ = add ohne Rückfrage, krank ohne Dauer = Pause bis heute und nachfragen, ein Gedächtniseintrag je Sache, App-Store-Link für Browser-Nutzer), Szenarien 25–26. Am 01.12. abends zweimal rot (83/84): bei „Rad oder Tempoblock, plane das“ fragte der Coach zurück statt einzutragen — lässt der Athlet die Wahl, entscheidet der Coach (ohne Frage nach der Zeit), Szenario 29.

### Der neue Coach, Stufe 2: plan_change (seit 22.11.2026)

Statt 13 überlappender Werkzeuge hat der Coach fünf zum Lesen (`get_plan`, `get_session`, `get_activities` ohne Strava-only-Zeilen, `get_health`, `get_races`) und fünf zum Schreiben (`plan_change`, `set_pause`, `update_race_target`, `remember`, `undo_change`) — `App\Services\Coach\CoachTools`. Der Kontext ist kleiner (3 letzte Läufe statt 10), der Rest kommt per Werkzeug.

- **`plan_change`** (`App\Services\Coach\PlanChange`): ein Paket Schritte `set` / `add` / `move` / `remove`, Einheiten **über ihre ID**, `sport` run/bike/strength/core/mobility/rest (Ruhetag = `set` + `rest`, Lauf → Rad = `set` mit `session_id` und `sport bike`, Faktor 1,25 wie bisher; langer Lauf, Schwelle, Rennen nicht aufs Rad). `mode`: `apply` (Athlet verlangt), `propose` (eigene Idee → `SessionRecommendation`, genau ein `set` mit ID), `dry_run` (Probe). Alles in einer Transaktion; danach prüft `check()` die berührten Tage (ein Lauf pro Tag außer Doppel-Schwelle nach `doubleAllowedOn()`, kein Lauf in der Pause). Verstoß = ganzes Paket verworfen, mit Grund. Erledigte, vergangene Einheiten und Rennen bleiben. Ohne `session_id` und mehreren passenden Einheiten wird abgelehnt — der Coach soll nachfragen. Höchstens ein `apply` je Nachricht, 6 Schritte je Nachricht. Eine Probe löst keine Beobachter aus (`withoutEvents`).
- **Bestätigung aus der Datenbank:** `PlanChange` schreibt die Zeilen („Gestrichen (Sonntag, 22.11.): Rad locker 30 min“), sie stehen als Aktionen `plan_change` an der Antwort. Web-Chat: Systemzeile mit „Rückgängig“; Telegram: `CoachMessageObserver::withReceipt()` hängt sie an, Knopf `cu:<id>`.
- **Rückgängig:** jedes angewendete Paket ist eine Zeile `coach_changes` (Vorher-Zeilen roh, neu angelegte IDs, Verfügbarkeit des Plans). `CoachChange::undo()` stellt her, solange keine Einheit erledigt und kein Tag vorbei ist (`undoBlocker()`). Wege: `POST /api/coach/changes/{change}/undo`, Telegram-Knopf, Werkzeug `undo_change`.
- **Nachprüfung statt Pflaster:** `asksForRestDay()` gilt nur noch für v1. Sagt eine Antwort eine Änderung zu (`claimsChange()`), ohne dass etwas angewendet wurde, wird einmal nachgehakt (Nudge `claim_without_change` in `coach_turns`). `looksLikeLeakedReasoning()` greift nur noch auf dem Chat-Completions-Weg.
- **Notausgang:** `app_settings.coach_tools = v1` (oder `OPENAI_COACH_TOOLS=v1`) schaltet die alten Werkzeuge zurück. `phpunit.xml` setzt `v1`, weil die älteren Coach-Tests die alten Werkzeuge fälschen; `CoachStageTwoTest` und die Evals laufen mit `v2`. Die gemeinsamen Schreibregeln (Felder, Rad, Titel, Caches) liegen in `App\Services\Coach\SessionWriter`, v1 ruft sie mit auf. Fallen die alten Werkzeuge weg, gehen die alten Tests mit.
- **Feste Termine ohne ID und Schwimmen** (24.11.2026, gemeldet: „heute nicht zum Laufclub, ich gehe schwimmen“ strich vor dem Planstart den Laufclub am 01.12.). `get_plan` liefert unter `without_id` die festen Termine, die kein Plan trägt (`FixedAppointment::unplanned()`), und den heutigen Tagesvorschlag; der Kontext nennt den Termin von heute. `op cancel` mit `date` sagt einen festen Termin ab: Tagesausnahme `fixed_off` (nur mit aktivem Plan), die `FixedAppointment::on()` überall auswertet; eine eingeplante Einheit des Termins an dem Tag fällt mit weg; Rückgängig stellt die Ausnahme her. `sport swim` = `cross_training` + `Swim`; eine genannte Strecke (`distance_m`, seit 27.11.2026) steht im Titel („Schwimmen 1.000 m“), die Dauer schätzt `PlanChange::swimMinutes()` aus der eigenen Schwimm-Pace (`swimPace()`: Median der letzten zehn Schwimmeinheiten ab 200 m aus 90 Tagen, ohne Strava-only, gerechnet statt gespeichert; sonst 2:30 je 100 m) — nie in `distance_km`, das zählen Wochenkilometer und Widget als Laufstrecke (Eval 17). Eine `Swim`-Aktivität erfüllt die geplante Schwimmeinheit des Tages wie eine Fahrt die Radeinheit (`TrainingSession::SWIM_SPORTS` in `matchActivityToSession()`). Spricht die Nachricht von heute (ohne anderen Tag) und trifft das Paket keinen Tag von heute, lehnt `CoachTools::missesToday()` einmal ab. Das Telegram-Briefing zeigt Plan- und eingeplante Einheiten, sonst den festen Termin, sonst den gespeicherten Tagesvorschlag. `CoachFixedAppointmentTest`, Eval 15.
- **Verlauf mit Datum** (26.11.2026, gemeldet: gestern „Heute kein Lauf mehr“ → Ruhetag, heute „plane mir Radintervalle ein“ → der Coach nahm den Ruhetag von gestern und sagte „Heute ist vorbei“): `CoachMessage::forHistory()` setzt vor jede Nachricht eines früheren Tages `[Zone3-Protokoll: Nachricht vom …]`, und ein vergangener Tag wird mit dem heutigen Datum abgelehnt (`PlanChange::pastDay()`), damit das Modell im selben Zug den richtigen Tag nimmt. Eval 16.
- **Der Coach kennt Zone3** (29.11.2026, gemeldet: „Wie kann ich meine Apple Watch verbinden?“ → „solange in diesem Programm keine Apple-Health-Integration eingerichtet ist …“): `App\Services\Coach\ZoneFacts::block()` steht in den v2-Anweisungen (iPhone-App mit App-Store-Link, kein Android, Mehr → Geräte & Apps, Apple Watch/Health nur in der App, FIT-Upload, Hilfe & Feedback), `accessLine()` nennt im Kontext, ob der Athlet zuletzt App, Homescreen oder Browser benutzt hat (`seen_*_on`). **Wer an der App etwas ändert, was der Athlet suchen muss** (neue Anbindung, neuer Menüpunkt), zieht den Text nach; Strava und WHOOP stehen bewusst nicht drin. Eval 18.
- **Wochentage stehen im Kontext** (30.11.2026, gemeldet: am Montag „Pause bis Donnerstag“ → `set_pause` bis 04.12., einen Freitag, und der Coach sagte „bis einschließlich Donnerstag“). Der Kontext trug nur `2026-11-30`, das Modell rechnete den Wochentag selbst. Jetzt `KALENDER` mit den nächsten 14 Tagen samt Wochentag (`CoachChatService::calendarLine()`), Kopf „heute Montag, 30.11.2026“, und `set_pause` antwortet „Pause bis einschließlich Donnerstag, 03.12.“ — der Coach bestätigt den Tag, der wirklich gespeichert ist. Die Pause selbst war überall schon einheitlich „bis einschließlich“ (`isPausedOn()`, Überspringen mit `<=`). Eval 19.
- Keine `strict`-Schemas: bei rund 18 optionalen Feldern je Schritt müsste das Modell jedes mit `null` ausschreiben; die Prüfung macht PHP.

### Der neue Coach, Stufe 3: Gedächtnis (seit 01.12.2026)

Plan „Coach Stufe 3: Gedächtnis“ mit Jans Antworten vom 30.11.2026. Statt eines Textfelds (`runner_profiles.coach_notes`) merkt sich der Coach **Einträge** in `coach_memories` (`App\Models\MemoryEntry`, Regeln in `App\Services\Coach\CoachMemory`).

- **Arten und Dauer:** `vorliebe`, `lebensumstand`, `motivation` bis gelöscht; `beschwerde` 14 Tage, danach steht sie einen Tag als „ABGELAUFEN … einmal nachfragen“ im Kontext; `voruebergehend` bis zum Datum, sonst 7 Tage. `alt` = aus den alten Notizen übernommen (Migration `2026_12_01_090000`, letzte 40 Zeilen ohne Doppelte), nur der Athlet kann es ändern. Höchstens 200 Zeichen, 40 aktive Einträge; ein fast gleicher Text derselben Art frischt auf (`similar_text` ≥ 85 %).
- **Nicht ins Gedächtnis:** Krankheit, OP, Pause (`set_pause`), Zielzeit (`update_race_target`), Wochenraster und feste Termine (Profil), eine bestimmte Einheit (`plan_change`); `CoachTools::misplaced()` lehnt das ab. Nie Messwerte, Arztbefunde, Dritte, nichts aus Strava.
- **Werkzeuge (v2):** `remember(kind, text, until?, replaces?)` und `forget(id)`. Der Kontextblock `GEDÄCHTNIS` nennt jeden Eintrag mit `[M<id>]`, Art und Datum. Fremdtext (Bild, weitergeleitete Sprache) erreicht beide nicht. Die Aktion `memory` steht als „Gemerkt: …“ im Chat (Knopf „Vergessen“, `DELETE more.memory.destroy` als JSON) und in Telegram (Knopf `cmf:<id>`). Ein Eintrag zählt in `coach_turns.changes` nicht als Änderung.
- **Überall genutzt, nie bestimmend:** Chat (Kontext), Plan (`CoachMemory::forPrompts()` statt `coach_notes` in `PlanContextBuilder`, höchstens 10, Beschwerden zuerst), Nachricht nach einer Einheit (5 Einträge, nur aufgreifen, wenn es passt), Tagesvorschlag und Tagesform-Vorschlag (6). Daten schlagen das Gedächtnis; ein Eintrag ändert den Plan nie von selbst.
- **Seite** `/mehr/gedaechtnis` (`More/Memory.vue`, `CoachMemoryController`): nach Art gruppiert, Tipp = ändern, Wischen = vergessen, „Neu“, „Alles vergessen“. Erreichbar über Mehr und den Kopf des Coach-Chats. Löschen ist hart, auch die Zeile im alten Textfeld (`dropNotes()`); Konto löschen kaskadiert.
- **Aufräumen:** `coach:prune-memories` (04:50) löscht abgelöste und abgelaufene Einträge nach 30 Tagen.
- **Admin und Diagnose nur die Anzahl** (`CoachMemory::counts()`), `coach_notes` ist an `RunnerProfile` `$hidden`, die Diagnose streicht die Labels der Gedächtnis-Aktionen.
- **Notausgang:** `app_settings.coach_memory = notes` (oder `OPENAI_COACH_MEMORY=notes`) schaltet zurück auf das Textfeld und das alte `remember(fact)`. v3 schreibt `coach_notes` mit, damit dabei nichts fehlt. `phpunit.xml` setzt `notes` für die älteren Tests; `CoachStageThreeTest` und die Evals (20–24) laufen mit `v3`. Das alte Textfeld fällt nach zwei fehlerfreien Wochen weg.
- `/privacy` (Abschnitt 4 und 7) und die FAQ („Merkt sich der Coach, was ich ihm erzähle?“) beschreiben es; wer an Dauer oder Arten etwas ändert, zieht beide nach.

### Der neue Coach, Stufe 4: Lernen (seit 01.12.2026)

Jans Antworten vom 01.12.2026, **für alle direkt**, ohne Schalter-Testlauf.

- **Wochenrückblick** (`ai:weekly-review`, **Sonntag 21:30**, kleines Modell, Flex): einer für Athlet und Coach — der alte Montagsrückblick auf Heute ist darin aufgegangen. Eingang: Plan gegen Erledigtes (`planned_snapshot`, gelaufene km), Aktivitäten **ohne Strava-only** (vorher gingen dort Strava-Läufe an die KI), Tagesform, was der Athlet im Chat geschrieben hat (ohne Fremdtext), die Muster. `weekly_reviews`, `week_start` = Montag der Woche. Heute zeigt ihn von Sonntagabend bis Montagabend als Zeile im Coach-Block (`WeeklyReview::freshFor()`, Tipp öffnet ihn; seit 04.12.2026, vorher stand er bis zu zwei Wochen als eigenes Modul da), der Coach liest die letzten 4 (`WeeklyReview::contextBlock()`), `/mehr/gedaechtnis` listet und löscht sie, nach 12 Wochen weg (`coach:prune-memories`). „Alles vergessen“ nimmt sie mit.
- **Muster** (`App\Services\Coach\CoachPatterns`, reines PHP): a) Wochentag mit vielen Ausfällen (8 Wochen, ≥ 3 Ausfälle in ≥ 3 Wochen, ≥ 50 %; Wochen ganz ohne Training, Krankheit und Kranktage zählen nicht; mehr als zwei Tage = kein Wochentagsmuster), b) lockere Läufe schneller als E-Grenze (74 % VO2max) − 5 s (6 Wochen, ≥ 4 von ≥ 5, 60 %), c) lange Läufe unter 85 % der geplanten Strecke (8 Wochen, ≥ 3, 60 %). b und c nur mit Aktivitäten, die nicht nur von Strava kommen. Im Coach-Kontext als `MUSTER` (nur v2), im Wochenrückblick. Ein Muster ändert den Plan nie.
- **Verschiebungen** (d) stehen ab jetzt in `session_moves` (von, nach, `source` athlet/coach/system über `SessionMove::as()`, geschrieben vom `TrainingSessionObserver`), 12 Wochen. Ein Muster daraus kommt erst mit sechs Wochen Daten. e) (Tagesform je Wochentag) ist verworfen.
- **Einstellungsvorschläge** (`App\Services\Coach\SettingProposals`, `coach_setting_proposals`): bisher nur „<Tag> aus deiner Trainingswoche nehmen?“ aus Muster a — nie der Tag mit festem Termin, mindestens vier Tage bleiben, abgelehnt kommt er 12 Wochen nicht wieder. **Höchstens einer je Woche** (`coach:setting-proposals` montags 09:00), offen verfällt er nach 7 Tagen. Heute zeigt ihn als Karte (`settingProposal`), Telegram mit Knöpfen `sp:accept|reject:<id>` (kein Push). Angenommen gilt **ab dem nächsten Montag** (sonntags angenommen: ab dem Montag danach, weil `plan:write-week` die Woche um 19:00 schon gebaut hat); `--apply` setzt um, Sonntag 18:50 und täglich 00:20.
- **Aufräumen** (`coach:clean-memories`, Sonntag 22:30, `MemoryCleanup`): das kleine Modell nennt doppelte und überholte Einträge, PHP prüft die IDs. Nie `alt` und nie, was der Athlet selbst eingetragen hat (`source = athlet`); höchstens 5 je Woche; nur wenn sich seit `runner_profiles.memory_reviewed_at` etwas geändert hat. Entfernt = abgelöst oder abgelaufen (`CoachMemory::retire()`), 30 Tage nachzusehen.
- `/privacy` (Abschnitt 4 und 7) und die FAQ („Lernt der Coach aus meinen Wochen?“) beschreiben es. Tests: `CoachStageFourTest`, Evals 27–28.

### Coach chat tools

The coach can really change the plan — `create_training_session`, `modify_training_session` (any day, not just today), `move_training_session`, `delete_training_session`, plus `skip_training_sessions`, `update_event_target`, `remember_user_fact`. Everything it writes gets `pinned_at`.

**Eigene Ideen sind Vorschläge** (Entscheidung von Jan, 29.10.2026). Verlangt der Athlet eine Änderung ausdrücklich, setzt der Coach sie direkt um. Kommt die Idee vom Coach — „war zu leicht" ist Rückmeldung, kein Auftrag —, ruft er `propose_session_change` auf: eine `SessionRecommendation` mit `source = coach`, derselbe Mechanismus wie beim Tagesform-Vorschlag (`accept()` schreibt und pinnt). Im Chat erscheint sie als Karte mit Annehmen/Ablehnen (JSON auf `recommendations.accept`/`reject`, kein Inertia-Besuch, der den Chat abreißen würde); `coach.messages` liefert die Aktionen mit dem heutigen Stand, damit nach dem Neuladen keine Knöpfe für Entschiedenes stehen. In Telegram folgt der Vorschlag der Antwort (`CoachMessageObserver`), nicht schon beim Anlegen. Ein Vorschlag für heute erscheint auch auf dem Dashboard — die Abfrage dort filtert auf heute, sonst verdeckte ein Vorschlag für Samstag den von heute. Verschieben und Löschen aus eigener Idee fragt der Coach im Text nach. Krankheit und Pausen setzt er weiter direkt um.

**Ruhetag an einem Tag ist ein eigenes Werkzeug** (seit 14.11.2026, gemeldet: dreimal „Heute Ruhetag bitte“, dreimal „Heute ist Ruhetag, Jan“ — kein Aufruf, „Heute“, Widget und Live Activity zeigten weiter den lockeren Lauf). Vor dem Planstart stand im Kontext nur „Kein Training geplant“, den angezeigten Tagesvorschlag kannte der Coach nicht, und kein Werkzeug erreichte ihn. Jetzt: `set_rest_day` (Standard heute) streicht alle geplanten Einheiten des Tages (`skipped`), legt einen gepinnten Ruhetag an, setzt die Verfügbarkeit des Tages im aktiven Plan auf aus (dann liefert `AIController::todayFor()` einen Ruhetag, auch über einen gespeicherten Vorschlag hinweg), lässt offene Vorschläge des Tages verfallen und leert die Caches. Der Kontext nennt den angezeigten Tagesvorschlag (`noSessionTodayLine()`). Verlangt die Nachricht einen Ruhetag (`asksForRestDay()`) und lief kein Werkzeug, wird **einmal** nachgehakt — die eigenen Bestätigungen im Verlauf bestärkten das Modell sonst. `CoachRestDayTest` prüft den ganzen Weg bis Dashboard, Widget und Live Activity.

**Rad hat ein eigenes Werkzeug** (seit 06.11.2026, gemeldet: „am Sonntag 30 Min locker auf Zwift" wurde ein `easy_run` mit 5,5 km und Laufpace). `create_training_session` kennt nur Laufen und Kraft, und `switch_to_bike` braucht einen Lauf, den es ersetzt — für ein zusätzliches Rad gab es nichts, also nahm das Modell den nächsten Lauftyp. Jetzt: `create_bike_session` legt eine Radeinheit **zusätzlich** an (ein Lauf am Tag bleibt, ein Ruhetag fällt weg, eine zweite Radeinheit ersetzt die erste), `switch_to_bike` nimmt optional `duration_min`, wenn der Athlet eine Dauer nennt. Ein Lauf mit „Zwift/Rad/Bike" im Titel wird von `create`/`modify` abgelehnt und auf die Rad-Werkzeuge verwiesen. Beide gehen über `fillBikeSession()` — dieselben `BikeWorkouts` wie im Plan.

**Die Überlegung des Modells erreicht den Athleten nie.** Mit `reasoning_effort: none` schrieb das Modell einmal seine Überlegung als Antwort („We need respond presumably correct prior mistake? … Use tool."). `CoachChatService::looksLikeLeakedReasoning()` erkennt das (englische Funktionswörter gegen deutsche, typische Anfänge, Werkzeugnamen im Text); dann wird **einmal** nachgefragt, danach gilt die Rückfallantwort. Werkzeugaufrufe zählen, auch wenn `finish_reason` nicht `tool_calls` ist, und `ai_logs.full_response` zeigt im Coach-Chat jetzt auch die Aufrufe und den `finish_reason` — vorher war die Zeile bei einem reinen Werkzeugaufruf leer.

Two rules learned the hard way and encoded in the system prompt: **never claim a change without calling the tool** (with only a today-tool available, the model would describe the change instead of making it), and **one running session per day** also applies here. `applySessionFields()` reconciles distance/duration/pace so the numbers can't contradict the title — a model that changes the type without supplying new numbers would otherwise leave the old ones standing.

### Die Nachricht nach einer Einheit (seit 12.11.2026)

Gemeldet von Jan mit einem Spaziergang: alle Messwerte aufgezählt, Steuerzeilen vorgelesen („Alternativtraining: nicht im Laufplan und keine Abweichung davon"), die OP-Pause als „1 von 6 geplanten Laufeinheiten" — „hört sich nicht an wie von einem echten Trainer". Der Prompt hatte es so bestellt („konkret mit Zahlen", „ordne ein"). Konzept im Dokument „Coach-Nachricht nach Einheiten".

- **Worüber entscheidet der Code** (`App\Services\Review\SessionHighlights::pick()`), wie beim Plan: feste Reihenfolge Rennen → Bestzeit → Wiedereinstieg → Ruhetag missachtet → Schlüsseleinheit zu schnell/langsam (ab 8 s/km) → zu lang (ab 20 %) → fitter (gleiches Tempo, weniger Puls) → Pulsdrift → Wetter → sauber umgesetzt → Routine. Der erste ist der Hauptpunkt, der zweite höchstens Nebenpunkt; daraus folgen Länge (Routine 2 Sätze, sonst 3, Bestzeit/Rennen 4) und ob ein Emoji erlaubt ist (nur Bestzeit/Rennen, höchstens eins).
- **Wetter nur draußen** (24.11.2026, Crossfit bekam „bei gefühlten −6 Grad trotzdem durchgezogen“): ohne Strecke auf der Karte oder virtuell steht weder der Wetterpunkt noch die Wetterzeile im Prompt. **Kein zweiter Ausblick:** nennt die letzte Coach-Nachricht schon den Wochentag der nächsten Einheit, bekommt der Prompt statt „Nächste Einheit“ die Anweisung, diesmal keinen Ausblick zu geben.
- **Keine Nachricht** für Walk, Yoga, Pilates, Stretching, Meditation und Wandern unter 60 min (`silent()`): `reviewed_at` wird gesetzt, kein Modellaufruf.
- **Kontext statt Quote:** Vorname, Ziel mit Wochen, nächste Einheit, Pause/später Planstart, die letzten Nachrichten des Coaches (gegen Wiederholung). In einer Pause oder vor dem Planstart fällt „Umsetzung der letzten 4 Wochen" weg. Die Messwerte stehen im Prompt nur zum Nachschlagen und sachlich formuliert — keine Anweisungszeile, die das Modell vorlesen könnte.
- **Prüfung danach** (`ReviewText::problems()`): Satzzahl, 25 Wörter je Satz, höchstens zwei Zahlen, Systemwörter (`BANNED`: Alternativtraining, bpm, Ø, min/km …), Emojis. Schlägt etwas an, geht es **einmal** mit der Liste zurück ans Modell; die zweite Antwort gilt.
- **Mittleres Modell** (`mid()`, Flex) statt des kleinen.
- **Rückfrage mit Knöpfen:** fragt der Coach etwas (`review_question`/`review_options`), trägt die Chat-Nachricht `actions: [{type: review_question, session_id}]`. Telegram zeigt die Antworten als Knöpfe (`CoachMessageObserver::reviewButtons()`, `rv:{session}:{index}`); ein Tipp speichert über `TrainingSession::answerReview()` (dieselbe Methode wie das Dashboard) und gibt die Antwort an den Coach weiter. Der Web-Chat blendet diese Aktion aus. Endet der Text selbst mit einer Frage, streicht `ReviewText::withoutTrailingQuestions()` sie (seit 27.11.2026, ohne Modellaufruf) — sonst standen zwei Fragen hintereinander. Beginnt eine Nachricht mit denselben vier Wörtern wie eine der letzten fünf des Coaches (`ReviewText::repeatsOpening()`), zählt das als Problem und geht einmal zurück ans Modell (29.11.2026: zweimal „Bei gefühlt −5 Grad trotzdem rauszugehen …“).
- **Coach-Persönlichkeiten auf Deutsch** mit typischen Sätzen (`CoachSeeder`, läuft bei jedem Deploy).
- **`php artisan review:compare {user} --limit=10`** legt alte und neue Nachricht nebeneinander (`storage/app/private/review-compare/`), speichert nichts an der Einheit, kostet je Einheit ein bis zwei Aufrufe.

## Was am 09.10.2026 abgerissen wurde

Eine vollständige Messung ergab 70.400 Zeilen für **zwei aktive Athleten** (Jan: 153 von 177 Coach-Nachrichten, 150 von 157 Wellbeing-Einträgen; Christopher der einzige zweite). Nicht der Kern war überengineert — der ist schwierig — sondern der Rand. Phase 1 nahm die Leichen, Phase 2 meinen eigenen Anbau.

**Gelöscht, weil scharf und unerreichbar.** Jede dieser Routen war aus dem Frontend nicht aufrufbar, geprüft gegen Routennamen *und* literale URL-Pfade:

| Weg | Warum er weg musste |
|---|---|
| `POST /plans/generate` → `PlanController` + `TrainingPlanService` | Ein Fossil aus der ersten Version: erzeugte `"Workout #1"` / `"Easy training run"` auf Englisch, ohne Tests, am Gerüst und Validator vorbei — und rief dabei die echte Strava-API. |
| `GET /ai/analyze/{goal}` · `/ai/plan/{goal}` · `/ai/suggestions` | Drei **GET**-Routen, die OpenAI aufrufen. Eine GET-Route, die Geld kostet, ist ein Konstruktionsfehler: ein Prefetch genügt. `/ai/plan` war zusätzlich **kaputt** — es rief `TrainingPlanGenerator::generateTrainingPlan()`, und die Methode liegt in `SessionContentService`; die Klassen erben nicht voneinander. Der Aufruftyp `goal_analysis` kommt in 1.994 `ai_logs`-Zeilen nicht ein einziges Mal vor. |
| `POST /api/profile/zones` · `GET /api/profile/runner` | `previewZones()` rief für eine Vorschau OpenAI auf. `runner.profile.store` **bleibt** — `Profile/Edit.vue:331` benutzt es. |
| `PATCH /events/{event}/plan/availability` | Doppelt zu `WeekAvailabilityController@store`. Dessen eigener Docblock sagt, warum er existiert: „Es gab zwar `availability_overrides` je Datum, aber keine Oberfläche." Der alte Pfad blieb danach stehen. |

Mit den Aufrufern fielen die Methoden, die nur sie benutzten: `CoachingTextService::analyzeTraining()` + `buildAnalysisPrompt()` + drei Formatierer (−120 Zeilen) und `SessionContentService::generateTrainingPlan()` (−30).

**Merkhilfe:** eine Route, die Geld ausgibt, gehört nie hinter `GET`, und ein zweiter Schreibpfad auf dasselbe Feld ist immer einer zu viel.

### Was ausdrücklich NICHT abgerissen wurde

- **`ProgressService`** sah in der Analyse tot aus (2 Referenzen, 0 Tests), war es aber nicht: `routes/web.php` rief `generateTrainingSuggestions()` in der Dashboard-Closure, und `AIController::recommendToday()` ruft `calculateProgress()`. Die Analyse war hier zu grob — beim Löschen prüfen, nicht beim Zählen. **Stand 04.12.2026 (Paket 5):** die Vorschläge las `Dashboard.vue` nie, die Methode ist weg; `calculateProgress()` blieb für die Ziel-Zeile im Tagesvorschlag. Am selben Tag ist mit dem alten Ziele-Modell die ganze Klasse gegangen (Jan).
- **`runner.profile.show`** ist eine einzeilige Weiterleitung auf `profile.edit`. Technisch unerreichbar, aber ein alter Lesezeichen-Link kostet sonst einen 404 statt nichts.
- **Wrapped** und **Impersonation** bleiben: klein, harmlos, im Betrieb kostenlos.
- **Das Plan-Interview bleibt** (Entscheidung vom 09.10.2026). Es hat noch 0 Datensätze; Jan will es behalten und beim nächsten Block einmal führen.

### Die 68 verwaisten Einheiten — angehängt statt weggeworfen

Die Anweisung lautete „hau die verwaisten Einheiten weg". Beim Nachsehen war die Menge aber **nicht Müll, sondern Trainingshistorie**: 51 erledigt, 49 an echten Strava-Aktivitäten, und **45 mit der eigenen Bewertung des Athleten** — von 128 bewerteten Einheiten überhaupt. Diese Bewertungen füttern den Prompt-Abschnitt „Bisherige Einheitsbewertungen"; ein Löschen hätte ein Drittel des Feedbacks gekostet, aus dem der Plan lernt.

63 der 68 trugen eine `event_id`, und zu jedem dieser Events gibt es den Plan noch. **Der Defekt war nie „diese Zeilen sind überflüssig", sondern „die Verknüpfung ist verloren gegangen"** — wohl beim Beenden oder Neuberechnen eines Plans.

`2026_10_09_140000_adopt_or_remove_orphaned_sessions` räumt deshalb nach **Regel, nicht nach Anzahl** (die lokale Kopie war vom 08.09., Produktion hat mehr Zeilen — eine Migration, die „die 68" löscht, löscht dort etwas anderes):

1. Mit `event_id` → an den neuesten Plan dieses Events anhängen.
2. Ohne Plan **und ohne jeden Inhalt** (keine Aktivität, keine Bewertung, keine Notiz, keine Rezension, nicht erledigt, Termin vorbei) → weg.
3. Alles andere bleibt stehen und wird als Warnung geloggt. Was Inhalt hat und sich nicht zuordnen lässt, entscheidet ein Mensch.

Ergebnis lokal: `{"vorher":68,"angehaengt":63,"geloescht":5,"bleibt_offen":0}` — Bewertungen 128 → 128, Einheiten 380 → 375.

`OrphanedSessionCleanupTest` hält die Grenze fest, an der das Aufräumen aufhört. Der wichtigste Test ist `test_a_rated_orphan_is_never_deleted`: **was Inhalt hat, wird nicht gelöscht, sondern sichtbar stehengelassen.** Die Tests bauen die Regeln nach statt die Migration aufzurufen — unter `RefreshDatabase` läuft sie schon beim Aufbau der Datenbank und ist danach nicht wiederholbar.

## Paket 1 der Plattform-Analyse: Sicherheit und Datenkonsistenz (04.12.2026)

Analyse im Dokument „Zone3: Plattform-Analyse Dezember 2026“ (Befunde B1–B22, fünf Pakete, Jans Go am 04.12.2026). Paket 1:

- **Coach-Chat ohne fremdes HTML** (B1): `CoachSlideOver.vue` gab die Nachricht des Athleten und Fehlertexte roh an `v-html`. Jetzt läuft nur die Antwort des Coaches durch `renderMarkdown()` (das selbst escapet), alles andere durch `escapeHtml()`. `SecurityHardeningTest` hält die Zeile fest — **wer dort ein `v-html` ergänzt, escapet**.
- **Plan-Neubau ist alles oder nichts** (B3): die Schreibphase beider Plan-Jobs läuft in einer Transaktion (`DB::beginTransaction()` … `DB::commit()`, im `catch` `DB::rollBack()`). Vorher blieb nach einem Abbruch zwischen „alten Plan löschen“ und „Einheiten umhängen“ ein Athlet ohne Plan zurück. In der Schreibphase steht **kein `return`** — wer eines ergänzt, lässt die Transaktion offen.
- **Ein Abgleich Aktivität ↔ Einheit** (B2): siehe „Aktivität ↔ Einheit zuordnen“.
- **Strava:** `state` beim Verbinden (im Cache mit der User-ID, 10 min, einmal benutzbar — nicht in der Session, weil der Rückweg aus der Homescreen-App in Safari landen kann), Löschen per Webhook erst nach Rückfrage (siehe „Strava Webhook“), Tokens verschlüsselt (`App\Casts\EncryptedToken` an `StravaAccount`, liest alten Klartext weiter; Migration `2026_12_04_120000` hat den Bestand verschlüsselt und die Spalten auf `text` gesetzt). **Wer `strava_accounts` roh abfragt (`DB::table`), bekommt Chiffretext.** Ein Zurückrollen auf einen Stand vor dem 04.12.2026 braucht vorher `migrate:rollback` für diese Migration, sonst liest der alte Code Chiffretext als Token.
- **Push-Endpunkt** nur echte Push-Dienste (siehe „Push Notifications“).
- **`is_active = false` sperrt wirklich** (`EnsureAccountActive` in der `web`-Gruppe): angemeldete Sitzungen eines deaktivierten Kontos werden beendet, JSON bekommt 403. Vorher prüften das nur Kalender-Abo und Widget. Eine Admin-Übernahme („Als … ansehen“) geht weiter.

Pakete 2–5 (eine Quelle fürs Frontend, KI, Zustände/Importe, Aufräumen) kamen in Etappen dazu; Paket 2 Etappe 1 siehe „‚Heute‘ entscheidet der Server“, Paket 3 Etappe 1 siehe „Kein Modell hinter GET, jeder Aufruf unter einem Konto“, Paket 4 siehe „Verpasst“ und „Erholungsquellen“, Paket 5 gleich hier. **Strava-Daten gehen weiter an die KI**, bis Jan es ändert (Entscheidung vom 04.12.2026) — der in der Analyse vorgeschlagene Filter wird nicht gebaut.

## Paket 5 der Plattform-Analyse: Aufräumen (04.12.2026)

Befunde B16–B21. Nichts davon ändert, was ein Athlet plant oder läuft; es nimmt weg, was niemand mehr aufrief, und schließt drei kleine Lücken.

- **Trennen und Löschen melden auch beim Anbieter ab** (B18). Strava trennen löschte nur die eigene Zeile — Zone3 blieb bei Strava verbunden, mit gültigen Tokens. `StravaService::revoke()` ruft jetzt `POST https://www.strava.com/oauth/revoke` (Stravas neuer Weg, ab 01.06.2027 der einzige; Client-ID und Secret als Basic Auth, der Refresh-Token im Formular). Antwortet Strava nicht, wird trotzdem getrennt (Warnung im Log). **Hängt derselbe Strava-Athlet an einem zweiten Konto, wird nicht widerrufen** — der Widerruf gilt bei Strava für alle Tokens des Athleten. Aktivitäten bleiben wie bisher.
- **`App\Services\Account\ConnectedServices`** ist die eine Liste aller Anbindungen mit Disconnector (`DISCONNECTORS`) und `disconnectAll($user)`. Konto löschen durch den Athleten **und durch einen Admin** ruft sie; vorher stand die Liste nur im Löschweg des Athleten, und ein Admin-Löschen meldete bei keinem Anbieter ab. Ein Anbieter, der nicht antwortet, hält das Löschen nicht auf. **Eine neue Anbindung mit Disconnector bekommt dort ihre Zeile** — `ConnectedServicesTest` schlägt sonst an.
- **Der Puls-Satz auf Heute** (B16, `TodayExtras::heartRateLine()`): nur noch Straßenläufe (`paceRuns()`, Trail und Laufband vergleichen sich nicht), Puls nur zwischen 90 und 210, verglichen wird mit dem **Median** der älteren Läufe, und ein Rückgang über 15 Schläge gilt als Messfehler (kein Satz). Vorher machte ein einzelner Ausreißer „18 Schläge weniger“ daraus.
- **Die Startseite nennt keine Versionen mehr** (B19): `laravelVersion`/`phpVersion` standen als Props im HTML jeder Startseite. `expose_php = Off` im `Dockerfile` nimmt den Kopf `X-Powered-By` weg.
- **Welcher Stand läuft**, steht dafür auf `/admin/system` und in `/diagnose/system` unter `environment`: `commit` (Coolifys `SOURCE_COMMIT`, sonst leer), `built_at` und `last_migration`. Nach einem Push ist `last_migration` der Nachweis, dass der neue Container wirklich läuft — `startup.sh` migriert zuerst, und scheitert die Migration, bleibt der alte Container stehen.
- **Datumsspalten mit `whereDate`** (B20): drei Stellen verglichen `planned_date`/`event_date` noch mit `where(…, '<=', 'Y-m-d')` — unter MySQL richtig, unter SQLite fällt der Tag selbst heraus. `DateComparisonGuardTest` hält `<=` und `>` gegen einen Datumstext auf Datumsspalten draußen.
- **Weg, weil unerreichbar:** `goals.index/store/destroy` samt `GoalController` (keine Seite legte je ein Ziel an), `training-sessions.adjust` und `adjust-intensity` (zwei Routen, die ein Modell riefen, ohne Aufrufer im Frontend), `wellbeing.status`, `wellbeing.latest`; die Methoden `CoachChatService::chatWithCoach()`, `ProgressService::generateTrainingSuggestions()`/`getAllGoalsProgress()`, `OpenAIClient::todayUsage()`/`transcriber()`, `StravaService::fetchActivityLaps()`, `WebPushService::broadcast()`, `Invitation::isReferral()`, `PlanInterview::actualTimeLabel()`/`isComplete()`. Das Dashboard schickt `stravaAccount`, `suggestions`, `canLogin`, `canRegister` und die Versionen nicht mehr (`PlatformCleanupTest` vergleicht die Props der Route mit dem, was `Dashboard.vue` liest).
- **Das alte Ziele-Modell ist weg** (Jan, 04.12.2026): Modell `Goal`, `User::goals()`, `ProgressService` und die Tabelle `goals` (Migration `2026_12_04_233000`, eigener Schritt nach dem Code). Ziele hatten keine Oberfläche mehr; gelesen hat sie nur noch der Tagesvorschlag, und weil nie eins aktiv war, stand in jedem Prompt „Kein aktives Ziel.“, auch bei einem Athleten mit eingetragenem Rennen. Die Zeile ist gestrichen, die Rennen stehen im Prompt wie bisher darunter. **Ein Ziel ist ein Event** (Rennen oder `goal_type = open`).
- **Nicht angefasst:** der Parameter `temperature` an `chat()` (das Modell nimmt ihn nicht, viele Aufrufstellen, kein Nutzen für Athleten).

## Frontend (`resources/js/Pages/`)

Inertia.js — no API calls, all data passed as props from Laravel controllers.

- `Dashboard.vue` — hub with metrics, today's session, week block (sport filter), form, threshold history, calendar
  - **Heute zeigt sechs Blöcke** (seit 04.12.2026, Design-Prüfung, Mockups „Heute im Alltag“ und „Heute an Tag 1“, Jan: „Go“). Vorher standen bis zu 14 Blöcke untereinander, und was man tun soll, ging zwischen dem unter, was man nachschlagen kann. **Heute zeigt, was jetzt zu tun ist; nachschlagen geht in der Statistik.** Reihenfolge fest: Aufmacher (am Desktop daneben die Rennkarte) → was eine Antwort verlangt (Checkliste, Zielprüfung, Wochenfrage, Bestzeit, Coach-Vorschlag, Einstellungsvorschlag) → **Körper** → **Coach und Woche** → **Als Nächstes** → **Zuletzt** → Wiedereinstieg, „Wie lief’s?“ → eine Zeile zur Statistik.
    - **„Übersicht anpassen“ ist weg** (`DashboardLayout`, `DashboardLayoutController`, die Routen `dashboard.layout*`, die Zeile auf Mehr). Bei sechs Blöcken gibt es nichts mehr zu ordnen. Die Spalte `users.dashboard_layout` steht noch, gelesen wird sie nicht.
    - **Körper** (`Components/Today/BodyRow.vue`, Prop `body` aus `AthleteInsights::body()`): die Kachelreihe ist zugleich die Frage nach der Tagesform — die große Karte „Wie geht’s dir heute?“ gibt es nur noch ohne Aufmacher (dort braucht der Tagesvorschlag den Check-in). Mit Uhr: Readiness, Tagesform-Kachel, Werte der Uhr; ohne Uhr die vier Tagesform-Kacheln; ohne Uhr und ohne Eintrag eine Zeile „Wie geht’s dir? Tagesform, 30 s“ mit „Eintragen“. Tagesform-Kacheln öffnen den Check-in, alle anderen den Verlauf (`/statistics?tab=erholung`). Der Block fehlt, solange es nichts zu zeigen gibt und entweder der nächste Schritt der Checkliste die Tagesform ist oder oben kein Aufmacher steht (`showBody` in `Dashboard.vue`) — sonst fragte die Seite zweimal dasselbe.
    - **Coach und Woche:** `CoachLine.vue` zeigt die Initialen des Coaches in seiner Farbe (`Composables/useCoachAvatar.js`: feste Farbwerte, damit Weiß darauf hell und dunkel lesbar bleibt) und einen Satz; ein frischer Wochenrückblick steht als Zeile darunter und öffnet sich als Sheet („Dem Coach antworten“, „Frühere Rückblicke“ → `/mehr/gedaechtnis`). Ohne Coach-Satz, aber mit Rückblick heißt der Satz „Dein Rückblick auf die Woche ist da.“ **Das Rennen ist am Telefon die Fußzeile der Wochenkarte** (`RaceCard.vue` mit `row`: Bild, Name, „128 Tage · Woche 1 von 19 · Grundlage“), keine eigene Karte mehr; am Desktop bleibt die große Rennkarte neben dem Aufmacher. Eine Woche, in der nichts steht und nichts gelaufen wurde (neues Konto ohne Ziel), zeigt keine Wochenkarte (`weekHasContent`).
    - **In die Statistik gezogen** (`/statistics`, Reiter **Umfang · Form · Erholung**, `?tab=`): Form (Fitness, Ermüdung, Form), Locker/Hart, Tempo (Schwelle mit Herkunft, Zonen, Prognosen, Verlauf, Strava-Sync) unter „Form“ (`Components/Stats/FormCard.vue`, `IntensityCard.vue`, `TempoCard.vue`), der Verlauf der Uhr-Werte (`GarminRecovery`) unter „Erholung“ — den Reiter gibt es nur mit einer Uhr, die Erholungswerte liefert. **`App\Services\Stats\AthleteInsights`** ist die eine Stelle (`form()`, `recovery()`, `body()`), gerechnet wird nur der Reiter, der gezeigt wird; die Dashboard-Route rechnet Belastung, Intensität, Prognosen und 60 Tage Aktivitäten nicht mehr bei jedem Öffnen. Die Module „Aktivitäten“ (stand als „Zuletzt“ doppelt da), „Rennen“ (steht in der Wochenkarte) und „Rückblick“ sind weg. Der Coach kennt den Weg (`ZoneFacts`, Eval 35).
    - **Ein neuer Block auf Heute braucht einen Grund, warum er heute etwas zu tun gibt.** Alles andere gehört in die Statistik, auf die Planseite oder nach Mehr. Tests: `TodaySixBlocksTest`, Browser-Tests „Heute zeigt Woche, Coach und die nächsten Einheiten“ und „Statistik zeigt Umfang und Form“.
  - **Körper-Kacheln als Garmin-Bögen** (seit 28.10.2026, Vorbild Garmin Connect, Mockup von Jan abgenommen): `GaugeTile.vue` zeichnet, `Composables/useRecoveryGauges.js` rechnet. Schlafwert (Garmins Stufen 60/80/90), Body Battery, HRV, Ruhepuls, VO2max (nur mit Wert); ohne Garmin die Tagesform in derselben Form. Feste Skala → Bogen füllt bis zum Wert; HRV und Ruhepuls haben keine, dort zeigt der Bogen den eigenen Normalbereich (Schnitt ± Streuung, ab 7 Werten) grün mit Punkt. HRV-Status wie bei Garmin aus dem 7-Tage-Schnitt. Pro Kennzahl gilt der jüngste Wert (höchstens einen Tag älter als der neueste Tag), weil Garmin einen Tag in Teilen schickt. Am iPhone eine wischbare Reihe, ab `lg` alle nebeneinander (Entscheidung von Jan). Unter „Erholung“ sind Werteliste und Mini-Kacheln dafür weggefallen. Seit 04.12.2026 zeichnet `Components/Today/BodyRow.vue` die Reihe (siehe „Heute zeigt sechs Blöcke“).
- `Events/Plan.vue` — plan view, session list, revisions ("Verlauf"), race strategy/analysis
- `Calendar.vue` — month grid; on mobile the grid shows only markers and the day's content sits below it
- `Profile/Edit.vue` — settings list on mobile, tab bar from `lg`
- `Activities/Show.vue` — Streckenkarte + pace zones per activity
  - **Streckenkarte im dunklen Look** (seit 07.11.2026, Jan wählte aus drei Varianten „Zonen"): `Components/Map/RouteMap.vue` mit **MapLibre** und Vektorkacheln von **OpenFreeMap** (kostenlos, ohne Schlüssel, kommerziell erlaubt), eigener kleiner Stil in `routeMapStyle.js`, dunkel/hell nach Theme. Die Route leuchtet **durchgehend in Akzentblau**; erst eine angetippte Runde zeigt ihre Zonenfarbe (dieselben Farben wie die Rundenbalken, Zuordnung über den Streckenanteil), die Karte zoomt auf sie, ein Chip oben zeigt ihre Werte, der Rest tritt zurück. Je Runde eingefärbt (`mode="zones"`) war bei 20 Runden und Hin-und-zurück-Strecken nicht mehr lesbar (Jan, 07.11.2026). **Titel und die drei großen Zahlen liegen unten auf der Karte** (Karte 460/520 px hoch, `padding.bottom` hält die Route darüber frei), Kilometermarken je 5 km (ab 12 km) bzw. je km. Hover (Maus) hebt nur hervor, Antippen wählt fest (`hoverLap`/`pickedLap` getrennt — ein Tipp am Handy feuert mouseenter und click, auf einem Wert hob sich beides auf). Die Namensnennung (OpenFreeMap © OpenMapTiles © OpenStreetMap) ist Pflicht und steht in der Quelle. OpenFreeMap steht in /privacy. Die Live-Seite benutzt weiter Leaflet + OSM-Kacheln. maplibre-gl bleibt auf **v5**: v6 lädt seinen Worker über `new URL(variable, import.meta.url)`, das Vite nicht bündelt.
- `Workouts/Builder.vue` — custom workout + Garmin FIT export
- `Welcome.vue` — Startseite. **„Funktioniert mit“** (seit 13.11.2026, Jan nach dem Vorbild einer anderen Trainings-App): die angebundenen Dienste rund um ein Handy, seit 04.12.2026 mit Logo (Polar und Apple Watch als Name, siehe „Herstellerlogos“), nur was wirklich geht (Garmin, COROS, Suunto, Polar, Apple Watch, Apple Health, intervals.icu, Zwift, ROUVY · MyWhoosh, FIT-Datei, Telegram). Strava steht dort wie überall in der Werbung nicht. **Smart App Banner** (seit 25.11.2026, Jan): `apple-itunes-app` mit `app-id=6832175374` steht in `app.blade.php` nur, wenn die Seite `Welcome` ist, und in `content/layout.blade.php` (Blog, Ratgeber, FAQ) — Safari liest ihn nur aus dem ersten HTML, in der App (WKWebView) zeigt iOS ihn nie (`SmartAppBannerTest`).
- `Onboarding.vue` — 11 Schritte (welcome → coach → profile → **model** → availability → strength → **bike** → goal → **notify** → **connect** → **history**), nach Schlüssel statt Nummer. **Verlauf** (seit 13.11.2026, Jan nach der App „Lactic“) kommt nur, wenn keine Verbindung die letzten Wochen mitbringt (Strava, COROS mit Einwilligung, Apple Health, oder schon ≥ 5 Aktivitäten): FIT-Dateien, mehrere auf einmal, auch ZIP (Garmin-Connect-Export, `FitArchive`, Grenzen gegen Zip-Bomben). Die Seite schickt je Datei einen Request an `activities.upload-history` (ohne Onboarding-Middleware); `FitUploadService::import(history: true)` speichert nur und trägt Bestzeiten ein — kein Abgleich mit dem Plan, kein Review, kein Bestzeit-Moment. Danach stößt `activities.upload-history.done` einmal die Schwelle an. `accept` ist bewusst weit, weil iOS `.fit` nicht als Dateityp kennt; ob die Dateien-App die Dateien wählbar zeigt, ist am Gerät ungeprüft. Der letzte Schritt verbindet **Garmin und Strava gleichrangig, auch beide** (Entscheidung von Jan, 28.10.2026); sind beide da, wird dort die Aktivitätsquelle gewählt. Abgeschlossen wird erst mit „Fertig" — darum stehen `strava.connect`/`strava.callback`, `garmin.connect` und `profile.activity-source` ohne die Onboarding-Middleware, und beide Rückwege führen zurück ins Onboarding. Wo es weitergeht, merkt sich die Session der App (`OnboardingController::RESUME_KEY`), nicht der Rückweg: Garmins Rückweg landet aus der Homescreen-App in Safari, und beim Zurückwechseln lädt die Seite die Verbindungen neu (`visibilitychange`). Nur Garmin heißt keine Historie — der Schritt rät dann, Strava dazuzunehmen. Trainingsmodell und Rad / Zwift stehen mit denselben Komponenten (`Components/Settings/TrainingModelFields.vue`, `BikeFields.vue`) und denselben Endpunkten auch im Profil. Das zweite Zeitfenster (`weekly_availability.*.second_min`) wird nur im norwegischen Modell abgefragt; die Planlogik dafür kommt separat. `TrainingModelService::norwegianReadiness()` sperrt nichts, sondern begründet eine Warnung (unter 2 Jahren Erfahrung oder 40 km/Woche aus Strava).
  - **Der Coach spricht** (seit 07.11.2026, Muster aus einer anderen Lauf-App, Jans Auswahl): ab dem Coach-Schritt steht unter jeder Überschrift eine Sprechblase des gewählten Coaches (`Components/Onboarding/CoachBubble.vue`) mit dem Grund der Frage. Feste Texte, kein Modellaufruf; der Admin pflegt sie unter `/admin/onboarding-texts` (`OnboardingTexts`, gespeichert in `app_settings` nur die Abweichungen, Platzhalter `{name}` und `{coach}`).
  - **Benachrichtigungen** sind ein eigener Schritt vor den Verbindungen: Telegram und Push **gleichrangig** (Jan: „damit jeder selber entscheidet“), `Components/Settings/NotificationChoice.vue`, Push über `Composables/usePush.js` (auch im Profil). `telegram.link`, `push.subscribe`/`unsubscribe` stehen dafür ohne die Onboarding-Middleware; der Telegram-Rückweg merkt sich den Schritt `notify`.
- **Einsteiger-Checkliste** (seit 07.11.2026): fest oben auf „Heute“, seit 04.12.2026 zugeklappt (Fortschritt und „Nächster: …“, ein Tipp auf den Kopf klappt die Liste auf, gemerkt je Gerät), für neue Athleten **und** Beta-Tester. `App\Services\StarterChecklist` liest jeden Haken aus den Daten — Ziel, Plan, Uhr (optional), Plan angesehen, erste Coach-Nachricht, Telegram oder Push, erste Tagesform, erste erledigte Planeinheit, erste Planwoche vorbei mit einer erledigten Einheit. Nur „Plan angesehen“ steht nirgends und wird beim Öffnen der Planseite gesetzt (`users.starter_plan_viewed_at`; die Migration setzt es für alle mit Plan). Vollständig → `users.beta_badge_at` (bleibt, auch wenn später etwas wegfällt), Abzeichen „Beta-Tester“ auf der Mehr-Seite; schliessen (`starter_dismissed_at`) geht erst dann.
- `Admin/` — user management, AI log, coach editor, settings, Onboarding-Texte

**Shared composables** — use these instead of copying tables around:
- `useActivityTypes.js` — Strava type → label/emoji/group/pill, plus `SPORT_FILTERS`. Mirrored in `StatisticsController::SPORT_TYPES`; the two must agree.
- `useSessionTypes.js` — session type → label/colour, and `paceWithUnit()` (the model writes "min/km" into `pace_target` itself; appending the unit produced "5:08–5:43 min/km /km")

### Die Woche rechnet eine Stelle (seit 02.12.2026)

Jan nach den 21,6 km im Coach-Satz über einer Kachel mit 10,9 km: „Warum kommen immer wieder solche Fehler zum Vorschein?“ Heute-Kachel, Coach-Satz, Widget, Live Activity, Telegram und Planseite rechneten die Woche je selbst und kannten verschiedene Sonderfälle. Jetzt **`App\Services\Plan\TrainingWeek`** (`week()`, `day()`, `sessions()`, `appointments()`, `plannedKm()`); alle Ansichten lesen daraus, keine rechnet selbst. Jans Regeln vom 02.12.2026:

- **Zur Woche gehören** Planeinheiten, eingeplante ohne Plan (Builder, Coach, angenommener Vorschlag) und der feste Termin vor dem Planstart (ohne km). **Ausgelassen gehört nicht dazu**, der Tag ist leer. **Verpasst gehört dazu** (seit 04.12.2026): das Wochenziel schrumpft nicht, weil ein Tag verstrichen ist; `open_runs` zählt nur, was noch kommt, `missed_runs` die verpassten.
- **Geplant** ist der Sollwert (`planned_snapshot.distance_km` bei erledigten), ein ungeplanter Zusatzlauf (`was_unplanned`) ist nicht geplant.
- **Gelaufen** sind alle Läufe Mo–So aus den Aktivitäten (auch Trail/Laufband), bei Planstart mitten in der Woche erst ab dem Planstart.
- **Ein Lauf** ist `TrainingSession::isRun()` — ein erledigter Trail-Lauf fiel vorher auf Heute und im Coach-Satz aus der Woche.
- Die Live Activity zeigt am Tag des festen Termins vor dem Planstart den Termin wie das Widget.
- **Der Kalender bleibt Verlauf**: dort stehen ausgelassene Einheiten weiter als „Ausgelassen“.

Dashboard bekommt `week` (Tage mit `state` done/today/open/rest/empty/pause, `planned_km`, `run_km`), der Coach-Satz liest dieselben Summen, das Widget `week` und `days`, die Planseite `run`/`planned_km` je Einheit und `planlessSessions` für „Diese Woche“ und die Wochenbalken (Tipp öffnet `SessionDetailSheet`). **Wer eine neue Ansicht der Woche baut oder einen Sonderfall einführt, ändert `TrainingWeek` und legt in `TrainingWeekTest` eine Testwoche an**, die prüft, dass Heute, Coach-Satz, Widget (und wo es passt Live Activity und Telegram) dasselbe sagen.

### Heute und „was ist ein Lauf“ an einer Stelle (seit 02.12.2026)

Gleich danach, Jans Antworten vom 02.12.2026. **`App\Services\Plan\TrainingToday`** sagt, was heute vorn steht: `pause()` (Trainingspause), `lead()`/`leadSession()` (die Reihenfolge), `storedSuggestion()` (der gespeicherte Tagesvorschlag ohne Modellaufruf). Heute, Widget (Feld `lead` an den Einträgen von heute, `pause` als Ruhetag-Eintrag), Live Activity, Telegram, Tagesvorschlag und die Punkte der Woche (`TrainingWeek::main()`) lesen daraus.

- **Pause** steht überall oben als „Trainingspause bis … (Grund)“ mit dem Chip „Pause“ (Heute und Widget, seit 04.12.2026; der Eintrag bleibt vom Typ Ruhetag); die nächste Einheit steht unter „Als Nächstes“. Keine Live Activity (Ruhetag).
- **Nichts oder alles ausgelassen:** Heute zeigt die nächste Einheit mit Datum, Telegram „Heute steht nichts im Plan“, Widget und Live Activity nichts.
- **Reihenfolge:** offen vor erledigt, darin Lauf vor Rad vor anderem Ausdauersport vor Kraft/Rumpf/Mobilität, Ruhetag zuletzt.

**Ein Lauf** ist `Activity::RUN_TYPES` (Run, TrailRun, VirtualRun; `TrainingSession::RUN_SPORTS` ist dieselbe Liste, in JS `isRunType()` aus `useActivityTypes.js`). Scope `runs()` für Umfang, Woche, Wiedereinstieg, Coach, Interview, Admin, Wrapped. **Tempo-Rechnungen** (Schwelle, Prognose, Bestzeiten) nur über `paceRuns()` / `Activity::countsForPace()` = Straße — Trail ist langsamer, Laufband-Strecke geschätzt. Nie wieder `where('type', 'Run')` schreiben. Tests: `TrainingTodayTest`.

### Pausentage heißen Pause (seit 04.12.2026)

Aus der Design-Prüfung (Befund 7, Mockup „Woche mit Pause“, Jan: „Go“). Jan kam am Freitag aus vier Tagen Antibiotikum-Pause zurück: Heute zeigte vier leere Säulen und „0 von 10,8 km“, die Planseite „Ruhetag“, der Kalender „Ausgelassen“ — ein Versäumnis statt einer Pause. Die Pause kannte nur ihr Ende, und `set_pause` setzt ihre Einheiten auf `skipped`; welche Tage Pause waren, wusste danach niemand.

- **Eine Pause hat einen Anfang:** `runner_profiles.training_paused_from`. `RunnerProfile::startPause()` setzt ihn auf heute, eine Verlängerung behält ihn. `endPause()` löscht die Pause nicht mehr: sie **endete gestern** (`training_paused_until` = gestern), Zeitraum und Grund bleiben; begann sie erst heute, bleibt nichts von ihr. `isPausedOn()` kennt den Anfang (ein Tag davor ist keine Pause), `pauseSpan()` liefert den Zeitraum. **Wer „läuft gerade eine Pause?“ wissen will, fragt `isPausedOn()`, nie `training_paused_until` auf null** — das Feld steht auch nach dem Ende.
- **Es gibt nur die letzte Pause.** Die nächste überschreibt sie; ältere Pausen zeigt keine Ansicht. Bestand: die Migration `2026_12_04_235000` hat den Anfang aus der Krankheitspause (`illness_pause_from`) oder der Coach-Antwort mit der Aktion `training_paused` gelesen, sonst gilt für eine laufende Pause der 04.12., für eine vergangene nur ihr letzter Tag. Eine Zeile ohne Anfang verhält sich wie vorher.
- **Die Regel steht in `TrainingWeek`:** ein Tag zeigt „Pause“, wenn er im Zeitraum liegt, **nichts gelaufen** wurde und **außer einem Ruhetag nichts dasteht** (ausgelassene Einheiten zählen ohnehin nicht zur Woche). Wer in der Pause trotzdem läuft, Kraft abhakt oder sich etwas einplant, sieht das. `week()` gibt solchen Tagen den Zustand `pause` und liefert `pause` (`days`, `running`, `reason`, `line`); `pause($user)` liefert dieselben Tage für Ansichten über mehr als eine Woche (höchstens die letzten 120 Tage der Pause). Der Satz (`line`) kommt fertig vom Server: läuft sie, „Pause bis Donnerstag (Antibiotikum).“ bzw. mit Datum, wenn sie über die Woche hinausgeht; ist sie vorbei, am ersten Tag danach „Pause Mo bis Do (Antibiotikum). Die Woche beginnt für dich heute: noch 3 Einheiten.“, später „… Diese Woche noch eine Einheit am Sonntag.“; kommt nichts mehr, bleibt nur der erste Satz.
- **Wo:** Heute (Wochenkarte: kurze gestreifte Säulen `bg-pause-stripes` und der Satz darunter), Planseite („Diese Woche“: gestreifte Karte „Pause“ statt „Ruhe“; in der Liste steht an Pausentagen „Pause · Grund“ statt „Ruhetag“/„Ausgelassen“), Kalender (Raster gestreift, am Desktop „Pause“ im Feld; in der Tagesansicht oben eine Karte „Pause · Grund“ mit dem Zeitraum, ausgelassene Einheiten des Tages tragen „Pause“ statt „Ausgelassen“), Widget (Chip „Pause“, kommt vom Server, kein App-Build). Die Wochensummen ändern sich nicht.
- **Der feste Termin fällt in der Pause aus** (`FixedAppointment::unplanned()`): vorher stand der Laufclub vor dem Planstart an einem Pausentag weiter in Woche, Widget und Kalender.
- Nicht gebaut: Einheiten, die eine Pause übersprungen hat, kommen nicht zurück, wenn sie früher endet (wie bisher; der Coach oder die nächste Neuberechnung schreibt neu).
- Tests: Fälle in `TrainingWeekTest` (jede Ansicht sagt dasselbe), `TrainingPauseTest` (Anfang, Verlängerung, früheres Ende, Migration), `CoachStageTwoTest`, Eval 34.

### Tageszeit als Label, nicht im Titel (seit 04.12.2026)

Aus der Design-Prüfung (Befund 9, Mockup „Plan als Liste“, Jan: „Go“). Stehen zwei Einheiten an einem Tag (Lauf und Kraft), verlangt der Plan-Prompt die Tageszeit im Titel („Morgens: Locker mit Lauf-ABC“, „Abends: Laufkraft aufbauen“). In der App kürzte das jeden Titel („Morgens: Locker mit L…“).

- **`training_sessions.day_part`** (`am` / `pm` / null). **Der Titel-Setter an `TrainingSession` ist die eine Stelle:** jeder Titel, der mit „Morgens:“ oder „Abends:“ beginnt, wird in sauberen Titel und `day_part` getrennt (`splitDayPart()`). Plan-Prompt und Validator sind **unverändert** — das Präfix bleibt das Format, in dem das Modell die Tageszeit liefert; ob Plan, Coach oder ein angenommener Vorschlag schreibt, ist egal. Die Migration `2026_12_05_000000` hat den Bestand getrennt.
- **Die Tageszeit bleibt an der Einheit**, auch wenn Titel oder Typ wechseln (es ist weiter der Lauf vor der Kraft am Abend) und wenn sie auf einen anderen Tag rückt (wie vorher das Präfix). Nur ein Ruhetag hat keine (`saving`-Hook). Ein neuer Titel mit Präfix setzt sie neu.
- **In der App ein Label vor dem Typ** („Morgens · Lockerer Lauf“): die Ansichten bekommen `day_part` fertig als „Morgens“ / „Abends“ (`dayPartLabel()`), `withDayPart()` in `useSessionTypes.js` setzt es vor das Typ-Label — Aufmacher auf Heute, Planseite (Zeile und Details), Kalender-Karte, `SessionDetailSheet`, Blase der Wochenbalken, „Mit Einheit verbinden“. In der schmalen Kachel „Als Nächstes“ steht sie unten rechts (oben wurde „Morgens · Lockerer…“ daraus).
- **Alles ohne eigenes Label nimmt `titleWithDayPart()`** und sieht aus wie vorher („Morgens: Locker mit Lauf-ABC“): Namen auf der Uhr (Garmin, COROS, Suunto, WorkoutKit, `.workout`, `.zwo`, intervals.icu, ROUVY — die Prüfsummen ändern sich nicht, also kein Neuabgleich), Kalender-Abo, Coach-Kontext und `get_plan`, die Einheiten im Plan-Prompt („steht bereits“). **Wer eine Einheit irgendwohin schreibt, wo kein Label daneben steht, nimmt `titleWithDayPart()`, nie `title` + eigenes Präfix.**
- **Telegram** nennt die Tageszeit als Zeilenanfang („**Morgens: Locker mit Lauf-ABC**“ statt „Heute: Morgens: …“; an einem Tag mit zwei Läufen stand sie vorher doppelt).
- **Widget und Live Activity** zeigen den sauberen Titel; ihr Label lässt sich ohne App-Build nicht erweitern. Nur an einem Tag mit zwei Läufen (Doppel-Schwelle, beide „Sub-Schwelle“ mit demselben Label) bleibt die Tageszeit im Titel (`WidgetPayload::twoRuns()`).
- Welche Hälfte einer Doppel-Schwelle morgens ist, sagt weiter `sort_order`, nicht `day_part` (Coach-Werkzeuge, `halfLabel()`).
- Tests: `SessionDayPartTest`.

### „Heute“ entscheidet der Server (seit 04.12.2026, Paket 2 Etappe 1)

Bis dahin schickte die Dashboard-Route drei lose Teile (`todayPlanSession`, `todayRecommendationSession`, `todayMore`), und `Dashboard.vue` entschied im Browser, was oben steht (`heroKind`), in welcher Reihenfolge, mit welchem Abzeichen und wohin „Details“ führt; die Wochenkachel rechnete dort noch einmal selbst (`weekStats`). Jetzt **`App\Services\Today\TodayView::for()`**, als Prop `today`:

- `state`: `plan` · `before_start` · `no_plan` (`TrainingToday::state()`; eine Planeinheit heute vor dem eingetragenen Start zählt als `plan`). `bridge` = wann der Plan startet, `plan_href` = Planseite bei aktivem Plan.
- `hero`: `kind` `pause` · `plan` · `scheduled` und `slides` **fertig sortiert** (offen, dann erledigt, eine Einheit von einem anderen Tag hinten; ein Ruhetag fällt weg, sobald anderes da ist, eine Pause nicht). Jede Folie trägt `key`, `main`, `badge`, `details_href` oder `sheet`, `swap`. Die Rangfolge ist in allen drei Zuständen `TrainingToday::leadOf()`.
- `more`: was heute schon gelaufen ist, nur ohne `hero` — für die Folien hinter dem Tagesvorschlag. `next`: „Als Nächstes“ (ab morgen, ohne die oben gezeigte Einheit — jede Einheit von heute ist schon eine Folie; bis 04.12.2026 stand die Kraft am Abend zweimal auf der Seite). `week`: `TrainingWeek`.
- **Der Tagesvorschlag bleibt ein Abruf aus dem Browser** (`ai.recommendation.today` liest, `ai.recommendation.generate` erzeugt per POST), damit der Seitenaufbau nie ein Modell ruft. Die Seite zeigt ihn nur, wenn `today.hero` null ist; nach „Einplanen“ lädt sie neu und bekommt die Einheit als `scheduled`.
- `TrainingWeek::query()` ist die Abfrage „Einheiten des aktiven Plans oder ohne Plan“ (`TrainingSession::currentFor()`, siehe unten); `nextAfter()` die nächste geplante.

**Wer an „Heute“ eine Regel ändert, ändert `TodayView` und legt in `TodayViewTest` einen Fall an** — nie wieder ein `computed` in `Dashboard.vue`, das Zustände unterscheidet (`TodayViewTest::test_the_page_no_longer_decides_the_hero` hält die alten Namen draußen). Widget, Live Activity, Telegram und Coach-Kontext lesen `TrainingToday`/`TrainingWeek` direkt.

**Was heute ansteht: `TrainingToday::decide()`** (seit 04.12.2026, Etappe 4). Die Reihenfolge stand je einmal in Live Activity, Telegram, Coach-Kontext und Widget; jetzt eine Stelle, `kind`: `pause` → `sessions` (Einheiten im Kalender ohne ausgelassene, `lead` vorn) → `rest` (nur ein Ruhetag im Kalender, schlägt den Vorschlag) → `appointment` (fester Termin ohne Planeinheit) → `suggestion` (der gespeicherte Tagesvorschlag, nie ein Modellaufruf) → `none`. `TodayView`, `LiveActivityService::state()` und `TelegramBriefing` fragen sie; das Widget bekommt Einträge und Vorschlag getrennt, die App wählt in derselben Reihenfolge. **Den gespeicherten Vorschlag liest nur `TrainingToday::storedSuggestion()`** — auch der Coach-Kontext. Er liefert nichts, solange `today_cleared_on` heute ist: vorher zeigte Heute „Heute steht nichts an“, während Widget, Live Activity, Telegram und Coach den alten Vorschlag weiter nannten. Wer eine Ansicht von „heute“ baut, fragt `decide()` und legt in `TodayDecisionTest` einen Fall an. Eval 31.

**Fester Termin neben einer Einheit** (seit 04.12.2026, Jan): steht am Laufclub-Tag vor dem Planstart zusätzlich eine eingeplante Einheit (Kraft, Rad, Schwimmen — ein Lauf oder Ruhetag ersetzt den Termin weiter), zeigt **jede** Ansicht beides: `decide()` liefert `appointment` auch bei `sessions`, `appointment_leads` sagt, wer vorn steht (Rangfolge `rank()`, bei Gleichstand die Einheit). Heute: eigene Folie `key = appointment` mit „Fester Termin“, Details → Kalender, Knöpfe bleiben an der Einheit (`main`); Telegram nennt beide Zeilen; der Coach-Kontext (v2) hängt den Termin an `HEUTE` an, mit dem Hinweis auf `op cancel`. Vorher zeigten ihn nur Widget und Live Activity. Ohne Einheit bleibt es auf Heute beim Tagesvorschlag, der den Termin kennt. Eval 32.

### Welche Einheiten gelten: `TrainingSession::currentFor()` (seit 04.12.2026, Paket 2 Etappe 2)

„Die Einheiten des aktiven Plans und die eingeplanten ohne Plan, nie die eines alten, abgeschalteten Plans“ stand zwölfmal von Hand im Code (Kalender, sechs Uhr-Abgleiche, WorkoutKit, Import, Readiness, Aktivitätsseite, `TrainingWeek`), und drei Ansichten hatten eine andere Regel. Jetzt der Scope **`TrainingSession::currentFor($user)`** (nimmt auch eine Konto-ID); `TrainingWeek::query()` ruft ihn auf. Was sich dadurch geändert hat:

- **Kalender-Abo** (`CalendarFeed`): zeigt auch Einheiten ohne Plan (Builder, Coach, angenommener Vorschlag), also auch alles vor dem Planstart und ohne Plan. Vorher nur der aktive Plan, ohne Plan war das Abo leer.
- **Coach-Kontext:** `HEUTE` und `NÄCHSTE 7 TAGE` nur noch, was gilt; die nächsten Tage nur `planned` (vorher standen ausgelassene Einheiten dort, in einer Pause als geplant, dazu Überbleibsel alter Pläne). `get_plan` ab heute ebenso; **vergangene Tage bleiben Verlauf**, auch aus einem früheren Plan. Die Wochenkilometer des Coaches bleiben ohne Strava-only-Läufe (Jan, 04.12.2026: „lass es erstmal so“). Eval 30.
- Die Schreibwege des Coaches (`PlanChange`, v1-Werkzeuge) treffen Einheiten weiter über die ID bzw. alle Einheiten des Tages.

**Wer Einheiten für eine Ansicht, einen Abgleich oder die Uhr abfragt, beginnt mit `currentFor()`.** `CurrentSessionsTest::test_the_condition_is_written_in_one_place` schlägt an, sobald jemand `whereNull('training_plan_id')` außerhalb der vier Stellen schreibt, die ausdrücklich nur Einheiten ohne Plan meinen. Verlauf (Statistik, Muster, Rückblick, Admin) fragt weiter alles ab.

### „Verpasst“ — der Tag ist ohne Training verstrichen (seit 04.12.2026, Paket 4)

Befund B10 der Plattform-Analyse: eine Einheit, die niemand lief und niemand ausließ, blieb für immer `planned`. Jede Abfrage „was ist geplant“ musste selbst wissen, ob sie Vergangenes meint, und der Coach-Satz sagte „noch drei Einheiten, dann steht die Woche“ mit dem Lauf vom Montag darin. Jetzt gibt es den Status **`missed`**. Jans Regeln (04.12.2026): „Ausgelassen ist deine Entscheidung, verpasst nicht“ — **verpasst zählt in „gelaufen von geplant“ weiter als geplant**, und **nachholen bleibt möglich**.

- **Wann:** `sessions:mark-missed` um 00:15 (`TrainingSession::markMissed()`): offen, kein Ruhetag, ohne Aktivität, Tag vor heute. Ruhetage bleiben `planned`. Die Migration `2026_12_04_190000` hat den Bestand gesetzt. **Kein Push.**
- **Drei Listen am Modell statt Statuswörtern im Code:** `TrainingSession::OPEN` (`planned`, `missed`: lässt sich erfüllen und verlegen, `isOpen()`), `DROPPED` (`skipped`, `missed`: nicht gelaufen — Rotation der Bausteine, härtere Vorschläge, Interview, Muster), `SETTLED` (`skipped`, `completed`, `missed`: zieht bei einem Plan-Neubau in den neuen Plan um, sonst hinge die Einheit am gelöschten Plan). **Wer `status = 'planned'` abfragt, meint „steht noch an“; wer „nicht ausgelassen“ meint (`!= 'skipped'`), bekommt verpasste mit** — so zählen Woche, Kalender, Kalender-Abo und `get_plan` sie weiter.
- **Der Lauf kommt doch noch** (Uhr synchronisiert am Morgen danach): `openSessionsOn()`, „Mit Einheit verbinden“ und `matchWindow()` nehmen verpasste wie geplante. Wird die Aktivität einer erledigten Einheit gelöscht, entscheidet `TrainingSession::openStatusOn()`: an einem verstrichenen Tag `missed`, sonst `planned`.
- **Nachholen = verlegen auf heute oder später**, dort ist die Einheit wieder `planned` und gepinnt: `SessionScheduleService::canMove()` / `move()` (Details-Sheet „Nachholen“, Ziehen im Kalender), im Coach `plan_change` mit `move` (von einem verstrichenen Tag nur für verpasste; Rückgängig legt sie als verpasst zurück). Der Coach-Kontext (v2) nennt unter `VERPASST` die verpassten Einheiten der letzten sieben Tage mit ID, damit er verlegt statt neu anzulegen (Eval 33). **Löschen und Ändern geht nicht** (`canChange()` bleibt bei `planned`); „Bewusst ausgelassen“ macht aus verpasst `skipped` mit Grund, **ohne** Neuberechnung; Kraft ohne Uhr lässt sich nachträglich abhaken (`complete`).
- **Anzeige:** blass mit „Verpasst“ (Kalender, „Diese Woche“ auf der Planseite, `SessionDetailSheet` — eine verpasste Einheit öffnet überall dieses Sheet, auch eine Planeinheit). Der Tageszustand in `TrainingWeek` bleibt `open`; Widget und Live Activity zeigen ab heute und sehen verpasste nie. Coach-Satz mit verpasster Einheit: „Diese Woche 6,2 von 28 km. Noch eine Einheit.“ — ohne „dann steht die Woche“. Ist nichts gelaufen und kommt nichts mehr (oder hatte die verpasste Einheit keine Strecke), gibt es keinen Wochensatz (`TodayExtras::weekLine()`).
- JS: `isMissed()` in `useSessionTypes.js`. Tests: `MissedSessionsTest`, Fälle in `TrainingWeekTest`, `PlanJobMatchingTest`, `HarderProposalTest`, `CoachStageTwoTest`.

### Tempo und Wochensumme im Frontend aus einer Stelle (seit 04.12.2026, Paket 2 Etappe 3)

- **Tempo formatiert nur `useFormat.js`:** `pace(sek/km)`, `paceFromMinutes(threshold_speed)`, `paceFromSpeed(m/s)`, `hoursFromDecimal(Schlafstunden)`, `clock(sek)`. Fünf Seiten (Profil, Planseite, Verlauf der Aktivität, Admin-Athletenseite, Erholung) hatten je einen eigenen Formatierer, der die Minute abschnitt und die Sekunde für sich rundete: 359,6 s/km wurden „5:60“, eine Schwelle von 4,9999 stand als „4:60“ vorbelegt im Profilfeld. **Nie wieder `Math.floor` und `Math.round` nebeneinander** — einmal auf ganze Sekunden runden, dann teilen (wie `PaceFormat` in PHP). `scripts/check-format.mjs` prüft die Grenzfälle (läuft in der CI nach `check-bindings.mjs`, lokal `node scripts/check-format.mjs`), `FrontendFormatTest` hält eigene Formatierer draußen.
- **Planseite, Wochensumme:** der Wochenkopf der Liste zählte selbst — bei erledigten Einheiten die gelaufene Strecke als „geplant“, ohne die Einheiten ohne Plan — und stand mit einer anderen Zahl über den Wochenbalken. Jetzt: die **laufende Woche** kommt als Prop `week` (`monday`, `planned_km`, `run_km`) aus `TrainingWeek::week()`, also dieselben Zahlen wie Heute, Widget und Coach-Satz („gelaufen“ sind alle Läufe der Woche aus den Aktivitäten, auch ungeplante). Alle anderen Wochen summiert `plannedRunKm()` aus `useSessionTypes.js` (Lauf laut Server, nicht ausgelassen, Sollwert `planned_km`) — dieselbe Funktion in `Plan.vue` und `PlanWeeksOverview.vue`. `TrainingWeekTest::assertViewsAgree()` prüft die Planseite in jeder Testwoche mit.

### Startzeit in Berliner Zeit (seit 22.11.2026)

Gemeldet von Jan: Lauf um 9:44, die App zeigte 8:44. Die Server-Uhr stimmte; `activities.start_date` stand in **UTC**, während `app.timezone` Europe/Berlin ist und Eloquent die Spalte als Berliner Zeit las. Dieselbe Verschiebung traf jede Abfrage mit `now()`/`today()`/`whereDate` (ein Lauf um 0:30 zählte zum Vortag) und das Wetter (stündlich in Ortszeit). Jetzt rechnet der Setter `Activity::startDate()` jeden Wert einmal in die App-Zeitzone um (Carbon mit Zone, `…Z`-Text, UTC-Sekunden; ein Text ohne Zone gilt als Berlin), die Migration `2026_11_22_120000` hat den Bestand je Zeile mit Sommer-/Winterzeit umgerechnet. **Wer `start_date` abfragt, vergleicht mit Berliner Zeit, nie mit `->utc()`.** Die Kennungen `*_start` (UTC-Sekunden) bleiben UTC. Tests: `ActivityStartTimeTest`.

### Aktivität ↔ Einheit zuordnen (seit 28.11.2026)

Gemeldet von Jan: „Lockerer Formhaltelauf“ 5,5 km geplant, 5,5 km gelaufen, die Einheit blieb offen und der Lauf stand als ungeplante Zusatzeinheit daneben. Der Abgleich (`ActivityImportService::matchActivityToSession()`) suchte nur Einheiten des **aktiven Plans**; Jans Einheit hatte `training_plan_id = NULL` wie jeder angenommene Tagesvorschlag vor dem Planstart (`AIController::acceptRecommendation()`), jedes eingeplante Builder-Workout und was der Coach vor dem Planstart einträgt. Jetzt:

- **`openSessionsOn()`** ist die eine Regel: offene Einheiten des Tages aus dem aktiven Plan **oder ohne Plan**, nach `sort_order`. Einheiten alter, abgeschalteter Pläne bleiben draußen. **`sessionFor()`** wählt: Lauf (alle `RUN_SPORTS`, auch Trail/Laufband) → Laufeinheit vor Ruhetag; Kraft → Kraft/Rumpf/Mobilität; Rad/Schwimmen → die passende `cross_training`-Einheit. **`completeSession()`** schreibt Schnappschuss und Ist-Werte, für Import und Hand gleich.
- **Von Hand verbinden:** die Aktivitätsseite listet unter „Mit Einheit verbinden“ offene Einheiten ±3 Tage (ohne Ruhetage), solange die Aktivität keiner geplanten Einheit gehört; `POST /activities/{activity}/link` → `linkToSession()`: alte Zuordnung lösen (`ActivityDeletionService::unlink()`), Review und Bewertung ziehen mit, eine Einheit von einem anderen Tag rückt auf den Tag der Aktivität, der leere Plantag bekommt einen Ruhetag.
- **„Heute“ vor dem Planstart** zeigt eine eingeplante Einheit ohne Plan (`today.hero.kind = scheduled`) in derselben Form wie die Planeinheit (`TodayView::slide()`): erledigt mit gemessenen Zahlen, „Erledigt“ statt „Eingeplant“ und „Details“ zur Aktivität. Vorher kannte diese Karte nur offene Einheiten, weil der Abgleich sie nie erledigte.
- **Details einer Einheit ohne Plan** (29.11.2026, Mockup „Zone3 Details auf Heute“, Jan): Heute (Aufmacher und weitere Folien), „Als Nächstes“ (Kachel mit `sheet` statt `href`) und der Kalender (`planless`) öffnen `Components/Plan/SessionDetailSheet.vue`, das die Einheit über `GET /training-sessions/{id}` (`training-sessions.show`, mit `can_change`, `plan_starts_on`, `watch_url`) lädt: Typ · Zone, Titel, „Eingeplant · vor dem Planstart am …“, drei Zahlen, Zweck, Ablauf, Uhr wie auf der Planseite, dann „Auf einen anderen Tag legen“, „Kein Training (heute)“, „Aus dem Kalender löschen“. Erledigte führen weiter zur Aktivität. **Löschen, Auslassen oder Wegschieben der letzten offenen Einheit ohne Plan von heute lässt Heute leer** (Jan: „Leer, Vorschlag nur auf Wunsch“): `runner_profiles.today_cleared_on` (`SessionScheduleService::clearTodayIfLeft()`), `AIController::todayFor()` gibt dann ohne Modell nichts zurück (auch für Widget und Live Activity), Heute zeigt „Heute steht nichts an“ mit „Doch einen Vorschlag holen“ (`POST ai.recommendation.restore`). Ausgelassene Einheiten ohne Plan stehen nicht mehr im Aufmacher. Tests: `PlanlessSessionSheetTest`.
- Die Migration `2026_11_28_190000` hat ungeplante Einheiten der letzten 60 Tage nach derselben Regel nachträglich verbunden. Tests: `ActivitySessionMatchingTest`.
- **Auch die Plan-Jobs gleichen so ab** (seit 04.12.2026, Paket 1 der Plattform-Analyse). `RegeneratePlanJob` und `GenerateEventTrainingPlanJob` hatten je einen eigenen Block („Retroactive run matching“), der ohne Schnappschuss erledigte, jede andere Einheit der Aktivität **löschte** (auch ein eingeplantes Builder-Workout samt Bewertung und Review) und an einem Ruhetag eine zweite Einheit für denselben Lauf anlegte. Jetzt `ActivityImportService::matchWindow()`: ohne Einheit → `matchActivityToSession()` (ohne `needs_plan_update` zu setzen); hängt die Aktivität an einer geplanten Einheit, bleibt das so (eine Einheit eines früheren Plans zieht in den neuen um, eine ohne Plan bleibt ohne Plan); hängt sie nur an einer Zusatzeinheit des Imports und steht jetzt eine passende offene Einheit im Plan, erfüllt sie diese mit Schnappschuss, Bewertung und Review ziehen mit (`reassign()`, derselbe Kern wie „Mit Einheit verbinden“). Gilt für alle Sportarten, nicht mehr nur Läufe. **Wer eine Aktivität einer Einheit zuordnet, geht über `ActivityImportService`** — nie wieder ein eigener Block. Tests: `PlanJobMatchingTest`.

### Aktivitätenliste: Training zuerst, Alltag gesammelt (seit 04.12.2026)

Aus der Design-Prüfung (Befund „Spaziergänge überlagern Aktivitäten“, Mockup „Aktivitäten“, Jan: „Go“). In Jans Liste standen 43 Spaziergänge und 18 Radwege unter 5 km zwischen den Läufen, vor jedem Garmin-Namen „Hannover“, und die Wochensumme mischte Lauf-, Rad- und Gehkilometer.

- **Reiter:** Training (Vorgabe, `?sport=` leer) · Laufen · Rad · Schwimmen · Alle (`ACTIVITY_FILTERS` in `useActivityTypes.js`; `SPORT_FILTERS` bleibt für die Statistik). Die alten Gruppen `walk`/`strength` gehen als Parameter weiter.
- **Was Alltag ist, sagt `Activity::isEveryday()`** — die eine Regel, nur aus den Spalten der Zeile: `Walk` immer, `Hike` unter 60 min (wie bei der Coach-Nachricht), `Ride`/`EBikeRide` mit Strecke unter 5 km (`EVERYDAY_RIDE_BELOW_M`). Eine Fahrt ohne Strecke (Spinning ohne Sensor) und die Rolle sind Training.
- **Unter „Training“** trägt jede Zeile `everyday`; die Seite sammelt diese Zeilen je Woche in einer grauen Zeile am Ende („Gehen und kurze Fahrten“, nur Gehen: „Gehen“, nur Rad: „Kurze Fahrten“), ein Tipp klappt auf. Anzahl und Strecke der Zeile kommen vom Server (`weekTotals.<Montag>.everyday`, über die ganze Woche); fehlen beim Aufklappen Zeilen, weil die Woche über das Seitenende läuft, lädt der Tipp die nächste Seite. **Unter „Alle“, unter einer Sportart und bei einer Suche wird nichts gesammelt.** Die Zahl oben („218 Einheiten“) zählt alles.
- **Wochensumme nach Sport:** `weekTotals.<Montag>.sports` je Gruppe (`StatisticsController::groupOf()`) mit `count` und `m` → „Laufen 11,6 km · Schwimmen 3.000 m“, ohne Strecke „Kraft 2×“; unter „Training“ ohne den Alltag. Die Gruppen sind **Schlüssel, keine Liste** — die Wochen werden beim Nachladen tief zusammengeführt (`Inertia::deepMerge`), eine Liste würde verdoppelt. Unter einer Sportart bleibt „2 Einheiten · 3.000 m“.
- **Der Name ohne Garmins Ort:** `Activity::cleanName()` / Attribut `display_name` (hängt an jeder Ausgabe eines `Activity`-Modells, `$appends`). Nur wenn der Name von Garmin stammt (`source = garmin`), nur zwei Muster: „Hannover - Lockerer Erhaltungslauf“ → „Lockerer Erhaltungslauf“ (Workout von der Uhr) und „Hannover Gehen“ → „Gehen“ (Garmins Sportwörter, `GARMIN_TYPE_WORDS`). Steht links eine Ziffer („5 km - locker“) oder eine App („Zwift - …“), bleibt der Name. **`name` selbst bleibt** (Suche, Admin, Prompts). Der Athlet liest überall `display_name`: Liste, Aktivitätsseite, Heute („Zuletzt“, Folien), Kalender, „Wie lief’s?“, Bestzeiten, Push „Neue Aktivität“. **Wer nur einzelne Spalten lädt, lädt `source` mit**, sonst bleibt der Name roh. Eine ungeplante Einheit bekommt den sauberen Namen als Titel; den Bestand hat die Migration `2026_12_05_010000` nachgezogen.
- Heute („Zuletzt“) hat weiter seine eigene Liste (`TodayExtras::LAST_TYPES`: ohne Gehen, Wandern, Yoga) und zeigt kurze Radwege noch.
- Tests: `ActivityListTest`.

### Deleting an activity

`DELETE /activities/{activity}` → `ActivityDeletionService`. A bare `$activity->delete()` is not enough:

- `training_sessions.activity_id` is `nullOnDelete`, so a session the import completed would stay on `completed` with the run's numbers but no evidence behind them. A session the import *created* (`was_unplanned`) is deleted with it; a **planned** session is restored from `planned_snapshot` and goes back to `planned`, review and rating cleared. Without a snapshot the numbers stay — inventing them would be worse.
- `race_analysis_text` pointing at it is cleared; `best_efforts` cascade away.
- **A tombstone is required.** The manual sync runs `Activity::updateOrCreate` over Strava's recent activities and would re-create the deleted one on the next run. `ignored_activities` holds (user_id, source, external_id) — `IgnoredActivity::bury()` writes one per ID the row carries, so neither Strava nor Garmin brings it back; both the sync and the webhook check it. The webhook alone would not have brought it back — it only handles `aspect_type = create` — but the sync would.

## Strava nur nach Freischaltung (seit 03.11.2026)

Strava hat keine freien Athletenplätze, und die Werbung holt Garmin-Läufer (Policy §5.3 verbietet Strava-Daten in KI ohnehin). Jans Entscheidung: **neue Athleten sehen Strava nicht**, ein Admin schaltet es pro Athlet frei (`users.strava_allowed`, Knopf „Strava freischalten“ unter `/admin/users/{id}`). `User::canUseStrava()` = freigeschaltet **oder** schon verbunden — wer verbunden ist, behält es; Ausblenden trennt nichts. Die Migration hat alle bestehenden Athleten freigeschaltet. Geteilt als `auth.strava`; Onboarding, Verbindungen, Konto und Mehr zeigen Strava nur damit, `strava.connect` leitet sonst zu den Verbindungen. Texte für alle anderen sind quellenneutral oder nennen Garmin.

## Strava Webhook

**Strava-IDs gehen als Text ans Frontend** (seit 17.11.2026). Ab dem 01.06.2027 vergibt Strava 64-Bit-IDs für Aktivitäten und Athleten. PHP (64 Bit) und die Spalten (`activities.strava_id` bigint, `strava_accounts.strava_id` Text, Webhook-Protokoll bigint) kommen damit klar; JavaScript rechnet nur bis 2^53 genau, und der Link „Auf Strava ansehen“ zeigte sonst auf eine fremde Aktivität. Wer eine Strava-ID an Inertia gibt, castet sie zu `string` (`StravaSixtyFourBitIdTest`).

`POST /strava/webhook` — **the import runs in the request.** Fetch the activity from the Strava API, store it, match it to the planned session, write best efforts, dispatch the review job, send the push.

It ran as a queued job for a while, and the reasoning was sound: the web process is single-threaded, and an import makes two outbound HTTP calls. But after that change activities stopped arriving, and a second attempt — a dedicated `imports` queue with its own worker — did not bring them back either. A core feature that does not work outweighs a request that takes a few seconds, so it went back to what worked. The job class and the second worker are gone.

What did **not** go back: the import and matching logic stays out of the controller, shared with the manual sync. Since 28.10.2026 the source-independent part (store/attach, session matching, review, push) lives in `ActivityImportService`; `StravaImportService` only translates Strava's fields.

What is new and deliberate: `Log::info('Strava-Webhook empfangen', …)` fires **before any filtering**, and a warning fires when the athlete is unknown or the activity is not retrievable. Diagnosing this cost two long sessions because nothing recorded whether Strava called at all.

The route carries **no throttle and no token check**. Both arrived with the rework, and both can reject a genuine Strava call; while the import is not reliably working, nothing stands in its way. `callbackTokenMatches()` is gone.

**Strava leads; Zone3 follows.** All three aspect types are handled, because an athlete who edits something over there does it on purpose.

- **`delete`** runs `ActivityDeletionService` — a planned session goes back to `planned` from its snapshot, an unplanned one disappears with it. Otherwise a run removed on Strava kept counting towards weekly volume, load and threshold pace. **Erst nach Rückfrage bei Strava** (seit 04.12.2026): der Webhook ist nicht signiert, also hätte jeder mit einer erratenen Athleten- und Aktivitäts-ID Läufe löschen können. `StravaService::activityIsGone()` fragt die Aktivität mit dem Token des Athleten ab; nur ein 404 löscht. Gibt es sie noch oder lässt sich Strava nicht fragen (Token weg, 5xx), bleibt sie (`delete_unconfirmed` im Webhook-Protokoll).
- **`update`** re-fetches the activity (the `updates` payload carries only what changed; the importer wants the whole record) and then splits on one question: **did the sport change?**
  - *Yes* → the match is no longer valid. `ActivityDeletionService::unlink()` undoes it and `matchActivityToSession()` runs again, so a "run" that turns out to be a ride releases the planned run session and lands as cross-training instead. A fresh review is dispatched, because the old one described something else.
  - *No* → the match stands and only the numbers follow. The title of an **unplanned** session tracks the activity name; a **planned** session keeps the coach's title ("Schwelle mit Kontrolle" must not become "Morning Run"), and `planned_snapshot` is never touched — it records what was *planned*, which a Strava edit does not change.

No push on an update: the athlete made the change themselves. Best efforts are re-synced for runs but without `flagPendingPr` — a correction is not a reason to celebrate.

An `update` for an activity that was never imported does nothing; importing it is `create`'s job.

**Strava does not sign its webhooks** — there is no signature to verify, unlike GitHub. The protection is that only `owner_id` and `object_id` are taken from the body, and the activity is then fetched from the API with the account's token, so a forged call cannot inject invented data.

### The safety net: `strava:sync` every fifteen minutes

The webhook used to be the **only** automatic path, which meant a core feature hung on something we do not control: Strava has to deliver, and when it stops, nobody notices. That is exactly what happened — six days without an import while the subscription was valid, the endpoint answered 200 in 0.35 s, and the athlete kept running.

`Schedule::command('strava:sync')->everyFifteenMinutes()` fetches for every connected account. The webhook stays the fast path (seconds); this turns "sometimes broken" into "sometimes a quarter of an hour late". It ran every five minutes while the webhook was down, when it was the only path; with delivery working again it is pure insurance and may run rarely. Do not go below five minutes: one list call per account per run is 1152 a day for four athletes, against Strava's daily ceiling of 2000.

It only touches what is genuinely new: an activity the webhook already imported is skipped entirely — no second match, no second review, no second push. Accounts without a refresh token are skipped with a log line, and one failing account cannot stop the others. Cost is one list call plus one detail call per new activity; with four athletes that is 4 per 15 minutes against Strava's limit of 200, and 384 a day.

### Cloudflare sits in front of zone3.run — and it broke the webhook

**The outage that cost several sessions had nothing to do with this code.** Cloudflare's **Bot Fight Mode** was blocking Strava's servers. The endpoint answered every request from a normal network (200 in 0.35 s, correct challenge echo), so from the inside everything looked healthy — and the app cannot see that a request never arrived.

What finally proved it: re-registering the subscription failed with Strava's own verdict.

```
{"field":"callback url","code":"GET to callback URL does not return 200"}
```

The identical GET from a laptop returned `{"hub.challenge":"…"}` and 200. Same URL, same parameters, different source IP.

If webhook deliveries ever stop again, check the edge before the code:

- `curl -sD- https://zone3.run/strava/webhook` — a `Server: cloudflare` / `CF-RAY` header means the edge can reject before Laravel ever runs
- Bot Fight Mode ignores WAF skip rules; it has to be **off** (Security → Bots). **Stand 25.10.2026: aus** (Jan hat es abgeschaltet). Wer es wieder einschaltet, legt Strava-, Telegram- und Kalender-Abrufe lahm, ohne dass innen etwas auffällt.
- A WAF custom rule with action **Skip** on `URI Path equals /strava/webhook` covers the managed rules, Browser Integrity Check and Security Level

**Never delete the subscription before confirming a new one can be created** — Strava allows exactly one, and a failed re-create leaves none at all. Test with a create against the same callback URL first, or accept that the scheduled sync is the only path until it works.

**Checking the subscription** (read-only, answers "is Strava even calling us?"):

```bash
curl -sG https://www.strava.com/api/v3/push_subscriptions \
  -d client_id=… -d client_secret=…
```

And `strava_webhook_events` answers it from the other side: every call from Strava is recorded **before any filtering**, with its outcome, and shown on `/admin/system`. It lives in the database on purpose — production logs to the container stream, not to a file, so `/admin/system/logs` finds nothing there.

An empty array means no subscription exists and no event will ever arrive — re-register with `php artisan strava:subscribe-webhook`.

## Kraft-Katalog aus RepDB (seit 05.11.2026, neu seit 01.12.2026)

Bis dahin schrieb das Modell die Übungen einer Krafteinheit frei — Namen ohne Bild und ohne Ausführung. Jetzt gibt es einen festen Katalog (`strength_exercises`), gepflegt **nur vom Admin** unter `/admin/strength-exercises` (Entscheidungen von Jan, 05.11.2026: kein eigener Upload, KI legt Sätze und Wiederholungen ohne Klammer fest).

- **Das Modell wählt Schlüssel**, nicht Namen: der Plan-Prompt listet je Gruppe `key (Name)`, passend zu Equipment und Erfahrung (`StrengthCatalog::promptList()`), die Antwort ist `{key, sets, reps, load, note}`. `TrainingPlanValidator::buildStrength()` wirft Übungen außerhalb des Katalogs oder ohne passendes Equipment weg (steht in den Korrekturen); bleibt nichts — auch beim Notnagel —, gilt `defaultProgram()`: je Gruppe eine Übung, nach Datum rotiert. Körpergewicht geht immer, `gym` bringt Hanteln, Kettlebell und Band mit.
- **Coach-Chat:** die Werkzeuge nehmen `exercises` mit Schlüssel; dort gilt der ganze aktive Katalog (wer ausdrücklich Swings verlangt, bekommt sie). Ohne Angabe bleiben vorhandene Übungen, sonst das Grundprogramm. Ein angenommener Vorschlag bringt die Übungen des Coaches mit (`after.exercises`).
- **Gespeichert** wird an der Einheit `{key, name, sets, reps, load, note}`; Bild, Ausführung und Quelle setzt `StrengthCatalog::present()` erst beim Anzeigen dazu — eine Änderung im Admin kommt auch an alten Einheiten an. Alte Einheiten ohne Schlüssel werden über den Namen gefunden oder bleiben, wie sie sind.
- **Gelöscht wird nie**, nur ausgeschaltet: alte Einheiten verweisen über den Schlüssel. Der Schlüssel ändert sich nie.
- **RepDB statt wger und YouTube** (01.12.2026, Jan: „deutlich professioneller", Mockup „Kraft neu" abgenommen). Alle **708 Übungen** aus RepDB (kostenlose Stufe), davon rund **100 für Läufer aktiv** (Liste in `database/data/strength/repdb-map.php`), deutscher Text mit Schritten und Tipps, Zeichnungen in **einem** Stil (Start- und Endpose, Halteübungen ein Bild). Daten in `database/data/strength/repdb.json`, Übersetzung in `App\Services\Strength\RepDb` (Gruppe, Equipment, Vorgaben, Muskeln), eingelesen von **einer** Migration (`2026_12_01_090000`); danach gilt die Datenbank. Die 43 zuordenbaren alten Übungen behielten Schlüssel, Namen, Vorgaben, Muskeln und Garmin-Zuordnung; sechs ohne Gegenstück sind ausgeschaltet (`tibialis_raise`, `band_face_pull`, `single_leg_landing`, `skater_jump`, `ankle_rocks`, `hip_circles`). Im Admin gibt es kein Anlegen mehr, nur Bearbeiten und An/Aus.
- **Bilder liegen als WebP unter `public/images/exercises/<repdb-id>-<start|peak|main>.webp`** (1.231 Dateien, ~22 MB), Grund `#D8F1FD` — `ExerciseImage.vue` blendet Start- und Endpose ineinander. Im Betrieb fragt Zone3 RepDB nie. wger-Bilder (`strength_exercise_images`) und YouTube-Videos sind weg, ebenso der Absatz dazu in /privacy.
- **Lizenz (RepDB Free Tier):** sichtbarer Link „Exercise data by RepDB (repdb.co)" — steht auf Mehr, im Fuß der Startseite und im Admin (`resources/js/credits.js`, PHP `RepDb::CREDIT`). Keine Weitergabe als Datensatz oder API, **die Bilder nie als Vorlage für Bild-KI**. Wer die Quellenzeile entfernt, verletzt die Lizenz.
- **Leichter · Schwerer:** an einer offenen Krafteinheit ab heute (`StrengthCatalog::canSwap()`) bekommt jede Übung bis zu zwei Alternativen (`alternatives()`: zuerst dieselbe RepDB-Variationsfamilie, sonst dieselbe Gruppe mit gleichem Hauptmuskel; eine Stufe leichter/schwerer, nur aktiv, nur mit dem Equipment des Athleten). `POST training-sessions/{id}/exercises/swap` tauscht und pinnt; Sätze/Wiederholungen bleiben, außer Halten ↔ Wiederholen oder einseitig ↔ beidseitig (dann die Vorgabe der neuen Übung).
- **Geführtes Training** (`Components/Strength/GuidedWorkout.vue`, Knopf „Training starten" in den Details): Übung für Übung, Wiederholungen mit ±, Halteübungen mit Ring, Pause mit Ring (Kraft 60 s, Rumpf 30 s, Mobilität 15 s, „+15 s", „Überspringen"). Zeit aus Zeitstempeln, Bildschirm bleibt an (Wake Lock). **Töne** (`useWorkoutSounds.js`, keine Dateien): Pause beginnt, die letzten drei Sekunden, weiter, fertig; ein/aus je Gerät (localStorage). **In der iOS-App spielt sie das Plugin `WorkoutSounds`** (`WorkoutSoundsPlugin.swift`, Sinus über AVAudioEngine, Session `.playback` + `.duckOthers`, danach freigegeben mit `.notifyOthersOnDeactivation`): hörbar trotz Stummschalter, Musik wird nur kurz leiser — Web Audio im WKWebView blieb am iPhone stumm und stoppte die Musik (Jan, 01.12.2026). Im Browser und in älteren Builds Web Audio mit `audioSession = ambient` (Musik läuft weiter, Stummschalter schaltet stumm), freigeschaltet synchron im Tipp auf „Training starten“ (`unlockWorkoutSounds()`). Die Töne stehen einmal in `SOUNDS`. Am iPhone bestätigt (Jan, 01.12.2026, TestFlight 1.0.2): Töne, Musik nur leiser, ± im Satz. „Als erledigt speichern" → `POST training-sessions/{id}/strength-log`: `training_sessions.strength_log` (`minutes`, je Übung die Sätze mit `reps`/`seconds`), Einheit erledigt.
- **Die Uhr hängt sich an** (Jan: „Erledigt, Uhr hängt sich an"): eine Kraft-Aktivität (`WeightTraining`/`Workout`) vom selben Tag landet an einer per Protokoll erledigten Krafteinheit ohne Aktivität (`ActivityImportService::guidedStrengthOn()`), Dauer und Puls kommen von der Uhr, das Protokoll bleibt. Tests: `StrengthGuidedTrainingTest`.
- **Kraft auf der Garmin-Uhr** (seit 05.11.2026, Jan: „Können auch als Workout auf die Uhr"). Kraft, Rumpf und Mobilität **mit Übungen** gehen über denselben Abgleich wie die Läufe (`GarminWorkoutBuilder::supports()` statt `AppleWorkoutWriter::supports()` in Sync und Senden-Knopf), gebaut von `GarminStrengthBuilder`: `sport = STRENGTH_TRAINING`, je Übung ein `WorkoutRepeatStep` über die Sätze mit Übung + Pause (Kraft 60 s, Rumpf 30 s, Mobilität 15 s). „10" → `REPS`, „45 s" → `TIME`, „8–10" die obere Zahl, „je Bein/Seite/Arm" verdoppelt (der Satz endet nach beiden Seiten), sonst `OPEN`. Gewicht nur bei „NN kg". **Garmins Übung** steht am Katalog (`garmin_category`/`garmin_name`, im Admin als Auswahl) und wird beim Senden gelesen; erlaubt ist nur, was in `database/data/strength/garmin-exercises.json` steht (aus `@garmin/fitsdk`, Kategorien der klassischen Kraftliste) — ein Tippfehler könnte Garmin das ganze Workout ablehnen lassen. Kategorie und Name gehen nur zusammen raus. **Ungeprüft gegen einen echten Aufruf:** die Feldnamen `exerciseCategory`, `exerciseName`, `weightValue`, `weightDisplayUnit` und `durationType = REPS` stammen aus dem FIT-Profil und der Spezifikation, nicht aus einer Antwort von Garmin. Lehnt Garmin ein Workout mit 400/422 ab, überspringt der Abgleich nur dieses (Log „Garmin-Kalender: Workout abgelehnt" mit Garmins Antwort) — vorher brach der ganze Lauf ab, und eine abgelehnte Einheit hätte bei jedem Lauf alle späteren blockiert.

## Kraftsätze von der Uhr (seit 06.11.2026)

Gewünscht von Jan: die Übungen eines Krafttrainings so sehen wie Strava („Kettlebell Swing · 3 Sätze") und mit der geplanten Krafteinheit vergleichen. Konzept im Dokument „Kraftübungen aus Uhr-Dateien". Strava liefert die Sätze über seine API nicht und wird dafür nicht bedient; Augenmerk liegt auf Garmin und COROS (Jan).

- **Die Sätze stehen nur in der FIT-Datei** (Nachricht `set`, 225: Kategorie, Übung, Wiederholungen, Gewicht, Dauer, aktiv/Pause). Die JSON-Zusammenfassung der Activity API kennt keine Übungen. `FitDecoder` liest `set` mit; Feld 254 ist dort der Zeitstempel, nicht 253.
- **Garmin:** Push „Activity Files" an `/garmin/webhook/activities` trägt nur einen `callbackURL` (24 h gültig) → `ImportGarminActivityFileJob`, nur für `WeightTraining`/`Workout`, Aktivität über die Garmin-ID (sonst bis zu sechs Versuche im 5-Minuten-Abstand). **Geladen wird nur unter `services.garmin.api_url`** — Garmin signiert nicht, ein gefälschter Push bekäme sonst den Token. Im Protokoll steht der Link ohne Token. Den Push muss man im Garmin-Endpunkt-Tool einschalten; sein Aufbau stammt aus der Spezifikation, nicht aus einem echten Aufruf.
- **COROS:** dieselbe FIT-Datei, die der Import ohnehin lädt — COROS schreibt `set`-Nachrichten (geprüft am 07.11.2026 mit einer PACE 3). Wählt der Athlet auf der Uhr keine Übung, steht in jedem Satz nur die Kategorie `SQUAT` ohne Übung; `queryActivityLapData` nennt dasselbe „Legs/Hips“ und liefert sonst nichts, was die Datei nicht hat (darum kein MCP-Abruf dafür). **Eine Kategorie ohne Übung ist keine Übung:** `name` bleibt null, die Seite zeigt „Übung nicht gewählt“, der Vergleich zählt die Sätze als nicht zugeordnet, die Kategorie färbt nur die Muskeln. Kraft auf die COROS-Uhr schicken verbietet MCP.
- **Bei Kraft keine „Runden“** auf der Aktivitätsseite — die Runden sind dort die Sätze, ohne Strecke und Pace.
- **Gespeichert** in `activities.strength_sets`, je aktivem Satz anbieterneutral: `source`, `alias` + `key` (Kennung für die Zuordnung), `name` (was die Uhr zeigt), `group`, `reps`, `weight_kg`, `duration_s`, `start`. Die FIT-Datei nummeriert nach dem FIT-Profil = Garmins Liste (`database/data/strength/garmin-exercise-ids.json`, aus `@garmin/fitsdk`), auch wenn COROS sie schreibt — deshalb `alias = garmin`.
- **Zuordnung zum Katalog nur über `strength_exercise_aliases`** (Übung · Anbieter · Kennung, eindeutig je Anbieter und Kennung), nie über Ähnlichkeit. Garmins `garmin_category`/`garmin_name` sind dort eingezogen (`HIP_RAISE/KETTLEBELL_SWING`) und als Accessor am Modell geblieben; das Admin-Formular schreibt über `setAlias()`. Ein weiterer Anbieter braucht nur Zeilen (Jan: „standardisieren, falls eine weitere API dazukommt").
- **Anzeige** baut `StrengthSets::present()` beim Aufruf (eine Katalogänderung erreicht alte Einheiten): aufeinanderfolgende Sätze derselben Übung = eine Zeile; ohne Katalogtreffer der Name der Uhr auf Englisch (Jan: „Kettlebell Swing übersetzt man nicht"), ohne Übung „Unbekannt".
- **Vergleich grob** (Jan), nur gegen die verknüpfte Kraft-/Rumpf-/Mobilitätseinheit: je geplanter Übung geschafft/teilweise/fehlt nach Sätzen, Zusätzliches darunter, unbekannte Sätze werden keiner Übung zugeschlagen. Nicht im Coach-Review.
- **Muskeln** je Katalog-Übung in `strength_exercises.muscles` (Startwerte `Muscles::CATALOG`, im Admin per Tippen: Haupt → Neben → aus), außerhalb des Katalogs grob nach Garmin-Gruppe (`Muscles::CATEGORY`). **Körpergrafik** `Components/Strength/MuscleMap.vue`: eigene Zeichnung (keine fremde Lizenz), Vorder- und Rückansicht, je Hälfte gezeichnet und gespiegelt; Hauptmuskel zählt einen Satz voll, Nebenmuskel halb, die stärkste Fläche ist voll Akzent. Unten rechts das Zone3-Zeichen als Wasserzeichen (Jan). Eine neue Fläche braucht Pfad **und** Eintrag in `Muscles::LABELS`.

## Rad / Zwift

Zwift-Fahrten kommen über Strava als `VirtualRide`. Zwift nimmt Einheiten nur auf zwei Wegen an: über die Training API (vergibt Zwift nur an ausgewählte Partner) oder als **.zwo-Datei**, die einmal auf PC oder Mac in `Dokumente/Zwift/Workouts/<ID>/` liegt und dann auf allen Geräten da ist. Zone3 geht den zweiten Weg.

- **Radeinheiten sind fest, nicht vom Modell** (`App\Services\Bike\BikeWorkouts`): locker 60–75 % FTP, VO2max 4–6×4 min bei 110–120 %, Schwelle 2–4×10 min bei 95–100 %. Die Schritte haben die Form der Laufschritte plus `power_low`/`power_high` (Anteil der FTP) und `watts`. Ein Modell würde hier nur Zahlen erfinden, die schon feststehen.
- **`GET /training-sessions/{session}/zwift.zwo`** (`ZwoWriter`) — nur für Einheiten, deren Schritte in % FTP stehen. Arbeit + Pause mit gleicher Wiederholung wird ein `IntervalsT`. Die Leistung steht als Anteil der FTP in der Datei; Zwift rechnet mit der FTP, die dort hinterlegt ist.
- **FTP-Hinweis** (`FtpCheck`): Zone3 schätzt keine FTP, aber eine Fahrt kann belegen, dass die eingetragene zu niedrig ist. Gemessen an der Normalized Power (`activities.weighted_average_watts`, sonst Durchschnitt), ab 20 min mit 95 %, ab 60 min mit 100 %, 3 % Luft. Geschätzte Watt (`device_watts = false`) zählen nicht; ältere Fahrten ohne Herkunft nur auf Zwift. Hinweis auf der Aktivitätsseite, Vorschlag mit „Übernehmen" im Profil (stärkste Fahrt der letzten 6 Wochen).
**Rad im Plan** (`App\Services\Bike\BikeSchedule`, läuft am Ende von `WeeklyPatternService::build()`, nach Umfangsbudget und 80/20). Jans fünf Regeln vom 25.10.2026:

0. **Seit 30.10.2026 kommt das Rad in Belastungswochen zusätzlich** (Jan, nach seinem Coach-Plan bei Mats): lockere Fahrten (45–90 min, `extra` am Slot) in der Restzeit neben einem lockeren oder langen Lauf, Wunschtage zuerst, Tage ohne Kraft vor Tagen mit Kraft, bis `bike_max_per_week`. Kein Lauf fällt weg; Validator und Prompt lassen den Lauf an dem Tag stehen. Regeln 1 und 2 gelten **nur in der Entlastungswoche**, und dort für genau einen Lauf; der Rest des Maximums kommt auch dort zusätzlich. In der Rennwoche kein Rad.
1. Rad ersetzt einen **lockeren Lauf** — Wunschtage zuerst, sonst nach Datum. Der lange Lauf nie. Dauer = Lauf × `BikeWorkouts::EASY_DURATION_FACTOR` (**1,25**, Entscheidung von Jan), gedeckelt durch das Tagesfenster.
2. **Höchstens ein Radintervall** pro Woche, statt der VO2-Intervalle (`interval`), nie statt Tempo/Schwelle. Bleibt hart (Abstand, Ruhetag danach); die Wiederholungen deckelt der `hard_min`, den 80/20 dem Lauf gelassen hat. Es zählt ins Wochenmaximum.
3. **Norwegisch:** Doppel-Schwelle und Sub-Schwelle bleiben Laufen. Die kurze schnelle Einheit wird auf dem Rad 1-Minuten-Stöße (`BikeWorkouts::FAST`), sofern ihr 5-%-Anteil fünf davon trägt.
4. **Taper und Rennwoche:** keine Radintervalle, lockeres Rad ja.
5. Die Kilometer des Radtags **fallen aus dem Laufumfang** und werden nicht auf andere Läufe verteilt — deshalb läuft der Tausch nach dem Budget.

Nie aufs Rad: Rennen, feste Termine, Wiedereinstiegs-Läufe. Saison `winter` = November bis März, je Tag geprüft.

**Das Modell schreibt keine Radeinheit.** Der Slot trägt die fertige Einheit (`workout`); der Prompt sagt „keinen Eintrag zurückgeben", `TrainingPlanValidator::clearBikeDays()` wirft weg, was das Modell trotzdem an dem Tag liefert (außer Kraft/Mobility), und `insertBikeSessions()` setzt die Radeinheit ein — `_locked`, damit das Tagesbudget sie nicht kürzt, denn die Schritte passen nur zu genau dieser Dauer. Beide Plan-Jobs speichern `sport_type` und `steps` mit. Gespeichert wird `type = cross_training`, `sport_type = VirtualRide`.

**Zwift-Fahrten bei Garmin als Quelle** (seit 08.11.2026): Garmin pusht nur, was eine Garmin-Uhr aufgezeichnet hat oder was von Hand angelegt wurde — eine Fahrt, die Zwift selbst in Garmin Connect hochlädt, kommt nie an (geprüft am 08.11.: nur `dailies`/`stressDetails`). Darum übernimmt Strava bei Quelle Garmin **genau die Zwift-Uploads** (`StravaImportService::accepts()`, erkannt an `external_id`/Gerät „Zwift", nie bei `garmin_push_…`), in Webhook, `strava:sync` und manuellem Abgleich (Jans Entscheidung: nur Zwift, alles andere kommt über Garmin). Der Abgleich fragt Details nur bei virtuellen Listeneinträgen ab und merkt sich ein Nein 7 Tage. Ohne Strava: **FIT-Upload** unter Aktivitäten (`POST /activities/upload`, `FitUploadService`, Quelle `file`, Kennung = Startzeit in `activities.file_start`, Sportart aus `FitSport`); dieselbe Übersetzung wie COROS (`FitActivityAttributes`), Dubletten über den gemeinsamen Abgleich.

**Strava:** eine `VirtualRide`- oder `Ride`-Aktivität erfüllt die geplante Radeinheit des Tages (`TrainingSession::BIKE_SPORTS`, mit Schnappschuss). Ein Lauf erfüllt sie nicht — er wird ungeplant, und die Radeinheit bleibt offen. Dieselbe Ausnahme gilt beim nachträglichen Abgleich in beiden Plan-Jobs.

**Coach-Werkzeug `switch_to_bike`** (Web und Telegram): „heute lieber Zwift" — lockerer Lauf → lockeres Rad (× 1,25), Intervalle → VO2max auf dem Rad; langer Lauf, Schwelle und Rennen bleiben Laufen. **Über den Chat gilt kein Tagesfenster** (Entscheidung von Jan): wer es dort bestellt, hat die Zeit. Die Einheit wird gepinnt. `modify_training_session` zurück auf einen Lauf setzt `sport_type` wieder auf NULL.

Oberfläche: `zwo_url` an jeder Einheit mit Schritten in % FTP (`TrainingSession::hasBikeSteps()`), Knopf „Für Zwift herunterladen" auf dem Dashboard und in der Einheit auf der Planseite statt „Zu Garmin senden". `AppButton` hat dafür `external` (ein echtes `<a>`, kein Inertia-Link — ein Download über XHR kommt nie an).

### intervals.icu als Brücke zu Zwift (seit 15.11.2026)

Zwift vergibt seine Training API nicht mehr (Antwort vom 13.11.2026, frühestens Frühjahr 2027); intervals.icu hat sie und hat Zone3 am 15.11.2026 als OAuth-App freigegeben. Jans Entscheidungen: **nur für Indoor-Rad** (Zwift, seit 15.11. auch ROUVY und MyWhoosh, die intervals.icu genauso bedient), keine Wellness, ein intervals-Konto je Athlet. **Eingeblendet nur mit `INTERVALS_CLIENT_ID` und `INTERVALS_CLIENT_SECRET`.**

- **OAuth mit PKCE ohne Refresh-Token** (`IntervalsClient`, Scopes `CALENDAR:WRITE,ACTIVITY:READ`): der Token gilt, bis der Athlet ihn widerruft; 401/403 heißt widerrufen. Rückweg `/intervals/callback` ohne Anmeldung über den `state` im Cache wie bei Garmin, steht in der apple-app-site-association. Ohne Einwilligung keine Verbindung (`intervals_connections.ai_consent_at`).
- **Hin:** `IntervalsWorkoutSync` legt jede geplante Einheit mit Schritten in % FTP (`hasBikeSteps()`) der nächsten 7 Tage als Event in den intervals-Kalender (`events/bulk?upsert=true`, `external_id = zone3-session-<id>`, `type = VirtualRide`, `indoor = true`, die `.zwo` aus `ZwoWriter` als `file_contents`). intervals.icu reicht sie an Zwift weiter, wenn der Athlet dort Zwift verbunden hat. Verglichen wird lokal über `intervals_scheduled_workouts.payload_hash`; was aus dem Plan fällt, wird per `bulk-delete` entfernt (vergangene und erledigte bleiben). Auslöser: `TrainingSessionObserver` → `SyncIntervalsWorkoutsJob` (60 s, eindeutig je Athlet) und `intervals:sync` stündlich (:45).
- **Zurück:** Webhook `/intervals/webhook` (`ACTIVITY_UPLOADED|UPDATED|DELETED`, `APP_SCOPE_CHANGED`), das Geheimnis (`INTERVALS_WEBHOOK_SECRET`) steht im Body (`secret`) oder im Authorization-Header — beides wird angenommen. Jeder Aufruf in `intervals_webhook_events` (30 Tage). Netz: `intervals:sync --activities` alle zwei Stunden (:50). **Nur Indoor-Fahrten** (`IntervalsActivityImporter::isZwift()`: `VirtualRide` oder „zwift/rouvy/whoosh“ in Quelle/Gerät/Name, nie was von Strava kam), unabhängig von der gewählten Aktivitätsquelle (Jan) — intervals.icu ist keine wählbare Quelle. Kennung = Startzeit (`activities.intervals_start`), ID daneben (`intervals_activity_id`); Zahlen aus der Originaldatei (FIT), sonst aus der Zusammenfassung. Dieselbe Fahrt von Garmin/Strava hängt `store()` an. Sie erfüllt die Radeinheit wie jede `VirtualRide`.
- Mit Verbindung (`auth.zwiftSync`) steht auf Heute „Kommt in Zwift“ statt des Downloads, in den Details der Hinweis; die `.zwo` bleibt als Zweitweg.
- **Trennen** (`IntervalsDisconnector`, auch beim Konto löschen) nimmt die bevorstehenden Events aus dem Kalender und widerruft (`DELETE /disconnect-app`); übernommene Fahrten bleiben wie bei Garmin.
- 100 Aufrufe pro Athlet und Tag. intervals.icu steht hinter Cloudflare, darum ein eigener User-Agent.
- **Ungeprüft gegen einen echten Aufruf:** das Feld `indoor`, wo das Webhook-Geheimnis ankommt, `athlete.id` in der Token-Antwort und woran eine Zwift-Fahrt im JSON erkennbar ist. Kommt nichts an: `intervals_webhook_events`, dann `/admin/system/logs` nach „intervals“. Tests: `IntervalsIntegrationTest`.

### ROUVY direkt (seit 18.11.2026)

ROUVY hat Zone3 am 18.11.2026 die Public API zugesagt (api@rouvy.com, OpenAPI 1.5.0 in `rouvy-antrag/` der Projektdateien): KI auf ROUVY-Fahrten **nur mit ausdrücklicher Einwilligung**, eine API-Policy folgt, keine Kosten, 30 bzw. 60 Aufrufe/min für die ganze App. Jan: intervals.icu ist für ROUVY nur ein Behelf, also direkt. **Eingeblendet nur mit `ROUVY_CLIENT_ID` und `ROUVY_CLIENT_SECRET`** (Startseite und FAQ ebenso; ohne bleibt dort „ROUVY über intervals.icu“). ROUVY verlangt dafür eine AGB-Seite: `/nutzungsbedingungen` (`Terms.vue`).

- **OAuth2 ohne PKCE** (`RouvyClient`, Scopes `profile:read activities:read workouts:write`). Rückweg `/rouvy/callback` ohne Anmeldung über den `state` im Cache, Ausgang heißt dort `response=success|error` (+ `reason`). Access-Token 1 h, der Refresh-Token **kann** rotieren → `Cache::lock('rouvy-refresh:<user>')` wie bei WHOOP. `GET /me` liefert nur die `userId` (= `ownerId` im Webhook), mehr wird nicht gespeichert. Ohne Einwilligung keine Verbindung (`rouvy_connections.ai_consent_at`).
- **Hin:** `RouvyWorkoutSync` schickt jede Einheit mit Schritten in % FTP der nächsten 7 Tage als .zwo (`ZwoWriter`) an `POST /workouts/push` mit `plannedAt` (nur der Tag zählt, Zone3 schickt 12:00 UTC). **ROUVY kennt kein Ändern:** geänderter `payload_hash` → `DELETE /workouts/{id}` und neu senden; die `workoutId` steht in `rouvy_scheduled_workouts`. 409 `incomplete_user_profile` = im ROUVY-Profil fehlt der Benutzername, das steht dann an der Verbindung. Auslöser `TrainingSessionObserver` → `SyncRouvyWorkoutsJob`, Netz `rouvy:sync` stündlich (:55).
- **Zurück:** Webhook `/rouvy/webhook` nach Standard Webhooks, **Ed25519 (`v1a`)** über `{webhook-id}.{webhook-timestamp}.{Body}`, Schlüssel von `GET /webhooks/public-keys` (`whpk_` + SPKI, eine Stunde gemerkt, bei Fehlschlag neu geholt), höchstens 5 min alt (`RouvyWebhookSignature`). **Der Schlüssel gilt für alle ROUVY-Apps** — darum zählt nur `clientId` = unsere. Wiederholungen tragen dieselbe `webhook-id` und werden einmal verarbeitet. `activity` → `ImportRouvyActivityJob` (die Nutzlast ist die ganze Fahrt), `disconnect` (im Riders Portal getrennt) → `RouvyDisconnector` mit `remote`. Jeder Aufruf in `rouvy_webhook_events` (30 Tage). Netz `rouvy:sync --activities` alle zwei Stunden, nach dem Verbinden einmal 42 Tage.
- **Fahrten** (`RouvyActivityImporter`, `Activity::SOURCE_ROUVY`): immer `VirtualRide`, unabhängig von der gewählten Aktivitätsquelle (wie intervals.icu, ROUVY ist keine wählbare Quelle). Kennung = Startzeit (`activities.rouvy_start`), ROUVYs ID daneben (`rouvy_activity_id`). Zahlen aus `GET /activities/{id}/fit`, sonst aus der Zusammenfassung (`aggregates`). Lädt ROUVY dieselbe Fahrt zu Garmin/Strava, hängt `store()` sie an. ROUVY meldet kein Löschen.
- **Trennen** (`RouvyDisconnector`, auch beim Konto löschen): bevorstehende Workouts löschen, Refresh-Token widerrufen (`/oauth/revoke`), Zugang löschen; übernommene Fahrten bleiben.
- **5xx von ROUVY** (26.11.2026 zweimal `internal_error` auf `GET /activities`): lesende Aufrufe wiederholt `RouvyClient::retryServerErrors()` zweimal (2 s, 5 s), schreibende nie. Scheitert das Netz trotzdem, ist es erst ab `RouvyActivityImporter::SERVER_ERRORS_BEFORE_REPORT` (3) Läufen in Folge ein Fehler (Sofort-Push, `last_error`), vorher eine Warnung im Log.
- **Workouts und Verbinden am 23.11.2026 mit Jans Konto geprüft.** Fahrten zurück noch ungeprüft. Kommt nichts an: zuerst `rouvy_webhook_events`, dann `/admin/system/logs` nach „ROUVY“. Tests: `RouvyIntegrationTest`.

## Apple Watch

Gewünscht am 25.10.2026: Einheiten als strukturiertes Training auf die Watch. Strukturierte Trainings nimmt die Watch nur über WorkoutKit an, eine eigene iOS-App (Mac, Xcode, 99 €/Jahr) braucht es trotzdem nicht: die Fitness-App importiert die `.workout`-Datei, die sie beim Teilen selbst erzeugt. Antippen auf dem iPhone → „Hinzufügen" → das Training steht in der Training-App.

- **`GET /training-sessions/{session}/apple.workout`** (`AppleWorkoutWriter`), Knopf „Auf die Apple Watch" auf dem Dashboard und in der Einheit auf der Planseite (`watch_url`). Nur Läufe, keine Rennen, keine Radeinheiten. **Wer den Plan automatisch auf die Garmin-Uhr legen lässt, sieht den Knopf nicht** (`AppleWorkoutWriter::offered()`, `User::offersAppleWatch()`, Entscheidungen von Jan 25.10. und 09.11.) — dort geht die Einheit an die Garmin-Uhr; die Route selbst bleibt offen.
- **Das Format ist von Apple nicht dokumentiert** — Protobuf, nachgebaut nach github.com/matjic/ios-workout-generator und an Jans iPhone geprüft. Der Autor lag bei Strecken falsch (Typ 2 in Metern); richtig ist Typ 3, Messwert in Feld 4, Einheit 1 = Meter — abgelesen aus einem echten Export. Für den Pace-Bereich gab es keine Vorlage; von drei Varianten importierte genau eine. `AppleWorkoutTest` hält die zwei importierten Dateien byte-genau fest. **Wer am Writer etwas ändert, prüft am Gerät**, nicht nur im Test; ein iOS-Update kann das Format jederzeit brechen.
- Eine Strecke bleibt eine Strecke (`distance_m` → Meter), sonst Zeit. Pace-Alarm nur auf Belastungsabschnitten; eine einzelne Zielpace wird ±5 % Geschwindigkeit (`PACE_TOLERANCE`), dieselbe Breite wie bei Garmin.
- Ohne gespeicherte Schritte wird die Einheit ein Abschnitt aus Strecke/Dauer/Pace — **kein Modellaufruf beim Herunterladen**, das wäre ein GET, der Geld kostet.
- Offen: ob die Watch beim Laufen wirklich warnt, zeigt nur ein Lauf; die Vorschau beweist nur, dass die Datei gelesen wird.

## Native iOS-App (Capacitor, im Aufbau seit 07.11.2026)

Entscheidungen von Jan (27.10.): **Capacitor-Hülle statt Neubau**, zuerst nur iOS über **TestFlight** (Beta bleibt kostenlos), mit Apple Health; Android später. **Kein Mac** — Xcode läuft ausschliesslich auf GitHub Actions (`.github/workflows/ios.yml`).

- `capacitor.config.json` → `server.url = https://zone3.run`, Start auf `appStartPath = dashboard`. **`server.url` muss die blanke Domain sein:** Capacitor hält nur Adressen in der App, die mit `server.url` *beginnen* — mit `/dashboard` darin öffnete schon die Weiterleitung auf `/login` Safari (08.11.2026, erster TestFlight-Build). Die App lädt die Live-Seite, Session-Login und alle Vue-Seiten bleiben unverändert, es gibt **keine API**. Eine Änderung an Laravel oder Vue braucht keinen neuen App-Build; nur `ios/`, Capacitor-Pakete und native Plugins.
- `mobile/www/` ist nur die Ausweichseite ohne Netz — Capacitor verlangt ein `webDir`. **`mobile/www/dashboard/` muss existieren:** Capacitor prüft beim Start, ob `appStartPath` *lokal* im `webDir` liegt, auch wenn es die Seite von `server.url` lädt, und beendet die App sonst mit `exit(1)` (`CAPBridgeViewController::loadWebView()`). Build 6 ging so auf und sofort wieder zu. Wer `appStartPath` ändert, legt den Ordner mit.
- **In der App erkennen:** `Composables/useNativeApp.js` — `isNativeApp()` liest `window.Capacitor` (Capacitor spritzt die Brücke auch in die Live-Seite), `nativePlugin(name)` gibt ein Plugin nur zurück, wenn der installierte Build es hat. Die Seite ist oft neuer als die App; ein alter Build bekommt null statt eines Fehlers. In der App entfällt der Banner „Zum Home-Bildschirm“.
- **Push in der App läuft über APNs** (seit 08.11.2026), nicht über Web-Push — WKWebView kennt keinen. `@capacitor/push-notifications`, das Gerätetoken geht an `POST /push/native` und steht in `push_subscriptions` mit `kind = apns` (Token in `endpoint`, keine Schlüssel). Dieselbe Tabelle, damit jede Stelle, die nach `pushSubscriptions` fragt, die App mitzählt; `WebPushService::sendToUser()` schickt `apns`-Zeilen über `App\Services\Push\ApnsClient` (HTTP/2, ES256-Token aus dem .p8, `APNS_KEY_ID`/`APNS_TEAM_ID`/`APNS_KEY`). TestFlight hängt am **Produktions**-Gateway. Ein abgelaufenes Token (410/`Unregistered`) wird gelöscht. In der App fragt `Components/Native/NativePushPrompt.vue` einmal mit Grund, bevor der iOS-Dialog kommt (den zeigt iOS nur ein einziges Mal); ein Tipp auf die Mitteilung öffnet `url` aus der Nutzlast. Der iOS-Workflow prüft nach dem Export, dass `aps-environment` mitsigniert ist — das Archiv ist unsigniert.
- **Mit Apple anmelden** (seit 09.11.2026): eigenes Plugin `AppleSignInPlugin.swift` im App-Target, Berechtigung `com.apple.developer.applesignin` (prüft der Workflow). Am App-Identifier muss „Sign In with Apple“ angehakt sein. Siehe „Anmelden ohne Passwort und Warteliste“.
- Bundle-ID `run.zone3.app`. Sie ist fest, sobald sie in App Store Connect registriert ist.
- **App Store** (seit 12.11.2026, Checkliste im Dokument „App Store: Checkliste für Zone3 (iOS)“): **nur iPhone** (`TARGETED_DEVICE_FAMILY = 1`; ein iPad lässt sich später dazunehmen, nach dem Start nicht mehr wegnehmen). `ios/App/App/PrivacyInfo.xcprivacy` ist das Datenschutz-Manifest: UserDefaults (WatchWorkoutsPlugin, CA92.1) und die erhobenen Datenarten — es muss zu „App-Datenschutz“ in App Store Connect passen; wer eine neue Datenart erhebt oder eine Required-Reason-API benutzt, zieht beides nach. **Konto löschen geht ohne Passwort** für Konten aus Mit Apple / Link (`users.has_password = false`, Bestätigung mit „LÖSCHEN“) — sonst Ablehnung nach 5.1.1(v), der Prüfer meldet sich meist mit Apple an. Prüfer kommen über `demo:create` rein, nicht über die Warteliste. **In der iOS-App ist von keiner Beta die Rede** (Guideline 2.2, `isIosApp()` in Login, Warteliste, Einladen, Impressum; das Abzeichen heißt dort „Pionier“), im Browser bleibt „Beta“. **KI-Einwilligung** (5.1.2(i)): `users.ai_coach_consent_at`, im Onboarding Pflicht beim Coach (kein Überspringen mehr), ältere Konten fragt `Components/Consent/AiConsentSheet.vue` einmal (nicht wegwischbar, nicht während einer Übernahme). Der Server blockiert ohne Einwilligung bisher keine Modellaufrufe. **Melden** (1.2): „Workout melden“ im Tauschen-Detail, `workout_reports`, der Meldende sieht es nicht mehr, Admins bekommen Push und sehen die Meldung unter `/admin/workouts` (gemeldete zuerst); zurückziehen bleibt Admin-Entscheidung.
- Der iOS-Workflow läuft nur bei Änderungen an `ios/`, Capacitor oder per Hand: macOS-Minuten zählen in privaten Repositories zehnfach.
- **Universal Links** (seit 08.11.2026): Die Rückwege `/garmin/callback`, `/coros/callback` und `/strava/callback` öffnen die App statt Safari. `/.well-known/apple-app-site-association` ist eine Route (Apple will `application/json`, die Datei hat keine Endung) und nennt **nur** diese drei Pfade — alles andere auf zone3.run, etwa das Kalender-Abo, bleibt im Browser. `App.entitlements` trägt `applinks:zone3.run`, der iOS-Workflow prüft es wie `aps-environment`. In der Seite lädt `listenForAppLinks()` (`useNativeApp.js`, aus `app.js`) die Adresse über `@capacitor/app` als ganze Seite, damit der Callback serverseitig läuft. Apple holt die Datei über sein CDN und cacht sie; eine Änderung an den Pfaden kommt erst nach Stunden an. **`/tagesform`** (seit 26.11.2026, Jan) ist der Knopf „Tagesform eintragen“ aus Telegram und Push: ein eigener kurzer Pfad, der auf `/dashboard?tagesform=1` weiterleitet und als Universal Link die App öffnet — `/dashboard` selbst steht bewusst nicht in der Datei. **Telegram öffnet Links in seinem eigenen Browser** (SFSafariViewController, auch mit Einstellung „Safari“ geprüft am 28.11.2026), und dort greift kein Universal Link. Darum hat die App das Schema `zone3://` (`CFBundleURLTypes`, ab 1.0.x nach 28.11.), `listenForAppLinks()` macht aus `zone3://tagesform` den Pfad `/tagesform`. Auf einem iPhone liefert `/tagesform` die Blade-Zwischenseite `open-in-app` („In der Zone3-App öffnen“ / „Im Browser weiter“); in der App (`window.Capacitor`) und der Homescreen-App leitet sie sofort weiter, andere Geräte bekommen die Weiterleitung vom Server. Telegram erlaubt an Knöpfen nur http(s), `zone3://` direkt geht dort nicht.
- **Apple Health** (seit 08.11.2026, Plan im Dokument „Apple Health in der iOS-App: Plan“): `@capgo/capacitor-health` (MPL-2.0, JS-Name `Health`), gelesen werden Schlafdauer, HRV, Ruhepuls, VO2max, Blutsauerstoff, Atemfrequenz und **Trainings mit Herzfrequenz und Strecke** (Jan: „Watch-Läufe + Erholung“, nach dem Vorbild MATS) — `useAppleHealth.js`. Kein Gewicht, keine Schritte, nie Zyklusdaten. Laufdynamik, Laufleistung und die GPS-Strecke kann das Plugin nicht lesen; eine Apple-Aktivität hat deshalb keine Karte. Eine neue Art in `APPLE_HEALTH_TYPES` braucht eine neue Fassung von `ASKED_KEY`, sonst fragt die Karte nicht neu. Schlaf zählt zum Tag des Aufwachens, Abschnitte von iPhone und Watch werden vereinigt, nicht addiert. HealthKit verrät nicht, ob Lesen erlaubt wurde; eine Ablehnung sieht aus wie „keine Daten“. Blutsauerstoff kommt als Anteil (0,97) und wird in Prozent gerechnet.
  - **Übertragen nur mit eigenem Haken** (`users.apple_health_consent_at`, `PATCH /health/apple/consent`), sonst nimmt der Server nichts an. Der Server kann HealthKit nicht abfragen: `Components/Native/AppleHealthSync.vue` schickt beim Öffnen und bei jeder Rückkehr in die App (höchstens alle 15 min, kein Hintergrund) an `POST /health/apple/metrics` und `/health/apple/workouts`; was zu schicken ist, steht in `auth.appleHealth`. Beim ersten Mal 30 Tage Erholung und 90 Tage Trainings (seit 29.11.2026, Jan; vorher 42, einmal je Gerät nachgeholt über `apple_health_workouts_back_v90` in localStorage, in Paketen zu 25), danach 3.
  - **Erholung** (`AppleHealthImporter`) landet in `garmin_daily_metrics` mit `source = apple`, neue Spalten `spo2` und `respiration_rate` (stehen in `GarminHealthSummary`). **Jede Uhr mit eigener Anbindung hat Vorrang** (`HealthSources`, siehe „Erholungsquellen“): dann nimmt der Server nichts von Apple an und löscht alte Apple-Zeilen — Apple misst HRV als SDNN, Garmin als RMSSD, nie in derselben Grundlinie. Apples VO2max zählt im VDOT mit (Herkunft im Label).
  - **Trainings** (`AppleWorkoutImporter`) sind die fünfte Aktivitätsquelle (`Activity::SOURCE_APPLE`, Kennung `apple_start` = Startzeit wie beim FIT-Upload), angenommen nur, wenn Apple die gewählte Quelle ist. Runden aus den Rundenmarken der Watch, Bestzeiten aus der Streckenreihe. Älter als 48 h: nur speichern, wie bei COROS.
  - „Übertragung beenden“ löscht die Apple-Erholungswerte; Trainings bleiben (wie bei Garmin).
  - **Im Onboarding** (seit 09.11.2026) steht dieselbe Karte im Schritt „Verbindungen“, nur in der App (`isNativeApp()`); die drei `apple-health.*`-Routen stehen dafür ohne die Onboarding-Middleware. Ist Apple die einzige Quelle, wird sie von selbst die Aktivitätsquelle.
- **WorkoutKit** (seit 08.11.2026, Jans Wahl: automatisch 7 Tage): ein eigenes Swift-Plugin im App-Target (`ios/App/App/WatchWorkoutsPlugin.swift`, JS-Name `WatchWorkouts`), angemeldet in `ZoneBridgeViewController` — Plugins im App-Target findet Capacitor nicht von selbst, und jede neue Swift-Datei braucht ihre Einträge in `project.pbxproj` (kein Xcode). Das Plugin rechnet nichts: `GET /apple-watch/workouts` (`WorkoutKitPayload`) liefert die geplanten Läufe der nächsten 7 Tage mit Blöcken und Pace-Bereichen nach denselben Regeln wie `.workout`/Garmin; `WatchWorkoutSync.vue` gleicht beim Öffnen und bei jeder Rückkehr ab (höchstens alle 15 min). Die UUID jeder Einheit kommt aus Einheit + Inhalt, also ersetzt eine Planänderung das Training auf der Uhr. Erledigte Trainings und vergangene Tage bleiben, höchstens `maxAllowedScheduledWorkoutCount` (15). Schalter `users.apple_watch_sync` (Profil → Apple Watch, Standard an); aus nimmt alles von der Uhr. Der Knopf „Auf die Apple Watch“ (`WatchButton.vue`) plant in der App direkt ein, im Browser und in alten Builds bleibt es die `.workout`-Datei. Wer den Plan automatisch auf die Garmin-Uhr legen lässt (`syncsPlanToGarmin()`), bekommt nichts (`auth.appleWatch` = null); ist dort „Plan automatisch auf die Uhr“ aus, gibt es die Watch auch neben Garmin, samt „Zu Garmin senden“ in den Details (`User::offersAppleWatch()`, Jan 09.11.2026). WorkoutKit gibt es ab iOS 17; darunter meldet das Plugin nicht verfügbar. **Ungeprüft am Gerät:** ob `SpeedRangeAlert` beim Laufen warnt.

- **Bewertungsdialog** (seit 25.11.2026, Jan: Bewertungen im App Store): nach dem ersten „Woche geschafft“-Moment fragt die iOS-App einmal je Konto mit Apples Dialog (`StoreReviewPlugin.swift`, JS-Name `StoreReview`, `SKStoreReviewController`). `POST /moments/seen` (Woche) antwortet `ask_review`, solange `users.review_prompted_at` leer ist; gesetzt wird es erst über `POST /review/prompted`, wenn die App den Dialog angefordert hat — ein alter Build ohne Plugin verbraucht ihn nicht. Ob der Dialog erscheint, entscheidet iOS (höchstens dreimal im Jahr, abschaltbar); in TestFlight erscheint er nie. Kommt mit Version 1.0.2.
- **Sprache der App ist Deutsch** (seit 12.11.2026, Jan: im Teilen-Menü stand „Copy“ statt „Kopieren“). Systemdialoge (Teilen-Menü, Kontextmenüs, Rückfragen von WKWebView) nimmt iOS aus den Lokalisierungen des Bundles, nicht aus `<html lang>`. Bis dahin kannte die App nur `en` (`CFBundleDevelopmentRegion`, `knownRegions`), also zeigte iOS Englisch, egal was am iPhone eingestellt war. Jetzt `de` in beiden plus `CFBundleLocalizations = [de]` in `Info.plist`. Wer später Englisch anbieten will, trägt `en` dort dazu ein — dann folgt iOS der Gerätesprache.
- **Widget** (seit 11.11.2026, Mockup „Zone3 Widget“, Jan: „Als Nächstes“ auch Kraft und Rad, groß mit Rennleiste, rund Countdown und Wochen-km): Erweiterung `ios/App/Zone3Widget/` (WidgetKit, ab iOS 17, Bundle-ID `run.zone3.app.widget`), drei Widgets `Zone3Today` (klein/mittel/groß/Sperrbildschirm eckig + Zeile), `Zone3Race` (klein + rund), `Zone3Week` (rund). Das Widget holt seine Daten **selbst** von `/widget/{token}.json` (`WidgetPayload`, 14 Tage, kein Modellaufruf; der Tagesvorschlag nur, wenn er heute schon gespeichert ist), Token `users.widget_token` wie beim Kalender-Abo. Die Seite holt ihn beim Öffnen (`POST /widget/token`, `WidgetSync.vue`) und gibt die Adresse dem Plugin `ZoneWidget`, das sie im **geteilten Schlüsselbund** ablegt (`keychain-access-groups` `TEAMID.run.zone3.shared`, `ios/App/Shared/WidgetFeedStore.swift` in beiden Targets) — bewusst keine App Group, die bräuchte eine Freischaltung im Portal. In der App-Liste steht `run.zone3.app` vorn, sonst wechselt die Standardgruppe des Schlüsselbunds. Fotos und Inter (OFL) liegen in der Erweiterung; Farben und Labels doppeln `useSessionTypes.js`/`useMomentPhotos.js` in `WidgetPayload`. Abmelden räumt das Widget ab (`clearWidget()`). Der iOS-Workflow prüft, dass die Erweiterung und die Schlüsselbund-Gruppe im signierten Build stehen.

- **Live Activity „Heute steht an“** (seit 12.11.2026, Mockup „Zone3 Live Activities“, Jan: alle Einheiten außer Ruhetagen; kommt mit **Version 1.0.1**, nicht in der ersten Prüfung). Kein Countdown — Zone3 kennt die Uhrzeit des Trainings nicht. Sperrbildschirm und Dynamic Island zeigen Typ, Titel, drei Zahlen und das Band, nach dem Import „Erledigt“ mit den echten Zahlen (bleibt 3 h, dann weg). **Gesteuert nur vom Server:** `live-activities:tick` (jede Minute, `App\Services\LiveActivity\LiveActivityService`) startet per APNs-Push (`apns-push-type: liveactivity`, Topic `run.zone3.app.push-type.liveactivity`, iOS 17.2+), aktualisiert nur bei geändertem Inhalt (`state_hash`) und beendet. **Start beim ersten Öffnen der iOS-App am Tag, ohne Öffnen um 12:00** (Jan, 28.11.2026; vorher 6 h vor der üblichen Laufzeit und erst nach der Tagesform): die App meldet das Öffnen und jede Rückkehr über `useUsageBeacon.js` (`users.seen_app_on`, Berliner Tag), `startAt()` liest es; frühestens 05:00, nach 21:00 kein Start mehr. Der Tagesvorschlag (ohne Planeinheit) braucht weiter die Tagesform, an solchen Tagen kommt die Activity also erst mit dem Check-in. Ein Ruhetag im Kalender schlägt den Tagesvorschlag und beendet eine laufende Activity — Apple lässt eine Activity nur 8 h laufen. Die App meldet Start-Token (je Gerät, `live_activity_devices`) und Update-Token (je Activity, `live_activities`) **selbst** über `POST /widget/{token}/live-activity` (Widget-Token, ohne Session, CSRF-Ausnahme): iOS weckt sie dafür nur kurz im Hintergrund, die Seite läuft dann nicht (`ios/App/App/LiveActivityRegistrar.swift`). Attribute und `content-state` in `ios/App/Shared/TrainingActivity.swift` sind ein Vertrag mit `LiveActivityService::state()` — Feldnamen auf beiden Seiten gleich halten. Ansicht `ios/App/Zone3Widget/TrainingLiveActivity.swift`, `NSSupportsLiveActivities` in der App-Info.plist. Inhalt aus `WidgetPayload::itemsOn()`. **Ohne Plan oder vor einem späteren Planstart** zeigt sie den Tagesvorschlag (Jan, 12.11.2026): nach dem Check-in schreibt `ensureSuggestion()` ihn selbst, falls „Heute“ es noch nicht getan hat (`AIController::todayFor()`, kleines Modell). **Ungeprüft am Gerät:** ob der Start-Push ohne geöffnete App ankommt. **Nach Apples 8 Stunden** (28.11.2026: Start 09:04, Coach kürzt um 17:25, die Karte zeigte weiter 8,7 km) beendet iOS die Activity, lässt die Karte aber bis zu 4 h stehen, und jedes Update bekommt `410 ExpiredToken`. Ändert sich die Einheit dann, startet der Server über das Start-Token eine neue (`restartAfterExpiry()`, Mitteilung „Geändert: …“, höchstens `MAX_PER_DAY` = 3 am Tag, nicht nach 21:00) — **nur für iPhones mit `live_activity_devices.replaces`**: der Build meldet das beim Start-Token mit und räumt die alte Karte weg (`LiveActivityRegistrar.dismissAll()`); ältere Builds bekämen sonst zwei Karten. Kommt der Lauf erst nach 8 h an (29.11.2026: Start 08:16, Lauf 16:33, Ende 410), startet der Server auf demselben Weg eine neue Karte mit dem erledigten Stand („Erledigt: …“, 3 h sichtbar, dieselben Grenzen); ältere Builds behalten die alte Karte.

## Android-App (Capacitor, im Aufbau seit 11.11.2026)

Plan im Dokument „Android-Version: Plan“. Dieselbe Hülle wie iOS (`server.url = https://zone3.run`), Ordner `android/`, gebaut auf Ubuntu in `.github/workflows/android.yml`: Debug-APK als Artefakt, und bei jedem Push auf `main` (Pfade wie iOS) ein signiertes Bundle (`versionCode` = Laufnummer), das mit dem Secret `PLAY_SERVICE_ACCOUNT_JSON` von selbst in den internen Test geht.
- **Startbild:** `Theme.SplashScreen` braucht `windowSplashScreenAnimatedIcon` und `postSplashScreenTheme`, `MainActivity` ruft `SplashScreen.installSplashScreen()` — ohne zeigte Android den Standard-Roboter (20.11.2026).
- **Startadresse:** Capacitor Android hängt `appStartPath` **ohne Schrägstrich** an `server.url` (`Bridge.java`: `appUrl += appUrlPath`) — bis 1.0.11 lud die App `https://zone3.rundashboard` und blieb schwarz. `android/start-path.mjs` läuft in den Workflows nach `cap sync android` und setzt nur in der Android-Kopie `/dashboard`; iOS hängt den Pfad selbst sauber an und bleibt bei `dashboard`. Die Fehlerseite (`errorPath`) liefert Capacitor nur bei genau gleicher Adresse lokal aus — kein Anker, keine Abfrage dranhängen.
- **Emulator** (`.github/workflows/android-emulator.yml`, per Hand): baut die Debug-APK, startet sie zweimal kalt im Emulator (API 34) und hängt Bildschirmfotos und Logcat als Artefakt `emulator-ergebnis` an. Erst dort prüfen, dann Jan aufs Gerät schicken.

- **`minSdk 26`**, weil `@capgo/capacitor-health` es verlangt; compile/target 36.
- **`android.includePlugins` in `capacitor.config.json` lässt nur `@capacitor/app` zu.** Push braucht Firebase (`google-services.json`), sonst stürzt `register()` ab; das Health-Plugin trägt eine Liste von Health-Connect-Berechtigungen ins Manifest, die Play erst nach einer Erklärung annimmt. Beides kommt mit eigenem Paket (FCM, Health Connect).
- **`isNativeApp()` heißt seitdem „iOS oder Android“.** Was es nur auf dem iPhone gibt (Apple Health, WorkoutKit, Widget, Mit Apple, `.workout`-Datei), fragt `isIosApp()`; `isAndroidApp()` für Android-Texte (`useNativeApp.js`).
- Icons und Startbild sind aus `resources/brand/zone3-icon-schwarz.svg` gerendert (Hintergrund schwarz).

## Garmin

**Es gibt nur noch einen Weg: die offizielle Verbindung** (OAuth2, Push-Webhooks, Training API). Der alte Login über den Python-Fit-Service (garth, E-Mail und Passwort im Formular, `users.garmin_session`) ist mit Schritt 6 am 28.10.2026 abgebaut worden (Entscheidung von Jan): Dienst, Spalten, Formulare, `SyncGarminHealthJob` / `garmin:sync-health`, der Knopf „Aktualisieren" unter Erholung und der Garmin-Abruf beim Tagesform-Speichern. Die nie gerouteten FIT-/TCX-Downloads im `TrainingSessionController` sind mit gegangen. **LiveTrack ist davon unabhängig** — es fragt `livetrack.garmin.com` direkt ab, `live_tracks.garmin_session_id` hat mit dem alten Login nichts zu tun.

Erholungswerte (HRV, Schlaf, Ruhepuls, Body Battery, Stress, Schritte, VO2max) stehen in `garmin_daily_metrics` (alles nullable — ein fehlender Wert ist „keine Daten", nie 0). `GarminHealthSummary::forUser()` gibt 7-Tage-Schnitte gegen eine 60-Tage-Grundlinie für den Plan; `forDay()` die heutigen Werte für den Tagesform-Vorschlag, weil ein Wochenschnitt zu träge ist für „was laufe ich heute".

**FIT export** im Builder nutzt `@garmin/fitsdk` (npm) im Frontend; Geschwindigkeiten stehen dort in mm/s.

### Offizielle Verbindung (OAuth2 PKCE, seit 27.10.2026)

Zone3 ist im Garmin Connect Developer Program (Activity, Health, Training API). Der Plan steht im Projekt-Dokument „Garmin-Integration: Plan“; dies ist Schritt 1 von 6. „Verbinden“ auf der Garmin-Karte im Profil startet die offizielle Verbindung. Ohne `GARMIN_CLIENT_ID` sagt die Karte „Auf diesem Server nicht eingerichtet“ — einen zweiten Weg gibt es seit Schritt 6 nicht mehr.

- `GarminController` (connect, callback, Trennen, `/garmin/webhook/user`), `GarminClient` (Transport), `GarminDisconnector` (der eine Weg zum Trennen). Tokens in `garmin_connections`, verschlüsselt und `Hidden`.
- **Redirect-URL im Portal: `https://zone3.run/garmin/callback`.** Die Token-URL steht in `config/services.php` (`GARMIN_TOKEN_URL`), weil zwei Quellen sich widersprachen.
- **Der Callback läuft ohne Anmeldung.** Aus der Homescreen-App öffnet iOS den Rückweg von Garmin in Safari — eigener Cookie-Speicher, keine Session. Verifier und User-ID liegen deshalb im Cache unter dem `state` (10 min, einmal benutzbar); ohne Anmeldung zeigt `Garmin/Callback.vue` „zurück zur App“. Ist im Browser ein anderer Athlet angemeldet als der, der gestartet hat, wird abgelehnt (Entscheidung von Jan: Restrisiko eines untergeschobenen Links ohne Anmeldung ist bei Einladungs-Beta vertretbar).
- **Ohne Einwilligung keine Verbindung** (`ai_consent_at`). Garmin verlangt sie für die KI-Auswertung; /privacy Abschnitt 7 sagt es zu. Widerruf = Trennen.
- **Jede Erneuerung liefert einen neuen Refresh-Token.** Erneuert wird unter `Cache::lock` pro Athlet und mit frisch gelesener Zeile, sonst benutzt ein zweiter Prozess einen verbrauchten Token und die Verbindung ist tot. `garmin:refresh-tokens` läuft täglich, weil ein Refresh-Token nach ~90 Tagen ohne Benutzung verfällt.
- **Garmin signiert keine Webhooks.** Aus dem Body zählt nur die User-ID: eine Deregistrierung gilt erst, wenn Garmin den Token wirklich abweist, die Freigaben kommen aus `user/permissions`. Ein Netzfehler trennt nie. Jeder Aufruf steht in `garmin_webhook_events`. `/garmin/webhook/*` braucht in Cloudflare eine WAF-Skip-Regel wie `/strava/webhook`.
- **Trennen** löscht Zugang und Garmins Erholungswerte (seit 04.12.2026 nur die eigenen Zeilen, vorher auch die anderer Uhren), Aktivitäten bleiben (Entscheidung von Jan). Konto löschen meldet vorher bei Garmin ab.

**Erholungswerte per Push (Schritt 2).** `POST /garmin/webhook/health` nimmt alle Health-Typen an einer URL an (`dailies`, `sleeps`, `hrv`, `stressDetails`, `userMetrics`), `GarminHealthImporter` schreibt sie in dieselben Spalten von `garmin_daily_metrics` wie der alte Abruf. Jede Summary belegt nur ihre eigenen Spalten — ein Tag kommt in Teilen. `-1`/`0` bleiben null. Body Battery tief/hoch kommt aus dem Verlauf in `stressDetails` und wird über Teil-Pushs desselben Tages erweitert. `User::receivesGarminHealth()` (Health-Freigabe) entscheidet, ob Dashboard und Plan-Prompt die Werte zeigen.

- **Feldnamen nach der Health API Specification 1.2.2** (PDF im Garmin-Portal). Jeder Push behält trotzdem 14 Tage seine Rohdaten in `garmin_webhook_events.payload` (`garmin:prune-webhook-payloads`). Kommt ein Wert nicht an: dort nachsehen, nicht raten.
- **200 vor der Verarbeitung** verlangt die Spezifikation (30 s Timeout), darum legt der Controller den Push nur als `ImportGarminHealthJob` in die Queue.
- Backfill und Ping/Pull sind laut Spezifikation **Enterprise**; Zone3 hat nur Push und keine Historie.
- **User Metrics** liefern `vo2max`, `vo2max_cycling` und `fitness_age` (nur ein Kalenderdatum, kommt bei Änderung). Die Lauf-VO2max zählt im VDOT mit und steht als Kachel unter „Erholung“, sobald im Zeitraum ein Wert da ist.
- **Training Readiness gibt es in der Health API nicht.** Die Oberfläche zeigt sie deshalb nicht mehr (Entscheidung von Jan): die Dashboard-Kachel ist jetzt Body Battery, Karte und Rohdaten unter „Erholung“ ohne Readiness. Spalte und Prompt-Zeile sind mit dem alten Login (Schritt 6) weggefallen.

**Eine Einheit, eine Zeile (Schritt 3).** Aktivitäten kommen aus Strava **oder** Garmin — `User::activitySource()` (Spalte `activity_source`; ohne Wahl Garmin nur, wenn kein Strava verbunden ist und die Activity-Freigabe besteht). Strava-Webhook, manueller Abgleich und `strava:sync` legen für einen Garmin-Athleten nichts an (Webhook-Ergebnis `other_source`). Dieselbe Einheit kommt trotzdem doppelt — beim Quellenwechsel und bei Zwift, das zu beiden hochlädt:

- `activities` trägt `strava_id` (jetzt nullable), `garmin_activity_id` (unique), `source` (wer die Zeile angelegt hat) und `device_name`.
- `ActivityImportService::store()`: gibt es die ID der Quelle, wird aufgefrischt; sonst sucht `ActivityMatcher::findTwin()` dieselbe Einheit aus der anderen Quelle — zuerst über Stravas `external_id = garmin_push_<ID>` (nicht dokumentiert, nur beobachtet), sonst gleiche Sportfamilie (`Activity::sportFamily()`), Start ±2 min, Distanz ±5 % (ohne Distanz: Dauer ±5 %). Gesucht wird nur unter Zeilen, denen die ID dieser Quelle fehlt — zwei Strava-Aktivitäten verschmelzen nie.
- **Die Zahlen der ersten Quelle bleiben**, die zweite füllt nur leere Felder. Zwei Uhren messen nie gleich, und ein Lauf soll nicht bei jedem Abgleich seine Distanz wechseln.
- **Zuordnung, Review und Push nur bei `wasRecentlyCreated`** (`processNew()`). Eine angehängte Aktivität ist kein neuer Lauf (Webhook-Ergebnis `attached`).
- Löscht Strava eine Zeile, die Garmin angelegt hat, fällt nur die `strava_id` weg (`detached`).
- **Strava trennen löscht keine Aktivitäten mehr** (vorher `$user->activities()->delete()`). Seit 04.12.2026 widerruft es den Zugang auch bei Strava (`StravaService::revoke()`, siehe Paket 5).
- **Ein Import je Athlet zur Zeit** (seit 04.12.2026, Befund B11 der Plattform-Analyse). Webhook, Queue-Job und Zeitplan können dieselbe Einheit im selben Augenblick bringen (Garmin-Push und `strava:sync`, Webhook und Netz derselben Quelle); beide suchten, fanden nichts und legten an — zwei Zeilen für einen Lauf, oder ein 500 am Unique-Index. `ActivityImportService::store()` sucht und schreibt jetzt unter `Cache::lock("activity-import:<user>")` (wartet bis 8 s; hängt die Sperre länger, läuft der Import mit Warnung „Import ohne Sperre“ trotzdem — ein verlorener Lauf wäre schlimmer als eine Dublette). Verliert ein Import trotzdem das Rennen am Unique-Index, übernimmt er die Zeile des anderen (`wasRecentlyCreated` false, also kein zweiter Abgleich, kein zweites Review, kein zweiter Push). Zuordnung, Review und Push laufen **außerhalb** der Sperre. Tests: `ImportLockTest`.

**Aktivitäten per Push (Schritt 4).** `POST /garmin/webhook/activities` nimmt `activities`, `activityDetails` und `manuallyUpdatedActivities` an einer URL an → `ImportGarminActivitiesJob` → `GarminActivityImporter`. Feldnamen nach der **Activity API Specification 2.0** (PDF im Portal).

- **Profil → Verbindungen → „Aktivitäten kommen von"** erscheint nur, wenn Strava verbunden ist **und** Garmin Aktivitäten freigegeben hat (`User::usableActivitySources()`). Eine Wahl, die nicht liefern kann (Freigabe entzogen), fällt still auf die andere Quelle zurück.
- Zusammenfassung und Details kommen getrennt, in beliebiger Reihenfolge. Die erste legt an, die zweite frischt auf; Bestzeiten entstehen, sobald Messpunkte da sind. Details liefern Linie (`Polyline::encode`, höchstens 2000 Punkte), Runden (aus den Rundenstarts und den Messpunkten dazwischen) und die Bewegungszeit (`movingDurationInSeconds`).
- **Bestzeiten rechnet Zone3 selbst** (`BestEffortService::effortsFromStream()`): kürzestes Zeitfenster je Distanz über Uhrzeit, nicht Bewegungszeit — eine Ampelpause gehört zur Zeit.
- `manuallyUpdatedActivities` trägt laut Spezifikation **kein `activityId`**, nur `summaryId` (dieselbe Zahl; bei Details mit `-detail`). Ein Mehrsport-Rahmen (`isParent`) wird nicht gespeichert, seine Teile kommen einzeln. `deviceName = unknown` heißt manuell angelegt.
- Typen übersetzt `GarminActivityType::toInternal()` in Stravas `type`-Vokabular (Trail/Laufband → `Run`, Gravel/MTB → `Ride`, Wechselzonen und Rollstuhl → `Workout`).
- `start_date` steht in **Berliner Zeit** wie jedes Datum der App (siehe „Startzeit in Berliner Zeit“). Jede Quelle liefert UTC, `Activity::startDate()` rechnet um; der Abgleich vergleicht in derselben Zone.
- Im Protokoll (`garmin_webhook_events.payload`) stehen nur die ersten drei Messpunkte plus `samples_count`; zwei Stunden mit einem Punkt pro Sekunde wären Megabytes je Lauf.
- Die Aktivitätsseite nennt das Gerät und verlinkt Garmin Connect (Garmin verlangt die Herkunftsangabe).
- Im Garmin-Endpunkt-Tool zeigen Activities, Activity Details und Manually Updated Activities auf `https://zone3.run/garmin/webhook/activities`.

**Der Plan auf der Uhr (Schritt 5, Training API V2).** Jans Regeln vom 28.10.2026: die **nächsten 7 Tage automatisch** in den Garmin-Kalender, für jeden mit Workout-Freigabe (`WORKOUT_IMPORT`), abschaltbar im Profil (`users.garmin_workout_sync`, Standard an). **Läufe ja (seit 05.11.2026 auch Kraft mit Übungen, siehe Kraft-Katalog); Vereinstermine, Rennen und Radeinheiten nicht** — den Laufclub gibt der Trainer vor Ort vor, Rad geht zu Zwift.

- `GarminWorkoutBuilder` übersetzt die Schritte so, wie `AppleWorkoutWriter` sie liest (Strecke vor Zeit, gleiche Wiederholungszahl = `WorkoutRepeatStep`, Pace nur auf Belastung, ±5 % bei einer einzelnen Pace, `targetType = PACE` in m/s). Zwei Uhren sollen eine Einheit nicht verschieden verstehen.
- `GarminWorkoutSync` vergleicht **lokal** über `garmin_scheduled_workouts.payload_hash`; ein unveränderter Plan kostet keinen Aufruf. Geändert wird per Löschen + neu anlegen (Workout und Termin). Erledigte Einheiten bleiben stehen, Builder-Workouts (`workout_id`) fasst der Abgleich nie an, per Knopf gesendete (`manual`) pflegt er auch hinter dem Fenster.
- **Builder-Workouts werden eingeplant, nicht gesendet** (Jan, 28.10.2026: „Zone3 ist die primäre App"). `WorkoutController::schedule()` legt eine echte Einheit an — **ohne Plan und ohne Rennen**, gepinnt, hinter allem, was an dem Tag steht. Ohne Plan heißt: eine Neuberechnung löscht sie nie, der Planer sieht den Tag nicht als belegt, und sie kommt **zusätzlich** zum geplanten Lauf (der Athlet darf bewusst zweimal laufen). Der Abgleich nimmt Einheiten ohne Plan mit; verschieben, ändern oder löschen erreicht so auch die Uhr. Direkt „senden“ gibt es für Builder-Workouts nicht mehr.
- Builder-Abschnitte sind **sekundengenau**: `WorkoutPaceResolver` schreibt 30 s als `duration_min = 0.5` (`stepAmount()` zeigt „30 s"). Vorher wurde auf die Minute gerundet, und 10 × 30 s kamen als 10 × 1 min auf der Uhr an.
- Zone 5 ist nach oben offen und Zone 1 nach unten (`min_pace = '0:00'`, `max_pace = '∞'`) — die Klassifizierung der Runden braucht das. Angezeigt wird es über `usePaceZones.js` als „schneller als 4:15" (Entscheidung von Jan).
- **Verschieben und Löschen per Geste** (Jan: „kein Fan von Knöpfen"): lange drücken und auf einen anderen Tag ziehen (Planseite: auf die Karte des Tages; Kalender: aus der Tagesansicht ins Raster), nach links wischen → „Löschen". Safari auf dem iPhone kann kein HTML-Drag-and-Drop, darum `useDragToDay.js` mit eigenen Touch-/Mausereignissen; Ziele tragen `data-drop-date`. Regeln in `SessionScheduleService`: nur geplant, kein Ruhetag, kein Rennen, nicht in die Vergangenheit. Der Zieltag wird **nicht** freigeräumt (anders als beim Coach), nur ein Ruhetag dort fällt weg. Ein geleerter **Plan**tag bekommt einen Ruhetag — `sealVacatedDay()` liegt jetzt dort, der Coach ruft es auf. **Am Desktop muss es genauso gehen** (Jan: „mobile first, aber es muss natürlich auch auf dem Desktop funktionieren"): mit der Maus beginnt das Ziehen **sofort** bei Bewegung, ohne langen Druck — der hatte am Desktop jeden Versuch abgebrochen, weil man mit der Maus gleich losbewegt. Knöpfe/Links in der Karte starten nichts, das native `dragstart` wird unterdrückt. Im Kalender zieht man am Desktop direkt den Eintrag im Raster. Löschen am Desktop: „Löschen" in der Karte (Planseite) bzw. Papierkorb (Kalender), mit Rückfrage — nur bei feinem Zeiger (`useFinePointer.js`), auf dem Telefon bleibt es beim Wischen.
- **Eingeplante Workouts zählen auf dem Dashboard** als heutige bzw. nächste Einheit, auch vor einem späteren Planstart (die Karte fragte nur `training_plan_id` des aktiven Plans ab und zeigte Jan den Planstart in fünf Wochen).
- **Eigene Tabelle statt Spalten an der Einheit:** eine Neuberechnung löscht Einheiten, und mit ihnen wären die Garmin-IDs weg — die Workouts stünden für immer im Kalender.
- Auslöser: `TrainingSessionObserver` (jede Änderung, `SyncGarminWorkoutsJob` einmalig pro Athlet, 60 s verzögert) und `garmin:sync-workouts` stündlich als Netz für Massen-Updates, die an Beobachtern vorbeilaufen.
- **Der feste Termin ist nicht gespeichert**, nur sein Typ. `GarminWorkoutSync::isFixedAppointment()` nimmt dieselbe Regel wie das Gerüst: Termin an diesem Wochentag im Wochenraster, keine Tagesausnahme, gleicher Typ.
- Der Anlege-Pfad heißt laut Spezifikation `POST /workoutportal/workout/v2`, alle anderen `…/training-api/…`. So steht es dort; erst ein echter Aufruf zeigt, ob es stimmt.
- Kontingent (Starter): 200 Aufrufe pro Athlet und Tag. Eine neue Woche kostet 14, eine komplett geänderte 28. Ein 429 bricht den Lauf ab, der nächste macht weiter.
- „Zu Garmin senden" an einer Einheit geht über dieselbe API; ohne Verbindung verweist das Sheet ins Profil. Trennen nimmt vorher die bevorstehenden Workouts aus dem Garmin-Kalender.

- Im Garmin-Endpunkt-Tool zeigen Dailies, Sleeps, HRV Summary, Stress und User Metrics auf `https://zone3.run/garmin/webhook/health`. Die Werte stehen ungeprüft im Body (Garmin signiert nicht); gespeichert wird nur für verbundene Athleten mit `HEALTH_EXPORT`.

## COROS (seit 05.11.2026)

COROS hat auf den Partner-Antrag geantwortet: für Zone3 reicht **COROS MCP**, ohne Freigabe (Plan im Dokument „COROS-Anbindung über MCP: Plan“, Probelauf-Antworten in `coros-antrag/mcp-probelauf/` der Projektdateien). Der Partner-Antrag (Webhooks, Daily Push) bleibt offen. Workouts auf die Uhr und, mit Einwilligung, Aktivitäten und Erholungswerte.

- **Eingeblendet nur mit `COROS_ENABLED=true`.** Endpunkt `COROS_MCP_BASE_URL` (Vorgabe EU: `https://mcpeu.coros.com`).
- **Keine Client-ID von COROS:** `CorosClient::clientId()` registriert Zone3 einmal dynamisch (`/connect/register`) und merkt sich die ID im Cache; `COROS_CLIENT_ID` übersteuert. Die ID steht zusätzlich an jeder Verbindung, weil ein Refresh-Token nur für seinen Client gilt. Den Device-Flow streicht COROS bei der Registrierung — Rückweg ist `/coros/callback`, ohne Anmeldung über den `state` im Cache wie bei Garmin.
- Access-Token 30 Tage, Refresh-Token 180 Tage, jede Erneuerung liefert einen neuen → Sperre pro Athlet wie bei Garmin. Erneuert wird bei Bedarf (zwei Tage vor Ablauf); der stündliche Abgleich hält die Tokens so frisch.
- **MCP antwortet nur mit Text** (kein `structuredContent`, kein `outputSchema`). Schreiben geht sauber per JSON. Wer etwas liest, liest es aus Text — `McpCorosCalendar` holt nur die `idInPlan` per Regex.
- **Im COROS-Kalender kann Zone3 nichts löschen oder verschieben.** Darum `CorosWorkoutSync`: nur **heute und morgen**, eine Änderung am selben Tag ersetzt das Workout, eine weggefallene Einheit wird zu „Entfällt (Plan in Zone3 geändert)“, und der Platz (`coros_scheduled_workouts`, `cancelled`) wird für die nächste Einheit an demselben Tag wieder benutzt. Läufe ja; Vereinstermine, Rennen, Rad und Kraft nein (MCP kann Kraft nicht anlegen).
- `CorosCalendar` ist die Naht für die Partner API: eine zweite Umsetzung neben `McpCorosCalendar`, Bindung in `AppServiceProvider`.
- **Erholungswerte nur mit Einwilligung** (seit 06.11.2026, COROS' vier Bedingungen: DPA mit OpenAI, Einwilligung, Datenminimierung, Ausgaben nur zu Fitness und Leistung). `coros_connections.ai_consent_at` setzt der Haken beim Verbinden (`ai_consent`, freiwillig — ohne gehen nur Workouts auf die Uhr) oder der Schalter „Daten übernehmen“ im Profil (`PATCH /coros/data-import`); Ausschalten widerruft und löscht die COROS-Werte. `coros:sync-health` holt stündlich (:20) die letzten 3 Tage, nach der Einwilligung einmal 30 (`SyncCorosHealthJob`): `queryDailyHealthData` (Schritte, Stress), `querySleepOverview` (Wert, „Main Sleep (asleep)“), `querySleepHrv` („HRV Avg“, die Zeitreihe darunter wird ignoriert), `queryRestingHeartRate`, `queryFitnessAssessmentOverview` (VO2max, auf heute). **Nie `queryMenstruationCycles`.** `CorosHealthParser` liest die Texte (Aufbau aus `coros:probe` vom 06.11.); ein Tag mit 0 Schritten und sonst nichts ist „keine Daten“.
- Die Werte landen in **`garmin_daily_metrics`** mit `source = coros` (Garmin schreibt `garmin`, alte Zeilen null), damit Dashboard, Plan und Tagesform sie ohne Umbau zeigen; `User::receivesHealthMetrics()` (vorher `receivesGarminHealth`) gilt für beide. Kommen schon Garmin-Erholungswerte an, fragt Zone3 COROS nicht ab. Trennen löscht Zugang, Kalenderplätze und die COROS-Werte. Der Prompt sagt jetzt „Gesundheitswerte der Uhr“ statt „Garmin-…“.
- **Aktivitäten (seit 06.11.2026): COROS ist die dritte Quelle** (`Activity::SOURCE_COROS`, Spalte `coros_label_id`). Wählbar, sobald die Einwilligung steht (`usableActivitySources()`); geholt wird nur, wenn COROS die gewählte Quelle ist. `coros:sync-activities` alle 15 min: `querySportRecords` der letzten 3 Tage (`CorosActivityParser`), für jede neue Aktivität `queryActivityFitFileDownloadUrls` → FIT-Datei → `App\Services\Fit\FitDecoder` (eigener Leser für record/lap/session, an einer echten COROS-Datei geprüft) → Linie, Runden, Bewegungszeit, Höhenmeter, Watt, Bestzeiten. Höchstens 10 neue je Lauf (COROS erlaubt 50 FIT-Dateien am Tag), neueste zuerst. Nach der Einwilligung einmal 42 Tage zurück; was älter als 48 h ist, wird nur gespeichert (kein Push, kein Review, keine Zuordnung). Sportarten übersetzt `CorosActivityType` (Trail/Laufband → `Run`, 201 Indoor → `VirtualRide`). Die Uhr kommt einmal aus `queryDevices` (`coros_connections.device_name`); die Aktivitätsseite zeigt „Daten von COROS · Aufgezeichnet mit …“ (COROS verlangt die Herkunft).
- **Ein laufendes Training steht schon in der Liste** (22.11.2026, Athlet 9: 15,56 km gelaufen, angekommen 3,57 km in 20 min). `querySportRecords` zeigt den Zwischenstand, die FIT-Datei antwortet „still in progress“. Solche Einträge überspringt der Import (`in_progress`), der nächste Abruf holt sie fertig. Eine gespeicherte COROS-Aktivität **ohne Runden** (ohne FIT angekommen), die deutlich von der Liste abweicht (`differs()`: 2 %/100 m bzw. 5 %/2 min), wird aufgefrischt — Einheit (`syncSessionsWithActivity()`), Bestzeiten und, ab 20 % Abweichung innerhalb von 48 h, ein neues Review. Mit Runden nie, sonst kostete eine dauerhafte Abweichung jeden Abruf eine FIT-Datei.
- **Trennen und Ausschalten löschen die COROS-Aktivitäten** (Entscheidung von Jan, 06.11.2026 — anders als bei Garmin): `CorosActivityImporter::forget()` dreht Zuordnungen zurück (`ActivityDeletionService::unlink`) und löscht ohne Grabstein, damit ein erneutes Verbinden sie wiederbringt. Hat eine andere Quelle die Zeile angelegt, geht nur die `coros_label_id`.
- **In COROS gelöscht = hier gelöscht** (Jan, 01.12.2026): fehlt eine COROS-Aktivität in der Liste des Abrufs, geht sie über `ActivityDeletionService` (Einheit zurück auf geplant, Grabstein); hat eine andere Quelle sie angelegt, nur die `coros_label_id`. Nur bei einer Liste, der man traut (Kopfzeile, Zahl im Kopf = gelesene Einträge, nicht am Limit; leer nur mit „No sport records found“), ohne den ersten Tag des Zeitraums, höchstens 3 je Abruf. **`querySportRecords` liefert ohne `limit` nur 20 Einträge** — der Rückblick über 42 Tage verlor so die älteren; Zone3 fragt jetzt 200 ab.
- **Eine FIT-Datei, die nicht kam** (Netz, 5xx, keine URL), holen die nächsten Abrufe bis zu dreimal nach (`FIT_RETRIES`, seit 01.12.2026) — vorher blieb so eine Aktivität für immer ohne Runden, Messpunkte, Bestzeiten und Soll/Ist, solange die Liste nicht abwich.
- **Netzaussetzer sind kein Fehler** (27.11.2026, DNS-Timeout „Resolving timed out“ auf `mcpeu.coros.com`, ein CNAME auf einen AWS-Lastverteiler mit kurzer TTL): `CorosClient` wiederholt Verbindungsfehler zweimal (1 s, 3 s) — lesende Werkzeuge (`query…`) und der Token-Abruf immer, schreibende nur, wenn die Anfrage nie rausging (`beforeSend()`: cURL 6/7, Timeout beim Auflösen/Verbinden), sonst stünde ein Workout doppelt im Kalender. Scheitert ein Lauf trotzdem an Netz oder 5xx (`CorosClient::transient()`), ist das in den drei `coros:sync-*` eine Warnung; erst ab dem dritten Lauf in Folge je Athlet und Kommando ein Fehler mit Sofort-Push (`CorosOutage`). Ein Netzfehler beim Erneuern setzt kein `refresh_error` (sonst zeigte das Profil „COROS nimmt die Verbindung nicht mehr an“). Tests: `CorosNetworkHiccupTest`.
- **`php artisan coros:probe <user>`** speichert Rohantworten (Aktivitäten, FIT, Gesundheit) unter `storage/app/private/coros-probe/`, herunterladen unter `/admin/coros-probe`. Nur mit Einverständnis des Athleten; ein Deploy löscht die Dateien. Echte Antworten gehören nicht ins Repo — Testtexte sind nachgebaut.

## Polar (seit 13.11.2026)

Polar AccessLink v3 (Doku und Vertrag in `polar-suunto/` der Projektdateien). Kein Antrag: Jan hat den Client im Polar-Admin angelegt (App „Zone3“, Redirect `https://zone3.run/polar/callback`, Datentypen Exercise + Physical info, Daily activity aus). **Eingeblendet nur mit `POLAR_CLIENT_ID` und `POLAR_CLIENT_SECRET`.** Polar ist reines Lesen — einen Plan auf die Uhr gibt es dort nicht.

- **Ohne Einwilligung keine Verbindung** (`polar.connect` verlangt `ai_consent`, gespeichert als `polar_connections.ai_consent_at`). Polar erlaubt KI, aber Weitergabe an Dritte (OpenAI) nur mit ausdrücklicher Erlaubnis (Vertrag §3.1.1). Komponente `Components/Settings/PolarConnection.vue` im Profil und im Onboarding-Schritt „Verbindungen“; Kachel `POLAR` unter Geräte & Apps.
- **OAuth ohne PKCE und ohne Refresh-Token** (`PolarClient`): Code gegen Token mit Basic-Auth (Client-ID:Secret) bei `polarremote.com`, die Antwort trägt `x_user_id`. Der Token gilt, bis er widerrufen wird. **Danach muss der Athlet registriert werden** (`POST /v3/users`, `member-id = zone3-<id>`), 409 heißt „schon registriert“. Rückweg ohne Anmeldung über den `state` im Cache wie bei Garmin/COROS; `/polar/callback` steht in der apple-app-site-association.
- **Trainings:** Webhook `EXERCISE` an `/polar/webhook` → `ImportPolarExerciseJob`, Netz `polar:sync` alle 30 min (`GET /v3/exercises`). **Polar signiert** (`Polar-Webhook-Signature`, HMAC-SHA256 über den Body). Nur der PING beim Anlegen kommt ohne Schlüssel an und bekommt 200. Jeder Aufruf steht in `polar_webhook_events` (30 Tage). Gelesen wird nur, wenn Polar die gewählte Quelle ist (`Activity::SOURCE_POLAR`).
- **Kennung = Startzeit** (`activities.polar_start`, UTC-Sekunden): Polars ID ist ein Hash-String, Grabsteine und `ActivityImportService::store()` rechnen mit Zahlen. Polar schreibt die Ortszeit ohne Zone und `start_time_utc_offset` in Minuten daneben (`PolarActivityImporter::startKey()`). Linie, Runden, Sportart und Bestzeiten aus der FIT-Datei (`/v3/exercises/{id}/fit`, `FitActivityAttributes`, `FitSport`); ohne FIT gilt die Zusammenfassung.
- **Kein Rückblick:** Polar gibt nur Trainings ab der Registrierung heraus (höchstens 30 Tage). Das Onboarding verweist auf den FIT-Verlauf.
- **Der Webhook wird nicht in `startup.sh` angelegt**, weil Polar beim Anlegen sofort einen PING schickt und der Webserver dort noch nicht läuft. `polar:webhook` (stündlich, `PolarWebhook::ensure()`) legt ihn an, schaltet ihn nach sieben Tagen Fehlzustellung wieder ein und legt neu an, wenn der Schlüssel fehlt. **Den Schlüssel gibt Polar nur einmal heraus** — er liegt verschlüsselt in `app_settings.polar_webhook_secret`. Ein Client hat genau einen Webhook. `/polar/webhook` braucht in Cloudflare dieselbe WAF-Skip-Regel wie `/strava/webhook`.
- **Erholung** (Jan: „auch Schlaf und HRV“, VO2max als VDOT-Quelle): `polar:sync --health` stündlich (`PolarHealthImporter`): Schlaf (`/v3/users/sleep`, Dauer = leicht + tief + REM, `sleep_score`), Nightly Recharge (HRV als RMSSD wie Garmin, Puls der ersten Schlafstunden als `resting_hr`, Atemfrequenz), VO2max aus der Physical info auf heute. In `garmin_daily_metrics` mit `source = polar`. **Rangfolge in `HealthSources`** (Polar zuletzt vor Apple Health). Keine Tagesaktivität (Schritte).
- **Trennen** (`PolarDisconnector`, auch beim Konto löschen): `DELETE /v3/users/{id}` widerruft den Token, dann gehen Zugang, Polar-Trainings (ohne Grabstein, wie bei COROS) und Polar-Erholungswerte. Polar verlangt nur das Löschen des Tokens; so steht es aber in der Beschreibung im Polar-Admin und in /privacy.
- **Kennzeichnung:** Polar verlangt die Quelle auch an abgeleiteten Daten (Vertrag §3.1.5) — „Daten von Polar“ auf der Aktivitätsseite, Herkunft im VDOT-Label. Polar-Logo nur in der App (Verbindungen, Geräte & Apps, Aktivität), **auf der Startseite und in Werbung nur der Name**, bis Polar schriftlich zustimmt (§7.3/7.4).
- **Ungeprüft gegen einen echten Aufruf:** alle Antworten stammen aus der Doku. Kommt etwas nicht an: zuerst `polar_webhook_events`, dann `/admin/system/logs` nach „Polar“.

## WHOOP (seit 13.11.2026)

WHOOP Developer API v2 (Bedingungen geprüft in `whoop-oura-antrag/befund.md` der Projektdateien). App im WHOOP Developer Dashboard, **Sandbox: höchstens 10 Mitglieder ohne Freigabe**; der Build-Antrag (100) erst, wenn die Anbindung mit einem echten Mitglied lief. Redirect `https://zone3.run/whoop/callback`, Webhook `https://zone3.run/whoop/webhook` (Modellversion v2), Scopes `offline read:recovery read:sleep read:workout read:profile` (kein `read:cycles`, kein `read:body_measurement` genutzt). **Eingeblendet nur mit `WHOOP_CLIENT_ID` und `WHOOP_CLIENT_SECRET`.** Reines Lesen.

- **Kein öffentlicher Hinweis ohne schriftliche Zustimmung** (API Terms 5.2): WHOOP steht in Profil, Onboarding, Geräte & Apps und /privacy, aber **nicht** auf der Startseite („Funktioniert mit“), im Blog oder auf Instagram, bis WHOOP zustimmt. Kontakt mit WHOOP nur über das Dashboard. Logo nur in der App, nie öffentlich.
- **Ohne Einwilligung keine Verbindung** (`whoop_connections.ai_consent_at`, `Components/Settings/WhoopConnection.vue`).
- **OAuth mit Refresh-Token** (`WhoopClient`): Access-Token 1 h, Client-ID/Secret im Body. Jede Erneuerung liefert einen neuen Refresh-Token und macht den alten ungültig → `Cache::lock('whoop-refresh:<user>')` und frisch gelesene Zeile wie bei Garmin. `whoop:sync` alle 30 min hält ihn frisch. Ohne Scope `offline` kein Refresh-Token.
- **Trainings** (`WhoopActivityImporter`, `Activity::SOURCE_WHOOP`): nur Zusammenfassung — Dauer, Strecke, Puls, Höhenmeter. **Keine Linie, keine Runden, keine Bestzeiten.** Kennung = Startzeit (`activities.whoop_start`, UTC-Sekunden), die UUID daneben (`whoop_workout_id`) für `workout.deleted`. Sportart aus `sport_name` (freier Text), sonst `sport_id`; Unbekanntes wird `Workout`, nie ein Lauf. Nach dem Verbinden einmal 42 Tage zurück, älter als 48 h nur speichern. Gelesen nur, wenn WHOOP die gewählte Quelle ist.
- **Erholung** (`WhoopHealthImporter`, `garmin_daily_metrics` mit `source = whoop`): Schlaf ohne Nickerchen (Dauer = leicht + tief + REM, Atemfrequenz) am **Tag des Aufwachens in WHOOPs Ortszeit**; Recovery (HRV als RMSSD wie Garmin/Polar, Ruhepuls, SpO2) über `sleep_id` am Tag dieses Schlafs. Nur `score_state = SCORED`. **Kein `sleep_score`** (Sleep Performance ist ein Anteil am Schlafbedarf, kein Schlafwert). **Recovery** (0–100 %) steht in `recovery_score` (Jan, 13.11.2026: anzeigen und dem Coach geben): Kachel unter Erholung in WHOOPs Stufen (rot < 34, gelb < 67, grün; die leere Body-Battery-Kachel fällt dann weg), Zeile in `GarminHealthSummary::forDay()`/`forUser()`, unter 34 % auffällig. **Nicht in `FatigueCheck`** — WHOOP rechnet sie großteils aus HRV und Ruhepuls, die dort schon zählen. Rangfolge in `HealthSources` (Garmin, COROS und Suunto vor WHOOP, Polar und Apple Health dahinter).
- **Webhook signiert:** `X-WHOOP-Signature` = Base64(HMAC-SHA256(`X-WHOOP-Signature-Timestamp` + Body, Client-Secret)); Zeitstempel höchstens 10 min alt, `trace_id` einen Tag gemerkt. Der Body trägt nur `user_id`, `id`, `type`: `workout.updated|deleted` → `ImportWhoopWorkoutJob`, `sleep.updated`/`recovery.updated` → `SyncWhoopJob` (nur Erholung, 2 min verzögert). Jeder Aufruf steht in `whoop_webhook_events` (30 Tage). `/whoop/webhook` braucht in Cloudflare dieselbe WAF-Skip-Regel wie `/strava/webhook`.
- **Trennen** (`WhoopDisconnector`, auch beim Konto löschen): `DELETE /v2/user/access`, dann Zugang, WHOOP-Trainings (ohne Grabstein) und WHOOP-Erholungswerte löschen. WHOOP verbietet dauerhafte Kopien (4.2.2).
- **Ungeprüft gegen einen echten Aufruf:** Feldnamen und Signatur stammen aus der Doku. Kommt nichts an: zuerst `whoop_webhook_events`, dann `/admin/system/logs` nach „WHOOP“.

## Suunto (seit 03.12.2026)

Suunto Cloud API (Partnerprogramm am 02.12.2026 angenommen, Doku auf apizone.suunto.com). Jans Entscheidungen: alles in einem Rutsch — Trainings als Aktivitätsquelle, Erholung (Schlaf, HRV, Ruhepuls, Ressourcen) und der Plan als **SuuntoPlus Guides** auf der Uhr. **Eingeblendet nur mit `SUUNTO_CLIENT_ID`, `SUUNTO_CLIENT_SECRET` und `SUUNTO_SUBSCRIPTION_KEY`.**

- **Bis Suunto OpenAI als Unterauftragnehmer zustimmt** (Vertrag §11, Mail von Jan), steht `SUUNTO_PUBLIC=false`: dann sehen und verbinden nur Admins (und wer schon verbunden ist, `SuuntoClient::availableFor()`), und Startseite, FAQ und Coach (`ZoneFacts`) nennen Suunto nicht (`publiclyListed()`). Nach der Zustimmung `SUUNTO_PUBLIC=true` und Blog/Instagram freigeben.
- **OAuth2** (`SuuntoClient`): Token-Abruf mit Basic-Auth, Access-Token 24 h (JWT, der Benutzername steht in `user`), Refresh unter `Cache::lock('suunto-refresh:<user>')`. **Jeder API-Aufruf braucht `Ocp-Apim-Subscription-Key`.** Rückweg `/suunto/callback` ohne Anmeldung über den `state` im Cache, steht in der apple-app-site-association. `/suunto/connect` (GET, für Suuntos Formular „Connect URL“) führt zur Karte im Profil. Ohne Einwilligung keine Verbindung (`suunto_connections.ai_consent_at`).
- **Kontingent der Developer API: 10 Aufrufe/min, 200/Woche** für die ganze App. Darum trägt der Webhook alles Nötige mit, und das Netz läuft selten: `suunto:sync` alle 4 h, `--health` 07/19 Uhr, `--guides` stündlich (unverändert = kein Aufruf). Mit der Production API wird es großzügiger.
- **Webhook** `/suunto/webhook`, signiert mit `X-HMAC-SHA256-Signature` (hex HMAC-SHA256 über den Body, `SUUNTO_WEBHOOK_SECRET` = Notification secret), Antwort in 2 s → nur Jobs. `WORKOUT_CREATED` bringt das Training und die Uhr (`gear.name`) → `ImportSuuntoWorkoutJob` (nur noch die FIT-Datei wird geladen); `SUUNTO_247_SLEEP_CREATED` / `_RECOVERY_CREATED` bringen die Messwerte selbst → `ImportSuuntoHealthJob` ohne Aufruf. Jeder Aufruf in `suunto_webhook_events` (30 Tage). Im Suunto-Portal muss „Notification sending“ an sein.
- **Trainings** (`SuuntoActivityImporter`, `Activity::SOURCE_SUUNTO`): Kennung = Startzeit (`activities.suunto_start`, Suunto schreibt mal Sekunden, mal ms), `workoutKey` daneben. Zahlen, Linie, Runden und Bestzeiten aus `GET /v3/workouts/{key}/fit`, sonst aus der Zusammenfassung. Sportart über `activityId` (`type()`), Unbekanntes wird `Workout`. Nur wenn Suunto die gewählte Quelle ist; nach dem Verbinden 42 Tage zurück, älter als 48 h nur speichern.
- **Erholung** (`SuuntoHealthImporter`, `garmin_daily_metrics` mit `source = suunto`): Schlaf ohne Nickerchen am Tag des Aufwachens (`BedtimeEnd`), Dauer = leicht + tief + REM, `SleepQualityScore`, `AvgHRV` (RMSSD), **Ruhepuls = `HRMin` der Nacht** (Suunto liefert keinen eigenen). **Ressourcen** (`Balance` 0–1) stehen als 0–100 in den Body-Battery-Spalten und heißen in der Kachel „Ressourcen“ — sie zählen damit in die Readiness wie Body Battery. Kein SpO2 (Suunto liefert nur das Maximum). **Rangfolge (Jan): Garmin → COROS → Suunto → WHOOP → Polar**, Apple Health weicht allen (`HealthSources`).
- **Guides** (`SuuntoGuideBuilder`, `SuuntoGuideSync`): jeder geplante Lauf der nächsten 7 Tage (wie Garmin: keine Termine, Rennen, Rad, Kraft) als ZIP mit `guide.json` + `icon.png` (300 × 300, `resources/brand/suunto/guide-icon.png`) an `/v2/guides/files`, `externalId = zone3-session-<id>`, Abgleich über `suunto_scheduled_guides.payload_hash` (geändert = PUT, weg = DELETE; 409 = schon da, ID über `/v2/guides/items`). Jeder Abschnitt setzt eine Runde (`createManualLap`), damit Soll/Ist 1:1 zuordnet; Strecke vor Zeit, offener Abschnitt bis Lap-Taste, Zielpace ±5 % nur auf Belastung. Texte nur im erlaubten Zeichensatz (Umlaute werden umschrieben, `text()`), Längen nach Doku (Titel 13, Hinweis 54 Zeichen).
- **Trennen** (`SuuntoDisconnector`, auch beim Konto löschen, Jan): Guides von der Uhr, `oauth/deauthorize`, dann Zugang, Suunto-Trainings (ohne Grabstein) und Suunto-Erholungswerte löschen.
- **Kennzeichnung:** „Daten von [Suunto-Logo]“ an der Aktivität, Logo auch in Verbindungen, Geräte & Apps und (mit `SUUNTO_PUBLIC`) auf der Startseite.
- **Ungeprüft gegen einen echten Aufruf:** alles aus der Doku; Jan hat noch keine Suunto-Uhr. Kommt nichts an: `suunto_webhook_events`, dann `/admin/system/logs` nach „Suunto“. Tests: `SuuntoIntegrationTest`.

## Instagram selbst veröffentlichen (seit 27.11.2026)

Metricools Monatskontingent war voll (Jan). Zone3 postet jetzt selbst über die **Instagram API mit Instagram-Login** (`graph.instagram.com`), ohne Facebook-Seite. Meta-App „Zone3“ im Entwicklungsmodus, Business-Portfolio Boostlife (Meta verlangt eins), @zone3.run als Instagram-Tester; keine App-Prüfung für das eigene Konto. Coolify: `INSTAGRAM_ACCOUNT_ID`, `INSTAGRAM_ACCESS_TOKEN`.

- **Ein Beitrag ist eine JSON-Datei** `resources/content/instagram/<slug>.json` (`at` Berliner Zeit, `type` image/carousel/reel/trial_reel/story, `media` als öffentliche URLs unter zone3.run/social, `cover`, `caption`), kommt per Commit wie der Blog. `InstagramPublishTest::test_the_committed_posts_are_valid` prüft, dass jede Datei in `public/` liegt.
- `instagram:publish` jede Minute (`InstagramPublisher`): Container anlegen (`waiting`), beim nächsten Lauf nach `FINISHED` veröffentlichen — kein Warten im Prozess. Zustand in `instagram_publications`. Mehr als 6 h zu spät = `missed`. **Kein automatischer Neuversuch**; ein Fehler geht als `Log::error` raus (Sofort-Push). Trial Reels mit `graduation_strategy = MANUAL`.
- **Sticker (Link, Umfrage, Fragen) kann die API nicht** — solche Stories sind `type = manual_story` (mit `sticker`: `type` link/poll/question/quiz/slider, `text`, `url`, `options`, dazu `note`). Zur Zeit `at` bekommen alle Admins eine Nachricht (`AdminPushService::notify`, Telegram vor Push) mit Link auf `/admin/instagram/<slug>`: Bild/Video teilen oder speichern, Sticker-Felder zum Kopieren, Knopf „Gepostet“. Läuft auch ohne Instagram-Zugang. Übersicht unter `/admin/instagram` (Mehr → Instagram, am Desktop Seitenleiste „Nachrichten“).
- **Musik kann die API nicht** (Bibliotheksmusik nur in der App). Reels mit Musik sind darum `manual_reel` / `manual_trial_reel` (Jan, 27.11.2026): gleiche Nachricht, im Admin Video teilen, Text kopieren, in der App Musik wählen. Ein echter Entwurf in Jans App geht über die API nicht.
- **Token:** Jans Token ist ein Facebook-Token (`EAA…`); dann spricht der Client `graph.facebook.com/v21.0` statt `graph.instagram.com` (`usesFacebookToken()`), und `instagram:refresh-token` verlängert ihn nicht. Fehlgeschlagene/verpasste Beiträge stößt im Admin „Erneut“ neu an.
- **Instagram-Skills** (29.11.2026, Jan): `.agents/skills/ig-*` (versioniert, wie die anderen Skills) sind das Instagram Agent Skill Pack (MIT, github.com/Jakeschincariol/instagram-agent-skill, Lizenz in `ig-LICENSE.txt`). Sie lesen `~/.claude/instagram/voice.md`; die Vorlage dafür liegt in den Projektdateien unter `instagram/skill/voice.md`. Die Python-Werkzeuge zählen englische Wörter, bei deutschen Texten sind Hook-Werte nur grob. Sie veröffentlichen nichts.
- Token gilt 60 Tage; `instagram:refresh-token` mittwochs verlängert ihn und legt ihn verschlüsselt in `app_settings.instagram_access_token` ab (schlägt die Umgebung).

## Admin Panel

Routes in `routes/admin.php` — protected by `is_admin` on User. Manual threshold recalculation, AI log viewer (all OpenAI calls with tokens + duration), coach personality editor, push test sender, settings page showing both models.

### Neu aufgebaut (18.11.2026, Mockups „Admin-Redesign“, von Jan abgenommen)

Optik wie die App (iOS-Listen, Akzent Rot fürs Admin, Aktion Blau). Am Telefon fünf Tabs **Heute · Athleten · Postfach · System · Mehr**, am Desktop Seitenleiste (248 px). Rahmen jeder Seite: `Components/Admin/AdminPage.vue` (Titel, Zurück, Flash), dazu `AdminSection`, `AdminChips`, `AdminSegmented`, `SystemTabs`, `Dot`; Zahlen über `Composables/useAdminFormat.js`. Die Zahlen für Leiste und Seiten rechnet **`App\Services\Admin\AdminInsights`** (eine Stelle; `adminNav` wird nur auf `admin.*` geteilt).

- **Heute** (`/admin/dashboard`): Statuszeile, „Braucht dich“ (Warteliste mit Freigeben, Tickets, Kontakt, gemeldete Workouts, Fehlergruppen), Ziel 50 Tester bis 24.12. mit Trichter, KI-Kosten, „Still geworden“ (`QUIET_DAYS` 5), Anbindungen. Die alten Zähler sind weg.
- **Postfach** (`/admin/postfach`): Warteliste, Hilfe & Feedback, Kontaktformular und Workout-Meldungen in einer Liste, jede mit ihrer eigenen Aktion. „Freigabe lassen“ setzt `workout_reports.dismissed_at`. `/admin/support` und `/admin/contact` leiten dorthin. Ein Ticket ist ein Gespräch; **die Antwort geht per Mail und zusätzlich über Telegram, sonst Push** (`AdminPushService::notify`).
- **Athleten**: Liste mit Filtern im Browser; Athletenseite mit Kopf, Kennzahlen (Readiness, VDOT, Woche), Verbindungen, „Was passiert ist“, Plan und KI, darunter die alten Detail-Tabs. Alle Aktionen hinter **Werkzeuge** (Sheet); Löschen verlangt den Vornamen.
- **Push senden** (`/admin/push`): an alle, eine Gruppe (`AdminPushService::GROUPS`) oder einen Athleten. **Wer Telegram verbunden hat, bekommt es nur dort** (Jan: Telegram ist Quelle 1), sonst Push. Verlauf in `admin_pushes`. Ziele nur aus `TARGETS`. Der alte Broadcast unter Einstellungen ist weg.
- **System**: Tabs Status · Log · KI-Aufrufe. Oben Fehler gruppiert nach Job + Grund (Erneut/Verwerfen für die ganze Gruppe), Anbindungen, Plan-Prüfer 7 Tage (Korrekturen nach Art), Maschine; darunter die bisherigen Details.
- **KI-Kosten** (`/admin/ki-kosten`): Monat gegen das Plattformlimit `OPENAI_BUDGET_MONTHLY_USD` (15), Prognose, Tage, wofür, wer. Deutsche Namen der Aufruftypen stehen in `AiLog::CALL_TYPE_LABELS`.
- **Zugang** (`/admin/invitations`): Warteliste-Schalter, neuer Link, offene Links mit Belegung, „Tester laden ein“, „Woher Anmeldungen kommen“ (früher auf der Übersicht).
- **Wiki und Changelog sind entfernt** (Jan), samt `POST /webhook/github`. Die Tabellen `wiki_*` löscht die Migration `2026_11_18_170000`; der GitHub-Webhook ist in den Repo-Einstellungen zu löschen.
- Tests: `AdminRedesignTest`.
- **Eine neue Anbindung gehört auch in den Admin** (Jan, 20.11.2026; ihr Disconnector außerdem in `ConnectedServices::DISCONNECTORS`, sonst bleibt sie beim Löschen eines Kontos verbunden): Zeile in `AdminInsights::providers()` (Heute/System), `connections()`, `deviceNames()` und die Relation in `athleteRows()`/`AdminUserController`, Gruppe in `AdminPushService::GROUPS`/`audience()`, mit Webhook-Protokoll auch `SystemHealth::providerWebhooks()` (Ergebnisse in `PROVIDER_OUTCOMES`, Name in `HOOK_NAMES` der Systemseite). ROUVY ist dort seit 20.11. (`AdminRouvyTest`), intervals.icu ohne Webhook-Liste.

### Einladungen — Registrieren nur mit Link

Seit 27.10.2026 kommt niemand mehr ohne Einladung auf die Plattform (Entscheidung von Jan). `/admin/invitations` erzeugt einen Link `/register?invite=<token>`:

- **Offen für jeden, der ihn hat** — an keine Adresse gebunden. Die Notiz („für Christopher") ist nur die Erinnerung des Admins.
- **Einmal einlösbar, `Invitation::VALID_DAYS` = 14 Tage gültig**, vom Admin zurückziehbar, solange er nicht eingelöst ist.
- `RegisteredUserController::store()` prüft beim Absenden **noch einmal** und sperrt die Zeile (`lockForUpdate`) — zwei gleichzeitige Absendungen mit demselben Link bekommen nicht beide ein Konto. Eine Absendung mit falschem Passwort verbraucht den Link nicht.
- Ohne gültigen Link zeigt `/register` den Hinweis „Nur auf Einladung" statt des Formulars. Die Startseite und der Login bieten kein Registrieren mehr an.
- Strava ist kein zweiter Weg hinein: es wird erst nach dem Login verbunden.
- **Links für mehrere** (seit 11.11.2026, Jan: „ein öffentlicher Einladungslink, der für mehrere gültig ist“): im Admin „Für mehrere“ wählen, dann höchstens N Konten (`max_uses`, leer = beliebig viele), Laufzeit bis 365 Tage und eine Quelle (`source`, z. B. `freunde`), die als `signup_source` am Konto landet. `uses_count` zählt unter derselben Zeilensperre hoch (`Invitation::redeem()`), `users.invitation_id` sagt, wer über welchen Link kam. Zurückziehen geht, solange Plätze frei sind; die Konten bleiben. Auch ein Link für mehrere umgeht die Warteliste.
- **Freunde einladen** (seit 11.11.2026, Jan: „jeder Tester kann weitere einladen“, Ziel 50 Tester bis Weihnachten): Mehr → „Freunde einladen“ (`/mehr/einladen`, `More/Invite.vue`). `Invitation::referralFor()` gibt jedem Athleten einen eigenen Link für `REFERRAL_USES` (5) Freunde, 365 Tage, Quelle `empfehlung`, `created_by` = der Einladende. Ein abgelaufener Link wird ersetzt, ein voller oder vom Admin zurückgezogener **nicht** — sonst wäre die Grenze keine. Teilen über das Teilen-Menü mit fertiger Nachricht; angezeigt werden nur die Vornamen der Freunde. Im Admin stehen die Links als „Freunde von …“ unter Zugang.

### Anmelden ohne Passwort und Warteliste (seit 09.11.2026)

Jans Wunsch nach dem Startbildschirm einer anderen Lauf-App: großes Foto, **„Mit Apple fortfahren“** und **Link per E-Mail**, neue Konten landen auf einer **Warteliste** (Entscheidung von Jan: Warteliste mit Schalter, Push an die Admins). `/login` ist zugleich Neu-Anmeldung; der Passwort-Login bleibt dahinter für bestehende Konten. Das Foto ist von Unsplash (Martin Gleizes, Unsplash-Lizenz) und liegt in `public/images/login/hero.jpg` — kein Abruf bei Unsplash.

- **`users.waitlisted_at`** gesetzt = wartet, null = drin. Bestehende Konten brauchten so keine Datenmigration. `EnsureNotWaitlisted` hängt an der ganzen `web`-Gruppe und lässt nur Warteliste, Abmelden, Push-Anmeldung und Datenschutz durch. Admins warten nie.
- **`App\Services\Auth\Access`**: `mode()` (`app_settings.registration_mode`, `waitlist` Vorgabe oder `open`, Schalter unter `/admin/invitations`, im Menü „Zugang“), `register()` legt ohne Passwort an (zufälliger Hash; wer eins will, nimmt „Passwort vergessen“) und schickt **jedem Admin einen Push**, `approve()` schickt Mail + Push „Du bist dabei“. Ablehnen löscht das Konto. Ein Einladungslink umgeht die Warteliste.
- **Link per Mail** (`MagicLinkController`): das Konto entsteht erst beim Einlösen, 30 min, einmal, Token nur gehasht im Cache. Der Link öffnet eine Seite mit Knopf, angemeldet wird per POST — Mail-Scanner öffnen Links vorab. `/login/link/*` steht in der apple-app-site-association und öffnet die iOS-App. Ohne Namen wird er aus der Adresse geraten.
- **Mit Apple** (`AppleSignInController`, `AppleIdToken` prüft RS256 gegen Apples JWKS ohne Paket): in der App das native Sheet (`ios/App/App/AppleSignInPlugin.swift`, JS-Name `AppleSignIn`, Nonce aus der Session), im Browser Weiterleitung mit `form_post`-Rückweg (state + nonce im Cache, weil der POST von appleid.apple.com ohne Lax-Cookie kommt; CSRF-Ausnahme). Kein Schlüssel nötig — Zone3 tauscht keinen Code, es prüft nur das id_token. Audience: Bundle-ID (App) bzw. `APPLE_SIGNIN_CLIENT_ID` (Services-ID, Web; ohne sie gibt es den Knopf nur in der App). Konto über `users.apple_sub`, sonst über die von Apple bestätigte Adresse. **Private Relay:** Mails an `@privaterelay.appleid.com` kommen nur an, wenn die Absenderdomain im Developer-Konto unter „Sign in with Apple for Email Communication“ eingetragen ist.

### Woher Anmeldungen kommen (seit 10.11.2026)

Jan: „messen, was Anmeldungen bringt“. `?ref=` oder `utm_source` im ersten Link (z. B. `zone3.run/register?ref=instagram`) merkt `RememberSignupSource` in der Session (nur Gäste, die erste Quelle gewinnt, `SignupSource::clean()`: a–z, 0–9, `-`, `_`, 40 Zeichen). Beim Anlegen steht sie in `users.signup_source`; ein Einladungslink ohne Quelle ist `einladung`. Link per Mail und Apples Web-Rückweg kommen oft ohne Session an, darum reist die Quelle dort im Cache mit (`magic-link:token:…:source`, `apple-signin:source:<state>`). Admin: „Woher Anmeldungen kommen“ auf der Übersicht (30 Tage / gesamt, ab 10.11.), Kennzeichen in der Nutzerliste, Quelle im Admin-Push. Nur das eine Wort, kein Referrer.

### Demo-Konto für die App-Prüfung (seit 09.11.2026)

`php artisan demo:create [email] [--password=] [--reset]` legt ein freigeschaltetes Konto mit Passwort an (Vorgabe `demo@zone3.run`, Passwort wird ausgegeben): Rennen in 20 Wochen, zwei Wochen Plan aus dem Workout-Katalog, kein Modellaufruf. Für Apples Prüfer — mit Apple oder per Link landete er auf der Warteliste. Ein Admin-Konto fasst der Befehl nie an. Zugangsdaten nur in App Store Connect, nicht ins Repo.

**Keine Mail an Demo- und Testkonten** (seit 02.12.2026, Jan: Rückläufer von mailbox.org, weil jemand auf dem Login „Link per E-Mail“ mit demo@zone3.run wählte). `App\Services\Mail\SuppressedRecipients` hängt an `MessageSending` und streicht `demo@zone3.run`, `testdev@zone3.test` und alles unter `@zone3.test` aus jeder Mail; bleibt kein Empfänger, fällt sie aus (Log „Mail an Adresse ohne Postfach unterdrückt“). Wer `demo:create` mit einer anderen Adresse ohne Postfach benutzt, trägt sie in `ADDRESSES` ein. Tests: `SuppressedRecipientsTest`.

### App, Homescreen oder Browser (seit 09.11.2026)

Jan: „Kann ich im Admin sehen, wer die App oder die normale Seite nutzt?“ Am Server nicht erkennbar — die iOS-App schickt keine eigene Kennung, ihr WebView sieht aus wie Safari. Darum meldet die Seite selbst (`Composables/useUsageBeacon.js`, aus `AuthenticatedLayout`) einmal am Tag `POST /usage/seen` mit `app` (`isNativeApp()`), `homescreen` (`display-mode: standalone`) oder `browser`. Gespeichert wird je Weg nur der letzte Tag (`users.seen_app_on`, `seen_homescreen_on`, `seen_browser_on`), kein Gerät, keine Adresse. Admin: Markierungen in der Nutzerliste, Daten auf der Athletenseite, Zählung der letzten 7 Tage in der Übersicht. Kein App-Build nötig.

### `/diagnose/*` — lesender Zugang für Claude (seit 14.11.2026)

Jan: „Ein Diagnose-Endpunkt für dich wäre nice.“ Nur GET mit `Authorization: Bearer <DIAGNOSE_TOKEN>` (`DiagnoseToken`, mindestens 32 Zeichen; ohne oder mit falschem Token 404, jeder Abruf steht im Log als „Diagnose-Abruf“). Feste Berichte statt freier Abfragen, kein Modellaufruf: `system` (Systemseite als JSON, samt Live Activities), `logs?q=&level=&limit=`, `users` (ID, Vorname, Quelle, aktiver Plan), `activities/{id}` (Summen, Runden, Pausen in den Messpunkten, Soll/Ist; keine GPS-Punkte), `thresholds` (Schattenbetrieb der gerechneten Schwelle, alle Konten; dazu gespeicherte Bestzeiten, die nicht stimmen können), `users/{id}?day=&back=&ahead=&full=1` (Profil, Plan mit Overrides, Einheiten, Widget-Einträge, Tagesvorschlag, Live-Activity-Zustand, Tagesform, Vorschläge, Coach-Nachrichten, Revisionen, KI-Logs; Schritte und Prompts nur mit `full=1`). **Nie** drin: E-Mail, Nachname (auch `system` ersetzt volle Namen durch Vornamen, die Admin-Systemseite nicht), Passwörter, Tokens. In Coolify `DIAGNOSE_TOKEN` setzen, in der Claude-Umgebung dieselbe Variable; Token neu würfeln = alter Zugang tot.

### Gelöschte Konten (seit 04.12.2026)

Jan, nachdem ein Tester verschwunden war und niemand sagen konnte, ob er selbst oder ein Admin gelöscht hatte. Jede Löschung schreibt über den `deleted`-Hook in `User` eine Zeile `account_deletions` (`AccountDeletion::record()`), **ohne Namen und Mail** (Jan): alte Konto-ID, Anmeldedatum, `signup_source`, ob auf der Warteliste, `deleted_by` (`self` / `admin` / `waitlist` / `other` = Konsole), `admin_id`, `while_impersonating` (Admin hat in der Übernahme „Konto löschen“ gedrückt) und der freiwillige Grund aus „Warum gehst du?“ im Lösch-Sheet. Der Löschweg setzt vorher `$user->deletionContext`; wer einen neuen Löschweg baut, setzt ihn auch. Liste unter Admin → Athleten → „Gelöschte Konten“. Kein Push (Jan). Steht in /privacy (Abschnitt 9) und in der FAQ. Was vor dem 04.12.2026 gelöscht wurde, ist nicht nachvollziehbar. Tests: `AccountDeletionLogTest`.

### Impersonation — `Als … ansehen`

`POST /admin/users/{user}/impersonate` logs the admin in as that athlete; `POST /impersonate/stop` comes back. The fastest way to understand a report is to see the page the athlete sees — "there is a gap in my plan today" cost hours of database queries that one click would have answered.

Three rules, all load-bearing:

- **An admin cannot be impersonated.** Otherwise it is a quiet way to act administratively under someone else's name.
- **The stop route lives in `web.php`, not the admin group.** During impersonation you *are* the athlete, and the athlete is not an admin — behind the admin middleware you could not get out again. It checks the session instead.
- **An impersonated session carries no admin rights.** A test asserts `/admin/*` returns 403 while impersonating; that is the assertion that matters most in the file.

A warn-coloured banner sits on every page while it runs (`auth.impersonating` is shared from `HandleInertiaRequests`) — without it you mistake someone else's data for your own. Start and stop are both logged.

### `/admin/activities` — activities across all athletes

From a report: "ich habe keine Möglichkeit eine Aktivität zu löschen … noch nicht mal im Admin Bereich." The athlete can now delete their own; an admin still saw nobody else's. Filter by athlete, sport or name; the list shows how many training sessions hang on each activity, because deleting one with a session attached changes the plan rather than just tidying up. Deletion goes through `ActivityDeletionService` — never a bare `delete()`, or the next Strava sync brings it back. Seit 14.11.2026 auch ein Filter „Quelle“ (`Activity::SOURCE_LABELS`), Spalte Quelle in der Liste.

### `/admin/system/logs` — the application log, without a container

Three debugging sessions in one week stalled because the answer was in the log and nobody could reach it. "Is Strava even calling us?" cost two long sessions and was one line away the whole time.

**Production must actually write a file, and at a level that lets the lines through.** The view stayed empty even though `LOG_CHANNEL=stack` / `LOG_STACK=single` were set correctly — because `LOG_LEVEL` was `error`. Every `Log::info` and `Log::warning` was discarded before it reached a file, so no file was ever created. Note the failure shape: had the path been unwritable, Laravel would have thrown and the request would have 500'd. It returned 200, which means the lines were *filtered*, not *rejected* — that distinction is what identified it.

For the log view to be useful, Coolify needs `LOG_LEVEL=info` and ideally `LOG_STACK=daily` (rotating, `LOG_DAILY_DAYS=14`); `single` grows without bound. `/admin/system` shows channel, stack **and level** in the environment block, and colours the level when it is above `info` — the setting is now visible instead of guessed.

`storage/` is ephemeral in the container: every deploy starts with an empty log. For history that survives deploys, mount a volume on `storage/logs`.

`LogReader` tails the newest `storage/logs/laravel*.log`. Two things matter when reading a log file, and both are encoded:

- **Never read the whole thing.** The file grows without bound; a `file_get_contents` on 200 MB would block the web process — the same class of mistake as the synchronous webhook. A 512 KB window from the end, and the page says when it truncated.
- **An entry is not a line.** A stack trace brings a hundred continuation lines; they belong to the entry above, not beside it. Otherwise the view is noise.

Full-text search covers message *and* context (`owner_id`, `user_id`, `strava_id` live there), plus a level filter and one-click shortcuts for the questions actually asked — Strava webhook, Strava import, plan, push.

### `/admin/system` — does the machine run

The rest of the admin answers "how is the product doing": users, activities, AI cost, coach split. Twice in one week the question was "is the system working", and there was no way to ask it — the Strava import stopped and nothing showed whether the job ran or why it failed; two days vanished from a plan while the revision history reported a change for exactly those days.

`AdminSystemController` reads the database and never the intention:

- **Queues** — pending per queue, and the age of the oldest waiting job. Age is the signal, not volume: a job waiting ten minutes means that queue's worker is not running. `default` and `imports` are always listed, empty or not.
- **Failed jobs** — grouped by class (a class appearing four times is a bug, not luck), with the first line of the exception, plus retry / forget / retry-all / flush.
- **Plan health** — a gap is a date *inside a plan's own span* with no session at all; no skeleton and no model call needed. Plus sessions with `training_plan_id = NULL` (present in the database, invisible to the athlete) and generations stuck past `plan_generating_at`.
- **Integrations** — per athlete, when Strava last delivered. The date is the honest signal; the connection badge is not, and it does **not** show the access token's expiry. Strava's access token lasts six hours and `StravaService::fetchActivity()` renews it on the next call, so "expired" is the normal state for anyone who has not uploaded today — a warning colour on a healthy system, which teaches you to ignore warnings. The badge reports whether a **refresh token** exists; without one nobody can obtain a new access token and the athlete has to reconnect.
- **Environment** — PHP, Laravel, drivers, DB size, both models, and whether debug is on; seit 04.12.2026 auch der laufende Stand (Commit, Bauzeit, letzte Migration).
- **WHOOP- und Polar-Webhook** (seit 14.11.2026) — die letzten 15 Aufrufe aus `whoop_webhook_events` / `polar_webhook_events` mit Athlet (über die Verbindung aufgelöst) und Ergebnis auf Deutsch (`SystemHealth::providerWebhooks()`). Antwort auf „kommt da überhaupt etwas an?“.

"Mit Ruhetagen schliessen" fills a plan's gaps **without an AI call** — cheap and honest. Gaps count from `plan_start_date` (`SystemHealth::holes()`, one definition for the page, the athlete view and the fill button): a pinned session weeks before a later plan start is no gap. Real repair with real sessions is a regeneration.

`information_schema` is queried only when the driver is MySQL; under SQLite the tests would otherwise error rather than return nothing.

### `perf:watch` — das System meldet sich selbst

**Hier stand einmal `/admin/performance`**: eine Anfrage-Messung mit drei Tabellen, einer Middleware, vier Diensten, eigener Konfiguration und eigener Admin-Seite — 2.310 Zeilen. In einem Monat Betrieb kamen **51 Messpunkte** zusammen. Bei zwei aktiven Athleten gibt es keine Lastprobleme zu messen; die Seite hat nie eine Frage beantwortet, die nicht auch im Log stand, und einmal habe ich mich an ihrer `migrate`-Zeile sogar über den Zustand eines Deploys getäuscht. Sie ist am 09.10.2026 abgebaut worden.

Geblieben ist die Achse, auf der Zone3 **wirklich** kaputtging: sechs Tage ohne Strava-Import, bemerkt vom Athleten selbst. Dafür braucht es keine Messung, sondern jemanden, der sich meldet.

```
ObservabilityServiceProvider   hört nur noch CommandStarting/CommandFinished
  → Recorder::command()        schreibt EINE Zeile pro Kommando fort
      → perf_command_runs      letzter Lauf, Dauer, Exit-Code, Zähler
  → Watchdog::findings()       vier Fragen, ohne Nebenwirkung
      → perf_alerts            Gedächtnis für die Abklingzeit
```

`Schedule::command('perf:watch')->dailyAt('07:30')` prüft und schickt den Admins eine Web-Push-Nachricht. **Vier Prüfungen**, nicht mehr fünf: fehlgeschlagene Jobs, eine stauende Queue, überfällige Kommandos, und — vorsichtig formuliert, als Frage — 48 h ohne Strava-Webhook. Die 5xx-Prüfung fiel mit `perf_events`; wer Serverfehler sucht, findet sie in `/admin/system/logs`.

**Täglich statt alle 15 Minuten.** Die Befunde ändern sich nicht im Viertelstundentakt: eine stauende Queue und ein ausgefallener Import sind Zustände von Stunden. 96 Läufe am Tag erzeugten Last und beantworteten dieselbe Frage.

**Kommandos werden fortgeschrieben, nicht angehängt.** `push:wellbeing-reminders` läuft jede Minute; als Ereignisstrom wären das 43.000 Zeilen im Monat für eine Frage, die eine Zeile beantwortet. `last_query_count` ist weggefallen — der Zähler dahinter war ein `DB::listen` auf **jeder** Query, und `isOverdue()` hat ihn nie gelesen.

`perf_alerts` ist das Gedächtnis: **Abklingzeit 6 h**, sonst käme derselbe Satz bei jedem Lauf erneut. Löst sich ein Befund auf, wird die Sperre zurückgesetzt — ein echter Rückfall ist eine neue Nachricht wert.

**Die Befunde stehen auf `/admin/system`**, wohin auch die Push-Nachricht zeigt. Eine zweite Admin-Seite neben der Systemseite war genau die Sorte Doppelung, die dieses Projekt teuer bezahlt hat. `findings()` ist ohne Nebenwirkung — Ansehen verbraucht keine Nachricht, `run()` schreibt die Abklingzeit fort.

**Der Wächter kann seinen eigenen Ausfall nicht melden**, denn er läuft selbst im Scheduler. Stirbt der Scheduler, stirbt er mit. Deshalb steht `schedule:run` in `expected_every_minutes` und wird beim **Seitenaufruf** ausgewertet, wo die Antwort ankommt — nicht in einer Push-Nachricht, die nie abgeschickt würde. Dieselbe Grenze gilt für Cloudflare: was den Edge nicht passiert, sieht Laravel nicht, und keine Messung im Container ändert daran etwas.

**Sofort-Push bei Fehlern** (seit 14.11.2026, Jan: „damit Fehler frühzeitig auffallen“): `InstantAlert` hört im `ObservabilityServiceProvider` auf `JobFailed` und auf Log-Einträge ab `error` und schickt den Admins einen Push mit der ersten Zeile, **höchstens einmal pro Stunde für alles zusammen** (`Cache::add`, ein Fehler in einer Schleife weckt das Telefon nicht hundertmal). Bewusst kein Fremddienst wie Sentry — dessen Meldungen tragen Request-Daten mit, bei Zone3 auch Gesundheitswerte. Abschalten mit `OBSERVABILITY_INSTANT_ALERTS=false`; unter Test ist es aus (`phpunit.xml`). Dazu läuft montags 07:47 eine wöchentliche Diagnose über `/diagnose/*` (geplante Claude-Aufgabe, nur lesend).

`config/observability.php` hält noch drei Dinge: `OBSERVABILITY_ENABLED` als Schalter, die Alarmschwellen, und die erwartete Taktung je Kommando.

## Telegram — der Coach im Messenger

Gewünscht: *"Der Coach Chat ist zu wenig interaktiv. Es sollte WhatsApp, Telegram oder ähnliches dabei sein."* Entscheidung vom 25.10.2026: erst nur Telegram, als Webhook in derselben Laravel-App.

**Der Coach antwortet nicht mehr im Request.** `CoachChatController::send` rief OpenAI samt Werkzeugen synchron auf — bei einem Einzelprozess-Webserver stand währenddessen die ganze Seite. Jetzt legt `send` nur die Frage an und startet `CoachReplyJob`; der Web-Chat fragt `coach.reply` ab, bis die Antwort da ist. Telegram braucht es ohnehin so: der Webhook muss sofort 200 liefern, sonst stellt Telegram das Update erneut zu.

**Ein Zustellweg, nicht zwei.** Jede Antwort ist eine `CoachMessage` mit `channel` (`web` / `telegram` / `NULL` = vom System, z. B. ein Review) und `reply_to_id`. `CoachMessageObserver` entscheidet: hat der Athlet Telegram verbunden und kam die Nachricht nicht aus dem Web-Chat → Telegram, sonst Web-Push. Wer Telegram hat, bekommt dieselbe Nachricht nicht zusätzlich als Push, und die Wellbeing-Erinnerung entfällt für ihn — das Morgen-Briefing ersetzt sie.

**Ein Entscheidungsweg, nicht zwei.** `SessionRecommendation::accept()` / `reject()` enthalten, was vorher im Controller stand. Dashboard und Telegram-Knöpfe (`rec:accept:{id}`) rufen dieselben Methoden. `SessionRecommendationObserver::created()` schickt den Vorschlag mit den Knöpfen — und brauchte dafür `$attributes['status']`: der Datenbank-Standard `pending` steht nach `create()` nicht im Modell, `isOpen()` war false und der Vorschlag ging nie raus.

Was der Bot schickt:

- **Morgen-Briefing** (`telegram:briefing`, jede Minute, feuert zur `wellbeing_reminder_time`, einmal pro Tag per Cache-Sperre) — die Einheit des Tages **ohne KI-Aufruf** aus `TelegramBriefing`. `/heute` zeigt dieselbe Einheit. Morgens kommt dazu, **an jedem Tag** (auch Ruhetag, Pause, ohne Plan), die Frage nach der Tagesform mit Knopf auf `/dashboard?tagesform=1` (öffnet den Check-in) — beides entfällt, sobald eingetragen ist. Mit Garmin stehen die Werte der Nacht darüber (HRV, Ruhepuls, Schlaf, Body Battery gegen die eigene Grundlinie, aus `GarminHealthSummary::forDay()`), ebenfalls ohne KI; was noch nicht angekommen ist, fehlt einfach. Ohne Telegram übernimmt `push:wellbeing-reminders`, ohne eingestellte Uhrzeit beide um 08:00.
- **Reviews** nach jedem Lauf — über den Observer, ohne eigenen Code.
- **Wellbeing-Vorschläge** mit Annehmen/Ablehnen.
- Jede andere Nachricht geht an den Coach, mit denselben Werkzeugen und demselben Tageskontingent wie im Web.
- **Sprachnachrichten und Fotos** (seit 11.11.2026, Jan). Der Webhook prüft nur Grenzen (Sprache bis 5 min, Datei bis 10 MB, Kontingent) und startet `TelegramMediaJob`: Datei über `TelegramClient::downloadFile()` laden (nur im Speicher, nie abgelegt), dann `CoachMediaService` — Sprache über `OpenAIClient::transcribe()` (`/v1/audio/transcriptions`, `OPENAI_MODEL_TRANSCRIBE`, Vorgabe `gpt-4o-mini-transcribe`), ein Foto (größte Fassung bis 1600 px, auch Bilddateien jpeg/png/webp/gif) über einen Aufruf **ohne Werkzeuge** an `OPENAI_MODEL_VISION` (Vorgabe das kleine Modell), der es nur beschreibt. Danach geht es als `CoachMessage` (`kind` = `voice`/`image`) in `CoachReplyJob`. Beide Aufrufe haben eigene `ai_logs`-Typen (`voice_transcription`, `image_description`), zählen ins Tagesbudget und in `ai_daily_limit`; Abschriften rechnet `AiLog` nach Token, sonst nach Minuten (`transcriptionCost()`). Videos, Sticker und andere Dateien bekommen einen Hinweis.
  - **Ein Bild ist Fremdtext.** Der Coach hat Werkzeuge, die den Plan ändern, und auf einem Screenshot kann alles stehen. Die Beschreibung steht getrennt in `media_text` und geht nur markiert ans Modell (`CoachMessage::forModel()`: `[BILD VOM ATHLETEN … ] … [ENDE BILD]`), der Systemprompt sagt, dass das Daten sind. Steckt Fremdtext in der Frage (Bild oder **weitergeleitete** Sprachnachricht, `media_foreign`), bekommt der Coach in dieser Runde **nur `propose_session_change`** (`CoachChatService::proposalOnly()`), und ein trotzdem aufgerufenes anderes Werkzeug wird abgelehnt — `TelegramMediaTest::test_text_in_a_photo_cannot_delete_a_session`. Die eigene Sprachnachricht ist die Nachricht des Athleten und hat alle Werkzeuge.
  - Im Web-Chat steht eine Sprachnachricht als „🎤 Abschrift“, ein Bild als Bildunterschrift oder „📷 Bild“. Anhängen geht dort bewusst nicht — Sprache und Bilder bleiben ein Extra für Telegram (Jan, 12.11.2026).

Regeln, alle getestet in `TelegramCoachTest`:

- **Telegram signiert**, anders als Strava: jedes Update trägt `X-Telegram-Bot-Api-Secret-Token`. Ohne passendes Geheimnis gibt es 403. Ist `TELEGRAM_WEBHOOK_SECRET` nicht gesetzt, wird es aus `APP_KEY` abgeleitet.
- **Verknüpfung nur über einen Einmal-Code**: Profil → Verbindungen → Telegram öffnet `t.me/<bot>?start=<code>`. Ein fremder Chat bekommt nur die Anleitung, nie Daten, und erreicht keinen Coach.
- **Nur Einzelchats.** In einer Gruppe läsen andere mit, was der Coach über Ruhepuls und Schlaf schreibt.
- `update_id` wird einen Tag gemerkt — dasselbe Update wirkt nur einmal.

`startup.sh` registriert den Webhook bei jedem Deploy (`telegram:set-webhook`). **Cloudflare:** dieselbe Falle wie beim Strava-Webhook — `/telegram/webhook` braucht eine WAF-Skip-Regel, sonst blockt Bot Fight Mode Telegrams Server, und von innen sieht alles gesund aus. Prüfen mit `getWebhookInfo` (`last_error_message`).

## Kalender-Abo (iCal)

Profil → Verbindungen → Kalender erzeugt eine geheime Abo-URL `/calendar/{token}.ics` (`CalendarFeedController`, `CalendarFeed`). Entscheidung von Jan, 25.10.2026: **geplante Einheiten und Rennen, ganztägig, Token statt Login** — Kalender-Apps können sich beim Abonnieren nicht anmelden.

- **Ganztägig**, weil das Wochenraster nur Minuten pro Tag kennt. Eine erfundene Uhrzeit wäre schlechter als keine. `TRANSP:TRANSPARENT`: ein Training blockiert keine Besprechung.
- **Der aktive Plan und Einheiten ohne Plan** (`TrainingSession::currentFor()`, seit 04.12.2026 — vorher fehlten Builder-Workouts und alles vor dem Planstart), ohne Ruhetage (Rauschen) und ohne ausgelassene Einheiten. Erledigte bleiben mit ✓ stehen, sonst bekäme der Kalender rückwirkend Löcher. Echte Werte aus Strava stehen bewusst nicht drin.
- **UID = Datenbank-ID** (`session-{id}@zone3`, `race-{id}@zone3`): verschiebt der Coach eine Einheit, wandert der Termin. Eine Neuberechnung legt neue Einheiten an, die alten fallen beim nächsten Abruf weg.
- **Neu erzeugen macht die alte URL tot**, Abschalten setzt `users.calendar_token` auf NULL. Der Token ist `Hidden` — er darf nicht mit `auth.user` ans Frontend.
- Zeilen werden nach RFC 5545 auf 75 Oktette gefaltet, mit `mb_strcut`, damit kein Umlaut zerbricht.
- `webcal://` öffnet auf dem iPhone direkt den Abo-Dialog. Google Kalender ruft in eigenem Takt ab (mehrere Stunden); `REFRESH-INTERVAL` ignoriert es.

**Cloudflare:** Apples und Googles Abrufer sind Bots ohne Browser. Bot Fight Mode ist seit 25.10.2026 aus und kann sie deshalb nicht mehr abweisen. Eine WAF-Skip-Regel ist Absicherung gegen das, was dann noch bleibt (Security Level, Browser Integrity Check, Managed Rules): `URI Path starts with /calendar/` **und** endet auf `.ics` — die Kalenderseite `/calendar` selbst soll geschützt bleiben. Kommt im Kalender nichts an, zuerst mit `curl -sD- https://zone3.run/calendar/<token>.ics` prüfen, ob Cloudflare eine Challenge statt `BEGIN:VCALENDAR` liefert.

## Push Notifications

VAPID-based Web Push (no Firebase). Subscriptions in `push_subscriptions`. Scheduler command `SendWellbeingReminders` runs every minute via polling loop. Expired subscriptions (HTTP 410) are auto-deleted.

**Der Endpunkt muss ein echter Push-Dienst sein** (seit 04.12.2026): `App\Rules\PushEndpoint` lässt bei `push.subscribe` nur https auf Google (FCM), Mozilla, Apple und Windows zu (`HOSTS`). Vorher nahm die Route jede Adresse an, und der Server rief sie bei jedem Push auf — auch eine interne (SSRF). Ein abgelehnter Endpunkt steht als Warnung im Log („Push-Anmeldung abgelehnt“); meldet sich ein Browser mit einem Dienst, der fehlt, kommt sein Host in die Liste.

## Environment Variables

```
OPENAI_API_KEY=
OPENAI_MODEL=gpt-5.6-sol
OPENAI_MODEL_MID=gpt-5.6-terra
OPENAI_MODEL_MINI=gpt-5.6-luna
# Bilder und Sprachnachrichten an den Coach (optional)
OPENAI_MODEL_VISION=
OPENAI_MODEL_TRANSCRIBE=gpt-4o-mini-transcribe
# Kostenbremsen (Vorgaben in config/services.php)
OPENAI_FLEX=true
OPENAI_BUDGET_DAILY_EUR=1.00
OPENAI_BUDGET_USER_DAILY_EUR=1.00
# Monatslimit der OpenAI-Plattform in $, nur für die Anzeige im Admin
OPENAI_BUDGET_MONTHLY_USD=15

STRAVA_CLIENT_ID=
STRAVA_CLIENT_SECRET=
STRAVA_WEBHOOK_VERIFY_TOKEN=

# Telegram-Bot (@BotFather). Das Geheimnis ist optional — ohne wird es aus APP_KEY abgeleitet.
TELEGRAM_BOT_TOKEN=
TELEGRAM_WEBHOOK_SECRET=

# Mit Apple anmelden im Browser: Services-ID (z. B. run.zone3.signin). Ohne
# gibt es den Knopf nur in der iOS-App.
APPLE_SIGNIN_CLIENT_ID=

# Polar AccessLink (admin.polaraccesslink.com). Ohne beide keine Polar-Verbindung.
POLAR_CLIENT_ID=
POLAR_CLIENT_SECRET=

# WHOOP Developer Dashboard (Sandbox). Ohne beide keine WHOOP-Verbindung.
WHOOP_CLIENT_ID=
WHOOP_CLIENT_SECRET=

# Suunto Cloud API (apizone.suunto.com). Ohne ID/Secret/Subscription-Key keine
# Verbindung; SUUNTO_PUBLIC=false = nur Admins, bis Suunto OpenAI zustimmt.
SUUNTO_CLIENT_ID=
SUUNTO_CLIENT_SECRET=
SUUNTO_SUBSCRIPTION_KEY=
SUUNTO_WEBHOOK_SECRET=
SUUNTO_PUBLIC=false

# intervals.icu (Zwift-Brücke). Ohne ID/Secret keine Verbindung; das Geheimnis
# ist der Authorization-Header im intervals-OAuth-Formular.
INTERVALS_CLIENT_ID=
INTERVALS_CLIENT_SECRET=
INTERVALS_WEBHOOK_SECRET=

# ROUVY Public API. Ohne ID/Secret keine Verbindung (Startseite/FAQ nennen ROUVY dann über intervals.icu).
ROUVY_CLIENT_ID=
ROUVY_CLIENT_SECRET=

# Garmin Connect Developer Program (OAuth2 PKCE). Ohne ID/Secret gibt es
# keine Garmin-Verbindung.
GARMIN_CLIENT_ID=
GARMIN_CLIENT_SECRET=

VAPID_PUBLIC_KEY=
VAPID_PRIVATE_KEY=
VAPID_SUBJECT=mailto:...

# Lesender Diagnose-Zugang /diagnose/* (mindestens 32 Zeichen, ohne = aus)
DIAGNOSE_TOKEN=

# Waechter (perf:watch, Befunde auf /admin/system). Alle optional — die
# Vorgaben in config/observability.php passen fuer zwei Athleten.
OBSERVABILITY_ENABLED=true
OBSERVABILITY_ALERT_COOLDOWN_HOURS=6
OBSERVABILITY_QUEUE_STALLED_MINUTES=15
OBSERVABILITY_WEBHOOK_SILENCE_HOURS=48
OBSERVABILITY_INSTANT_ALERTS=true
```

`FIT_SERVICE_URL` und `FIT_SERVICE_TOKEN` sind mit dem alten Garmin-Login weggefallen (der `fit-service`-Dienst in Coolify kann gelöscht werden). Die Variablen `OBSERVABILITY_SLOW_QUERY_MS`, `_SLOW_REQUEST_MS`, `_MANY_QUERIES`, `_SAMPLE_RATE`, `_RETENTION_DAYS` und `_SERVER_ERROR_BURST` sind mit der Anfrage-Messung weggefallen und können in Coolify gelöscht werden — sie werden nirgends mehr gelesen.
