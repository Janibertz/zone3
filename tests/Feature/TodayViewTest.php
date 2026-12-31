<?php

namespace Tests\Feature;

use App\Models\Activity;
use App\Models\Event;
use App\Models\RunnerProfile;
use App\Models\TrainingPlan;
use App\Models\TrainingSession;
use App\Models\User;
use App\Services\LiveActivity\LiveActivityService;
use App\Services\TelegramBriefing;
use App\Services\Today\TodayView;
use App\Services\Widget\WidgetPayload;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * „Heute“ entscheidet der Server (04.12.2026, Paket 2 der Plattform-Analyse):
 * was oben steht, in welcher Reihenfolge, mit welchem Abzeichen, wohin
 * „Details“ führt und welche Zahlen die Woche trägt. Die Seite zeichnet nur.
 *
 * Jeder Fall hier ist eine Regel, die vorher im Browser stand oder an zwei
 * Stellen verschieden war. Wer „Heute“ ändert, legt hier einen Fall an.
 *
 * Heute ist Mittwoch, 02.12.2026.
 */
class TodayViewTest extends TestCase
{
    use RefreshDatabase;

    private const TODAY = '2026-12-02';

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(self::TODAY . ' 09:00:00');
        CarbonImmutable::setTestNow(self::TODAY . ' 09:00:00');
        $this->withoutVite();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    private function athlete(?string $planStart = '2026-11-30'): array
    {
        $user = User::factory()->onboarded()->create(['name' => 'Jan Test']);
        $week = array_fill_keys(['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'], ['available' => true, 'duration_min' => 90]);
        RunnerProfile::create(['user_id' => $user->id, 'threshold_speed' => 4.3, 'weekly_availability' => $week]);

        $plan = null;
        if ($planStart) {
            $event = Event::create(['user_id' => $user->id, 'name' => 'HM Hannover', 'event_date' => '2027-04-11', 'race_distance' => 'half_marathon', 'priority' => 'A', 'plan_start_date' => $planStart]);
            $plan  = TrainingPlan::create(['user_id' => $user->id, 'event_id' => $event->id, 'sessions' => [], 'is_active' => true]);
        }

        return [$user->fresh(), $plan];
    }

    /** Eine Einheit; mit `$plan = null` eine eingeplante ohne Plan (Builder, Coach, Vorschlag). */
    private function unit(User $user, ?TrainingPlan $plan, string $date, string $type, string $status = 'planned', array $extra = []): TrainingSession
    {
        static $order = 0;

        return TrainingSession::create(array_merge([
            'user_id' => $user->id, 'training_plan_id' => $plan?->id, 'event_id' => $plan?->event_id, 'description' => '',
            'planned_date' => $date, 'type' => $type, 'title' => "{$type} {$date}", 'intensity' => 'low',
            'status' => $status, 'sort_order' => ++$order, 'duration_min' => 45, 'distance_km' => $type === 'easy_run' ? 8 : null,
        ], $extra));
    }

    private function activity(User $user, string $type, string $start, string $name, float $meters = 8000): Activity
    {
        static $id = 9000;

        return Activity::create([
            'user_id' => $user->id, 'strava_id' => ++$id, 'name' => $name, 'type' => $type,
            'distance' => $meters, 'moving_time' => 2700, 'elapsed_time' => 2700,
            'average_speed' => $meters / 2700, 'start_date' => $start,
        ]);
    }

    private function today(User $user): array
    {
        $props = null;
        $this->actingAs($user)->get('/dashboard')->assertOk()
            ->assertInertia(function ($page) use (&$props) {
                $props = $page->toArray()['props'];
            });

        return $props['today'];
    }

    /** Was Widget, Live Activity und Telegram heute vorn zeigen. */
    private function elsewhere(User $user): array
    {
        $widget = app(WidgetPayload::class)->build($user->fresh());
        $day    = collect($widget['days'])->firstWhere('date', self::TODAY);

        return [
            'widget'      => collect($day['items'] ?? [])->firstWhere('lead', true),
            'widget_week' => $widget['week'],
            'live'        => app(LiveActivityService::class)->state($user->fresh(), CarbonImmutable::today()),
            'telegram'    => app(TelegramBriefing::class)->today($user->fresh()),
        ];
    }

    // ── Zustand ──────────────────────────────────────────────────────────

