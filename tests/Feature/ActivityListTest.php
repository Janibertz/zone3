<?php

namespace Tests\Feature;

use App\Models\Activity;
use App\Models\Event;
use App\Models\TrainingPlan;
use App\Models\TrainingSession;
use App\Models\User;
use App\Services\ActivityImportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * Die Aktivitätenliste nach dem Redesign (28.10.2026): nach Sportart-Gruppe
 * gefiltert, nach Wochen gruppiert, Seiten werden angehängt.
 */
class ActivityListTest extends TestCase
{
    use RefreshDatabase;

    private int $seq = 900000;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-10-28 12:00'); // ein Mittwoch
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function add(User $user, string $type, float $km, string $date, array $attrs = []): Activity
    {
        return Activity::create(array_merge([
            'user_id' => $user->id, 'strava_id' => $this->seq++, 'source' => 'strava', 'name' => $type, 'type' => $type,
            'distance' => $km * 1000, 'moving_time' => 1800, 'elapsed_time' => 1800,
            'average_speed' => $km * 1000 / 1800, 'start_date' => Carbon::parse($date),
        ], $attrs));
    }

    /** Eine Aktivität, wie Garmin sie schickt: der Ort steht vor dem Namen. */
    private function garmin(User $user, string $name, string $type, float $km, string $date, array $attrs = []): Activity
    {
        return $this->add($user, $type, $km, $date, array_merge([
            'strava_id' => null, 'garmin_activity_id' => $this->seq++, 'source' => 'garmin', 'name' => $name,
        ], $attrs));
    }

    /** Der alte Filter `type=Run` traf weder Trail- noch Laufbandläufe. */
    public function test_the_run_filter_covers_every_kind_of_run(): void
    {
        $user = User::factory()->onboarded()->create();
        $this->add($user, 'Run', 10, '2026-10-27 07:00');
        $this->add($user, 'TrailRun', 12, '2026-10-26 07:00');
        $this->add($user, 'Ride', 40, '2026-10-26 18:00');

        $this->actingAs($user)->get(route('activities.index', ['sport' => 'run']))
            ->assertInertia(fn ($page) => $page
                ->component('Activities')
                ->has('activities', 2)
                ->where('filters.sport', 'run'));
    }

    /**
     * Die Wochensumme kommt vom Server und zählt die ganze Woche — auch
     * Aktivitäten, die erst auf der nächsten Seite stünden.
     */
    public function test_week_totals_count_the_whole_week(): void
    {
        $user = User::factory()->onboarded()->create();
        for ($i = 0; $i < 31; $i++) {
            $this->add($user, 'Run', 5, '2026-10-26 06:00'); // alle am Montag dieser Woche
        }
        $this->add($user, 'Run', 8, '2026-10-20 06:00');

        $this->actingAs($user)->get(route('activities.index'))
            ->assertInertia(fn ($page) => $page
                ->has('activities', 30)
                ->where('pagination.last_page', 2)
                ->where('weekTotals.2026-10-26.count', 31)
                ->where('weekTotals.2026-10-26.km', 155));
    }

    /* ── Training: Gehen und kurze Fahrten gesammelt (04.12.2026) ───────── */

    /**
     * Was Alltag ist, entscheidet eine Stelle. Gehen immer, eine Wanderung
     * unter einer Stunde, eine Fahrt unter 5 km. Eine Fahrt ohne Strecke
     * (Spinning ohne Sensor) und die Rolle sind Training.
     */
    public function test_what_counts_as_everyday(): void
    {
        $is = fn (string $type, float $km, int $seconds = 1800) => (new Activity([
            'type' => $type, 'distance' => $km * 1000, 'moving_time' => $seconds,
        ]))->isEveryday();

        $this->assertTrue($is('Walk', 1.5));
        $this->assertTrue($is('Walk', 12, 3 * 3600), 'ein langer Spaziergang bleibt ein Spaziergang');
        $this->assertTrue($is('Hike', 3, 3599));
        $this->assertFalse($is('Hike', 12, 3600));
        $this->assertTrue($is('Ride', 4.41));
        $this->assertTrue($is('EBikeRide', 0.96));
        $this->assertFalse($is('Ride', 5.0));
        $this->assertFalse($is('Ride', 0), 'ohne Strecke lässt sich ein Weg nicht erkennen');
        $this->assertFalse($is('VirtualRide', 3));
        $this->assertFalse($is('Run', 1));
        $this->assertFalse($is('Swim', 0.4));
        $this->assertFalse($is('WeightTraining', 0));
    }

