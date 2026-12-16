<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\AI\SessionContentService;
use App\Services\Garmin\GarminWorkoutBuilder;
use App\Services\Run\RunWorkouts;
use App\Services\Run\WorkoutExecution;
use App\Services\Widget\WidgetPayload;
use App\Services\TrainingPlanValidator;
use App\Services\WeeklyPatternService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Gemeldet am 29.10.2026: „Die Intervalle sind mir viel zu wenig … So
 * wiederholen sich zu schnell die Einheiten." Zwölf Bausteine wurden 32,
 * dazu eine Rotation über drei Wochen und eine Auswahl je Phase.
 */
class WorkoutVarietyTest extends TestCase
{
    use RefreshDatabase;

    private const PACES = [
        'easy'          => '5:10–5:50',
        'long'          => '5:20–5:50',
        'marathon'      => '4:40',
        'threshold'     => '4:20',
        'sub_threshold' => '4:25–4:35',
        'interval'      => '3:58–4:05',
        'repetition'    => '3:45',
        'target_pace'   => '4:15',
        'form10k'       => '4:08',
        'form_half'     => '4:22',
    ];

    private function catalog(): RunWorkouts
    {
        return app(RunWorkouts::class);
    }

    // ── Der Katalog ──────────────────────────────────────────────────────

    public function test_every_variant_has_a_prompt_text_and_a_purpose(): void
    {
        foreach (RunWorkouts::VARIANTS as $variants) {
            foreach ($variants as $v) {
                $this->assertArrayHasKey($v, RunWorkouts::DESCRIPTIONS, $v);
                $this->assertArrayHasKey($v, RunWorkouts::PURPOSE, $v);
            }
        }

        $this->assertSame(44, count(array_merge(...array_values(RunWorkouts::VARIANTS))));
    }

    /** Jan, 05.12.2026: „bleib bei 4“ — der 4×4 wächst nicht mit dem Hauptteil. */
    public function test_four_by_four_always_has_four_reps(): void
    {
        foreach ([10, 16, 20, 30] as $hard) {
            $built = $this->catalog()->build('interval', 'vo2_4x4', ['minutes' => 60, 'hard_min' => $hard, 'paces' => self::PACES]);
            $work  = collect($built['steps'])->firstWhere('type', 'work');

            $this->assertSame(4, $work['repetitions'], "hard_min {$hard}");
            $this->assertSame(4.0, $work['duration_min']);
            $this->assertSame('3:58–4:05', $work['pace_target']);
        }
    }

    /** 4 × (3 min schnell + 1 min all-out), 4 min Traben — all-out ist das R-Tempo. */
    /** Over-Under und Wechseltempo laufen im Wechsel, nicht erst alle langen, dann alle kurzen. */
    public function test_alternating_blocks_unfold_in_turn(): void
    {
        foreach (['over_under' => [2.0, 1.0], 'wechseltempo' => [3.0, 2.0]] as $v => [$long, $short]) {
            $built = $this->catalog()->build('tempo_run', $v, ['minutes' => 60, 'hard_min' => 24, 'paces' => self::PACES]);
            $work  = array_values(array_filter(
                app(WorkoutExecution::class)->segments($built['steps']),
                fn ($s) => $s['type'] === 'work',
            ));
            $reps = count($work) / 2;
            $this->assertGreaterThan(1, $reps, $v);
            foreach ($work as $k => $s) {
                $this->assertEquals($k % 2 === 0 ? $long : $short, (float) $s['duration_min'], "$v Abschnitt $k");
            }

            $band = array_values(array_filter(WidgetPayload::band($built['steps']), fn ($b) => $b['w']));
            $this->assertSame(array_map(fn ($s) => round((float) $s['duration_min'], 2), $work), array_column($band, 'f'), $v);
        }
    }

    /** Eine Pause mit derselben Zahl folgt auch der letzten Runde, eine mit kleinerer nicht. */
    public function test_pauses_keep_their_place(): void
    {
        $work = ['type' => 'work', 'duration_min' => 3, 'repetitions' => 3];
        $same = WorkoutExecution::unfold([$work, ['type' => 'rest', 'duration_min' => 2, 'repetitions' => 3]]);
        $this->assertSame(['work', 'rest', 'work', 'rest', 'work', 'rest'], array_column($same, 'type'));

        $fewer = WorkoutExecution::unfold([$work, ['type' => 'rest', 'duration_min' => 2, 'repetitions' => 2]]);
        $this->assertSame(['work', 'rest', 'work', 'rest', 'work'], array_column($fewer, 'type'));
    }

