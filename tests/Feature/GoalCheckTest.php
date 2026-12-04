<?php

namespace Tests\Feature;

use App\Http\Controllers\GoalCheckController;
use App\Models\Activity;
use App\Models\Event;
use App\Models\User;
use App\Services\GoalCheckService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Ein Trainingsplan steht auf der Annahme, dass das Ziel erreichbar ist.
 * Nachgerechnet hat das bisher niemand — die Zahl wurde beim Anlegen des
 * Events eingetragen und dann monatelang durchgezogen.
 *
 * Der Kern der Prüfung: sie steht auf zwei Beinen. Die Prognose aus der
 * Schwellenpace beschreibt das Tempo, nicht die Fähigkeit, es über die
 * Distanz zu halten. Ein Läufer mit 4:22 Schwellenpace und 25
 * Wochenkilometern bekommt 3:26 als Marathonprognose — als Tempoaussage
 * richtig, als Rennaussage falsch.
 */
class GoalCheckTest extends TestCase
{
    use RefreshDatabase;

    private int $seq = 910000;

    /**
     * Eine feste Gegenwart: seit die Prüfung die Leiter der langen Läufe
     * fragt, hängt das Ergebnis an Wochengrenzen. Mit der echten Uhr fiele
     * ein Fall an einem Sonntag anders aus als an einem Montag.
     */
    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-02 10:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /**
     * Schwelle 4:35 → VDOT 45,6 → Marathon 3:26. Bis zur Umstellung auf
     * Daniels war das 4:22 (× 1,12); die Fälle unten sind um 3:26 gebaut.
     */
    private function athlete(float $thresholdPace = 4 + 35 / 60): User
    {
        $user = User::factory()->create(['onboarding_completed_at' => now()]);
        $user->runnerProfile()->create(['threshold_speed' => $thresholdPace]);

        return $user->refresh();
    }

    /** Volle Wochen mit gleichmäßigem Umfang, damit der Schnitt eindeutig ist. */
    private function weeklyVolume(User $user, float $kmPerWeek, float $longest): void
    {
        $monday = CarbonImmutable::today()->startOfWeek();

        for ($w = 1; $w <= 4; $w++) {
            $start = $monday->subWeeks($w);
            Activity::create([
                'user_id' => $user->id, 'strava_id' => $this->seq++, 'name' => 'Lang', 'type' => 'Run',
                'distance' => $longest * 1000, 'moving_time' => 3600, 'elapsed_time' => 3600,
                'start_date' => $start,
            ]);
            $rest = max(0, $kmPerWeek - $longest);
            if ($rest > 0) {
                Activity::create([
                    'user_id' => $user->id, 'strava_id' => $this->seq++, 'name' => 'Rest', 'type' => 'Run',
                    'distance' => $rest * 1000, 'moving_time' => 3600, 'elapsed_time' => 3600,
                    'start_date' => $start->addDay(),
                ]);
            }
        }
    }

    private function marathon(User $user, int $h, int $m, int $daysUntil = 60): Event
    {
        return $this->race($user, 'marathon', $h, $m, $daysUntil);
    }

    /**
     * Ein Ziel, das seit einem Monat steht. Ein frisch eingetragenes prüft
     * die erste Woche niemand ({@see test_a_fresh_goal_gets_a_week_of_quiet}).
     */
    private function race(User $user, string $distance, int $h, int $m, int $daysUntil, int $ageDays = 30): Event
    {
        $event = Event::create([
            'user_id' => $user->id, 'name' => 'Berlin Marathon',
            'event_date' => now()->addDays($daysUntil),
            'race_distance' => $distance, 'priority' => 'A',
            'target_time_hours' => $h, 'target_time_minutes' => $m,
        ]);

        $event->forceFill(['created_at' => now()->subDays($ageDays)])->save();

        return $event;
    }