    /** Jans letzte Novemberwoche aus dem Mockup: zwei Läufe, zweimal Becken, ein Spaziergang, zwei kurze Fahrten. */
    private function mockupWeek(User $user): void
    {
        $this->garmin($user, 'Hannover - Lockerer Erhaltungslauf', 'Run', 6.1, '2026-10-25 16:33');
        $this->garmin($user, 'Hannover - Lockerer Formhaltelauf', 'Run', 5.5, '2026-10-24 18:10');
        $this->garmin($user, 'Hannover Gehen', 'Walk', 2.03, '2026-10-24 12:00');
        $this->garmin($user, 'Hannover Radfahren', 'Ride', 0.96, '2026-10-23 22:35');
        $this->garmin($user, 'Hannover Radfahren', 'Ride', 4.41, '2026-10-23 17:40');
        $this->garmin($user, 'Schwimmbad', 'Swim', 1.625, '2026-10-22 09:17');
        $this->garmin($user, 'Schwimmbad', 'Swim', 1.375, '2026-10-20 09:58');
    }

    public function test_training_is_the_default_and_collects_walks_and_short_rides(): void
    {
        $user = User::factory()->onboarded()->create();
        $this->mockupWeek($user);

        $this->actingAs($user)->get(route('activities.index'))
            ->assertInertia(fn ($page) => $page
                ->where('filters.sport', 'training')
                ->has('activities', 7)
                ->where('pagination.total', 7)
                ->where('activities.0.everyday', false)
                ->where('activities.2.everyday', true)   // Gehen
                ->where('activities.3.everyday', true)   // 0,96 km Rad
                ->where('activities.4.everyday', true)   // 4,41 km Rad
                ->where('activities.5.everyday', false)
                // Die Summe trennt nach Sport, der Alltag zählt dort nicht mit …
                ->where('weekTotals.2026-10-19.sports.run', ['count' => 2, 'm' => 11600])
                ->where('weekTotals.2026-10-19.sports.swim', ['count' => 2, 'm' => 3000])
                ->missing('weekTotals.2026-10-19.sports.ride')
                ->missing('weekTotals.2026-10-19.sports.walk')
                // … und steht als eigene Zeile: „Gehen und kurze Fahrten · 3 · 7,4 km“.
                ->where('weekTotals.2026-10-19.everyday', ['count' => 3, 'm' => 7400, 'walks' => 1, 'rides' => 2]));
    }

    /** „Alle“ zeigt jede Aktivität einzeln, die Summe nennt Gehen und Rad mit. */
    public function test_all_lists_everything_separately(): void
    {
        $user = User::factory()->onboarded()->create();
        $this->mockupWeek($user);

        $this->actingAs($user)->get(route('activities.index', ['sport' => 'all']))
            ->assertInertia(fn ($page) => $page
                ->where('filters.sport', 'all')
                ->has('activities', 7)
                ->where('activities.2.everyday', false)
                ->where('activities.3.everyday', false)
                ->where('weekTotals.2026-10-19.sports.walk', ['count' => 1, 'm' => 2030])
                ->where('weekTotals.2026-10-19.sports.ride', ['count' => 2, 'm' => 5370])
                ->where('weekTotals.2026-10-19.everyday', null));
    }

    /** Unter „Rad“ steht jede Fahrt, auch der Weg zur Arbeit. */
    public function test_a_sport_tab_does_not_collect(): void
    {
        $user = User::factory()->onboarded()->create();
        $this->mockupWeek($user);

        $this->actingAs($user)->get(route('activities.index', ['sport' => 'ride']))
            ->assertInertia(fn ($page) => $page
                ->has('activities', 2)
                ->where('activities.0.everyday', false)
                ->where('weekTotals.2026-10-19.count', 2)
                ->where('weekTotals.2026-10-19.sports.ride.m', 5370)
                ->where('weekTotals.2026-10-19.everyday', null));
    }

    /** Wer „Gehen“ sucht, will die Spaziergänge sehen, nicht eine Sammelzeile. */
    public function test_a_search_does_not_collect(): void
    {
        $user = User::factory()->onboarded()->create();
        $this->mockupWeek($user);

        $this->actingAs($user)->get(route('activities.index', ['search' => 'Gehen']))
            ->assertInertia(fn ($page) => $page
                ->where('filters.sport', 'training')
                ->has('activities', 1)
                ->where('activities.0.everyday', false)
                ->where('weekTotals.2026-10-19.sports.walk.count', 1)
                ->where('weekTotals.2026-10-19.everyday', null));
    }

