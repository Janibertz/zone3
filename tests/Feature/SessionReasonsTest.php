<?php

namespace Tests\Feature;

use App\Models\CoachChange;
use App\Models\Event;
use App\Models\RunnerProfile;
use App\Models\TrainingPlan;
use App\Models\TrainingSession;
use App\Models\User;
use App\Models\WeekFeeling;
use App\Models\WellbeingEntry;
use App\Services\Plan\SessionReasons;
use App\Services\WeeklyPatternService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * „Warum heute?“ (Schritt 6, Teil A, nur mit Vorschau): jede Zeile liest das
 * Gespeicherte und die Regel der Woche, kein Modell.
 */
class SessionReasonsTest extends TestCase
{
    use RefreshDatabase;

    private const START = '2027-01-04';   // Montag, Planstart
    private const RACE  = '2027-05-16';   // 132 Tage → 19 Wochen
    private const DAY   = '2027-02-17';   // Mittwoch, Tag 44 → Woche 7
    private const MONDAY = '2027-02-15';

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(self::DAY . ' 08:00');
        CarbonImmutable::setTestNow(self::DAY . ' 08:00');
        Http::fake();
        WeekFeeling::forget();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    private function athlete(bool $preview = true, array $profile = []): User
    {
        $user = User::factory()->onboarded()->create();
        $user->forceFill(['preview_enabled' => $preview])->save();
        $days = [];
        foreach (['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'] as $d) {
            $days[$d] = ['available' => true, 'duration_min' => 90];
        }
        RunnerProfile::create(['user_id' => $user->id, 'threshold_speed' => 5.0, 'weekly_availability' => $days] + $profile);

        return $user->fresh();
    }

    private function plan(User $user, array $event = []): TrainingPlan
    {
        $e = Event::create(array_merge([
            'user_id' => $user->id, 'name' => 'Halbmarathon Hannover', 'event_date' => self::RACE,
            'race_distance' => 'half_marathon', 'priority' => 'A', 'plan_start_date' => self::START,
        ], $event));
        $plan = TrainingPlan::create(['user_id' => $user->id, 'event_id' => $e->id, 'sessions' => []]);
        $plan->forceFill(['is_active' => true])->save();

        return $plan;
    }

    private function unit(TrainingPlan $plan, string $date, string $type, array $extra = []): TrainingSession
    {
        $steps = match ($type) {
            'interval' => [
                ['type' => 'warmup', 'label' => 'Einlaufen', 'duration_min' => 15, 'zone' => 2],
                ['type' => 'work', 'label' => '800 m', 'duration_min' => 3, 'zone' => 5, 'repetitions' => 6, 'pace_target' => '3:50'],
                ['type' => 'rest', 'label' => 'Traben', 'duration_min' => 2, 'zone' => 1, 'repetitions' => 6],
                ['type' => 'cooldown', 'label' => 'Auslaufen', 'duration_min' => 10, 'zone' => 2],
            ],
            'tempo_run' => [
                ['type' => 'warmup', 'label' => 'Einlaufen', 'duration_min' => 15, 'zone' => 2],
                ['type' => 'work', 'label' => 'Schwelle', 'duration_min' => 20, 'zone' => 4, 'pace_target' => '4:20'],
                ['type' => 'cooldown', 'label' => 'Auslaufen', 'duration_min' => 10, 'zone' => 2],
            ],
            'long_run' => [['type' => 'work', 'label' => 'Locker', 'duration_min' => 100, 'zone' => 2, 'pace_target' => '5:30–6:10']],
            default => [['type' => 'work', 'label' => 'Lockerer Lauf', 'duration_min' => 45, 'zone' => 2, 'pace_target' => '5:30–6:10']],
        };
        $minutes = array_sum(array_map(fn ($s) => $s['duration_min'] * ($s['repetitions'] ?? 1), $steps));

        return TrainingSession::create(array_merge([
            'user_id' => $plan->user_id, 'training_plan_id' => $plan->id, 'event_id' => $plan->event_id,
            'planned_date' => $date, 'type' => $type, 'title' => TrainingSession::TYPE_LABELS[$type] ?? 'Einheit',
            'intensity' => 'low', 'status' => 'planned', 'steps' => $steps, 'duration_min' => $minutes,
            'distance_km' => $type === 'long_run' ? 18 : 8,
        ], $extra));
    }

    /** Die übliche Woche: Di Intervalle, Mi locker, Do Tempo, So lang. */
    private function week(TrainingPlan $plan): array
    {
        return [
            'tue' => $this->unit($plan, '2027-02-16', 'interval'),
            'wed' => $this->unit($plan, self::DAY, 'easy_run'),
            'thu' => $this->unit($plan, '2027-02-18', 'tempo_run'),
            'sun' => $this->unit($plan, '2027-02-21', 'long_run'),
        ];
    }