    public function test_the_three_states(): void
    {
        [$none]    = $this->athlete(null);
        [$running] = $this->athlete('2026-11-30');
        [$later]   = $this->athlete('2026-12-14');

        $view = app(TodayView::class);

        $a = $view->for($none);
        $this->assertSame('no_plan', $a['state']);
        $this->assertNull($a['bridge']);
        $this->assertSame('/events', $a['plan_href']);
        $this->assertNull($a['hero']);

        $b = $view->for($running);
        $this->assertSame('plan', $b['state']);
        $this->assertNull($b['bridge']);
        $this->assertStringEndsWith('/plan', $b['plan_href']);

        $c = $view->for($later);
        $this->assertSame('before_start', $c['state']);
        $this->assertSame(12, $c['bridge']['days']);
        $this->assertSame('HM Hannover', $c['bridge']['race']);
        $this->assertStringEndsWith('/plan', $c['plan_href'], 'Mit Plan führt der Knopf immer zur Planseite.');
    }

    public function test_a_plan_session_today_counts_even_before_the_recorded_start(): void
    {
        // Der Coach trägt vor dem Planstart eine Planeinheit ein: der Plan läuft dann schon.
        [$user, $plan] = $this->athlete('2026-12-14');
        $run = $this->unit($user, $plan, self::TODAY, 'easy_run');

        $t = $this->today($user);
        $this->assertSame('plan', $t['state']);
        $this->assertNull($t['bridge']);
        $this->assertSame('plan', $t['hero']['kind']);
        $this->assertSame($run->id, $t['hero']['slides'][0]['id']);
        $this->assertNull($t['hero']['slides'][0]['badge']);
    }

    // ── Was vorn steht ───────────────────────────────────────────────────

    public function test_before_the_plan_start_the_run_leads_not_the_first_by_sort_order(): void
    {
        // Vorher: der Server nahm die erste Einheit nach sort_order (die
        // Kraft), Widget und Live Activity den Lauf.
        [$user] = $this->athlete('2026-12-14');
        $strength = $this->unit($user, null, self::TODAY, 'strength', 'planned', ['title' => 'Kraft']);
        $run      = $this->unit($user, null, self::TODAY, 'easy_run', 'planned', ['title' => 'Lockerer Lauf']);

        $t = $this->today($user);
        $this->assertSame('scheduled', $t['hero']['kind']);
        $this->assertSame([$run->id, $strength->id], array_column($t['hero']['slides'], 'id'));
        $this->assertSame([true, false], array_column($t['hero']['slides'], 'main'));
        $this->assertSame('Eingeplant', $t['hero']['slides'][0]['badge']);
        $this->assertNull($t['hero']['slides'][1]['badge']);
        $this->assertSame([], $t['more']);

        $e = $this->elsewhere($user);
        $this->assertSame('Lockerer Lauf', $e['widget']['title']);
        $this->assertSame('Lockerer Lauf', $e['live']['title']);
        $this->assertStringContainsString('Lockerer Lauf', $e['telegram']);
    }

    public function test_without_a_plan_a_finished_scheduled_run_stands_once(): void
    {
        // Vorher: die erledigte Einheit vorn und derselbe Lauf noch einmal als
        // Aktivität dahinter; eine zweite eingeplante Einheit fehlte ganz.
        [$user] = $this->athlete(null);
        $lauf   = $this->activity($user, 'Run', self::TODAY . ' 07:10:00', 'Morgenlauf', 8200);
        $run    = $this->unit($user, null, self::TODAY, 'easy_run', 'completed', ['title' => 'Lockerer Lauf', 'activity_id' => $lauf->id]);
        $kraft  = $this->unit($user, null, self::TODAY, 'strength', 'planned', ['title' => 'Kraft']);
        $rad    = $this->activity($user, 'VirtualRide', self::TODAY . ' 08:00:00', 'Zwift', 20000);

        $t = $this->today($user);
        $this->assertSame('no_plan', $t['state']);
        $this->assertSame('scheduled', $t['hero']['kind']);
        // Offen vor erledigt: die Kraft steht vorn, dann der Lauf, dann das Rad.
        $this->assertSame(['Kraft', 'Lockerer Lauf', 'Zwift'], array_column($t['hero']['slides'], 'title'));
        $this->assertSame($kraft->id, $t['hero']['slides'][0]['id']);
        $this->assertSame($run->id, $t['hero']['slides'][1]['id']);
        $this->assertSame(1, collect($t['hero']['slides'])->where('activity_id', $lauf->id)->count());
        $this->assertSame($rad->id, $t['hero']['slides'][2]['activity_id']);
        $this->assertSame(['Eingeplant', 'Erledigt', 'Erledigt'], array_column($t['hero']['slides'], 'badge'));

        $e = $this->elsewhere($user);
        $this->assertSame('Kraft', $e['widget']['title']);
    }