    /**
     * Mehrere Läufe je Woche, für Fälle, in denen der längste Lauf und der
     * Wochenumfang getrennt stimmen müssen.
     *
     * @param  list<float>  $runs  Kilometer der Läufe einer Woche
     */
    private function weeksOf(User $user, array $runs, int $weeks = 4): void
    {
        $monday = CarbonImmutable::today()->startOfWeek();

        for ($w = 1; $w <= $weeks; $w++) {
            foreach ($runs as $i => $km) {
                Activity::create([
                    'user_id' => $user->id, 'strava_id' => $this->seq++, 'name' => 'Lauf', 'type' => 'Run',
                    'distance' => $km * 1000, 'moving_time' => (int) ($km * 330), 'elapsed_time' => (int) ($km * 330),
                    'start_date' => $monday->subWeeks($w)->addDays($i)->setTime(8, 0),
                ]);
            }
        }
    }

    private function check(User $user, Event $event): ?array
    {
        return app(GoalCheckService::class)->forEvent($user->fresh(), $event->fresh());
    }

    // ── Der Fall, für den es die Prüfung gibt ────────────────────────────

    /**
     * Tempo trägt, Unterbau nicht. Eine Prüfung, die nur die Prognose
     * hochrechnet, würde hier „passt schon" sagen — mit einer Zahl, die
     * Sicherheit vortäuscht.
     */
    public function test_pace_carries_the_goal_but_the_base_does_not(): void
    {
        $user = $this->athlete();            // Schwelle 4:22 → Prognose 3:26
        $this->weeklyVolume($user, 25, 16);  // 25 km/Woche, längster 16 km
        $event = $this->marathon($user, 3, 30);

        $check = $this->check($user, $event);

        $this->assertNotNull($check);
        $this->assertSame('pace_ok_base_thin', $check['kind']);
        $this->assertSame('warn', $check['status']['tone']);
        $this->assertSame(['Tempo', 'Umfang'], array_column($check['rows'], 'label'));
        $this->assertSame('ok', $check['rows'][0]['tone'], 'Das Tempo passt, und das steht auch da');
        $this->assertSame('warn', $check['rows'][1]['tone']);
        $this->assertStringContainsString('25 km pro Woche', $check['rows'][1]['text'], 'Die Zahl gehört in die Begründung');
        $this->assertNotNull($check['suggested'], 'Es braucht einen konkreten Vorschlag, nicht nur „langsamer"');
    }

    /**
     * Der Fehler, der die Prüfung am 04.12.2026 umgebaut hat: Ziel 1:45,
     * Form für 1:42:58, und der gefüllte Knopf hieß „Ziel 1:50". Trägt die
     * Form das Ziel, schlägt der Hauptknopf nie ein langsameres vor — er
     * lässt das Ziel stehen, und das Anpassen steht daneben.
     */
    public function test_the_main_button_never_offers_a_slower_goal_when_the_pace_fits(): void
    {
        $user = $this->athlete();
        $this->weeklyVolume($user, 25, 16);

        $check = $this->check($user, $this->marathon($user, 3, 30));

        $this->assertSame('pace_ok_base_thin', $check['kind']);
        $this->assertSame(['action' => 'confirm', 'label' => '3:30 behalten'], $check['primary']);
        $this->assertSame(['action' => 'edit', 'label' => 'Ziel anpassen'], $check['secondary']);
    }

    // ── Die Ausdauer misst gegen den Plan ────────────────────────────────

    /**
     * Heute dünn, aber der Plan bringt den langen Lauf rechtzeitig auf die
     * nötige Länge: das ist ein Weg, kein Urteil. Grün, ohne Vorschlag.
     */
    public function test_a_thin_base_the_plan_builds_in_time_is_good_news(): void
    {
        $user = $this->athlete();
        $this->weeksOf($user, [12, 8, 7]);                // 27 km/Woche, längster 12 km
        $event = $this->race($user, 'half_marathon', 1, 40, daysUntil: 140);

        $check = $this->check($user, $event);

        $this->assertNotNull($check);
        $this->assertSame('base_building', $check['kind']);
        $this->assertSame(['tone' => 'ok', 'label' => 'Ziel passt'], $check['status']);
        $this->assertSame('1:40 ist drin. Jetzt kommt die Ausdauer.', $check['headline']);
        $this->assertStringContainsString('Der Plan baut das bis zum Rennen auf', $check['rows'][1]['text']);
        $this->assertStringContainsString('20 km', $check['rows'][1]['text'], 'Die Länge aus der Leiter, nicht eine erfundene');
        $this->assertNull($check['suggested'], 'Kein langsameres Ziel, wenn alles passt');
        $this->assertSame('confirm', $check['primary']['action']);
        $this->assertNull($check['secondary']);
    }