    private function why(TrainingSession $s): ?array
    {
        return app(SessionReasons::class)->for($s->fresh());
    }

    private function row(array $why, string $key): ?array
    {
        return collect($why['rows'])->firstWhere('key', $key);
    }

    public function test_a_build_week_says_week_seven_of_nineteen_and_the_place_in_the_week(): void
    {
        $user = $this->athlete();
        $w    = $this->week($this->plan($user));

        $why = $this->why($w['wed']);

        $this->assertSame('Warum heute?', $why['title']);
        $this->assertSame(['phase', 'week', 'pace', 'goal'], array_column($why['rows'], 'key'));
        $this->assertStringContainsString('Woche 7 von 19', $this->row($why, 'phase')['head']);
        $this->assertStringContainsString('Gestern: Intervalltraining.', $this->row($why, 'week')['text']);
        $this->assertStringContainsString("Sonntag 18\u{00A0}km langer Lauf.", $this->row($why, 'week')['text']);
        $this->assertCount(7, $this->row($why, 'week')['bars']);
        $this->assertTrue(collect($this->row($why, 'week')['bars'])->firstWhere('this', true)['day'] === 'Mi');
        $this->assertStringContainsString('5:30–6:10', $this->row($why, 'pace')['head']);
        $this->assertStringContainsString('Noch 88 Tage bis Halbmarathon Hannover', $this->row($why, 'goal')['head']);
        Http::assertNothingSent();
    }

    public function test_another_day_is_named_by_its_weekday(): void
    {
        $user = $this->athlete();
        $w    = $this->week($this->plan($user));

        $this->assertSame('Warum am Donnerstag?', $this->why($w['thu'])['title']);
    }

    public function test_the_day_after_is_only_named_when_yesterday_really_was_hard(): void
    {
        $user = $this->athlete();
        $plan = $this->plan($user);
        $this->unit($plan, '2027-02-16', 'easy_run');
        $wed = $this->unit($plan, self::DAY, 'easy_run');

        $text = $this->row($this->why($wed), 'week')['text'];
        $this->assertStringNotContainsString('Gestern', $text);
        $this->assertStringNotContainsString('Davor frei', $text);
    }

    public function test_the_hard_share_is_the_sum_of_the_stored_steps(): void
    {
        $user = $this->athlete();
        $w    = $this->week($this->plan($user));

        $hard  = 6 * 3 + 20;                           // Intervalle + Schwelle
        $total = (15 + 18 + 12 + 10) + 45 + 45 + 100;        // alle Laufminuten
        $row   = $this->row($this->why($w['thu']), 'hard');

        $this->assertNotNull($row);
        $this->assertSame((int) round($hard / $total * 100) . ' %', $row['badge']);
        $this->assertStringContainsString("{$hard} von {$total}\u{00A0}min", $row['text']);
        $this->assertStringContainsString((int) round(WeeklyPatternService::HARD_SHARE * 100) . "\u{00A0}%", $row['text']);
        $this->assertSame((float) $hard, SessionReasons::hardMinutes($w['tue']->fresh()) + SessionReasons::hardMinutes($w['thu']->fresh()));
    }

    public function test_a_recovery_week_runs_half_as_much(): void
    {
        $user = $this->athlete();
        $plan = $this->plan($user, ['early_recovery_week' => self::MONDAY]);
        $w    = $this->week($plan);

        $row = $this->row($this->why($w['wed']), 'phase');
        $this->assertSame('Entlastungswoche', $row['head']);
        $this->assertStringContainsString('halb so viel', $row['text']);
        $this->assertStringContainsString('Ermüdung', $row['text']);
    }

    public function test_a_hard_week_answer_names_one_hard_session_less_only_when_it_applies(): void
    {
        $user = $this->athlete();
        $plan = $this->plan($user);
        WeekFeeling::create(['user_id' => $user->id, 'event_id' => $plan->event_id, 'week_start' => '2027-02-08', 'answer' => 'hard']);
        WeekFeeling::forget();
        $w = $this->week($plan);

        $effect = WeekFeeling::effectFor($plan->event->fresh(), CarbonImmutable::parse(self::MONDAY));
        $text   = $this->row($this->why($w['wed']), 'phase')['text'];

        $this->assertStringContainsString('zu hart', $text);
        if ((int) $effect['max_hard_delta'] < 0) {
            $this->assertStringContainsString('eine harte Einheit weniger', $text);
        } else {
            $this->assertStringNotContainsString('harte Einheit weniger', $text);
        }
    }