    public function test_three_plus_one_runs_the_last_minute_at_repetition_pace(): void
    {
        $built = $this->catalog()->build('interval', 'vo2_3_1', ['minutes' => 60, 'paces' => self::PACES]);
        $main  = array_slice($built['steps'], 1, -1);

        $this->assertCount(11, $main);
        $this->assertSame(['work', 'work', 'rest'], array_column(array_slice($main, 0, 3), 'type'));
        $this->assertSame([3.0, 1.0, 4.0], array_column(array_slice($main, 0, 3), 'duration_min'));
        $this->assertSame('3:58–4:05', $main[0]['pace_target']);
        $this->assertSame('3:45', $main[1]['pace_target']);
        $this->assertSame('repetition', $main[1]['pace_key']);
        $this->assertSame(8, collect($main)->where('type', 'work')->count());
        $this->assertSame(60, $built['duration_min']);
        $this->assertSame('3:58–4:05', $built['pace_target']);

        // Die Uhr bekommt jeden Abschnitt einzeln.
        $this->assertNotEmpty(app(GarminWorkoutBuilder::class)->build('3+1', null, $built['steps']));
    }

    /** Ein fester Ablauf steht nur an einem Slot, dessen Hauptteil ihn trägt (80/20). */
    public function test_fixed_variants_need_room_in_the_hard_minutes(): void
    {
        $tight = RunWorkouts::variantsFor(['type' => 'interval', 'phase' => 'build', 'hard_min' => 12]);
        $this->assertNotContains('vo2_4x4', $tight);
        $this->assertNotContains('vo2_3_1', $tight);

        $roomy = RunWorkouts::variantsFor(['type' => 'interval', 'phase' => 'build', 'hard_min' => 20]);
        $this->assertContains('vo2_4x4', $roomy);
        $this->assertContains('vo2_3_1', $roomy);

        // Ohne Gerüst (Coach-Chat) gibt es keine Grenze.
        $this->assertContains('vo2_3_1', RunWorkouts::variantsFor(['type' => 'interval']));
        // In der Grundlage gibt es beide nicht.
        $this->assertNotContains('vo2_3_1', RunWorkouts::variantsFor(['type' => 'interval', 'phase' => 'base']));
    }

    // ── Erweiterung vom 16.12.2026 ───────────────────────────────────────

    /** Jan, 16.12.2026: feste Abläufe bleiben fest, egal wie viel Hauptteil der Slot hat. */
    public function test_the_fixed_blocks_of_december_keep_their_shape(): void
    {
        $expect = [
            'schwelle_3x8'  => ['tempo_run', 3, 8.0, 2.0, null],
            'schwelle_5x5'  => ['tempo_run', 5, 5.0, 1.0, null],
            'schwelle_2x15' => ['tempo_run', 2, 15.0, 3.0, null],
            'zehnk_1000'    => ['tempo_run', 6, null, 2.0, 1000],
            'yasso_800'     => ['interval', 10, null, null, 800],
        ];

        foreach ($expect as $variant => [$type, $reps, $len, $rest, $meters]) {
            foreach ([10, 25, 40] as $hard) {
                $built = $this->catalog()->build($type, $variant, ['minutes' => 70, 'hard_min' => $hard, 'paces' => self::PACES]);
                $work  = collect($built['steps'])->firstWhere('type', 'work');
                $pause = collect($built['steps'])->firstWhere('type', 'rest');

                $this->assertSame($reps, $work['repetitions'], "{$variant} bei {$hard} min");
                $this->assertSame($reps, $pause['repetitions'], "{$variant} bei {$hard} min");
                if ($len !== null) {
                    $this->assertSame($len, $work['duration_min'], $variant);
                }
                if ($rest !== null) {
                    $this->assertSame($rest, $pause['duration_min'], $variant);
                }
                $this->assertSame($meters, $work['distance_m'], $variant);
            }
            $this->assertArrayHasKey($variant, RunWorkouts::FIXED_HARD_MIN, $variant);
        }

        $tenK = $this->catalog()->build('tempo_run', 'zehnk_1000', ['minutes' => 60, 'paces' => self::PACES]);
        $this->assertSame('4:08', collect($tenK['steps'])->firstWhere('type', 'work')['pace_target']);
        $this->assertSame('form10k', collect($tenK['steps'])->firstWhere('type', 'work')['pace_key']);

        // Yasso läuft am langsamen Ende des Intervallbereichs (5-km-Tempo).
        $yasso = $this->catalog()->build('interval', 'yasso_800', ['minutes' => 80, 'paces' => self::PACES]);
        $this->assertSame('4:05', collect($yasso['steps'])->firstWhere('type', 'work')['pace_target']);
        $this->assertSame(400, collect($yasso['steps'])->firstWhere('type', 'rest')['distance_m']);
    }