    /** Die gute Nachricht kommt einmal je Ziel, nicht alle vier Wochen. */
    public function test_the_good_news_is_told_once(): void
    {
        $user = $this->athlete();
        $this->weeksOf($user, [12, 8, 7]);
        $event = $this->race($user, 'half_marathon', 1, 40, daysUntil: 140);

        $event->update(['goal_confirmed_at' => now()->subWeeks(6)]);

        $this->assertNull($this->check($user, $event));
    }

    /**
     * Der längste Trainingstag der Woche hat 85 Minuten: dann erreicht die
     * Leiter ihr eigenes Ziel, aber nicht das der Distanz. Das lässt sich
     * nicht wegtrainieren, und die Karte sagt, woran es liegt.
     */
    public function test_a_short_longest_day_is_named_as_the_reason(): void
    {
        $user = $this->athlete();
        $user->runnerProfile->update(['weekly_availability' => [
            'tuesday'  => ['available' => true, 'duration_min' => 45],
            'thursday' => ['available' => true, 'duration_min' => 45],
            'sunday'   => ['available' => true, 'duration_min' => 85],
        ]]);
        $this->weeksOf($user, [12, 8, 7]);
        $event = $this->race($user, 'half_marathon', 1, 40, daysUntil: 140);

        $check = $this->check($user, $event);

        $this->assertSame('pace_ok_base_thin', $check['kind']);
        $this->assertStringContainsString('85 Minuten', $check['rows'][1]['text']);
        $this->assertStringContainsString('Athletenprofil', $check['rows'][1]['text']);
        $this->assertSame('confirm', $check['primary']['action']);
    }

    /**
     * Zu ehrgeizig, aber der Plan baut die Ausdauer auf: der Vorschlag ist
     * die heutige Form, ohne Aufschlag. Vorher stand er fünf Minuten
     * langsamer da, als der Athlet heute laufen könnte.
     */
    public function test_the_suggestion_carries_no_penalty_for_a_base_the_plan_builds(): void
    {
        $user = $this->athlete();                          // Halbmarathon heute rund 1:39
        $this->weeksOf($user, [12, 8, 7]);
        $event = $this->race($user, 'half_marathon', 1, 30, daysUntil: 140);

        $check = $this->check($user, $event);

        $this->assertSame('too_ambitious', $check['kind']);
        $this->assertSame('1:40', $check['suggested']);
        $this->assertSame(['action' => 'edit', 'label' => 'Ziel 1:40 nehmen'], $check['primary']);
        $this->assertSame(['action' => 'confirm', 'label' => '1:30 behalten'], $check['secondary']);
        $this->assertStringStartsWith('Für 1:30 fehlen dir heute ', $check['headline']);
    }

    /** Für eine Auskunft klingelt kein Telefon, für eine Frage schon. */
    public function test_the_good_news_sends_no_push(): void
    {
        $building = $this->athlete();
        $this->weeksOf($building, [12, 8, 7]);
        $this->race($building, 'half_marathon', 1, 40, daysUntil: 140);

        $asking = $this->athlete();
        $this->weeklyVolume($asking, 25, 16);
        $this->marathon($asking, 3, 30);

        foreach ([$building, $asking] as $user) {
            $user->forceFill(['push_notifications_enabled' => true])->save();
            \App\Models\PushSubscription::create(['user_id' => $user->id, 'kind' => 'apns', 'endpoint' => "token-{$user->id}"]);
        }

        $this->mock(\App\Services\WebPushService::class)
            ->shouldReceive('sendToUser')
            ->once()
            ->withArgs(fn (User $to) => $to->id === $asking->id);

        $this->artisan('push:goal-check')->assertSuccessful();
    }