    public function test_the_intro_run_uses_its_own_sentence(): void
    {
        $user = $this->athlete();
        $plan = $this->plan($user);
        $s    = $this->unit($plan, self::DAY, 'easy_run', ['workout_variant' => 'kennenlernlauf']);

        $row = $this->row($this->why($s), 'phase');
        $this->assertSame('Dein Kennenlernlauf', $row['head']);
        $this->assertSame(\App\Services\Plan\IntroRun::text($user->fresh()), $row['text']);
    }

    public function test_a_comeback_session_names_its_step(): void
    {
        $user = $this->athlete();
        $plan = $this->plan($user);
        WellbeingEntry::create(['user_id' => $user->id, 'date' => '2027-02-15', 'energy_level' => 3, 'mood' => 3,
            'sleep_quality' => 5, 'muscle_soreness' => 3, 'stress_level' => 3, 'is_sick' => true]);
        $s = $this->unit($plan, self::DAY, 'easy_run', ['comeback_key' => 'sick:2027-02-15']);

        $row = $this->row($this->why($s), 'phase');
        $this->assertStringContainsString('Wiedereinstieg', $row['head']);
        $this->assertStringContainsString('Stufe 1 von', $row['text']);
    }

    public function test_after_a_race_the_days_are_recovery(): void
    {
        $user = $this->athlete();
        $plan = $this->plan($user);
        Event::create(['user_id' => $user->id, 'name' => 'Winterlauf', 'event_date' => '2027-02-14',
            'race_distance' => '10km', 'priority' => 'B']);
        $s = $this->unit($plan, self::DAY, 'easy_run');

        $row = $this->row($this->why($s), 'phase');
        $this->assertSame('Erholung nach Winterlauf', $row['head']);
        $this->assertStringContainsString('Tag 3 von', $row['text']);
    }

    public function test_the_norwegian_model_names_its_own_limits(): void
    {
        $user = $this->athlete(profile: ['training_model' => 'norwegian']);
        $w    = $this->week($this->plan($user));

        $row = $this->row($this->why($w['thu']), 'hard');
        $this->assertSame('Norwegisches Modell', $row['head']);
        $this->assertStringContainsString((int) round(WeeklyPatternService::SUB_THRESHOLD_SHARE * 100) . "\u{00A0}% Sub-Schwelle", $row['text']);
        $this->assertStringContainsString((int) round(WeeklyPatternService::FAST_SHARE * 100) . "\u{00A0}% schneller", $row['text']);
    }

    public function test_a_pinned_session_only_says_week_goal_and_who_entered_it(): void
    {
        $user = $this->athlete();
        $plan = $this->plan($user);
        $mine = $this->unit($plan, self::DAY, 'easy_run', ['pinned_at' => now()]);
        $coach = $this->unit($plan, '2027-02-18', 'tempo_run', ['pinned_at' => now()]);
        CoachChange::create(['user_id' => $user->id, 'steps' => [], 'lines' => [], 'before' => [], 'created_ids' => [$coach->id]]);

        $why = $this->why($mine);
        $this->assertSame(['phase', 'goal'], array_column($why['rows'], 'key'));
        $this->assertStringContainsString('Von dir oder dem Coach festgelegt', $why['rows'][0]['text']);
        $this->assertStringContainsString('Vom Coach eingetragen', $this->why($coach)['rows'][0]['text']);
    }

    public function test_a_goal_without_a_race_names_block_and_test(): void
    {
        $user = $this->athlete();
        $plan = $this->plan($user, Event::openAttributes('speed', '10km', true, self::START) + ['name' => 'Schneller werden']);
        $s    = $this->unit($plan, self::DAY, 'easy_run');

        $row = $this->row($this->why($s), 'goal');
        $this->assertStringContainsString('im Block', $row['head']);
        $this->assertStringContainsString('5-km-Test', $row['text']);
    }

    public function test_nothing_outside_a_planned_run_of_the_active_plan_with_preview(): void
    {
        $user = $this->athlete();
        $plan = $this->plan($user);

        $this->assertNull($this->why($this->unit($plan, self::DAY, 'easy_run', ['status' => 'completed'])));
        $this->assertNull($this->why($this->unit($plan, self::DAY, 'strength', ['steps' => null])));
        $this->assertNull($this->why($this->unit($plan, self::DAY, 'cross_training', ['sport_type' => 'VirtualRide'])));
        $this->assertNull($this->why($this->unit($plan, self::DAY, 'race_prep')));
        $this->assertNull($this->why($this->unit($plan, self::DAY, 'easy_run', ['training_plan_id' => null])));

        $off = $this->athlete(false);
        $this->assertNull($this->why($this->unit($this->plan($off), self::DAY, 'easy_run')));

        $tri = $this->athlete();
        $triPlan = $this->plan($tri, ['sport' => 'triathlon', 'race_distance' => 'tri_sprint']);
        $this->assertNull($this->why($this->unit($triPlan, self::DAY, 'easy_run')));
        Http::assertNothingSent();
    }