    /** Was im Plan nie Platz hat, gibt es trotzdem beim Coach. */
    public function test_long_fixed_blocks_come_only_from_the_coach(): void
    {
        $tempo = RunWorkouts::variantsFor(['type' => 'tempo_run', 'phase' => 'build', 'hard_min' => 25]);
        $this->assertContains('schwelle_3x8', $tempo);
        $this->assertContains('schwelle_5x5', $tempo);
        $this->assertContains('zehnk_1000', $tempo);
        $this->assertNotContains('schwelle_2x15', $tempo);

        $this->assertNotContains('yasso_800', RunWorkouts::variantsFor(['type' => 'interval', 'phase' => 'build', 'hard_min' => 20, 'distance' => 'marathon']));

        $this->assertContains('schwelle_2x15', RunWorkouts::variantsFor(['type' => 'tempo_run']));
        $this->assertContains('yasso_800', RunWorkouts::variantsFor(['type' => 'interval']));
    }

    public function test_the_goal_distance_decides_about_marathon_sessions(): void
    {
        foreach (['5km', '10km'] as $distance) {
            $this->assertNotContains('marathontempo_dauer', RunWorkouts::variantsFor(['type' => 'tempo_run', 'phase' => 'build', 'distance' => $distance]), $distance);
            $this->assertNotContains('yasso_800', RunWorkouts::variantsFor(['type' => 'interval', 'phase' => 'build', 'distance' => $distance]), $distance);
        }

        $this->assertContains('marathontempo_dauer', RunWorkouts::variantsFor(['type' => 'tempo_run', 'phase' => 'build', 'distance' => 'half_marathon']));
        $this->assertContains('yasso_800', RunWorkouts::variantsFor(['type' => 'interval', 'phase' => 'build', 'distance' => 'marathon', 'hard_min' => 30]));
    }

    public function test_the_new_variable_blocks_follow_the_hard_minutes(): void
    {
        $cruise = $this->catalog()->build('tempo_run', 'cruise_2km', ['minutes' => 60, 'hard_min' => 25, 'paces' => self::PACES]);
        $this->assertSame('3×2000 m Schwelle', $cruise['summary']);

        $mp = $this->catalog()->build('tempo_run', 'marathontempo_dauer', ['minutes' => 60, 'hard_min' => 25, 'paces' => self::PACES]);
        $this->assertSame('25 min Marathontempo am Stück', $mp['summary']);
        $this->assertSame('medium', $mp['intensity']);

        $two = $this->catalog()->build('interval', 'vo2_2min', ['minutes' => 60, 'hard_min' => 16, 'paces' => self::PACES]);
        $this->assertSame('8×2 min', $two['summary']);

        $six = $this->catalog()->build('interval', 'vo2_600', ['minutes' => 60, 'hard_min' => 20, 'paces' => self::PACES]);
        $this->assertSame(300, collect($six['steps'])->firstWhere('type', 'rest')['distance_m']);

        $fast = $this->catalog()->build('interval', 'schnell_200', ['minutes' => 50, 'hard_min' => 8, 'paces' => self::PACES]);
        $this->assertSame('3:45', collect($fast['steps'])->firstWhere('type', 'work')['pace_target']);

        $thirds = $this->catalog()->build('progressive_run', 'progressiv_drittel', ['minutes' => 60, 'hard_min' => 15, 'paces' => self::PACES]);
        $this->assertSame(['Locker', 'Marathontempo', 'Halbmarathontempo'], array_column($thirds['steps'], 'label'));
        $this->assertSame([30.0, 15.0, 15.0], array_column($thirds['steps'], 'duration_min'));
        $this->assertSame('4:22', $thirds['steps'][2]['pace_target']);
    }

    /** Ohne Paces (kein VDOT) entsteht trotzdem ein Ablauf. */
    public function test_every_variant_builds_without_paces(): void
    {
        foreach (RunWorkouts::VARIANTS as $type => $variants) {
            foreach ($variants as $v) {
                $built = $this->catalog()->build($type, $v, ['minutes' => 60, 'km' => 16, 'race_km' => 4]);
                $this->assertNotNull($built, $v);
                $this->assertNotEmpty($built['steps'], $v);
            }
        }
    }