    // ── Nicht am ersten Tag ──────────────────────────────────────────────

    /**
     * Wer sich gerade angemeldet hat, bekam am ersten Tag „Passt deine
     * Zielzeit noch?". Ein Ziel wird erst nach einer Woche geprüft.
     */
    public function test_a_fresh_goal_gets_a_week_of_quiet(): void
    {
        $user = $this->athlete();
        $this->weeklyVolume($user, 25, 16);

        $fresh = $this->race($user, 'marathon', 3, 30, daysUntil: 60, ageDays: 3);
        $this->assertNull($this->check($user, $fresh));

        $fresh->forceFill(['created_at' => now()->subDays(7)])->save();
        $this->assertNotNull($this->check($user, $fresh));
    }

    /** Aus ein, zwei Läufen ist jedes Urteil geraten. */
    public function test_two_runs_are_not_enough_for_a_verdict(): void
    {
        $user   = $this->athlete();
        $monday = CarbonImmutable::today()->startOfWeek();

        foreach ([1, 2] as $w) {
            Activity::create([
                'user_id' => $user->id, 'strava_id' => $this->seq++, 'name' => 'Lauf', 'type' => 'Run',
                'distance' => 10000, 'moving_time' => 3300, 'elapsed_time' => 3300,
                'start_date' => $monday->subWeeks($w),
            ]);
        }

        $event = $this->marathon($user, 3, 30);
        $this->assertNull($this->check($user, $event));

        Activity::create([
            'user_id' => $user->id, 'strava_id' => $this->seq++, 'name' => 'Lauf', 'type' => 'Run',
            'distance' => 10000, 'moving_time' => 3300, 'elapsed_time' => 3300,
            'start_date' => $monday->subWeeks(3),
        ]);
        $this->assertNotNull($this->check($user, $event));
    }

    /**
     * Der Grund, warum der Median zaehlt und nicht der Mittelwert: drei ruhige
     * Wochen plus ein Backyard ergeben einen Schnitt, der einen Unterbau
     * vortaeuscht, den es nicht gibt.
     */
    public function test_one_huge_week_does_not_fake_a_base(): void
    {
        $user   = $this->athlete();
        $monday = CarbonImmutable::today()->startOfWeek();

        // Drei Alltagswochen um 25 km …
        foreach ([1, 2, 3] as $w) {
            Activity::create([
                'user_id' => $user->id, 'strava_id' => $this->seq++, 'name' => 'Woche', 'type' => 'Run',
                'distance' => 25000, 'moving_time' => 9000, 'elapsed_time' => 9000,
                'start_date' => $monday->subWeeks($w),
            ]);
        }
        // … und ein einzelner Backyard über 69 km.
        Activity::create([
            'user_id' => $user->id, 'strava_id' => $this->seq++, 'name' => 'Backyard', 'type' => 'Run',
            'distance' => 69000, 'moving_time' => 36000, 'elapsed_time' => 36000,
            'start_date' => $monday->subWeeks(4),
        ]);

        $event = $this->marathon($user, 3, 30);
        $check = $this->check($user, $event);

        // Mittelwert wäre 36 km (60 %) und hätte geschwiegen; der Median ist
        // 25 km (42 %) und stellt die Frage.
        $this->assertNotNull($check, 'Ein einzelner grosser Tag ersetzt keine Wiederholung');
        $this->assertSame('pace_ok_base_thin', $check['kind']);
    }

