<?php

namespace Tests\Feature;

use App\Models\Activity;
use App\Models\BestEffort;
use App\Models\RunnerProfile;
use App\Models\TrainingSession;
use App\Models\User;
use App\Services\WrappedService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Der Rückblick (seit 18.12.2026 für alle Sportarten, als Story im Stil von
 * Spotify Wrapped). Feste Gegenwart, weil der laufende Zeitraum bis heute zählt.
 */
class WrappedTest extends TestCase
{
    use RefreshDatabase;

    private int $seq = 5000;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-18 10:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function add(User $u, string $type, string $datetime, int $meters, int $sec, int $elev = 0, string $name = 'Einheit', bool $outdoor = true): Activity
    {
        return Activity::create([
            'user_id' => $u->id, 'strava_id' => $this->seq++, 'name' => $name, 'type' => $type,
            'distance' => $meters, 'moving_time' => $sec, 'elapsed_time' => $sec,
            'total_elevation_gain' => $elev, 'average_speed' => $meters > 0 ? $meters / $sec : 0,
            'start_date' => $datetime, 'start_lat' => $outdoor ? 52.37 : null,
        ]);
    }

    public function test_the_year_counts_every_sport_but_not_everyday_walks(): void
    {
        $user = User::factory()->create(['name' => 'Jan Anders']);

        $this->add($user, 'Run', '2025-01-03 06:40:00', 8200, 2770, 40, 'Lockerer Lauf');
        $this->add($user, 'Ride', '2025-06-07 09:00:00', 112000, 14292, 900, 'Deister-Runde');
        $this->add($user, 'Swim', '2025-08-08 18:00:00', 3200, 3870, 0, 'Steinhuder Meer');
        $this->add($user, 'WeightTraining', '2025-09-01 19:00:00', 0, 2400, 0, 'Kraft', false);
        $this->add($user, 'Run', '2025-09-20 08:10:00', 24600, 7601, 120, 'Wattlauf');
        $this->add($user, 'Walk', '2025-09-21 12:00:00', 4000, 3000);      // Alltag
        $this->add($user, 'Ride', '2025-09-22 08:00:00', 3000, 600);       // Weg zur Arbeit

        $s = app(WrappedService::class)->generate($user, 'year', 2025);

        $this->assertTrue($s['has_data']);
        $this->assertSame('Jan', $s['name']);
        $this->assertSame(5, $s['totals']['sessions']);
        $this->assertSame(148, $s['totals']['km']);          // 8,2 + 112 + 3,2 + 24,6
        $this->assertSame(9, $s['totals']['hours']);         // 30 933 s

        $this->assertSame('Freitag, 3. Januar, um 6:40 Uhr.', $s['first']['when']);
        $this->assertSame('8,2 km · 46:10 · 5:38 /km', $s['first']['line']);
        $this->assertStringContainsString('Noch dunkel, und du warst draußen.', $s['first']['text']);

        $this->assertSame('Am meisten Kilometer machst du auf dem Rad.', $s['mix']['headline']);
        $this->assertSame(['ride', 'run', 'swim', 'strength'], array_column($s['mix']['rows'], 'key'));
        $this->assertSame('1-mal · 40 Min.', $s['mix']['rows'][3]['line']);

        $this->assertSame('Das sind 3,5 Marathons. Mit dem Rad, zu Fuß und im Wasser.', $s['totals']['compare']);

        $titles = array_column($s['top'], 'title');
        $this->assertSame(['Längster Lauf', 'Längste Fahrt', 'Längstes Schwimmen', 'Meiste Höhenmeter', 'Härteste Woche'], $titles);
        $this->assertSame('24,6', $s['top'][0]['value']);
        $this->assertSame('Sa 20. Sep · 2:06:41', $s['top'][0]['when']);
        $this->assertSame('3.200', $s['top'][2]['value']);

        $this->assertSame(9, $s['quiz']['hours']);
        $this->assertContains(9, $s['quiz']['options']);
        $this->assertSame(9, $s['quiz']['options'][$s['quiz']['answer']]);

        $this->assertSame('Jan – Apr', $s['book']['chapters'][0]['range']);
        $this->assertSame('9 Stunden in Bewegung', $s['book']['title']);
    }