    public function test_nothing_today_in_a_running_plan_shows_the_next_session_with_its_date(): void
    {
        [$user, $plan] = $this->athlete();
        $this->unit($user, $plan, self::TODAY, 'easy_run', 'skipped');
        $next = $this->unit($user, $plan, '2026-12-04', 'tempo_run', 'planned', ['title' => 'Schwelle']);
        $this->unit($user, $plan, '2026-12-06', 'long_run', 'planned', ['title' => 'Lang']);

        $t    = $this->today($user);
        $main = $t['hero']['slides'][0];
        $this->assertSame('plan', $t['hero']['kind']);
        $this->assertSame($next->id, $main['id']);
        $this->assertFalse($main['is_today']);
        $this->assertSame('Fr, 4. Dez', $main['badge']);
        // Oben gezeigt heißt: nicht noch einmal unter „Als Nächstes“.
        $this->assertSame(['Lang'], array_column($t['next'], 'title'));

        $e = $this->elsewhere($user);
        $this->assertNull($e['widget'], 'Widget zeigt heute nichts.');
        $this->assertNull($e['live']);
        $this->assertStringContainsString('Heute steht nichts im Plan', $e['telegram']);
    }

    public function test_before_the_plan_start_nothing_today_means_no_hero(): void
    {
        // Dann holt die Seite den Tagesvorschlag; die erste Planeinheit steht unter „Als Nächstes“.
        [$user, $plan] = $this->athlete('2026-12-07');
        $first = $this->unit($user, $plan, '2026-12-07', 'easy_run', 'planned', ['title' => 'Planstart']);
        $rad   = $this->activity($user, 'Ride', self::TODAY . ' 07:00:00', 'Radrunde', 30000);

        $t = $this->today($user);
        $this->assertSame('before_start', $t['state']);
        $this->assertNull($t['hero']);
        $this->assertSame([$rad->id], array_column($t['more'], 'activity_id'));
        $this->assertSame('Erledigt', $t['more'][0]['badge']);
        $this->assertFalse($t['more'][0]['main']);
        $this->assertSame([$first->id], array_column($t['next'], 'id'));
    }

    public function test_a_rest_day_gives_way_to_what_was_done(): void
    {
        [$user, $plan] = $this->athlete();
        $this->unit($user, $plan, self::TODAY, 'rest', 'planned', ['title' => 'Ruhetag']);
        $lauf = $this->activity($user, 'Run', self::TODAY . ' 07:10:00', 'Doch gelaufen');

        $t = $this->today($user);
        $this->assertSame(['Doch gelaufen'], array_column($t['hero']['slides'], 'title'));

        // Ohne Lauf bleibt der Ruhetag stehen, ohne Details und ohne Tauschen.
        $lauf->delete();
        $rest = $this->today($user)['hero']['slides'];
        $this->assertSame(['Ruhetag'], array_column($rest, 'title'));
        $this->assertNull($rest[0]['details_href']);
        $this->assertFalse($rest[0]['sheet']);
        $this->assertFalse($rest[0]['swap']);
    }

    public function test_a_pause_stays_on_top_next_to_what_was_done(): void
    {
        [$user, $plan] = $this->athlete();
        $user->runnerProfile->update(['training_paused_until' => '2026-12-03', 'training_pause_reason' => 'Erkältung']);
        $this->unit($user, $plan, self::TODAY, 'easy_run', 'skipped');
        $this->activity($user, 'Ride', self::TODAY . ' 07:00:00', 'Locker gerollt', 15000);

        $t = $this->today($user->fresh());
        $this->assertSame('pause', $t['hero']['kind']);
        $this->assertSame(['Trainingspause bis 03.12. (Erkältung)', 'Locker gerollt'], array_column($t['hero']['slides'], 'title'));
        $this->assertTrue($t['hero']['slides'][0]['pause']);
        $this->assertFalse($t['hero']['slides'][0]['swap']);
        $this->assertNull($t['hero']['slides'][0]['details_href']);
    }

    // ── Details, Tauschen ────────────────────────────────────────────────