    /**
     * Der Fall, an dem die Schwelle von 60 auf 70 Prozent gehoben wurde:
     * zwei ruhige Wochen, zwei Ausreisser. Der Median liegt bei 36,6 km und
     * damit bei 61 % der noetigen 60 — mit der alten Schwelle ein
     * Prozentpunkt zu viel, um zu fragen.
     */
    public function test_a_base_at_two_thirds_is_not_enough(): void
    {
        $user   = $this->athlete();
        $monday = CarbonImmutable::today()->startOfWeek();

        foreach ([[1, 22.9], [2, 24.1], [3, 49.0], [4, 81.0]] as [$w, $km]) {
            Activity::create([
                'user_id' => $user->id, 'strava_id' => $this->seq++, 'name' => 'Woche', 'type' => 'Run',
                'distance' => $km * 1000, 'moving_time' => 9000, 'elapsed_time' => 9000,
                'start_date' => $monday->subWeeks($w),
            ]);
        }

        $check = $this->check($user, $this->marathon($user, 3, 30));

        $this->assertNotNull($check, 'Median 36,6 km sind 61 % der noetigen 60 — das traegt keinen Marathon');
        $this->assertSame('pace_ok_base_thin', $check['kind']);
    }

    /**
     * Ein Vorschlag, der dem bestehenden Ziel entspricht, ist keiner.
     *
     * Der Aufschlag mass zuerst gegen 80 % Unterbau statt gegen 100, und
     * gerundet wurde nach dem Vergleich statt davor. Bei 61 % Unterbau kamen
     * so 2,9 % Aufschlag heraus — 3:32, gerundet 3:30, also exakt die
     * Zielzeit, die zur Debatte stand. Der Knopf haette "Auf 3:30 aendern"
     * geheissen.
     */
    public function test_the_suggestion_is_meaningfully_slower_than_the_goal(): void
    {
        $user   = $this->athlete();
        $monday = CarbonImmutable::today()->startOfWeek();

        foreach ([[1, 22.9], [2, 24.1], [3, 49.0], [4, 81.0]] as [$w, $km]) {
            Activity::create([
                'user_id' => $user->id, 'strava_id' => $this->seq++, 'name' => 'Woche', 'type' => 'Run',
                'distance' => $km * 1000, 'moving_time' => 9000, 'elapsed_time' => 9000,
                'start_date' => $monday->subWeeks($w),
            ]);
        }

        $check = $this->check($user, $this->marathon($user, 3, 30));

        $this->assertNotSame($check['target'], $check['suggested']);
        // Seit 04.12.2026 misst der Aufschlag am Renntag statt heute: der
        // lange Lauf kommt in den acht Wochen auf 21 statt 30 km.
        $this->assertSame('3:35', $check['suggested'], 'Prognose 3:26 plus Aufschlag fuer den langen Lauf, der bis zum Rennen fehlt');
    }

    /** Wer den Unterbau hat, wird nicht gefragt. */
    public function test_a_solid_base_with_matching_pace_asks_nothing(): void
    {
        $user = $this->athlete();
        $this->weeklyVolume($user, 65, 32);
        $event = $this->marathon($user, 3, 30);

        $this->assertNull($this->check($user, $event));
    }

    // ── Beide Richtungen ─────────────────────────────────────────────────

    public function test_an_unreachable_goal_is_flagged(): void
    {
        $user = $this->athlete();
        $this->weeklyVolume($user, 65, 32);
        $event = $this->marathon($user, 2, 50);   // deutlich schneller als 3:26

        $check = $this->check($user, $event);

        $this->assertSame('too_ambitious', $check['kind']);
        $this->assertNotNull($check['suggested']);
    }

    /** Das motivierendere Ende: die Daten tragen mehr, als der Athlet sich zutraut. */
    public function test_a_goal_that_sells_the_athlete_short_is_flagged(): void
    {
        $user = $this->athlete();
        $this->weeklyVolume($user, 65, 32);
        $event = $this->marathon($user, 5, 0);

        $check = $this->check($user, $event);

        $this->assertSame('too_conservative', $check['kind']);
        $this->assertSame('3:25', $check['suggested'], 'Vorgeschlagen wird die Prognose, auf fünf Minuten gerundet');
    }

    // ── Welches Rennen gemeint ist ───────────────────────────────────────