    /** Ein unbekannter Reiter fällt auf die Vorgabe zurück, die alten Gruppen gehen weiter. */
    public function test_unknown_tabs_fall_back_to_training(): void
    {
        $user = User::factory()->onboarded()->create();
        $this->mockupWeek($user);

        $this->actingAs($user)->get(route('activities.index', ['sport' => 'quatsch']))
            ->assertInertia(fn ($page) => $page->where('filters.sport', 'training'));

        $this->actingAs($user)->get(route('activities.index', ['sport' => 'walk']))
            ->assertInertia(fn ($page) => $page->where('filters.sport', 'walk')->has('activities', 1));
    }

    /** Die Sammelzeile zählt die ganze Woche, auch was erst auf der nächsten Seite steht. */
    public function test_the_collected_line_counts_the_whole_week(): void
    {
        $user = User::factory()->onboarded()->create();
        for ($i = 0; $i < 29; $i++) {
            $this->add($user, 'Run', 5, '2026-10-27 06:00');
        }
        for ($i = 0; $i < 4; $i++) {
            $this->add($user, 'Walk', 1, '2026-10-26 06:00'); // drei davon erst auf Seite 2
        }

        $this->actingAs($user)->get(route('activities.index'))
            ->assertInertia(fn ($page) => $page
                ->has('activities', 30)
                ->where('activities.29.everyday', true)
                ->where('weekTotals.2026-10-26.everyday.count', 4)
                ->where('weekTotals.2026-10-26.everyday.m', 4000)
                ->where('weekTotals.2026-10-26.sports.run.count', 29));
    }

    /** Kraft hat keine Strecke: in der Summe steht dann die Gruppe mit ihrer Anzahl. */
    public function test_a_sport_without_distance_still_has_its_group(): void
    {
        $user = User::factory()->onboarded()->create();
        $this->add($user, 'WeightTraining', 0, '2026-10-27 18:00');
        $this->add($user, 'Pilates', 0, '2026-10-26 18:00');

        $this->actingAs($user)->get(route('activities.index'))
            ->assertInertia(fn ($page) => $page
                ->where('weekTotals.2026-10-26.sports.strength', ['count' => 1, 'm' => 0])
                ->where('weekTotals.2026-10-26.sports.other', ['count' => 1, 'm' => 0])
                ->where('weekTotals.2026-10-26.everyday', null));
    }

    /* ── Der Name ohne Garmins Ort ─────────────────────────────────────── */

    public function test_garmins_place_is_not_part_of_the_name(): void
    {
        $clean = fn (string $name, string $source = 'garmin') => Activity::cleanName($name, $source);

        // Workout von der Uhr: „<Ort> - <Workout>“.
        $this->assertSame('Lockerer Erhaltungslauf', $clean('Hannover - Lockerer Erhaltungslauf'));
        $this->assertSame('Longrun 15 km Hauptteil', $clean('Hannover - Longrun 15 km Hauptteil'));
        $this->assertSame('Locker mit Lauf-ABC', $clean('Frankfurt am Main - Locker mit Lauf-ABC'));
        $this->assertSame('Tempo - kurz', $clean('Hannover - Tempo - kurz'));
        // Ohne Workout: „<Ort> <Sportart>“.
        $this->assertSame('Laufen', $clean('Hannover Laufen'));
        $this->assertSame('Gehen', $clean('Bad Nenndorf Gehen'));
        $this->assertSame('Radfahren', $clean('Hannover Radfahren'));
        $this->assertSame('Trail Running', $clean('Boulder Trail Running'));
        // Was nicht passt, bleibt.
        $this->assertSame('Schwimmbad', $clean('Schwimmbad'));
        $this->assertSame('Gehen', $clean('Gehen'));
        $this->assertSame('5 km - locker', $clean('5 km - locker'), 'links steht eine Ziffer: ein eigener Name');
        $this->assertSame('Zwift - Rad locker', $clean('Zwift - Rad locker'));
        $this->assertSame('Lauf-ABC mit Tom', $clean('Lauf-ABC mit Tom'));
        $this->assertSame('Hannover Halbmarathon', $clean('Hannover Halbmarathon'));
        // Nur Garmin setzt den Ort davor. Ein Strava-Name gehört dem Athleten.
        $this->assertSame('Longrun - mit Tom', $clean('Longrun - mit Tom', 'strava'));
        $this->assertSame('Hannover Laufen', $clean('Hannover Laufen', 'strava'));
        $this->assertSame('Zwift - Rad locker', $clean('Zwift - Rad locker', 'intervals'));
    }

