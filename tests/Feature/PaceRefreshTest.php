<?php

namespace Tests\Feature;

use App\Jobs\CalculateThresholdPaceJob;
use App\Models\Event;
use App\Models\RunnerProfile;
use App\Models\TrainingSession;
use App\Models\User;
use App\Services\AI\AthleteProfileService;
use App\Services\LiveActivity\LiveActivityService;
use App\Services\Run\PaceKeys;
use App\Services\Run\PaceRefresh;
use App\Services\Run\RunWorkouts;
use App\Services\Run\SessionStructure;
use App\Services\TrainingPaceService;
use App\Services\WebPushService;
use App\Services\Widget\WidgetPayload;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Geplante Läufe folgen einer neuen Schwelle (Jan, 04.12.2026).
 *
 * Eine Neuberechnung lässt jeden Tag stehen, der zum Gerüst passt — samt
 * den Tempi, mit denen er gebaut wurde. Am 04.12.2026 standen bei drei
 * Konten Einheiten aus zwei Ständen nebeneinander im Plan (ein lockerer Lauf
 * in 5:10–6:12, der nächste in 4:53–5:52). Ab 1,5 % Änderung der geltenden
 * Schwelle werden die Tempi jetzt ohne Modell nachgezogen; der Ablauf
 * bleibt, und was der Athlet sich selbst gewünscht hat, auch.
 */
class PaceRefreshTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-04 12:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** Ein Athlet mit gemessener Schwelle (Minuten je km, 4.5 = 4:30). */
    private function athlete(float $threshold = 4.5): User
    {
        $user = User::factory()->onboarded()->create();
        RunnerProfile::updateOrCreate(['user_id' => $user->id], [
            'threshold_speed' => $threshold, 'max_heart_rate' => 185, 'has_completed_setup' => true,
        ]);

        return $user->fresh();
    }

    private function setThreshold(User $user, float $threshold): void
    {
        RunnerProfile::where('user_id', $user->id)->update(['threshold_speed' => $threshold]);
    }

    /** Ein geplanter Lauf aus dem Katalog, gebaut mit den Tempi von heute. */
    private function plannedRun(User $user, int $inDays, string $type, int $minutes, array $attributes = [], array $wish = []): TrainingSession
    {
        $session = new TrainingSession($attributes + [
            'user_id' => $user->id, 'planned_date' => now()->addDays($inDays)->toDateString(),
            'type' => $type, 'title' => 'Lauf', 'intensity' => 'low',
            'duration_min' => $minutes, 'status' => 'planned',
        ]);
        $session->setRelation('user', $user->fresh());

        $this->assertTrue(app(SessionStructure::class)->apply(
            $session,
            $attributes['workout_variant'] ?? null,
            $wish['easy'] ?? null,
            $wish['hard'] ?? null,
            $wish['open_warmup'] ?? null,
        ));
        $session->unsetRelation('user');
        $session->save();

        return $session;
    }

    private function refresh(User $user, bool $force = false): array
    {
        return app(PaceRefresh::class)->forUser($user->fresh(), $force);
    }

    /** Die Tempotabelle des Athleten, wie sie gerade gilt. */
    private function table(User $user): array
    {
        return app(TrainingPaceService::class)->forEvent(new Event(), $user->fresh()->runnerProfile->vdot());
    }

    /** Art, Wiederholungen, Dauer bzw. Strecke — alles am Ablauf außer dem Tempo. */
    private static function shape(array $steps, bool $withDuration = true): array
    {
        return array_map(fn ($s) => [
            $s['type'], $s['label'], $s['repetitions'] ?? null, $s['distance_m'] ?? null,
            $withDuration && empty($s['distance_m']) ? $s['duration_min'] : null,
        ], $steps);
    }

    // ── Wann nachgezogen wird ────────────────────────────────────────────

    public function test_the_first_look_only_remembers_where_the_paces_stand(): void
    {
        $user    = $this->athlete(4.5);
        $session = $this->plannedRun($user, 2, 'easy_run', 40);

        $result = $this->refresh($user);

        $this->assertSame(0, $result['sessions']);
        $this->assertEqualsWithDelta($user->runnerProfile->vdot(), $user->fresh()->runnerProfile->paces_vdot, 0.0001);
        $this->assertSame($session->steps, $session->fresh()->steps);
    }

    /** Zwei Sekunden an der Schwelle: jede Einheit bekäme neue Zahlen, jede Uhr ein neues Workout. */
    public function test_a_small_shift_leaves_the_sessions_alone(): void
    {
        $user    = $this->athlete(4.5);
        $session = $this->plannedRun($user, 2, 'tempo_run', 50);
        $this->refresh($user);
        $base = $user->fresh()->runnerProfile->paces_vdot;

        $this->setThreshold($user, 4.47); // 4:28 statt 4:30, 0,7 %

        $this->assertSame(0, $this->refresh($user)['sessions']);
        $this->assertSame($session->steps, $session->fresh()->steps);
        $this->assertEqualsWithDelta($base, $user->fresh()->runnerProfile->paces_vdot, 0.0001, 'der gemerkte Stand bleibt der, auf dem die Einheiten stehen');
    }

    /** Zweimal 1 % sind 2 %: gemessen wird am Stand der Einheiten, nicht am Vortag. */
    public function test_small_shifts_add_up(): void
    {
        $user    = $this->athlete(4.5);
        $session = $this->plannedRun($user, 2, 'tempo_run', 50);
        $this->refresh($user);

        $this->setThreshold($user, 4.455);
        $this->assertSame(0, $this->refresh($user)['sessions']);

        $this->setThreshold($user, 4.41);
        $result = $this->refresh($user);

        $this->assertSame(1, $result['sessions']);
        $this->assertSame('4:30', $result['from']);
        $this->assertSame('4:25', $result['to']);
        $this->assertNotSame($session->steps, $session->fresh()->steps);
    }

    // ── Was sich ändert und was bleibt ───────────────────────────────────

    public function test_planned_runs_follow_a_new_threshold_and_keep_their_structure(): void
    {
        $user   = $this->athlete(4.5);
        $easy   = $this->plannedRun($user, 1, 'easy_run', 40, ['workout_variant' => 'locker']);
        $blocks = $this->plannedRun($user, 3, 'tempo_run', 55, ['workout_variant' => 'schwelle_bloecke']);
        $cruise = $this->plannedRun($user, 5, 'tempo_run', 50, ['workout_variant' => 'cruise_km']);
        $long   = $this->plannedRun($user, 7, 'long_run', 100, ['workout_variant' => 'lang_locker', 'distance_km' => 18]);
        $this->refresh($user);

        $old = $this->table($user);
        $this->setThreshold($user, 4.3); // 4:18 statt 4:30
        $new = $this->table($user);

        $this->assertSame(4, $this->refresh($user)['sessions']);

        // Locker nach Zeit: 40 min bleiben 40 min, die Strecke wächst.
        $after = $easy->fresh();
        $this->assertSame($new['easy'], $after->steps[0]['pace_target']);
        $this->assertSame($new['easy'], $after->pace_target);
        $this->assertSame(40, $after->duration_min);
        $this->assertGreaterThan($easy->distance_km, $after->distance_km);

        // Schwelle in Blöcken: derselbe Ablauf, neue Tempi.
        $after = $blocks->fresh();
        $this->assertSame(self::shape($blocks->steps), self::shape($after->steps));
        $this->assertSame(55, $after->duration_min);
        $this->assertSame($new['easy'], $after->steps[0]['pace_target']);
        $this->assertSame($new['threshold'], $after->steps[1]['pace_target']);
        $this->assertSame($new['threshold'], $after->pace_target);
        $this->assertNull($after->steps[2]['pace_target'], 'die Trabpause hat kein Tempo');

        // 1000er: die Meter bleiben, die geschätzte Dauer folgt.
        $after = $cruise->fresh();
        $this->assertSame(self::shape($cruise->steps), self::shape($after->steps));
        $this->assertSame(1000, $after->steps[1]['distance_m']);
        $this->assertSame($new['threshold'], $after->steps[1]['pace_target']);
        $this->assertLessThan($cruise->steps[1]['duration_min'], $after->steps[1]['duration_min']);
        $this->assertEqualsWithDelta(PaceKeys::mid($new['threshold']) / 60, $after->steps[1]['duration_min'], 0.011);

        // Langer Lauf: 18 km bleiben 18 km, er dauert kürzer.
        $after = $long->fresh();
        $this->assertSame(18000, $after->steps[0]['distance_m']);
        $this->assertEqualsWithDelta(18.0, $after->distance_km, 0.01);
        $this->assertSame($new['long'], $after->pace_target);
        $this->assertLessThan($long->duration_min, $after->duration_min);

        $this->assertNotSame($old['threshold'], $new['threshold']);
        $this->assertEqualsWithDelta($user->fresh()->runnerProfile->vdot(), $user->fresh()->runnerProfile->paces_vdot, 0.0001);
    }

    /** Nach dem Nachziehen steht dieselbe Einheit da, die der Katalog heute bauen würde. */
    public function test_a_followed_session_equals_a_freshly_built_one(): void
    {
        $user = $this->athlete(4.5);
        $old  = [
            $this->plannedRun($user, 2, 'tempo_run', 55, ['workout_variant' => 'over_under']),
            $this->plannedRun($user, 3, 'interval', 50, ['workout_variant' => 'vo2_3min']),
            $this->plannedRun($user, 4, 'easy_run', 45, ['workout_variant' => 'locker_steigerungen']),
            $this->plannedRun($user, 5, 'progressive_run', 50, ['workout_variant' => 'progressiv']),
        ];
        $this->refresh($user);

        $this->setThreshold($user, 4.3);
        $this->refresh($user);

        foreach ($old as $session) {
            $fresh = $this->plannedRun($user, 9, $session->type, $session->duration_min, ['workout_variant' => $session->workout_variant]);
            $after = $session->fresh();

            $this->assertSame($fresh->steps, $after->steps, $session->workout_variant);
            $this->assertSame($fresh->pace_target, $after->pace_target, $session->workout_variant);
            $this->assertSame($fresh->duration_min, $after->duration_min, $session->workout_variant);
            $this->assertEqualsWithDelta((float) $fresh->distance_km, (float) $after->distance_km, 0.001, $session->workout_variant);
        }
    }

    /**
     * Jeder Baustein des Katalogs: jedes Tempo trägt seinen Schlüssel, und
     * mit einer anderen Tabelle neu gerechnet stehen genau deren Tempi da.
     * Ein neuer Baustein ohne Schlüssel fiele hier auf.
     */
    public function test_every_pace_in_the_catalog_knows_where_it_comes_from(): void
    {
        $catalog = app(RunWorkouts::class);
        $paces   = app(TrainingPaceService::class);
        $event   = new Event(['race_distance' => 'half_marathon', 'target_time_hours' => 1, 'target_time_minutes' => 35]);
        $a       = $paces->forEvent($event, 45.0);
        $b       = $paces->forEvent($event, 48.0);

        $variants = RunWorkouts::VARIANTS + ['norwegian' => array_merge(...array_values(RunWorkouts::NORWEGIAN_VARIANTS))];

        foreach ($variants as $type => $list) {
            foreach ($list as $variant) {
                $built = $catalog->build($type === 'norwegian' ? 'tempo_run' : $type, $variant, [
                    'minutes' => 70, 'km' => 20, 'hard_min' => 24, 'race_km' => 6, 'paces' => $a,
                ]);
                $this->assertNotNull($built, $variant);

                foreach ($built['steps'] as $step) {
                    if ($step['pace_target'] !== null) {
                        $this->assertArrayHasKey('pace_key', $step, "{$variant}: {$step['label']}");
                        $this->assertSame($step['pace_target'], PaceKeys::resolve($step['pace_key'], $a), "{$variant}: {$step['label']}");
                    } else {
                        $this->assertArrayNotHasKey('pace_key', $step, "{$variant}: {$step['label']}");
                    }
                }

                [$moved] = PaceKeys::repace($built['steps'], $b);

                $this->assertSame(self::shape($built['steps']), self::shape($moved), $variant);
                foreach ($moved as $step) {
                    if (isset($step['pace_key'])) {
                        $this->assertSame(PaceKeys::resolve($step['pace_key'], $b), $step['pace_target'], "{$variant}: {$step['label']}");
                    }
                }

                // Zurück mit der alten Tabelle: wieder genau der gebaute Ablauf.
                [$back] = PaceKeys::repace($moved, $a);
                $this->assertSame($built['steps'], $back, $variant);
            }
        }
    }

    // ── Was der Athlet sich gewünscht hat, bleibt ────────────────────────

    public function test_an_easy_pace_the_athlete_asked_for_stays(): void
    {
        $user    = $this->athlete(4.5);
        $session = $this->plannedRun($user, 2, 'easy_run', 40, ['pinned_at' => now()], ['easy' => '6:00–6:30']);
        $other   = $this->plannedRun($user, 3, 'easy_run', 40);
        $this->refresh($user);

        $this->assertSame('6:00–6:30', $session->steps[0]['pace_target']);
        $this->assertArrayNotHasKey('pace_key', $session->steps[0]);

        $this->setThreshold($user, 4.3);

        $this->assertSame(1, $this->refresh($user)['sessions'], 'nur der Lauf ohne Wunsch');
        $this->assertSame($session->steps, $session->fresh()->steps);
        $this->assertSame('6:00–6:30', $session->fresh()->pace_target);
        $this->assertNotSame($other->steps, $other->fresh()->steps);
    }

    /** „Die Intervalle lieber in 4:09": die Intervalle bleiben, Ein- und Auslaufen folgen. */
    public function test_a_hard_pace_the_athlete_asked_for_stays_while_the_warmup_follows(): void
    {
        $user    = $this->athlete(4.5);
        $session = $this->plannedRun($user, 2, 'interval', 50, ['workout_variant' => 'vo2_3min', 'pinned_at' => now()], ['hard' => '4:09']);
        $this->refresh($user);

        $this->setThreshold($user, 4.3);
        $this->refresh($user);

        $after = $session->fresh();
        $new   = $this->table($user);

        $this->assertSame('4:09', $after->steps[1]['pace_target']);
        $this->assertSame('4:09', $after->pace_target);
        $this->assertSame($new['easy'], $after->steps[0]['pace_target']);
        $this->assertSame($new['easy'], $after->steps[count($after->steps) - 1]['pace_target']);
    }

    /** Ein Builder-Workout trägt eigene Abschnitte ohne Schlüssel — es bleibt. */
    public function test_a_builder_workout_stays(): void
    {
        $user  = $this->athlete(4.5);
        $steps = [
            ['type' => 'warmup', 'label' => 'Einlaufen', 'duration_min' => 10, 'distance_m' => null, 'pace_target' => '5:10–6:10', 'zone' => 1, 'repetitions' => null],
            ['type' => 'work', 'label' => '500 m schnell', 'duration_min' => 1.9, 'distance_m' => 500, 'pace_target' => '3:50', 'zone' => 5, 'repetitions' => 8],
            ['type' => 'rest', 'label' => 'Pause', 'duration_min' => 1.5, 'distance_m' => null, 'pace_target' => null, 'zone' => 1, 'repetitions' => 8],
        ];
        $session = TrainingSession::create([
            'user_id' => $user->id, 'planned_date' => now()->addDays(2)->toDateString(), 'type' => 'interval',
            'title' => 'Mein Workout', 'intensity' => 'high', 'duration_min' => 37, 'distance_km' => 6.5,
            'pace_target' => '3:50', 'status' => 'planned', 'pinned_at' => now(), 'steps' => $steps,
        ]);
        $this->refresh($user);

        $this->setThreshold($user, 4.3);

        $this->assertSame(0, $this->refresh($user)['sessions']);
        $this->assertSame($steps, $session->fresh()->steps);
    }

    /**
     * Das Renntempo der Woche liegt auf dem Weg von der Form zum Ziel
     * (`race_pace` am Slot) — es gehört zur Woche und bleibt; der lockere
     * Teil desselben Laufs folgt.
     */
    public function test_the_race_pace_of_the_week_stays_while_the_long_part_follows(): void
    {
        $user  = $this->athlete(4.5);
        $table = $this->table($user);
        $built = app(RunWorkouts::class)->forSlot(
            ['type' => 'long_run', 'workout' => 'lang_renntempo', 'distance_km' => 20, 'duration_min' => 115, 'date' => now()->addDays(3)->toDateString()],
            ['type' => 'long_run', 'race_km' => 5, 'race_pace' => '4:47'],
            $table,
        );

        $this->assertSame('4:47', $built['steps'][1]['pace_target']);
        // Die Tabelle kennt `race` nicht — nur eine neue Zielzeit rechnet es nach.
        $this->assertSame(\App\Services\Run\PaceKeys::RACE, $built['steps'][1]['pace_key']);
        $this->assertSame('long', $built['steps'][0]['pace_key']);

        $session = TrainingSession::create([
            'user_id' => $user->id, 'planned_date' => now()->addDays(3)->toDateString(), 'type' => 'long_run',
            'title' => 'Langer Lauf', 'intensity' => 'medium', 'status' => 'planned',
            'workout_variant' => 'lang_renntempo', 'steps' => $built['steps'],
            'duration_min' => $built['duration_min'], 'distance_km' => $built['distance_km'], 'pace_target' => $built['pace_target'],
        ]);
        $this->refresh($user);

        $this->setThreshold($user, 4.3);
        $this->refresh($user);

        $after = $session->fresh();

        $this->assertSame('4:47', $after->steps[1]['pace_target']);
        $this->assertSame(5000, $after->steps[1]['distance_m']);
        $this->assertSame($this->table($user)['long'], $after->steps[0]['pace_target']);
        $this->assertEqualsWithDelta(20.0, $after->distance_km, 0.01);
    }

    /** Ein offenes Einlaufen (Lap-Taste) bleibt offen; gezählt wird weiter nur, was feststeht. */
    public function test_an_open_warmup_stays_open(): void
    {
        $user    = $this->athlete(4.5);
        $session = $this->plannedRun($user, 2, 'tempo_run', 50, ['workout_variant' => 'schwelle_dauer', 'pinned_at' => now()], ['open_warmup' => true]);
        $this->refresh($user);

        $this->setThreshold($user, 4.3);
        $this->refresh($user);

        $after = $session->fresh();
        $new   = $this->table($user);

        $this->assertTrue($after->steps[0]['open']);
        $this->assertSame(0, (int) $after->steps[0]['duration_min']);
        $this->assertSame($new['easy'], $after->steps[0]['pace_target']);
        $this->assertSame($new['threshold'], $after->steps[1]['pace_target']);
        $this->assertSame($session->duration_min, $after->duration_min);
    }

    public function test_only_planned_runs_from_today_follow(): void
    {
        $user  = $this->athlete(4.5);
        $other = $this->athlete(4.5);

        $done      = $this->plannedRun($user, 1, 'easy_run', 40);
        $done->update(['status' => 'completed']);
        $skipped   = $this->plannedRun($user, 2, 'easy_run', 40);
        $skipped->update(['status' => 'skipped']);
        $yesterday = $this->plannedRun($user, -1, 'easy_run', 40);
        $foreign   = $this->plannedRun($other, 2, 'easy_run', 40);
        $today     = $this->plannedRun($user, 0, 'easy_run', 40);
        $this->refresh($user);
        $this->refresh($other);

        $this->setThreshold($user, 4.3);

        $this->assertSame(1, $this->refresh($user)['sessions']);

        foreach ([$done, $skipped, $yesterday, $foreign] as $session) {
            $this->assertSame($session->steps, $session->fresh()->steps);
        }
        $this->assertNotSame($today->steps, $today->fresh()->steps);
    }

    // ── Jede Ansicht zeigt die neuen Zahlen ──────────────────────────────

    public function test_today_the_widget_and_the_live_activity_show_the_new_numbers(): void
    {
        $user = $this->athlete(4.5);
        $session = $this->plannedRun($user, 0, 'tempo_run', 50, ['workout_variant' => 'schwelle_dauer', 'title' => 'Schwelle am Stück']);
        $this->refresh($user);

        $this->setThreshold($user, 4.3);
        $this->refresh($user);

        $after = $session->fresh();
        $new   = $this->table($user);
        $this->assertSame($new['threshold'], $after->pace_target);

        $props = null;
        $this->actingAs($user->fresh())->get('/dashboard')->assertOk()
            ->assertInertia(function ($page) use (&$props) {
                $props = $page->toArray()['props'];
            });
        $slide = $props['today']['hero']['slides'][0];

        $this->assertSame($after->id, $slide['id']);
        $this->assertSame($after->pace_target, $slide['pace_target']);
        $this->assertEqualsWithDelta((float) $after->distance_km, (float) $slide['distance_km'], 0.001);
        $this->assertSame($new['threshold'], collect($slide['steps'])->firstWhere('type', 'work')['pace_target']);

        $widget = app(WidgetPayload::class)->build($user->fresh());
        $item   = collect(collect($widget['days'])->firstWhere('date', '2026-12-04')['items'])->first();
        $this->assertSame(WidgetPayload::paceValue($after->pace_target, $after->steps), $item['pace']);

        $live = app(LiveActivityService::class)->state($user->fresh(), CarbonImmutable::today());
        $this->assertStringContainsString($new['threshold'], json_encode($live, JSON_UNESCAPED_UNICODE));
    }

    // ── Auslöser ─────────────────────────────────────────────────────────

    public function test_a_newly_calculated_threshold_moves_the_planned_runs_at_once(): void
    {
        Queue::fake();

        $user    = $this->athlete(4.5);
        $session = $this->plannedRun($user, 2, 'tempo_run', 50, ['workout_variant' => 'schwelle_dauer']);
        $this->refresh($user);

        $this->mock(AthleteProfileService::class, function ($m) {
            $m->shouldReceive('forUser')->andReturnSelf();
            $m->shouldReceive('calculateThresholdPaceWithAI')
                ->andReturn(['pace' => 4.35, 'range' => null, 'confidence' => 'high', 'evidence' => []]);
        });
        $this->mock(WebPushService::class, fn ($m) => $m->shouldReceive('sendToUser')->andReturnNull());

        \App\Models\Activity::create([
            'user_id' => $user->id, 'strava_id' => 4242, 'name' => 'Lauf', 'type' => 'Run',
            'start_date' => now(), 'distance' => 10000, 'moving_time' => 3000,
            'elapsed_time' => 3000, 'average_speed' => 3.33,
        ]);

        (new CalculateThresholdPaceJob($user->id))->handle(app(AthleteProfileService::class), app(WebPushService::class));

        $this->assertSame('4:21', $session->fresh()->pace_target);
    }

    public function test_the_nightly_command_looks_at_everyone_with_planned_runs(): void
    {
        $a = $this->athlete(4.5);
        $b = $this->athlete(5.0);
        $first  = $this->plannedRun($a, 2, 'easy_run', 40);
        $second = $this->plannedRun($b, 2, 'easy_run', 40);

        Artisan::call('paces:refresh');
        $this->assertNotNull($a->fresh()->runnerProfile->paces_vdot);

        $this->setThreshold($a, 4.3);
        $this->setThreshold($b, 4.98);

        Artisan::call('paces:refresh');

        $this->assertNotSame($first->steps, $first->fresh()->steps);
        $this->assertSame($second->steps, $second->fresh()->steps, 'unter 1,5 % bleibt die Einheit');

        Artisan::call('paces:refresh', ['--user' => $b->id, '--force' => true]);

        $this->assertNotSame($second->steps, $second->fresh()->steps);
    }

    // ── Der Bestand von vor dem 04.12.2026 ───────────────────────────────

    /** Eine Einheit ohne Schlüssel, wie sie vor dem Umbau gespeichert wurde. */
    private function legacy(TrainingSession $session): TrainingSession
    {
        $session->steps = array_map(fn ($s) => array_diff_key($s, ['pace_key' => true]), $session->steps);
        $session->saveQuietly();

        return $session;
    }

    public function test_older_sessions_get_their_keys_where_the_paces_are_todays(): void
    {
        $user    = $this->athlete(4.5);
        $session = $this->plannedRun($user, 2, 'interval', 50, ['workout_variant' => 'fahrtspiel_1_1']);
        $keyed   = $session->steps;
        $this->legacy($session);

        $this->assertSame(1, app(PaceRefresh::class)->backfill($user->fresh()));
        $this->assertSame($keyed, $session->fresh()->steps);
        $this->assertSame(0, app(PaceRefresh::class)->backfill($user->fresh()), 'ein zweiter Lauf ändert nichts');
    }

    /**
     * Der Fall vom 04.12.2026: Einheiten aus einem älteren Stand neben
     * neueren. Die Suche findet den Stand, mit dem sie gebaut wurden, und
     * der erzwungene Lauf zieht sie auf heute.
     */
    public function test_older_sessions_from_an_earlier_threshold_are_found_and_brought_up_to_date(): void
    {
        $user  = $this->athlete(4.5);
        $stale = [
            $this->legacy($this->plannedRun($user, 2, 'easy_run', 40, ['workout_variant' => 'locker'])),
            $this->legacy($this->plannedRun($user, 3, 'interval', 50, ['workout_variant' => 'fahrtspiel_1_1'])),
            $this->legacy($this->plannedRun($user, 4, 'long_run', 100, ['workout_variant' => 'lang_locker', 'distance_km' => 18])),
        ];

        $this->setThreshold($user, 4.7); // die Form ist seither gesunken
        $new = $this->table($user);

        $refresh = app(PaceRefresh::class);
        $this->assertSame(3, $refresh->backfill($user->fresh()));
        $this->assertSame(3, $refresh->forUser($user->fresh(), force: true)['sessions']);

        $this->assertSame($new['easy'], $stale[0]->fresh()->pace_target);
        $this->assertSame($new['interval'], $stale[1]->fresh()->pace_target);
        $this->assertSame($new['easy'], $stale[1]->fresh()->steps[0]['pace_target']);
        $this->assertSame($new['long'], $stale[2]->fresh()->pace_target);
        $this->assertEqualsWithDelta(18.0, $stale[2]->fresh()->distance_km, 0.01);
    }

    /** Hinter einem Pin kann ein Wunsch stehen: dort wird nicht gesucht, und ein Wunsch bekommt nie einen Schlüssel. */
    public function test_pinned_older_sessions_are_not_explained_away(): void
    {
        $user   = $this->athlete(4.5);
        $wish   = $this->legacy($this->plannedRun($user, 2, 'easy_run', 40, ['pinned_at' => now()], ['easy' => '6:00–6:30']));
        $pinned = $this->legacy($this->plannedRun($user, 3, 'easy_run', 40, ['pinned_at' => now()]));

        $this->setThreshold($user, 4.7);

        $refresh = app(PaceRefresh::class);
        $refresh->backfill($user->fresh());
        $refresh->forUser($user->fresh(), force: true);

        $this->assertSame($wish->steps, $wish->fresh()->steps);
        $this->assertSame($pinned->steps, $pinned->fresh()->steps);
    }
}