    public function test_where_details_lead(): void
    {
        [$user, $plan] = $this->athlete();
        $lauf    = $this->activity($user, 'Run', self::TODAY . ' 07:10:00', 'Morgenlauf');
        $open    = $this->unit($user, $plan, self::TODAY, 'easy_run', 'planned', ['title' => 'Offen im Plan']);
        $done    = $this->unit($user, $plan, self::TODAY, 'strength', 'completed', ['title' => 'Erledigt ohne Uhr']);
        $withRun = $this->unit($user, null, self::TODAY, 'easy_run', 'completed', ['title' => 'Erledigt mit Lauf', 'activity_id' => $lauf->id]);
        $builder = $this->unit($user, null, self::TODAY, 'interval', 'planned', ['title' => 'Builder ohne Plan']);
        $loose   = $this->unit($user, null, self::TODAY, 'strength', 'completed', ['title' => 'Ohne Plan, ohne Uhr']);

        $slides = collect($this->today($user)['hero']['slides'])->keyBy('title');
        $planUrl = "/events/{$plan->event_id}/plan";

        // Offene Planeinheit: die Einheit auf der Planseite, und nur sie lässt sich tauschen.
        $this->assertSame("{$planUrl}?open={$open->id}", $slides['Offen im Plan']['details_href']);
        $this->assertTrue($slides['Offen im Plan']['main']);
        $this->assertTrue($slides['Offen im Plan']['swap']);

        // Erledigt ohne Aktivität: weiter die Planseite.
        $this->assertSame("{$planUrl}?open={$done->id}", $slides['Erledigt ohne Uhr']['details_href']);
        $this->assertFalse($slides['Erledigt ohne Uhr']['swap']);

        // Erledigt mit Aktivität: die Aktivität, mit Rückweg nach Heute.
        $this->assertSame(route('activities.show', $lauf->id) . '?back=%2Fdashboard', $slides['Erledigt mit Lauf']['details_href']);
        $this->assertFalse($slides['Erledigt mit Lauf']['sheet']);

        // Offen ohne Plan: das Details-Sheet auf Heute, auch neben einem laufenden Plan.
        $this->assertTrue($slides['Builder ohne Plan']['sheet']);
        $this->assertNull($slides['Builder ohne Plan']['details_href']);
        $this->assertFalse($slides['Builder ohne Plan']['swap']);

        // Ohne Plan erledigt, ohne Aktivität: der Kalender.
        $this->assertSame(route('calendar'), $slides['Ohne Plan, ohne Uhr']['details_href']);

        // Jede Folie hat einen eigenen Schlüssel.
        $this->assertSame($slides->count(), $slides->pluck('key')->unique()->count());
        $this->assertSame('main', $slides['Offen im Plan']['key']);
    }

    public function test_swapping_is_only_for_an_open_plan_session(): void
    {
        [$user] = $this->athlete('2026-12-14');
        $this->unit($user, null, self::TODAY, 'easy_run');
        $this->assertFalse($this->today($user)['hero']['slides'][0]['swap'], 'Vor dem Planstart gibt es nichts zu tauschen.');

        [$other, $plan] = $this->athlete();
        $this->unit($other, $plan, self::TODAY, 'easy_run', 'completed');
        $this->assertFalse($this->today($other)['hero']['slides'][0]['swap'], 'Erledigt ist erledigt.');
    }

    // ── Als Nächstes ─────────────────────────────────────────────────────

    public function test_next_never_repeats_what_stands_on_top(): void
    {
        foreach ([null, '2026-12-14', '2026-11-30'] as $start) {
            [$user, $plan] = $this->athlete($start);
            $running = $start === '2026-11-30' ? $plan : null;
            $today   = $this->unit($user, $running, self::TODAY, 'easy_run', 'planned', ['title' => 'Heute']);
            $this->unit($user, $running, '2026-12-03', 'strength', 'planned', ['title' => 'Morgen']);

            $t = $this->today($user);
            $this->assertSame($today->id, $t['hero']['slides'][0]['id'], (string) $start);
            $this->assertSame(['Morgen'], array_column($t['next'], 'title'), 'Planstart: ' . ($start ?? 'kein Plan'));
        }
    }