    public function test_a_race_and_a_best_time_write_the_book(): void
    {
        $user = User::factory()->create();
        \App\Models\Event::create([
            'user_id' => $user->id, 'name' => 'HM Hannover', 'event_date' => '2025-10-12',
            'race_distance' => 'half_marathon', 'distance_km' => 21.1,
        ]);
        $race = $this->add($user, 'Run', '2025-10-12 09:00:00', 21200, 5388);
        $this->add($user, 'Run', '2025-02-01 09:00:00', 10000, 3000);
        BestEffort::create([
            'user_id' => $user->id, 'activity_id' => $race->id, 'distance_key' => '10k',
            'distance_m' => 10000, 'elapsed_time' => 2472, 'achieved_at' => '2025-10-12 09:30:00',
        ]);

        $s = app(WrappedService::class)->generate($user, 'year', 2025);

        $this->assertSame('Der lange Weg zur 1:29', $s['book']['title']);
        $this->assertSame('HM Hannover in 1:29:48', $s['book']['chapters'][2]['title']);
        $this->assertContains('Schnellste 10 km', array_column($s['top'], 'title'));
    }

    public function test_the_early_riser_is_a_morning_person(): void
    {
        $user = User::factory()->create();
        foreach (range(1, 8) as $i) {
            $this->add($user, 'Run', sprintf('2025-03-%02d 06:00:00', $i * 2), 8000, 2400);
        }
        $this->add($user, 'Run', '2025-03-20 18:00:00', 8000, 2400);

        $s = app(WrappedService::class)->generate($user, 'year', 2025);

        $this->assertSame('morning', $s['type']['key']);
        $this->assertSame('Morgenmensch', $s['type']['label']);
        $this->assertStringStartsWith('89 % deiner Einheiten', $s['type']['reason']);
    }

    public function test_quality_runs_make_a_tempo_hunter(): void
    {
        $user = User::factory()->create();
        foreach (range(1, 6) as $i) {
            $a = $this->add($user, 'Run', sprintf('2025-05-%02d 17:00:00', $i * 3), 8000, 2400);
            if ($i <= 3) {
                TrainingSession::create([
                    'user_id' => $user->id, 'planned_date' => $a->start_date->toDateString(), 'type' => 'interval',
                    'title' => 'Intervalle', 'intensity' => 'high', 'status' => 'completed', 'activity_id' => $a->id,
                ]);
            }
        }

        $s = app(WrappedService::class)->generate($user, 'year', 2025);

        $this->assertSame('tempo', $s['type']['key']);
        $this->assertStringStartsWith('3 harte Läufe', $s['type']['reason']);
    }

    public function test_the_form_slide_needs_a_faster_threshold(): void
    {
        $user = User::factory()->create();
        $this->add($user, 'Run', '2025-02-01 09:00:00', 10000, 3000);
        RunnerProfile::create(['user_id' => $user->id, 'threshold_pace_history' => [
            ['date' => '15.01.2025', 'pace' => 4 + 38 / 60],
            ['date' => '01.06.2025', 'pace' => 4.5],
            ['date' => '01.12.2025', 'pace' => 4.35],
            ['date' => '01.03.2026', 'pace' => 4.0],   // anderes Jahr
        ]]);

        $s = app(WrappedService::class)->generate($user, 'year', 2025);

        $this->assertSame('4:38', $s['form']['from']);
        $this->assertSame('4:21', $s['form']['to']);
        $this->assertSame(17, $s['form']['delta']);
        $this->assertSame('Du bist fitter als im Januar.', $s['form']['headline']);
        $this->assertCount(3, $s['form']['points']);
        $this->assertSame('4:21', $s['share']['last']['value']);

        // Langsamer geworden: keine Folie.
        $user->runnerProfile->update(['threshold_pace_history' => [
            ['date' => '15.01.2025', 'pace' => 4.3], ['date' => '01.12.2025', 'pace' => 4.4],
        ]]);
        $this->assertNull(app(WrappedService::class)->generate($user->fresh(), 'year', 2025)['form']);
    }

