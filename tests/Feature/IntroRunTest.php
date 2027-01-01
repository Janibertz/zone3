<?php

namespace Tests\Feature;

use App\Jobs\GenerateEventTrainingPlanJob;
use App\Jobs\GenerateSessionReviewJob;
use App\Jobs\RegeneratePlanJob;
use App\Models\Activity;
use App\Models\CoachMessage;
use App\Models\Event;
use App\Models\RunnerProfile;
use App\Models\TrainingPlan;
use App\Models\TrainingSession;
use App\Models\User;
use App\Services\AI\TrainingPlanGenerator;
use App\Services\Plan\IntroRun;
use App\Services\PlanContextBuilder;
use App\Services\Run\RunWorkouts;
use App\Services\Run\SessionStructure;
use App\Services\Today\TodayExtras;
use App\Services\Plan\TrainingWeek;
use App\Services\Wellbeing\HarderProposal;
use App\Services\WeeklyPatternService;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Der Kennenlernlauf (05.12.2026, Design-Prüfung, Befund „Tag 1 ist ein
 * Ruhetag“): im allerersten Plan steht am ersten Tag ein kurzer lockerer
 * Lauf, danach fragt der Coach, wie sich das Tempo angefühlt hat.
 *
 * Heute ist Mittwoch, 09.12.2026, 10:00. Das Rennen ist ein Halbmarathon am
 * 25.04.2027.
 */
class IntroRunTest extends TestCase
{
    use RefreshDatabase;

    private const TODAY    = '2026-12-09';
    private const TOMORROW = '2026-12-10';

