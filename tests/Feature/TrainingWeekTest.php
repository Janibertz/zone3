<?php

namespace Tests\Feature;

use App\Models\Activity;
use App\Models\Event;
use App\Models\RunnerProfile;
use App\Models\TrainingPlan;
use App\Models\TrainingSession;
use App\Models\User;
use App\Services\Plan\TrainingWeek;
use App\Services\TelegramBriefing;
use App\Services\Today\TodayExtras;
use App\Services\Widget\WidgetPayload;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Feste Testwochen (02.12.2026, Jan: „Warum kommen immer wieder solche
 * Fehler zum Vorschein?“). Jede Woche ist ein Fall, der schon einmal
 * schiefging oder schiefgehen kann, und jede prüft zwei Dinge: was
 * `TrainingWeek` sagt, und dass Heute, Coach-Satz, Widget und Telegram
 * dasselbe sagen.
 *
 * Woche 30.11.–06.12.2026, heute Mittwoch 02.12.
 */
class TrainingWeekTest extends TestCase
{
    use RefreshDatabase;

    private const TODAY = '2026-12-02';

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(self::TODAY . ' 09:00:00');
        $this->withoutVite();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function athlete(?string $planStart = null, array $fixed = []): array
    {
        $user  = User::factory()->onboarded()->create(['name' => 'Jan Test']);
        $event = Event::create(['user_id' => $user->id, 'name' => 'HM', 'event_date' => '2027-04-11', 'race_distance' => 'half_marathon', 'priority' => 'A', 'plan_start_date' => $planStart]);
        $plan  = TrainingPlan::create(['user_id' => $user->id, 'event_id' => $event->id, 'sessions' => [], 'is_active' => true]);
        $day   = ['available' => true, 'duration_min' => 60];
        $week  = [];
        foreach (['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'] as $d) {
            $week[$d] = $day + (isset($fixed[$d]) ? ['fixed' => $fixed[$d]] : []);
        }
        RunnerProfile::create(['user_id' => $user->id, 'threshold_speed' => 4.3, 'weekly_availability' => $week]);

        return [$user->fresh(), $plan];
    }

    private function unit(User $user, ?TrainingPlan $plan, string $date, string $type, ?float $km, string $status = 'planned', array $extra = []): TrainingSession
    {
        return TrainingSession::create([
            'user_id' => $user->id, 'training_plan_id' => $plan?->id, 'event_id' => $plan?->event_id, 'description' => '',
            'planned_date' => $date, 'type' => $type, 'title' => ucfirst($type), 'intensity' => 'low',
            'status' => $status, 'sort_order' => 1, 'duration_min' => $km ? (int) round($km * 6) : 30, 'distance_km' => $km,
        ] + $extra);
    }

    private function ran(User $user, string $start, float $km, string $type = 'Run'): Activity
    {
        return Activity::create([
            'user_id' => $user->id, 'source' => 'garmin', 'garmin_activity_id' => random_int(1, PHP_INT_MAX >> 8),
            'name' => 'Lauf', 'type' => $type, 'distance' => $km * 1000, 'moving_time' => (int) ($km * 330),
            'elapsed_time' => (int) ($km * 340), 'average_speed' => 3.0, 'start_date' => CarbonImmutable::parse($start, 'Europe/Berlin'),
        ]);
    }

    private function week(User $user): array
    {
        return app(TrainingWeek::class)->week($user, CarbonImmutable::today());
    }

    /** Was Heute, Coach-Satz und Widget über die Woche sagen. */
    private function views(User $user): array
    {
        $props = null;
        $this->actingAs($user)->get('/dashboard')
            ->assertOk()
            ->assertInertia(function ($page) use (&$props) {
                $props = $page->toArray()['props'];
            });
        $widget = app(WidgetPayload::class)->build($user);

        // Die Planseite: Wochenkopf und „Diese Woche“ lesen dieselben Summen
        // (04.12.2026, vorher zählte die Seite selbst).
        $plan = null;
        $this->actingAs($user)->get(route('events.plan.show', $user->activeTrainingPlan->event_id))
            ->assertOk()
            ->assertInertia(function ($page) use (&$plan) {
                $plan = $page->toArray()['props'];
            });

        return [
            'plan'      => $plan,
            'dashboard' => $props['today']['week'],
            'coach'     => $props['coachLine'],
            'widget'    => $widget['week'],
            'widgetDays' => $widget['days'],
        ];
    }