    /** Am Hang sagt die Pace nichts — die Belastung trägt nur eine Zone. */
    public function test_hill_sessions_carry_no_pace_on_the_hill(): void
    {
        foreach (['easy_run' => 'locker_bergsprints', 'interval' => 'bergintervalle'] as $type => $v) {
            $built = $this->catalog()->build($type, $v, ['minutes' => 50, 'paces' => self::PACES]);
            $hill  = collect($built['steps'])->first(fn ($s) => $s['zone'] === 5);

            $this->assertNull($hill['pace_target'], $v);
        }

        // Und die Uhr bekommt die Einheit trotzdem, nur ohne Pace-Ziel.
        $built   = $this->catalog()->build('interval', 'bergintervalle', ['minutes' => 50, 'paces' => self::PACES]);
        $payload = app(GarminWorkoutBuilder::class)->build('Berg', null, $built['steps']);
        $this->assertNotEmpty($payload);
    }

    public function test_the_long_run_variants_keep_the_ladder_distance(): void
    {
        foreach (['lang_renntempo_bloecke', 'lang_progressiv', 'lang_steigerungen'] as $v) {
            $built = $this->catalog()->build('long_run', $v, ['km' => 18, 'race_km' => 6, 'paces' => self::PACES]);
            $this->assertEqualsWithDelta(18, $built['distance_km'], 0.11, $v);
        }

        $blocks = $this->catalog()->build('long_run', 'lang_renntempo_bloecke', ['km' => 18, 'race_km' => 6, 'paces' => self::PACES]);
        $race   = collect($blocks['steps'])->firstWhere('label', 'Zielrenntempo');
        $this->assertSame(3, $race['repetitions']);
        $this->assertSame(2000, $race['distance_m']);
        $this->assertSame('4:15', $race['pace_target']);
    }

    public function test_the_threshold_pyramid_fits_the_hard_minutes(): void
    {
        $built = $this->catalog()->build('tempo_run', 'schwelle_pyramide', ['minutes' => 70, 'hard_min' => 28, 'paces' => self::PACES]);

        $this->assertSame('4-6-8-6-4 min Schwelle', $built['summary']);
    }

    // ── Phase und Hang ───────────────────────────────────────────────────

    public function test_the_phase_decides_which_intervals_are_offered(): void
    {
        $this->assertSame(['fahrtspiel_pyramide', 'fahrtspiel_1_1', 'bergintervalle'], RunWorkouts::variantsFor(['type' => 'interval', 'phase' => 'base']));
        $this->assertSame(['vo2_400', 'vo2_30_30', 'schnell_200'], RunWorkouts::variantsFor(['type' => 'interval', 'phase' => 'taper']));
        $this->assertContains('renntempo_bloecke', RunWorkouts::variantsFor(['type' => 'tempo_run', 'phase' => 'peak']));
        $this->assertNotContains('renntempo_bloecke', RunWorkouts::variantsFor(['type' => 'tempo_run', 'phase' => 'base']));
    }

    public function test_without_hills_there_are_no_hill_sessions(): void
    {
        $this->assertSame(['fahrtspiel_pyramide', 'fahrtspiel_1_1'], RunWorkouts::variantsFor(['type' => 'interval', 'phase' => 'base', 'hills' => false]));
        $this->assertNotContains('locker_bergsprints', RunWorkouts::variantsFor(['type' => 'easy_run', 'hills' => false]));
    }

    public function test_the_profile_saves_the_hill_switch(): void
    {
        $user = User::factory()->onboarded()->create();
        $user->runnerProfile()->create(['threshold_speed' => 4.5]);

        $this->actingAs($user)->postJson(route('onboarding.training-model'), [
            'training_model' => 'polarized', 'has_lactate_meter' => false, 'hills_available' => false,
        ])->assertOk();

        $this->assertFalse($user->runnerProfile->fresh()->hills_available);
    }

    // ── Rotation ─────────────────────────────────────────────────────────

    public function test_a_variant_from_the_last_three_weeks_is_left_out(): void
    {
        $allowed = ['vo2_1000', 'vo2_800', 'vo2_400'];
        $history = ['vo2_1000' => '2026-11-02', 'vo2_800' => '2026-10-01'];

        $this->assertSame(['vo2_800', 'vo2_400'], RunWorkouts::fresh($allowed, $history, '2026-11-16'));
    }

    public function test_the_plain_run_never_drops_out(): void
    {
        $fresh = RunWorkouts::fresh(['locker', 'locker_steigerungen'], ['locker' => '2026-11-15', 'locker_steigerungen' => '2026-11-14'], '2026-11-16');

        $this->assertSame(['locker'], $fresh);
        $this->assertSame('locker', RunWorkouts::pick(['locker', 'locker_bergsprints'], null, '2026-11-16'));
    }