    protected function setUp(): void
    {
        parent::setUp();
        $this->at(self::TODAY . ' 10:00:00');
        $this->withoutVite();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    private function at(string $now): void
    {
        Carbon::setTestNow($now);
        CarbonImmutable::setTestNow($now);
    }

    /** @return array{0: User, 1: Event} */
    private function athlete(array $grid = [], array $profile = [], array $event = []): array
    {
        $user = User::factory()->onboarded()->create(['name' => 'Lena Neu']);
        $week = array_fill_keys(['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday'], ['available' => true, 'duration_min' => 60]);
        $week['sunday'] = ['available' => true, 'duration_min' => 120];

        RunnerProfile::create(['user_id' => $user->id, 'threshold_speed' => 5.5, 'weekly_availability' => array_replace($week, $grid)] + $profile);

        $race = Event::create($event + [
            'user_id' => $user->id, 'name' => 'Halbmarathon', 'event_date' => '2027-04-25',
            'race_distance' => 'half_marathon', 'priority' => 'A',
            'target_time_hours' => 1, 'target_time_minutes' => 55,
        ]);

        return [$user->fresh(), $race];
    }

    private function skeleton(User $user, Event $event): array
    {
        return app(PlanContextBuilder::class)->build($user->fresh(), $event->fresh(), [])->skeleton;
    }

    /** @return array<string, array> Datum → Slot des Kennenlernlaufs */
    private function introDays(array $skeleton): array
    {
        $found = [];
        foreach ($skeleton['days'] as $date => $day) {
            foreach ($day['slots'] as $slot) {
                if (! empty($slot['intro'])) {
                    $found[$date] = $slot;
                }
            }
        }

        return $found;
    }

    /** Die Modellantwort: je Slot eine Einheit — und was das Modell sonst noch dazuschreibt. */
    private function fakeModel(User $user, Event $event, array $extra = []): void
    {
        $answer = [];
        foreach ($this->skeleton($user, $event)['days'] as $date => $day) {
            foreach ($day['slots'] as $slot) {
                if (! empty($slot['bike'])) {
                    continue;
                }
                $answer[] = [
                    'date' => $date, 'type' => $slot['type'], 'title' => 'Lockerer Dauerlauf',
                    'description' => 'Ruhig laufen.', 'distance_km' => 0, 'duration_min' => 50,
                    'intensity' => 'low', 'part' => $slot['double'] ?? null,
                ];
            }
        }

        $planner = \Mockery::mock(TrainingPlanGenerator::class)->makePartial();
        $planner->shouldReceive('withCoach')->andReturnSelf();
        $planner->shouldReceive('forUser')->andReturnSelf();
        $planner->shouldReceive('generateEventTrainingPlan')->andReturn([...$answer, ...$extra]);
        $this->app->instance(TrainingPlanGenerator::class, $planner);
    }

    private function intro(User $user): ?TrainingSession
    {
        return TrainingSession::where('user_id', $user->id)->where('workout_variant', RunWorkouts::INTRO)->first();
    }

    // ── Ob und an welchem Tag ────────────────────────────────────────────

    public function test_the_first_plan_starts_with_the_intro_run_on_day_one(): void
    {
        [$user, $event] = $this->athlete();
        $skeleton = $this->skeleton($user, $event);
        $intro    = $this->introDays($skeleton);

        $this->assertSame([self::TODAY], array_keys($intro));
        $slot = $intro[self::TODAY];
        $this->assertSame('easy_run', $slot['type']);
        $this->assertSame(30, $slot['target_min']);
        $this->assertSame(30, $slot['max_min']);
        $this->assertGreaterThan(0, $slot['target_km']);
        $this->assertFalse($slot['hard']);

        // Am Tag steht nur der Lauf, und der Tag ist kein Ruhetag.
        $this->assertCount(1, $skeleton['days'][self::TODAY]['slots']);
        $this->assertEmpty($skeleton['days'][self::TODAY]['rest'] ?? null);
        $this->assertSame([RunWorkouts::INTRO], RunWorkouts::variantsFor($slot));
    }

    public function test_a_blocked_first_day_moves_it_to_the_next_free_day(): void
    {
        [$user, $event] = $this->athlete(['wednesday' => ['available' => false, 'duration_min' => 0]]);

        $this->assertSame([self::TOMORROW], array_keys($this->introDays($this->skeleton($user, $event))));
    }

    public function test_a_fixed_appointment_keeps_its_day(): void
    {
        [$user, $event] = $this->athlete(['wednesday' => ['available' => true, 'duration_min' => 60, 'fixed' => ['type' => 'easy_run', 'label' => 'Laufclub']]]);
        $skeleton = $this->skeleton($user, $event);

        $this->assertSame([self::TOMORROW], array_keys($this->introDays($skeleton)));
        $this->assertNotEmpty(collect($skeleton['days'][self::TODAY]['slots'])->first(fn ($s) => ! empty($s['fixed'])));
    }

    public function test_a_short_day_gets_a_short_intro_run(): void
    {
        [$user, $event] = $this->athlete(['wednesday' => ['available' => true, 'duration_min' => 20]]);
        $intro = $this->introDays($this->skeleton($user, $event));

        $this->assertSame(20, $intro[self::TODAY]['target_min']);
    }

    public function test_late_in_the_evening_it_moves_to_tomorrow(): void
    {
        [$user, $event] = $this->athlete();

        $this->at(self::TODAY . ' 19:59:00');
        $this->assertSame([self::TODAY], array_keys($this->introDays($this->skeleton($user, $event))));

        $this->at(self::TODAY . ' 20:00:00');
        $this->assertSame([self::TOMORROW], array_keys($this->introDays($this->skeleton($user, $event))));
    }

    public function test_nothing_is_planned_before_the_intro_run(): void
    {
        // Jan, 01.01.2027: Onboarding um 21 Uhr abgeschlossen, der
        // Kennenlernlauf rückte auf morgen, und heute Abend standen
        // VO2-Intervalle im Plan. Vor dem ersten Lauf steht nichts.
        [$user, $event] = $this->athlete();
        $this->at(self::TODAY . ' 21:00:00');

        $days = $this->skeleton($user, $event)['days'];
        $this->assertSame([self::TOMORROW], array_keys($this->introDays(['days' => $days])));
        $this->assertSame([], $days[self::TODAY]['slots']);
        $this->assertFalse($days[self::TODAY]['available']);
    }

    /** „Plan aktualisieren“ am selben Abend: heute bleibt leer (Prüfer, 01.01.2027). */
    public function test_a_rebuild_the_same_evening_keeps_today_empty(): void
    {
        [$user, $event] = $this->athlete();
        $this->at(self::TODAY . ' 21:00:00');
        $this->fakeModel($user, $event);
        dispatch_sync(new GenerateEventTrainingPlanJob($event->id, $user->id));
        $this->assertSame(self::TOMORROW, $this->intro($user)->planned_date->toDateString());

        // Jede Neuberechnung danach baut das Gerüst mit dem stehenden Lauf.
        $this->at(self::TODAY . ' 21:30:00');
        $days = $this->skeleton($user, $event)['days'];
        $this->assertSame([self::TOMORROW], array_keys($this->introDays(['days' => $days])));
        $this->assertSame([], $days[self::TODAY]['slots']);
    }

    /** Gepinnt (Coach, verschoben) zählt er weiter als Grenze (Prüfer, 01.01.2027). */
    public function test_a_pinned_intro_run_still_keeps_today_empty(): void
    {
        [$user, $event] = $this->athlete();
        $this->at(self::TODAY . ' 21:00:00');
        $this->fakeModel($user, $event);
        dispatch_sync(new GenerateEventTrainingPlanJob($event->id, $user->id));
        $this->intro($user)->update(['pinned_at' => now()]);

        $this->at(self::TODAY . ' 21:30:00');
        $this->assertSame([], $this->skeleton($user->fresh(), $event)['days'][self::TODAY]['slots']);
    }

    /** Passt sein Tag nicht mehr (gesperrt), bleibt heute trotzdem leer. */
    public function test_a_locked_intro_day_still_keeps_today_empty(): void
    {
        [$user, $event] = $this->athlete();
        $this->at(self::TODAY . ' 21:00:00');
        $this->fakeModel($user, $event);
        dispatch_sync(new GenerateEventTrainingPlanJob($event->id, $user->id));

        $weekday = strtolower(\Carbon\Carbon::parse(self::TOMORROW)->englishDayOfWeek);
        $profile = $user->runnerProfile()->first();
        $grid = $profile->weekly_availability;
        $grid[$weekday] = ['available' => false, 'duration_min' => 0];
        $profile->update(['weekly_availability' => $grid]);

        $this->at(self::TODAY . ' 21:30:00');
        $this->assertSame([], $this->skeleton($user->fresh(), $event)['days'][self::TODAY]['slots']);
    }

    /** Was heute schon eigenes steht (Coach, gepinnt), bleibt neben der Sperre stehen. */
    public function test_a_pinned_session_before_the_intro_run_keeps_its_day(): void
    {
        [$user, $event] = $this->athlete();
        $this->at(self::TODAY . ' 21:00:00');
        $this->fakeModel($user, $event);
        dispatch_sync(new GenerateEventTrainingPlanJob($event->id, $user->id));
        $plan = \App\Models\TrainingPlan::where('user_id', $user->id)->where('is_active', true)->first();
        TrainingSession::create([
            'user_id' => $user->id, 'training_plan_id' => $plan->id, 'event_id' => $event->id,
            'planned_date' => self::TODAY, 'type' => 'strength', 'title' => 'Kraft', 'status' => 'planned', 'pinned_at' => now(), 'intensity' => 'low',
        ]);

        $this->at(self::TODAY . ' 21:30:00');
        $this->assertTrue($this->skeleton($user->fresh(), $event)['days'][self::TODAY]['available']);
    }

    /** Nach hinten gezogen: nur der Rest von heute bleibt leer, die Tage dazwischen plant der Plan (Prüfer, 01.01.2027). */
    public function test_a_later_pinned_intro_run_leaves_the_days_between_to_the_plan(): void
    {
        [$user, $event] = $this->athlete();
        $this->at(self::TODAY . ' 21:00:00');
        $this->fakeModel($user, $event);
        dispatch_sync(new GenerateEventTrainingPlanJob($event->id, $user->id));
        $later = \Carbon\Carbon::parse(self::TODAY)->addDays(4)->toDateString();
        $this->intro($user)->update(['pinned_at' => now(), 'planned_date' => $later]);

        $this->at(self::TODAY . ' 21:30:00');
        $days = $this->skeleton($user->fresh(), $event)['days'];
        $this->assertFalse($days[self::TODAY]['available']);
        $this->assertTrue($days[self::TOMORROW]['available']);

        // Am nächsten Morgen gilt wieder alles wie immer.
        $this->at(self::TOMORROW . ' 08:00:00');
        $this->assertTrue($this->skeleton($user->fresh(), $event)['days'][self::TOMORROW]['available']);
    }

    /** Eine Einheit ohne Plan von heute öffnet den Tag nicht wieder für den Plan (Prüfer, 01.01.2027). */
    public function test_a_planless_session_today_does_not_reopen_the_day(): void
    {
        [$user, $event] = $this->athlete();
        TrainingSession::create([
            'user_id' => $user->id, 'planned_date' => self::TODAY, 'type' => 'strength', 'title' => 'Kraft aus dem Builder',
            'status' => 'planned', 'pinned_at' => now(), 'intensity' => 'low',
        ]);
        $this->at(self::TODAY . ' 21:00:00');
        $this->fakeModel($user, $event);
        dispatch_sync(new GenerateEventTrainingPlanJob($event->id, $user->id));

        $this->at(self::TODAY . ' 21:30:00');
        $this->assertSame([], $this->skeleton($user->fresh(), $event)['days'][self::TODAY]['slots']);
    }

    /** Gelöscht am selben Abend: heute bleibt trotzdem leer (Prüfer, 01.01.2027). */
    public function test_a_deleted_intro_run_still_keeps_today_empty(): void
    {
        [$user, $event] = $this->athlete();
        $this->at(self::TODAY . ' 21:00:00');
        $this->fakeModel($user, $event);
        dispatch_sync(new GenerateEventTrainingPlanJob($event->id, $user->id));
        $this->intro($user)->delete();

        $this->at(self::TODAY . ' 21:45:00');
        $this->assertSame([], $this->skeleton($user->fresh(), $event)['days'][self::TODAY]['slots']);
    }

    /** Am Vormittag entstanden: eine Neuberechnung am Abend plant wie immer. */
    public function test_a_first_plan_from_the_morning_is_not_touched_in_the_evening(): void
    {
        [$user, $event] = $this->athlete();
        $this->at(self::TODAY . ' 10:00:00');
        $this->fakeModel($user, $event);
        dispatch_sync(new GenerateEventTrainingPlanJob($event->id, $user->id));
        $this->intro($user)->update(['pinned_at' => now(), 'planned_date' => self::TOMORROW]);

        $this->at(self::TODAY . ' 21:00:00');
        $this->assertTrue($this->skeleton($user->fresh(), $event)['days'][self::TODAY]['available']);
    }

    public function test_a_run_already_done_today_leaves_today_without_a_plan(): void
    {
        [$user, $event] = $this->athlete();
        Activity::create([
            'user_id' => $user->id, 'strava_id' => 4712, 'name' => 'Morgenlauf', 'type' => 'Run',
            'start_date' => self::TODAY . ' 07:00:00', 'distance' => 6000, 'moving_time' => 2100, 'elapsed_time' => 2100, 'average_speed' => 2.86,
        ]);

        $this->assertSame([], $this->skeleton($user, $event)['days'][self::TODAY]['slots']);
    }

    public function test_a_run_already_done_today_moves_it_to_tomorrow(): void
    {
        [$user, $event] = $this->athlete();
        Activity::create([
            'user_id' => $user->id, 'strava_id' => 4711, 'name' => 'Morgenlauf', 'type' => 'Run',
            'start_date' => self::TODAY . ' 07:00:00', 'distance' => 6000, 'moving_time' => 2100, 'elapsed_time' => 2100, 'average_speed' => 2.86,
        ]);

        $this->assertSame([self::TOMORROW], array_keys($this->introDays($this->skeleton($user, $event))));
    }

    public function test_a_day_with_a_scheduled_session_is_skipped(): void
    {
        [$user, $event] = $this->athlete();
        TrainingSession::create([
            'user_id' => $user->id, 'planned_date' => self::TODAY, 'type' => 'strength', 'title' => 'Kraft', 'description' => '',
            'intensity' => 'medium', 'status' => 'planned', 'duration_min' => 30, 'pinned_at' => now(),
        ]);

        $this->assertSame([self::TOMORROW], array_keys($this->introDays($this->skeleton($user, $event))));
    }

    public function test_no_free_day_in_the_first_week_means_no_intro_run(): void
    {
        $off = ['available' => false, 'duration_min' => 0];
        [$user, $event] = $this->athlete(array_fill_keys(['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'], $off));

        $this->assertSame([], $this->introDays($this->skeleton($user, $event)));
    }

    public function test_only_the_very_first_plan_gets_it(): void
    {
        [$user, $event] = $this->athlete();
        $user->forceFill(['first_plan_at' => '2026-06-01 10:00:00'])->save();

        $this->assertSame([], $this->introDays($this->skeleton($user, $event)));
    }

    public function test_a_later_plan_start_gets_none(): void
    {
        [$user, $event] = $this->athlete(event: ['plan_start_date' => '2026-12-14']);

        $this->assertSame([], $this->introDays($this->skeleton($user, $event)));
    }

    public function test_a_comeback_gets_none(): void
    {
        [$user, $event] = $this->athlete();
        $from = CarbonImmutable::parse(self::TODAY);

        $this->assertNull(app(IntroRun::class)->forPlan($user, $event, $from, $from->addDays(13), ['step' => 1]));
        $this->assertNotNull(app(IntroRun::class)->forPlan($user, $event, $from, $from->addDays(13), null));
    }

    /** Am Tag des Kennenlernlaufs steht weder Kraft noch Rad. */
    public function test_nothing_else_lands_on_the_intro_day(): void
    {
        [$user, $event] = $this->athlete(profile: ['strength_enabled' => true, 'strength_days_per_week' => 3]);
        $skeleton = $this->skeleton($user, $event);

        $this->assertCount(1, $skeleton['days'][self::TODAY]['slots']);
        $this->assertTrue(
            collect($skeleton['days'])->flatMap(fn ($d) => $d['slots'])->contains(fn ($s) => $s['type'] === 'strength'),
            'Kraft steht im Plan, nur nicht am Tag des Kennenlernlaufs.',
        );
    }

    /**
     * Er nimmt den ersten Tag, die harte Einheit rückt nach hinten. An einem
     * Samstag stand sie damit am Sonntag — und am Montag die der nächsten
     * Woche. Der Abstand gilt über die Wochengrenze.
     */
    public function test_hard_sessions_keep_their_distance_across_the_week_boundary(): void
    {
        foreach (['2026-12-12 10:00' => null, '2026-12-13 10:00' => '2026-01-01'] as $now => $hadPlan) {
            $this->at($now);
            [$user, $event] = $this->athlete(['sunday' => ['available' => true, 'duration_min' => 60]]);
            $user->forceFill(['first_plan_at' => $hadPlan])->save();

            $previous = false;
            $hardDays = 0;
            foreach ($this->skeleton($user, $event)['days'] as $date => $day) {
                $hard = collect($day['slots'])->contains(fn ($s) => ! empty($s['hard']));
                $this->assertFalse($hard && $previous, "Zwei harte Tage hintereinander am {$date} (Start {$now}).");
                $previous = $hard;
                $hardDays += (int) $hard;
            }
            $this->assertGreaterThanOrEqual(2, $hardDays, 'Die harten Einheiten fallen nicht weg, sie rücken nur auseinander.');
        }
    }

    public function test_the_prompt_names_it_as_set_by_the_system(): void
    {
        [$user, $event] = $this->athlete();
        $section = app(WeeklyPatternService::class)->toPromptSection($this->skeleton($user, $event));

        $this->assertStringContainsString('KENNENLERNLAUF', $section);
    }

    // ── Im gespeicherten Plan ────────────────────────────────────────────

    public function test_the_saved_plan_carries_title_text_and_steps(): void
    {
        [$user, $event] = $this->athlete();
        // Das Modell schreibt 50 min, einen eigenen Titel und Kraft daneben.
        $this->fakeModel($user, $event, [[
            'date' => self::TODAY, 'type' => 'strength', 'title' => 'Kraft', 'description' => 'Rumpf.',
            'distance_km' => 0, 'duration_min' => 20, 'intensity' => 'medium', 'part' => null,
        ]]);

        dispatch_sync(new GenerateEventTrainingPlanJob($event->id, $user->id));

        $this->assertNull($event->fresh()->plan_error);
        $today = TrainingSession::where('user_id', $user->id)->whereDate('planned_date', self::TODAY)->get();
        $this->assertCount(1, $today, 'Am ersten Tag steht nur der Kennenlernlauf.');

        $intro = $today->first();
        $this->assertTrue($intro->isIntroRun());
        $this->assertSame('Kennenlernlauf', $intro->title);
        $this->assertSame('easy_run', $intro->type);
        $this->assertSame(30, (int) $intro->duration_min);
        $this->assertSame('low', $intro->intensity);
        $this->assertNotEmpty($intro->steps);
        $this->assertSame(30.0, (float) collect($intro->steps)->sum('duration_min'));
        $this->assertGreaterThan(0, (float) $intro->distance_km);
        // Ohne Uhr: der Coach fragt danach.
        $this->assertSame('Ganz locker, du kannst dabei reden. Danach fragt dein Coach, wie es sich angefühlt hat.', $intro->description);

        $this->assertNotNull($user->fresh()->first_plan_at);
        $this->assertSame(1, TrainingSession::where('user_id', $user->id)->where('workout_variant', RunWorkouts::INTRO)->count());
    }

    /** „Plan aktualisieren“ am selben Tag: der Lauf bleibt, wo er ist, und kommt nicht doppelt. */
    public function test_a_rebuild_keeps_it_and_never_adds_a_second(): void
    {
        [$user, $event] = $this->athlete();
        $this->fakeModel($user, $event);
        dispatch_sync(new GenerateEventTrainingPlanJob($event->id, $user->id));
        $this->assertNotNull($this->intro($user));

        $this->fakeModel($user, $event);
        dispatch_sync(new GenerateEventTrainingPlanJob($event->id, $user->id));
        $this->assertSame(1, TrainingSession::where('user_id', $user->id)->where('workout_variant', RunWorkouts::INTRO)->count());
        $this->assertSame(self::TODAY, $this->intro($user)->planned_date->toDateString());

        $this->fakeModel($user, $event);
        \App\Models\TrainingPlan::where('user_id', $user->id)->where('is_active', true)->update(['needs_plan_update' => true]);
        dispatch_sync(new RegeneratePlanJob($user->id, RegeneratePlanJob::REASON_MANUAL));
        $this->assertSame(1, TrainingSession::where('user_id', $user->id)->where('workout_variant', RunWorkouts::INTRO)->count());
        $this->assertSame(self::TODAY, $this->intro($user)->planned_date->toDateString());
        $this->assertSame('Kennenlernlauf', $this->intro($user)->title);
    }

    /** Ist er gelaufen, verpasst oder gelöscht, kommt er nicht wieder. */
    public function test_once_gone_it_does_not_come_back(): void
    {
        [$user, $event] = $this->athlete();
        $this->fakeModel($user, $event);
        dispatch_sync(new GenerateEventTrainingPlanJob($event->id, $user->id));
        $this->intro($user)->delete();

        $this->at(self::TOMORROW . ' 09:00:00');
        $this->assertSame([], $this->introDays($this->skeleton($user, $event)));

        $this->fakeModel($user, $event);
        dispatch_sync(new GenerateEventTrainingPlanJob($event->id, $user->id));
        $this->assertNull($this->intro($user));
    }

    /** Auch ein gelöschtes Rennen macht das Konto nicht wieder neu. */
    public function test_deleting_the_race_does_not_reset_the_account(): void
    {
        [$user, $event] = $this->athlete();
        $this->fakeModel($user, $event);
        dispatch_sync(new GenerateEventTrainingPlanJob($event->id, $user->id));
        $event->delete();

        $next = Event::create([
            'user_id' => $user->id, 'name' => '10 km', 'event_date' => '2027-03-14',
            'race_distance' => '10k', 'priority' => 'A',
        ]);

        $this->assertNotNull($user->fresh()->first_plan_at);
        $this->assertSame([], $this->introDays($this->skeleton($user, $next)));
    }

    public function test_with_a_watch_the_text_says_what_the_coach_learns(): void
    {
        [$user] = $this->athlete();
        $this->assertStringContainsString('Danach fragt dein Coach', IntroRun::text($user));

        $user->forceFill(['activity_source' => 'file'])->save();
        $stub = \Mockery::mock($user->fresh())->makePartial();
        $stub->shouldReceive('usableActivitySources')->andReturn(['garmin']);
        $this->assertSame('Ganz locker, du kannst dabei reden. Dein Coach lernt dein Tempo und deinen Puls kennen.', IntroRun::text($stub));
    }

    // ── Was ihn in Ruhe lässt ────────────────────────────────────────────

    private function planned(User $user, Event $event, array $attributes = []): TrainingSession
    {
        $plan = TrainingPlan::create(['user_id' => $user->id, 'event_id' => $event->id, 'sessions' => [], 'is_active' => true]);
        $s = TrainingSession::create($attributes + [
            'user_id' => $user->id, 'training_plan_id' => $plan->id, 'event_id' => $event->id,
            'planned_date' => self::TODAY, 'type' => 'easy_run', 'title' => 'Kennenlernlauf',
            'description' => IntroRun::text($user), 'intensity' => 'low', 'status' => 'planned',
            'duration_min' => 30, 'workout_variant' => RunWorkouts::INTRO,
        ]);
        app(SessionStructure::class)->apply($s);
        $s->save();

        return $s->fresh();
    }

    public function test_a_rebuild_of_the_steps_keeps_the_variant(): void
    {
        [$user, $event] = $this->athlete();
        $s = $this->planned($user, $event);

        $this->assertTrue($s->isIntroRun());
        $this->assertNotEmpty($s->steps);
        $this->assertSame(30, (int) $s->duration_min);
        $this->assertNotNull(app(RunWorkouts::class)->build('easy_run', RunWorkouts::INTRO, ['minutes' => 30, 'paces' => []]));
    }

    public function test_good_form_does_not_turn_it_into_a_hard_session(): void
    {
        [$user, $event] = $this->athlete();
        $s = $this->planned($user, $event);
        $user->wellbeingEntries()->create(['date' => self::TODAY, 'energy_level' => 9, 'mood' => 9, 'sleep_quality' => 9, 'muscle_soreness' => 1, 'stress_level' => 1]);

        $entry = $user->wellbeingEntries()->first();

        $this->assertNull(app(HarderProposal::class)->for($s, $entry, null));

        // Gegenprobe: derselbe Lauf als gewöhnlicher lockerer bekäme den Vorschlag.
        $s->update(['workout_variant' => 'locker']);
        $this->assertNotNull(app(HarderProposal::class)->for($s->fresh(), $entry, null));
    }

    public function test_the_catalog_does_not_offer_it_as_a_choice(): void
    {
        foreach (RunWorkouts::VARIANTS as $type => $variants) {
            $this->assertNotContains(RunWorkouts::INTRO, $variants, $type);
        }
        $this->assertNotContains(RunWorkouts::INTRO, RunWorkouts::variantsFor(['type' => 'easy_run']));
    }

    // ── Heute ────────────────────────────────────────────────────────────

    public function test_today_shows_it_with_its_sentence_and_a_welcome(): void
    {
        [$user, $event] = $this->athlete();
        $this->fakeModel($user, $event);
        dispatch_sync(new GenerateEventTrainingPlanJob($event->id, $user->id));
        $user = $user->fresh();

        $props = null;
        $this->actingAs($user)->get('/dashboard')->assertOk()->assertInertia(function ($page) use (&$props) {
            $props = $page->toArray()['props'];
        });

        $slide = $props['today']['hero']['slides'][0];
        $this->assertSame('Kennenlernlauf', $slide['title']);
        $this->assertTrue($slide['intro']);
        $this->assertStringStartsWith('Ganz locker', $slide['description']);

        // Der Satz, den die Seite bekommt — sie reicht die Woche ohne Modelle weiter.
        $this->assertStringStartsWith('Willkommen, Lena. Diese Woche ', (string) $props['coachLine']);
        $this->assertStringContainsString('Läufe', $props['coachLine']);

        $week = app(TrainingWeek::class)->week($user, CarbonImmutable::today());
        $this->assertSame($props['coachLine'], app(TodayExtras::class)->coachLine($user, $week, null));

        // Ist er gelaufen, gilt wieder der gewöhnliche Satz.
        $this->intro($user)->update(['status' => 'completed']);
        $week = app(TrainingWeek::class)->week($user, CarbonImmutable::today());
        $this->assertStringStartsNotWith('Willkommen', (string) app(TodayExtras::class)->coachLine($user, $week, null));
    }

    public function test_the_welcome_counts_runs_and_names_the_first_long_one(): void
    {
        [$user, $event] = $this->athlete();
        $this->planned($user, $event);
        $plan = TrainingPlan::where('user_id', $user->id)->first();
        $add  = fn (string $date, string $type, string $title) => TrainingSession::create([
            'user_id' => $user->id, 'training_plan_id' => $plan->id, 'event_id' => $event->id, 'planned_date' => $date,
            'type' => $type, 'title' => $title, 'description' => '', 'intensity' => 'low', 'status' => 'planned', 'duration_min' => 60, 'distance_km' => 10,
        ]);
        $add('2026-12-12', 'long_run', 'Langer Lauf');
        $add('2026-12-11', 'rest', 'Ruhetag');

        $line = fn () => app(TodayExtras::class)->coachLine($user->fresh(), app(TrainingWeek::class)->week($user->fresh(), CarbonImmutable::today()), null);
        $this->assertSame('Willkommen, Lena. Diese Woche zwei Läufe, am Samstag der erste lange. Mehr nicht.', $line());

        // Steht Kraft daneben, stimmt „Mehr nicht“ nicht mehr.
        $add('2026-12-10', 'strength', 'Laufkraft');
        $this->assertSame('Willkommen, Lena. Diese Woche zwei Läufe, am Samstag der erste lange.', $line());
    }

    // ── Nach dem Lauf ────────────────────────────────────────────────────

    public function test_after_the_run_the_coach_asks_how_the_pace_felt(): void
    {
        Http::fake(['api.openai.com/*' => Http::response([
            'choices' => [['message' => ['role' => 'assistant', 'content' => json_encode([
                'review' => 'Schön, dass du losgelaufen bist. Der Lauf zeigt mir, wo du stehst. Wie ging es dir dabei?',
                'question' => 'War es anstrengend?', 'options' => ['Ja', 'Nein'],
            ])], 'finish_reason' => 'stop']],
            'usage' => ['prompt_tokens' => 400, 'completion_tokens' => 60, 'total_tokens' => 460],
        ])]);

        [$user, $event] = $this->athlete();
        $s = $this->planned($user, $event);
        $activity = Activity::create([
            'user_id' => $user->id, 'strava_id' => 4712, 'name' => 'Lauf', 'type' => 'Run',
            'start_date' => self::TODAY . ' 08:00:00', 'distance' => 4600, 'moving_time' => 1800, 'elapsed_time' => 1800,
            'average_speed' => 2.55, 'average_heartrate' => 141, 'weather' => ['temp_c' => 6, 'description' => 'bewölkt'],
        ]);
        $s->update(['status' => 'completed', 'activity_id' => $activity->id]);

        dispatch_sync(new GenerateSessionReviewJob($s->id));

        $s->refresh();
        $this->assertSame(IntroRun::QUESTION, $s->review_question);
        $this->assertSame(IntroRun::OPTIONS, $s->review_options);
        $this->assertStringNotContainsString('?', $s->coach_review);

        $message = CoachMessage::where('user_id', $user->id)->latest('id')->first();
        $this->assertStringEndsWith('Wie hat sich das Tempo angefühlt?', $message->content);

        $prompt = (string) (collect(Http::recorded())->first()[0]->data()['messages'][1]['content'] ?? '');
        $this->assertStringContainsString('Kennenlernlauf', $prompt);

        // Die Antwort merkt sich der Coach, sie ändert kein Tempo.
        $s->answerReview('Zu schnell');
        $this->assertSame('Zu schnell', $s->fresh()->review_feedback);
    }

    // ── Bestand ──────────────────────────────────────────────────────────

    public function test_the_migration_marks_accounts_that_already_had_a_plan(): void
    {
        [$with, $event] = $this->athlete();
        DB::table('training_plans')->insert(['user_id' => $with->id, 'event_id' => $event->id, 'sessions' => '[]', 'created_at' => '2026-09-01 08:00:00', 'updated_at' => '2026-09-01 08:00:00']);

        // Plan und Rennen sind gelöscht, die Einheiten von damals hängen noch am Konto.
        [$left] = $this->athlete();
        DB::table('training_sessions')->insert([
            'user_id' => $left->id, 'event_id' => null, 'training_plan_id' => null, 'planned_date' => '2026-08-01', 'type' => 'easy_run',
            'title' => 'Alt', 'description' => '', 'intensity' => 'low', 'status' => 'completed', 'created_at' => '2026-07-20 08:00:00', 'updated_at' => '2026-07-20 08:00:00',
        ]);

        [$fresh] = $this->athlete();

        Schema::table('users', fn ($t) => $t->dropColumn('first_plan_at'));
        (require database_path('migrations/2026_12_05_020000_add_first_plan_at_to_users.php'))->up();

        $at = fn (User $u) => DB::table('users')->where('id', $u->id)->value('first_plan_at');
        $this->assertSame('2026-09-01 08:00:00', $at($with));
        $this->assertNull($at($left), 'Eine Einheit ohne Plan und ohne Rennen ist kein Plan.');
        $this->assertNull($at($fresh));
    }
}