    private function assertViewsAgree(User $user, array $week): array
    {
        $v = $this->views($user);
        $this->assertEquals($week['planned_km'], $v['dashboard']['planned_km']);
        $this->assertEquals($week['run_km'], $v['dashboard']['run_km']);
        $this->assertEquals($week['planned_km'], $v['plan']['week']['planned_km'], 'Planseite: geplant');
        $this->assertEquals($week['run_km'], $v['plan']['week']['run_km'], 'Planseite: gelaufen');
        $this->assertSame($week['monday'], $v['plan']['week']['monday']);
        // Und die Einheiten der Seite ergeben mit der Regel der Wochenbalken
        // (Lauf, nicht ausgelassen, Sollwert) dieselbe geplante Zahl.
        $bars = collect($v['plan']['sessions'])->concat($v['plan']['planlessSessions'])
            ->filter(fn ($s) => $s['planned_date'] >= $week['monday'] && $s['planned_date'] <= $week['sunday'])
            ->filter(fn ($s) => $s['status'] !== 'skipped' && ($s['run'] ?? false))
            ->sum('planned_km');
        $this->assertEquals($week['planned_km'], round($bars, 1), 'Planseite: Wochenbalken');
        $this->assertSame(array_column($week['days'], 'state'), array_column($v['dashboard']['days'], 'state'));
        $this->assertSame($week['planned_km'] > 0 ? $week['planned_km'] : null, $v['widget']['planned_km']);
        $this->assertSame($week['run_km'], $v['widget']['run_km']);

        return $v;
    }

    public function test_pause_skipped_club_leaves_the_day_empty(): void
    {
        // Gemeldet am 02.12.2026: Pause bis Donnerstag, Laufclub ausgelassen.
        [$user, $plan] = $this->athlete('2026-11-30');
        $this->unit($user, $plan, '2026-12-01', 'interval', 10.7, 'skipped');
        $this->unit($user, $plan, '2026-12-04', 'easy_run', 3.7);
        $this->unit($user, $plan, '2026-12-06', 'easy_run', 7.2);

        $w = $this->week($user);
        $this->assertSame(10.9, $w['planned_km']);
        $this->assertSame(2, $w['open_runs']);
        $this->assertSame('empty', $w['days'][1]['state']);
        $this->assertSame([], $w['days'][1]['items']);

        $v = $this->assertViewsAgree($user, $w);
        $this->assertSame('Diese Woche sind 10,9 km geplant, in 2 Einheiten. Fang locker an.', $v['coach']);
        $this->assertNotContains('2026-12-01', array_column($v['widgetDays'], 'date'));
    }

    public function test_a_missed_run_stays_in_the_weekly_target(): void
    {
        // Jan, 04.12.2026: „Ausgelassen ist deine Entscheidung, verpasst
        // nicht, und das Wochenziel soll nicht schrumpfen, weil ein Tag
        // verstrichen ist.“
        [$user, $plan] = $this->athlete('2026-11-30');
        $this->unit($user, $plan, '2026-11-30', 'easy_run', 8.0, 'missed');
        $this->unit($user, $plan, '2026-12-01', 'strength', null, 'missed');
        $act = $this->ran($user, '2026-12-02 07:00', 6.2);
        $this->unit($user, $plan, '2026-12-02', 'easy_run', 6.2, 'completed', [
            'activity_id' => $act->id, 'planned_snapshot' => ['type' => 'easy_run', 'distance_km' => 6.0],
        ]);
        $this->unit($user, $plan, '2026-12-05', 'long_run', 14.0);

        $w = $this->week($user);
        $this->assertSame(28.0, $w['planned_km'], 'die verpassten 8 km bleiben im Ziel');
        $this->assertSame(6.2, $w['run_km']);
        $this->assertSame(1, $w['missed_runs']);
        $this->assertSame(1, $w['open_runs'], 'offen ist nur, was noch kommt');
        $this->assertSame('open', $w['days'][0]['state']);
        $this->assertSame('missed', $w['days'][0]['main']['status']);
        $this->assertSame('open', $w['days'][1]['state']);

        $v = $this->assertViewsAgree($user, $w);
        // Kein „dann steht die Woche“: mit einer verpassten Einheit steht sie nicht.
        $this->assertSame('Diese Woche 6,2 von 28 km. Noch eine Einheit.', $v['coach']);
        // Das Widget zeigt ab heute; die Wochenzahl trägt die verpassten km.
        $this->assertNotContains('2026-11-30', array_column($v['widgetDays'], 'date'));
    }