    /**
     * Ein kleineres Rennen zwischendurch darf die Frage nicht kapern.
     *
     * Zuerst nahm die Pruefung schlicht das naechste A- oder B-Event nach
     * Datum. Bei einem Athleten mit einem 5-km-Lauf neun Tage vor dem
     * Marathon pruefte sie damit die Zielzeit des 5ers — die passte, und
     * ueber den Marathon fiel kein Wort.
     */
    public function test_the_check_follows_the_active_plan_not_the_next_race(): void
    {
        $user = $this->athlete();
        $this->weeklyVolume($user, 25, 16);

        $marathon = $this->marathon($user, 3, 30, daysUntil: 40);

        // Ein B-Event davor, dessen Ziel voellig in Ordnung ist.
        Event::create([
            'user_id' => $user->id, 'name' => 'Sportcheck 5k', 'event_date' => now()->addDays(30),
            'race_distance' => '5km', 'priority' => 'B',
            'target_time_hours' => 0, 'target_time_minutes' => 20,
        ]);

        \App\Models\TrainingPlan::create([
            'user_id' => $user->id, 'event_id' => $marathon->id,
            'sessions' => [], 'is_active' => true,
        ]);

        $event = GoalCheckController::eventFor($user->fresh());

        $this->assertSame($marathon->id, $event->id, 'Gefragt wird nach dem Ziel, das den Plan bestimmt');
    }

    /** Ohne aktiven Plan zaehlt die Prioritaet vor dem Datum. */
    public function test_without_a_plan_the_a_event_wins(): void
    {
        $user = $this->athlete();
        $marathon = $this->marathon($user, 3, 30, daysUntil: 40);

        Event::create([
            'user_id' => $user->id, 'name' => 'Sportcheck 5k', 'event_date' => now()->addDays(30),
            'race_distance' => '5km', 'priority' => 'B',
            'target_time_hours' => 0, 'target_time_minutes' => 20,
        ]);

        $this->assertSame($marathon->id, GoalCheckController::eventFor($user->fresh())->id);
    }

    // ── Wann geschwiegen wird ────────────────────────────────────────────

    /** Kurz vor dem Rennen ist die Zielzeit Renntaktik, keine Planungsfrage. */
    public function test_no_question_in_the_last_two_weeks(): void
    {
        $user = $this->athlete();
        $this->weeklyVolume($user, 25, 16);
        $event = $this->marathon($user, 3, 30, daysUntil: 9);

        $this->assertNull($this->check($user, $event));
    }

    /** Ohne Laufdaten ist jede Aussage geraten. */
    public function test_without_running_data_there_is_no_verdict(): void
    {
        $user  = $this->athlete();
        $event = $this->marathon($user, 3, 30);

        $this->assertNull($this->check($user, $event));
    }

    /** Der Backyard hat keine Zielzeit, die man verfehlen könnte. */
    public function test_backyard_is_left_alone(): void
    {
        $user = $this->athlete();
        $this->weeklyVolume($user, 25, 16);

        $event = Event::create([
            'user_id' => $user->id, 'name' => 'Backyard', 'event_date' => now()->addDays(60),
            'race_distance' => 'backyard_ultra', 'priority' => 'A',
            'target_time_hours' => 0, 'target_time_minutes' => 0, 'target_yards' => 12,
        ]);

        $this->assertNull($this->check($user, $event));
    }

    // ── Einmal fragen, nicht jeden Sonntag ───────────────────────────────

    public function test_a_decision_silences_the_question(): void
    {
        $user  = $this->athlete();
        $this->weeklyVolume($user, 25, 16);
        $event = $this->marathon($user, 3, 30);

        $this->assertTrue(GoalCheckController::isDue($event));

        $this->actingAs($user)->postJson(route('goal-check.confirm'))->assertOk();

        $this->assertFalse(GoalCheckController::isDue($event->fresh()), 'In derselben Woche nicht noch einmal');
    }