    public function test_period_without_training_has_no_data(): void
    {
        $user = User::factory()->create();
        $this->add($user, 'Run', '2025-03-03 08:00:00', 10000, 3000);
        $this->add($user, 'Walk', '2023-03-03 08:00:00', 3000, 2000);

        $this->assertFalse(app(WrappedService::class)->generate($user, 'year', 2023)['has_data']);
        $this->assertSame([2025], app(WrappedService::class)->availablePeriods($user)['years']);
    }

    public function test_the_month_review_counts_the_month(): void
    {
        $user = User::factory()->create();
        $this->add($user, 'Run', '2026-11-02 07:00:00', 10000, 3000);
        $this->add($user, 'Ride', '2026-11-25 07:00:00', 40000, 5400);
        $this->add($user, 'Run', '2026-12-02 07:00:00', 10000, 3000);

        $s = app(WrappedService::class)->generate($user, 'month', 2026, 11);

        $this->assertSame('November 2026', $s['period_label']);
        $this->assertSame(2, $s['totals']['sessions']);
        $this->assertSame('Ein Monat in drei Kapiteln', $s['book']['subtitle']);
        $this->assertSame('21. – 30.', $s['book']['chapters'][2]['range']);

        // Der laufende Monat steht noch nicht zur Wahl.
        $months = array_column(app(WrappedService::class)->availablePeriods($user)['months'], 'value');
        $this->assertSame(['2026-11'], $months);
    }

    public function test_heute_shows_the_year_once_at_the_end_of_december(): void
    {
        $user = User::factory()->onboarded()->create(['name' => 'Lena Test']);
        $this->add($user, 'Run', '2026-05-03 08:00:00', 10000, 3000);
        $wrapped = app(WrappedService::class);

        $this->assertNull($wrapped->teaser($user), 'am 18.12. noch nicht');

        Carbon::setTestNow('2026-12-20 08:00:00');
        $this->assertSame(['year' => 2026, 'name' => 'Lena'], $wrapped->teaser($user));

        Carbon::setTestNow('2027-01-10 08:00:00');
        $this->assertSame(2026, $wrapped->teaser($user)['year'], 'im Januar das vorige Jahr');

        $this->actingAs($user)->postJson(route('moments.seen'), ['kind' => 'wrapped', 'year' => 2026])->assertOk();
        $this->assertNull($wrapped->teaser($user->fresh()));

        Carbon::setTestNow('2027-02-01 08:00:00');
        $this->assertNull($wrapped->teaser(User::factory()->create()));
    }

    public function test_after_later_a_small_tile_stays_until_the_review_is_opened(): void
    {
        $user = User::factory()->onboarded()->create(['name' => 'Lena Test']);
        $this->add($user, 'Run', '2026-05-03 08:00:00', 10000, 3000);
        $wrapped = app(WrappedService::class);

        Carbon::setTestNow('2026-12-20 08:00:00');
        $this->assertNull($wrapped->tile($user), 'erst das Vollbild, keine Kachel daneben');

        $this->actingAs($user)->postJson(route('moments.seen'), ['kind' => 'wrapped', 'year' => 2026])->assertOk();
        $this->assertSame(['year' => 2026], $wrapped->tile($user->fresh()));
        $this->actingAs($user)->get(route('dashboard'))
            ->assertInertia(fn ($page) => $page->where('wrappedTile.year', 2026)->where('wrappedTeaser', null));

        // Ein Monatsrückblick zählt nicht, der Jahresrückblick schon.
        $this->actingAs($user)->get(route('wrapped.index', ['jahr' => 2026, 'monat' => 5]))->assertOk();
        $this->assertNotNull($wrapped->tile($user->fresh()));
        $this->actingAs($user)->get(route('wrapped.index', ['jahr' => 2026]))->assertOk();
        $this->assertNull($wrapped->tile($user->fresh()));

        Carbon::setTestNow('2027-02-01 08:00:00');
        $other = User::factory()->onboarded()->create(['moment_wrapped_seen' => 2026]);
        $this->add($other, 'Run', '2026-05-03 08:00:00', 10000, 3000);
        $this->assertNull($wrapped->tile($other), 'im Februar nicht mehr');
    }