    public function test_a_week_with_only_a_missed_run_gets_no_empty_sentence(): void
    {
        // In der Produktion gleich nach dem Ausrollen gesehen: „Diese Woche
        // 0 von 0 km.“ (die verpasste Einheit hatte nur eine Dauer) und
        // „Diese Woche 0 von 16,6 km.“ ohne eine Einheit, die noch kommt.
        [$user, $plan] = $this->athlete('2026-11-30');
        $this->unit($user, $plan, '2026-11-30', 'easy_run', 8.0, 'missed');

        $w = $this->week($user);
        $this->assertSame(8.0, $w['planned_km'], 'die Zahl der Woche bleibt');
        $v = $this->assertViewsAgree($user, $w);
        $this->assertStringStartsNotWith('Diese Woche', (string) $v['coach']);

        // Nur eine Dauer geplant, aber gelaufen wurde: kein „von 0 km“.
        [$other, $otherPlan] = $this->athlete('2026-11-30');
        $this->unit($other, $otherPlan, '2026-11-30', 'easy_run', null, 'missed');
        $this->ran($other, '2026-12-01 07:00', 5.0);

        $v = $this->views($other);
        $this->assertSame('Diese Woche bisher 5 km gelaufen.', $v['coach']);
    }

    public function test_planned_is_the_target_not_what_was_run(): void
    {
        [$user, $plan] = $this->athlete('2026-11-30');
        $act = $this->ran($user, '2026-12-01 18:00', 9.4, 'TrailRun');
        // So hinterlässt der Abgleich eine erledigte Einheit: Ist-Werte, Soll im Schnappschuss.
        $this->unit($user, $plan, '2026-12-01', 'easy_run', 9.4, 'completed', [
            'sport_type' => 'TrailRun', 'activity_id' => $act->id,
            'planned_snapshot' => ['type' => 'easy_run', 'distance_km' => 8.0],
        ]);
        $this->unit($user, $plan, '2026-12-05', 'long_run', 14.0);

        $w = $this->week($user);
        $this->assertSame(22.0, $w['planned_km']);
        $this->assertSame(9.4, $w['run_km']);
        $this->assertSame(1, $w['done_runs']);
        $this->assertSame('done', $w['days'][1]['state']);

        $v = $this->assertViewsAgree($user, $w);
        $this->assertSame('Diese Woche 9,4 von 22 km. Noch eine Einheit, dann steht die Woche.', $v['coach']);
    }

    public function test_an_extra_run_counts_as_run_not_as_planned(): void
    {
        [$user, $plan] = $this->athlete('2026-11-30');
        $this->unit($user, $plan, '2026-12-04', 'easy_run', 6.0);
        $act = $this->ran($user, '2026-11-30 07:00', 5.0);
        $this->unit($user, $plan, '2026-11-30', 'easy_run', 5.0, 'completed', ['was_unplanned' => true, 'activity_id' => $act->id]);

        $w = $this->week($user);
        $this->assertSame(6.0, $w['planned_km']);
        $this->assertSame(5.0, $w['run_km']);
        $this->assertSame(1, $w['runs']);
        $this->assertViewsAgree($user, $w);
    }