    /** Die Kachel „Als Nächstes“ der Vorschau zeigt bei Kraft die Zahl der Übungen. */
    public function test_next_counts_the_exercises_of_a_strength_session(): void
    {
        [$user, $plan] = $this->athlete('2026-11-30');
        $this->unit($user, $plan, self::TODAY, 'easy_run', 'planned', ['title' => 'Heute']);
        $this->unit($user, $plan, '2026-12-03', 'strength', 'planned', ['title' => 'Kraft', 'exercises' => [
            ['key' => 'squat', 'name' => 'Kniebeuge', 'sets' => 3, 'reps' => '10'],
            ['key' => 'plank', 'name' => 'Unterarmstütz', 'sets' => 3, 'reps' => '45 s'],
        ]]);
        $this->unit($user, $plan, '2026-12-04', 'easy_run', 'planned', ['title' => 'Locker']);

        $next = collect($this->today($user)['next'])->keyBy('title');

        $this->assertSame(2, $next['Kraft']['exercises']);
        $this->assertNull($next['Locker']['exercises']);
    }

    // ── Woche ────────────────────────────────────────────────────────────

    public function test_the_week_card_reads_the_same_numbers_as_the_widget_in_every_state(): void
    {
        foreach ([null, '2026-12-14', '2026-11-30'] as $start) {
            [$user, $plan] = $this->athlete($start);
            $running = $start === '2026-11-30' ? $plan : null;

            // Montag gelaufen (Trail zählt), Dienstag Rad (zählt nicht), heute und Freitag geplant.
            $mo = $this->activity($user, 'TrailRun', '2026-11-30 18:00:00', 'Trail', 9400);
            $this->unit($user, $running, '2026-11-30', 'easy_run', 'completed', ['distance_km' => 9.4, 'activity_id' => $mo->id, 'planned_snapshot' => ['distance_km' => 9]]);
            $this->activity($user, 'Ride', '2026-12-01 18:00:00', 'Rad', 30000);
            $this->unit($user, $running, self::TODAY, 'easy_run', 'planned', ['distance_km' => 8]);
            $this->unit($user, $running, '2026-12-04', 'tempo_run', 'planned', ['distance_km' => 10]);

            $week = $this->today($user)['week'];
            $e    = $this->elsewhere($user);
            $label = 'Planstart: ' . ($start ?? 'kein Plan');

            $this->assertEqualsWithDelta(9.4, $week['run_km'], 0.01, $label);
            $this->assertEqualsWithDelta(27.0, $week['planned_km'], 0.01, $label);
            $this->assertEqualsWithDelta($week['run_km'], $e['widget_week']['run_km'], 0.01, $label);
            $this->assertEqualsWithDelta($week['planned_km'], $e['widget_week']['planned_km'], 0.01, $label);
        }
    }

    // ── Rennkarte mit Phasenstreifen (Desktop in der Vorschau) ───────────

    public function test_the_race_card_carries_the_phase_track_of_the_plan_page(): void
    {
        [$user] = $this->athlete();
        $event = Event::where('user_id', $user->id)->firstOrFail();

        $card = app(\App\Services\Today\TodayExtras::class)->raceCard($user);

        $this->assertNotEmpty($card['phase_track']);
        $this->assertSame(app(\App\Services\PeriodizationService::class)->track($event), $card['phase_track']);

        // Ohne Plan zu diesem Rennen gibt es keinen Streifen.
        TrainingPlan::where('user_id', $user->id)->update(['is_active' => false]);
        $this->assertSame([], app(\App\Services\Today\TodayExtras::class)->raceCard($user->fresh())['phase_track']);
    }

    // ── Die Seite entscheidet nichts mehr ────────────────────────────────

    public function test_the_page_no_longer_decides_the_hero(): void
    {
        $vue = file_get_contents(resource_path('js/Pages/Dashboard.vue'));

        foreach (['heroKind', 'weekStats', 'todayPlanSession', 'todayRecommendationSession', 'todayMore', 'bridgeToPlan', 'hasActivePlan', 'upcomingSessions'] as $gone) {
            $this->assertStringNotContainsString($gone, $vue, "{$gone} gehört auf den Server (TodayView).");
        }
    }

    /** Ein Rennen lässt sich auf Heute nicht gegen ein Workout tauschen (Jan, 31.12.2026). */
    public function test_a_race_today_offers_no_swap(): void
    {
        [$user, $plan] = $this->athlete();
        $this->unit($user, $plan, self::TODAY, 'race_prep', 'planned', ['title' => 'Silvesterlauf', 'intensity' => 'high', 'distance_km' => 5]);

        $t = $this->today($user->fresh());
        $this->assertSame('Silvesterlauf', $t['hero']['slides'][0]['title']);
        $this->assertFalse($t['hero']['slides'][0]['swap']);
    }
}