    public function test_opening_the_review_first_skips_the_full_screen(): void
    {
        $user = User::factory()->onboarded()->create();
        $this->add($user, 'Run', '2026-05-03 08:00:00', 10000, 3000);

        Carbon::setTestNow('2026-12-21 08:00:00');
        $this->actingAs($user)->get(route('wrapped.index'))->assertOk();

        $this->assertNull(app(WrappedService::class)->teaser($user->fresh()));
        $this->assertNull(app(WrappedService::class)->tile($user->fresh()));
    }

    /**
     * Die Zeile „Rückblick“ unter „Ich“ nennt dasselbe Jahr, das die Seite
     * ohne Angabe öffnet (01.01.2027: dort stand 2027, geöffnet wurde 2026).
     */
    public function test_ich_names_the_year_the_review_opens(): void
    {
        $user = User::factory()->onboarded()->create();
        $this->add($user, 'Run', '2026-05-03 08:00:00', 10000, 3000);

        $sameYear = function (int $year) use ($user) {
            $this->actingAs($user)->get(route('more'))
                ->assertInertia(fn ($page) => $page->where('summary.wrapped_year', $year));
            $this->actingAs($user)->get(route('wrapped.index'))
                ->assertInertia(fn ($page) => $page->where('initialStats.year', $year));
        };

        Carbon::setTestNow('2027-01-01 10:00:00');
        $sameYear(2026);

        // Auch mit einer ersten Einheit im neuen Jahr bleibt der Januar beim
        // abgelaufenen Jahr, wie die Karte auf Heute.
        $this->add($user, 'Run', '2027-01-01 09:00:00', 5000, 1500);
        $sameYear(2026);

        Carbon::setTestNow('2027-06-15 10:00:00');
        $sameYear(2027);
    }

    public function test_ich_names_the_current_year_without_training(): void
    {
        $user = User::factory()->onboarded()->create();

        Carbon::setTestNow('2027-01-05 10:00:00');
        $this->actingAs($user)->get(route('more'))
            ->assertInertia(fn ($page) => $page->where('summary.wrapped_year', 2027));
        $this->actingAs($user)->get(route('wrapped.index'))
            ->assertInertia(fn ($page) => $page->where('initialStats.year', 2027));
    }

    public function test_the_coach_sentence_comes_from_a_post_and_is_read_as_json(): void
    {
        config(['services.openai.api_key' => 'test-key']);
        Http::fake(['api.openai.com/*' => Http::response([
            'choices' => [['message' => ['content' => '{"quote": "Du hast das Rad als Waffe benutzt.", "next": "2026 gehen wir an die 1:27."}'], 'finish_reason' => 'stop']],
            'usage'   => ['prompt_tokens' => 500, 'completion_tokens' => 50, 'total_tokens' => 550],
        ])]);

        $user = User::factory()->onboarded()->create();
        $this->add($user, 'Run', '2025-05-03 08:00:00', 10000, 3000);

        $this->withoutVite()->actingAs($user)->get(route('wrapped.index'))->assertOk();
        Http::assertNothingSent();

        $res = $this->actingAs($user)->postJson(route('wrapped.review'), ['period' => 'year', 'year' => 2025])->assertOk();
        // Die Queue läuft unter Test synchron: der Satz steht schon da.
        $res = $this->actingAs($user)->postJson(route('wrapped.review'), ['period' => 'year', 'year' => 2025])->assertOk();

        $this->assertSame('Du hast das Rad als Waffe benutzt.', $res->json('review.quote'));
        $this->assertSame('2026 gehen wir an die 1:27.', $res->json('review.next'));
        Http::assertSentCount(1);
    }
}