    public function test_bike_instead_of_run_is_not_running_volume(): void
    {
        [$user, $plan] = $this->athlete('2026-11-30');
        $this->unit($user, $plan, '2026-12-03', 'cross_training', null, 'planned', ['sport_type' => 'VirtualRide', 'duration_min' => 60]);
        $this->unit($user, $plan, '2026-12-05', 'easy_run', 8.0);

        $w = $this->week($user);
        $this->assertSame(8.0, $w['planned_km']);
        $this->assertSame(1, $w['runs']);
        $this->assertSame('cross_training', $w['days'][3]['main']['type']);
        $this->assertSame('open', $w['days'][3]['state']);
        $this->assertViewsAgree($user, $w);
    }

    public function test_a_plan_starting_mid_week_counts_runs_from_its_start(): void
    {
        [$user, $plan] = $this->athlete('2026-12-03');
        $this->ran($user, '2026-11-30 07:00', 18.3);
        $this->unit($user, $plan, '2026-12-03', 'easy_run', 6.0);
        $this->unit($user, $plan, '2026-12-06', 'long_run', 12.0);

        $w = $this->week($user);
        $this->assertSame('2026-12-03', $w['counts_from']);
        $this->assertSame(0.0, $w['run_km']);
        $this->assertSame(18.0, $w['planned_km']);
        $this->assertViewsAgree($user, $w);
    }

    public function test_the_club_before_the_plan_start_is_in_the_week_without_km(): void
    {
        [$user] = $this->athlete('2026-12-07', ['thursday' => ['type' => 'interval', 'label' => 'KRAFT Laufclub']]);

        $w = $this->week($user);
        $thu = $w['days'][3];
        $this->assertTrue($thu['main']['appointment']);
        $this->assertSame('KRAFT Laufclub', $thu['main']['title']);
        $this->assertSame('open', $thu['state']);
        $this->assertSame(0.0, $w['planned_km']);
        $this->assertSame(0, $w['runs']);

        $v = $this->assertViewsAgree($user, $w);
        $this->assertContains('2026-12-03', array_column($v['widgetDays'], 'date'));

        // Am Tag selbst zeigen ihn Live Activity und Telegram wie das Widget.
        Carbon::setTestNow('2026-12-03 07:00:00');
        $state = app(\App\Services\LiveActivity\LiveActivityService::class)->state($user, CarbonImmutable::today());
        $this->assertSame('KRAFT Laufclub', $state['title']);
        $this->assertStringContainsString('KRAFT Laufclub', app(TelegramBriefing::class)->today($user));
    }

    public function test_a_planless_session_belongs_to_the_week(): void
    {
        // Ein eingeplantes Builder-Workout vor dem Planstart.
        [$user] = $this->athlete('2026-12-07');
        $this->unit($user, null, self::TODAY, 'interval', 8.0);

        $w = $this->week($user);
        $this->assertSame(8.0, $w['planned_km']);
        $this->assertSame('today', $w['days'][2]['state']);
        $this->assertViewsAgree($user, $w);

        $this->assertStringContainsString('Interval', app(TelegramBriefing::class)->today($user));
    }

    public function test_a_rest_day_and_a_run_on_it(): void
    {
        [$user, $plan] = $this->athlete('2026-11-30');
        $this->unit($user, $plan, '2026-11-30', 'rest', null);
        $this->unit($user, $plan, '2026-12-01', 'rest', null);
        $this->ran($user, '2026-12-01 07:00', 4.0);

        $w = $this->week($user);
        $this->assertSame('rest', $w['days'][0]['state']);
        $this->assertSame('done', $w['days'][1]['state']);
        $this->assertViewsAgree($user, $w);
    }

    public function test_the_sentence_for_a_finished_week(): void
    {
        Carbon::setTestNow('2026-12-06 19:00:00');
        [$user, $plan] = $this->athlete('2026-11-30');
        $a = $this->ran($user, '2026-12-02 07:00', 10.0);
        $this->unit($user, $plan, '2026-12-02', 'easy_run', 10.0, 'completed', ['activity_id' => $a->id, 'planned_snapshot' => ['distance_km' => 10.0]]);
        $this->unit($user, $plan, '2026-12-06', 'rest', null);

        $w = $this->week($user);
        $this->assertTrue($w['plan_covers_week']);
        $v = $this->assertViewsAgree($user, $w);
        $this->assertSame('Diese Woche steht: 10 km gelaufen. Gut gemacht.', $v['coach']);
    }
}