    public function test_the_route_answers_without_a_model(): void
    {
        $user = $this->athlete();
        $w    = $this->week($this->plan($user));

        $this->actingAs($user)->getJson(route('training-sessions.why', $w['wed']))
            ->assertOk()->assertJsonPath('why.title', 'Warum heute?');

        $other = $this->athlete();
        $this->actingAs($other)->getJson(route('training-sessions.why', $w['wed']))->assertForbidden();

        $off = $this->athlete(false);
        $s   = $this->unit($this->plan($off), self::DAY, 'easy_run');
        $this->actingAs($off)->getJson(route('training-sessions.why', $s))->assertNotFound();
        Http::assertNothingSent();
    }

    // ── Runde 2 (Prüfer) ──────────────────────────────────────────────────

    public function test_a_later_comeback_session_names_no_step_of_today(): void
    {
        $user = $this->athlete();
        $plan = $this->plan($user);
        WellbeingEntry::create(['user_id' => $user->id, 'date' => '2027-02-15', 'energy_level' => 3, 'mood' => 3,
            'sleep_quality' => 5, 'muscle_soreness' => 3, 'stress_level' => 3, 'is_sick' => true]);
        $later = $this->unit($plan, '2027-02-19', 'easy_run', ['comeback_key' => 'sick:2027-02-15']);

        $row = $this->row($this->why($later), 'phase');
        $this->assertStringContainsString('Wiedereinstieg', $row['head']);
        $this->assertStringNotContainsString('Stufe', $row['text']);
        $this->assertStringContainsString("45\u{00A0}min", $row['text']);
        $this->assertNull($row['badge']);
    }

    public function test_the_base_phase_does_not_promise_no_intervals(): void
    {
        $user = $this->athlete();
        $s    = $this->unit($this->plan($user, ['event_date' => '2027-09-26']), self::DAY, 'easy_run');

        $row = $this->row($this->why($s), 'phase');
        $this->assertStringContainsString('Grundlage', $row['head']);
        $this->assertStringNotContainsString('Intervalle kommen erst', $row['text']);
    }

    public function test_the_norwegian_phase_text_names_threshold_days(): void
    {
        $user = $this->athlete(profile: ['training_model' => 'norwegian']);
        $w    = $this->week($this->plan($user));

        $text = $this->row($this->why($w['wed']), 'phase')['text'];
        $this->assertStringNotContainsString('Intervalle', $text);
        $this->assertStringNotContainsString('Renntempo', $text);
        $this->assertStringContainsString('Schwelle', $text);
    }

    public function test_numbers_keep_their_unit(): void
    {
        $user = $this->athlete();
        $w    = $this->week($this->plan($user));

        $text = $this->row($this->why($w['thu']), 'hard')['text'];
        $this->assertStringContainsString("20\u{00A0}%", $text);
        $this->assertDoesNotMatchRegularExpression('/\d (%|km|min)\b/u', $text);
    }

    public function test_a_bike_next_door_is_named_not_free(): void
    {
        $user = $this->athlete();
        $plan = $this->plan($user);
        $this->unit($plan, '2027-02-16', 'cross_training', ['sport_type' => 'VirtualRide', 'title' => 'Rad locker', 'steps' => null, 'distance_km' => null]);
        $wed = $this->unit($plan, self::DAY, 'easy_run');

        $text = $this->row($this->why($wed), 'week')['text'];
        $this->assertStringNotContainsString('Davor frei', $text);
        $this->assertStringContainsString('Gestern: Rad', $text);
        $this->assertStringContainsString('Danach frei', $text);
    }

    public function test_the_place_in_the_week_always_says_something(): void
    {
        $user = $this->athlete();
        $plan = $this->plan($user);
        $this->unit($plan, '2027-02-16', 'easy_run');
        $wed = $this->unit($plan, self::DAY, 'easy_run');
        $this->unit($plan, '2027-02-18', 'easy_run');

        $text = $this->row($this->why($wed), 'week')['text'];
        $this->assertNotSame('', (string) $text);
        $this->assertStringContainsString('Gestern: Lockerer Lauf. Morgen: Lockerer Lauf.', $text);
    }
}