    public function test_when_everything_ran_recently_the_oldest_comes_back(): void
    {
        $history = ['vo2_400' => '2026-11-10', 'vo2_30_30' => '2026-11-03'];

        $this->assertSame(['vo2_30_30'], RunWorkouts::fresh(['vo2_400', 'vo2_30_30'], $history, '2026-11-16'));
    }

    public function test_without_a_choice_the_least_recently_used_wins(): void
    {
        $history = ['vo2_1000' => '2026-10-20', 'vo2_800' => '2026-09-01'];

        $this->assertSame('vo2_800', RunWorkouts::pick(['vo2_1000', 'vo2_800'], null, '2026-11-16', $history));
    }

    /** Zwei Wochen im selben Plan: die zweite bekommt nicht dasselbe Intervall. */
    public function test_the_validator_rotates_within_the_window(): void
    {
        $days = [];
        $sessions = [];
        foreach (['2026-11-17', '2026-11-24'] as $date) {
            $days[$date] = ['date' => $date, 'slots' => [[
                'type' => 'interval', 'target_min' => 60, 'max_min' => 90, 'hard_min' => 20, 'required' => true, 'phase' => 'build',
            ]]];
            $sessions[] = ['date' => $date, 'type' => 'interval', 'title' => 'Intervalle', 'duration_min' => 60, 'workout' => 'vo2_1000'];
        }

        $build  = new \ReflectionMethod(TrainingPlanValidator::class, 'buildStructures');
        $result = $build->invoke(app(TrainingPlanValidator::class), $sessions, $days, self::PACES, [], true);

        $this->assertSame('vo2_1000', $result[0]['workout']);
        $this->assertNotSame('vo2_1000', $result[1]['workout']);
    }

    public function test_the_history_before_the_window_blocks_the_choice(): void
    {
        $date = '2026-11-17';
        $days = [$date => ['date' => $date, 'slots' => [[
            'type' => 'tempo_run', 'target_min' => 60, 'max_min' => 90, 'hard_min' => 25, 'required' => true, 'phase' => 'build',
        ]]]];

        $build  = new \ReflectionMethod(TrainingPlanValidator::class, 'buildStructures');
        $result = $build->invoke(app(TrainingPlanValidator::class), [
            ['date' => $date, 'type' => 'tempo_run', 'title' => 'Schwelle', 'duration_min' => 60, 'workout' => 'schwelle_bloecke'],
        ], $days, self::PACES, ['schwelle_bloecke' => '2026-11-10'], true);

        $this->assertNotSame('schwelle_bloecke', $result[0]['workout']);
        $this->assertSame(SessionContentService::stepsTotalKm($result[0]['steps']), $result[0]['distance_km']);
    }

    /** Der Prompt bietet nur an, was die Rotation übrig lässt. */
    public function test_the_prompt_offers_only_fresh_variants(): void
    {
        $choices = new \ReflectionMethod(WeeklyPatternService::class, 'workoutChoices');
        $text    = $choices->invoke(app(WeeklyPatternService::class),
            ['type' => 'interval', 'phase' => 'base'],
            '2026-11-17',
            ['hills' => false, 'workout_history' => ['fahrtspiel_pyramide' => '2026-11-10']],
        );

        $this->assertStringContainsString('fahrtspiel_1_1', $text);
        $this->assertStringNotContainsString('fahrtspiel_pyramide', $text);
        $this->assertStringNotContainsString('bergintervalle', $text);
    }

    /**
     * Gemeldet am 14.11.2026 aus dem Log: „Undefined array key 0“ in jeder
     * Plan-Verlängerung, sobald ein optionaler Kraft- oder Mobility-Slot an
     * einem offenen Tag lag und schon Workouts gelaufen waren.
     */
    public function test_a_slot_without_run_variants_survives_the_rotation(): void
    {
        $this->assertSame([], RunWorkouts::fresh([], ['locker' => '2026-11-10'], '2026-11-14'));

        $choices = new \ReflectionMethod(WeeklyPatternService::class, 'workoutChoices');
        foreach (['strength', 'mobility', 'core'] as $type) {
            $text = $choices->invoke(app(WeeklyPatternService::class),
                ['type' => $type, 'optional' => true, 'phase' => 'base'],
                '2026-11-14',
                ['hills' => true, 'workout_history' => ['vo2_800' => '2026-11-10']],
            );
            $this->assertSame('', $text);
        }
    }
}