    /** Liste, Aktivität, Heute und Kalender zeigen denselben Namen; gesucht wird weiter im ganzen. */
    public function test_every_view_shows_the_name_without_the_place(): void
    {
        $user = User::factory()->onboarded()->create();
        $run  = $this->garmin($user, 'Hannover - Lockerer Erhaltungslauf', 'Run', 6.1, '2026-10-27 16:33');

        $this->actingAs($user)->get(route('activities.index', ['search' => 'Hannover']))
            ->assertInertia(fn ($page) => $page
                ->has('activities', 1)
                ->where('activities.0.name', 'Hannover - Lockerer Erhaltungslauf')
                ->where('activities.0.display_name', 'Lockerer Erhaltungslauf'));

        $this->actingAs($user)->get(route('activities.show', $run))
            ->assertInertia(fn ($page) => $page->where('activity.name', 'Lockerer Erhaltungslauf'));

        $this->actingAs($user)->get(route('dashboard'))
            ->assertInertia(fn ($page) => $page
                ->where('lastActivities.0.name', 'Lockerer Erhaltungslauf')
                ->where('recentActivities.0.display_name', 'Lockerer Erhaltungslauf'));

        $this->actingAs($user)->get(route('calendar'))
            ->assertInertia(fn ($page) => $page->where('activities.0.display_name', 'Lockerer Erhaltungslauf'));
    }

    /** Eine ungeplante Einheit heißt wie ihre Aktivität — ohne Ort. */
    public function test_an_unplanned_session_takes_the_clean_name(): void
    {
        $user  = User::factory()->onboarded()->create();
        $event = Event::create([
            'user_id' => $user->id, 'name' => 'Halbmarathon', 'event_date' => '2027-04-11',
            'race_distance' => 'half_marathon', 'priority' => 'A',
        ]);
        TrainingPlan::create(['user_id' => $user->id, 'event_id' => $event->id, 'sessions' => [], 'is_active' => true]);

        $walk = $this->garmin($user, 'Hannover Gehen', 'Walk', 2.03, '2026-10-27 12:00');
        app(ActivityImportService::class)->matchActivityToSession($user->id, $walk);

        $session = TrainingSession::where('activity_id', $walk->id)->firstOrFail();
        $this->assertTrue((bool) $session->was_unplanned);
        $this->assertSame('Gehen', $session->title);
    }

    /** Der Bestand zieht nach: nur ungeplante Einheiten, deren Titel der Garmin-Name ist. */
    public function test_the_migration_cleans_existing_unplanned_titles(): void
    {
        $user  = User::factory()->onboarded()->create();
        $walk  = $this->garmin($user, 'Hannover Gehen', 'Walk', 2.03, '2026-10-27 12:00');
        $run   = $this->garmin($user, 'Hannover - Lockerer Erhaltungslauf', 'Run', 6.1, '2026-10-26 16:33');
        $other = $this->add($user, 'Run', 8, '2026-10-25 08:00', ['name' => 'Longrun - mit Tom']);

        $session = fn (Activity $a, string $title, bool $unplanned) => TrainingSession::create([
            'user_id' => $user->id, 'activity_id' => $a->id, 'planned_date' => $a->start_date->toDateString(),
            'type' => 'easy_run', 'title' => $title, 'status' => 'completed', 'intensity' => 'medium',
            'was_unplanned' => $unplanned,
        ]);
        $unplanned = $session($walk, 'x', true);
        $planned   = $session($run, 'x', false);
        $strava    = $session($other, 'x', true);
        // Am Titel-Setter vorbei, so wie die Zeilen vor dem 04.12. dastanden.
        TrainingSession::whereKey($unplanned->id)->update(['title' => 'Hannover Gehen']);
        TrainingSession::whereKey($planned->id)->update(['title' => 'Hannover - Lockerer Erhaltungslauf']);
        TrainingSession::whereKey($strava->id)->update(['title' => 'Longrun - mit Tom']);

        $migration = require database_path('migrations/2026_12_05_010000_clean_garmin_names_in_unplanned_sessions.php');
        $migration->up();

        $this->assertSame('Gehen', $unplanned->fresh()->title);
        $this->assertSame('Hannover - Lockerer Erhaltungslauf', $planned->fresh()->title, 'eine geplante Einheit behält ihren Titel');
        $this->assertSame('Longrun - mit Tom', $strava->fresh()->title);

        $migration->down();
        $this->assertSame('Hannover Gehen', $unplanned->fresh()->title);
    }
}