    /**
     * Nachfragen ist keine Entscheidung.
     *
     * Zuerst verbrauchte "Erklaer mir das" die Frage fuer die ganze Woche.
     * Wer sich erklaeren liess und danach nichts tat, sah die Karte erst am
     * naechsten Sonntag wieder — obwohl nichts entschieden war.
     */
    public function test_asking_for_an_explanation_keeps_the_question_open(): void
    {
        $user  = $this->athlete();
        $this->weeklyVolume($user, 25, 16);
        $event = $this->marathon($user, 3, 30);

        $this->actingAs($user)->postJson(route('goal-check.discuss'))->assertOk();

        $this->assertTrue(GoalCheckController::isDue($event->fresh()), 'Die Frage steht weiter aus');
    }

    /** Eine Entscheidung hält vier Wochen — danach ist die Lage eine andere. */
    public function test_the_question_returns_after_four_weeks(): void
    {
        $user  = $this->athlete();
        $this->weeklyVolume($user, 25, 16);
        $event = $this->marathon($user, 3, 30);

        $event->update([
            'goal_check_week'   => '2020-W01',
            'goal_confirmed_at' => now()->subWeeks(5),
        ]);

        $this->assertTrue(GoalCheckController::isDue($event->fresh()));
    }

    /**
     * Der Merker gehoert zur Entscheidung, nicht zum Anschauen. Ein Merker
     * ohne goal_confirmed_at kann nur aus dem fehlerhaften discuss-Aufruf
     * stammen — die Reparatur-Migration raeumt genau diese weg.
     */
    public function test_a_week_mark_without_a_decision_is_repaired(): void
    {
        $user  = $this->athlete();
        $this->weeklyVolume($user, 25, 16);
        $event = $this->marathon($user, 3, 30);

        // Der Zustand, den der alte discuss-Endpunkt hinterliess.
        $event->update(['goal_check_week' => GoalCheckController::weekKey(), 'goal_confirmed_at' => null]);
        $this->assertFalse(GoalCheckController::isDue($event->fresh()));

        \Illuminate\Support\Facades\DB::table('events')
            ->whereNotNull('goal_check_week')
            ->whereNull('goal_confirmed_at')
            ->update(['goal_check_week' => null]);

        $this->assertTrue(GoalCheckController::isDue($event->fresh()), 'Nach der Reparatur steht die Frage wieder aus');
    }

    /** Eine echte Entscheidung raeumt die Migration nicht weg. */
    public function test_a_real_decision_survives_the_repair(): void
    {
        $user  = $this->athlete();
        $this->weeklyVolume($user, 25, 16);
        $event = $this->marathon($user, 3, 30);

        $this->actingAs($user)->postJson(route('goal-check.confirm'))->assertOk();

        \Illuminate\Support\Facades\DB::table('events')
            ->whereNotNull('goal_check_week')
            ->whereNull('goal_confirmed_at')
            ->update(['goal_check_week' => null]);

        $this->assertFalse(GoalCheckController::isDue($event->fresh()), 'Wer entschieden hat, bleibt in Ruhe');
    }

    // ── Die Entscheidung wirkt ───────────────────────────────────────────

    public function test_adjusting_sets_the_new_target(): void
    {
        $user  = $this->athlete();
        $this->weeklyVolume($user, 25, 16);
        $event = $this->marathon($user, 3, 30);

        $this->actingAs($user)
            ->postJson(route('goal-check.adjust'), ['hours' => 3, 'minutes' => 45])
            ->assertOk();

        $event->refresh();

        $this->assertSame(3, $event->target_time_hours);
        $this->assertSame(45, $event->target_time_minutes);
        $this->assertNotNull($event->goal_confirmed_at, 'Ein gesetztes Ziel ist eine Entscheidung');
    }

    public function test_a_zero_target_is_refused(): void
    {
        $user  = $this->athlete();
        $this->weeklyVolume($user, 25, 16);
        $this->marathon($user, 3, 30);

        $this->actingAs($user)
            ->postJson(route('goal-check.adjust'), ['hours' => 0, 'minutes' => 0])
            ->assertStatus(422);
    }
}
