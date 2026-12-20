<?php

namespace Tests\Feature;

use App\Models\Activity;
use App\Models\Event;
use App\Models\User;
use App\Services\Multisport\MultisportGroups;
use App\Services\Multisport\MultisportLoad;
use App\Services\Multisport\WeeklyHours;
use App\Services\Triathlon\TriathlonDistance;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Triathlon und Hyrox, Paket T0 (Jans Go vom 19.12.2026: „Was wichtig ist,
 * dass aktuell an den Plänen und Abläufen nichts kaputt geht“).
 *
 * Der erste Teil hält fest, dass ein Laufziel bleibt, was es war, und dass
 * kein Weg ein Triathlon-Ziel anlegen kann, solange es keine Oberfläche
 * dafür gibt. Der zweite prüft die neuen Rechnungen, die das Gerüst in
 * Paket T1 benutzt.
 */
class TriathlonFoundationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-21 10:00:00');
        CarbonImmutable::setTestNow('2026-12-21 10:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    private function race(array $attrs = []): Event
    {
        $user = User::factory()->create(['onboarding_completed_at' => now()]);

        return Event::create(array_merge([
            'user_id' => $user->id, 'name' => 'Rennen', 'event_date' => '2027-04-11',
            'race_distance' => 'half_marathon', 'priority' => 'A',
            'target_time_hours' => 1, 'target_time_minutes' => 30,
        ], $attrs));
    }

    // ── Laufziele bleiben, was sie waren ─────────────────────────────

    public function test_every_goal_is_a_run_unless_said_otherwise(): void
    {
        $event = $this->race()->fresh();

        $this->assertSame('run', $event->sport);
        $this->assertFalse($event->isTriathlon());
        $this->assertNull($event->triathlonLegs());
    }

    public function test_run_goals_keep_label_distance_and_target_pace(): void
    {
        $half = $this->race()->fresh();
        $this->assertSame('Halbmarathon', $half->distance_label);
        $this->assertEqualsWithDelta(21.0975, $half->race_km, 0.0001);
        $this->assertEqualsWithDelta(5400 / 21.0975, $half->target_pace_seconds, 0.001);

        $custom = $this->race(['race_distance' => 'custom', 'distance_km' => 24.6])->fresh();
        $this->assertSame('24,6 km', $custom->distance_label);
        $this->assertEqualsWithDelta(24.6, $custom->race_km, 0.0001);

        $backyard = $this->race(['race_distance' => 'backyard_ultra', 'target_yards' => 10])->fresh();
        $this->assertSame('Backyard Ultra', $backyard->distance_label);
    }

    /** Seit T1 (20.12.2026) legt nur ein freigeschaltetes Konto einen Triathlon an. */
    public function test_without_the_beta_no_route_creates_a_triathlon_goal(): void
    {
        $user = User::factory()->create(['onboarding_completed_at' => now()]);

        $this->actingAs($user)->post(route('events.store'), [
            'name' => 'Sprint', 'event_date' => '2027-06-06', 'race_distance' => 'tri_sprint',
            'priority' => 'A', 'target_time_hours' => 1, 'target_time_minutes' => 20,
        ])->assertSessionHasErrors('race_distance');

        $this->actingAs($user)->post(route('events.store'), [
            'name' => 'Sprint', 'event_date' => '2027-06-06', 'race_distance' => 'tri_sprint', 'sport' => 'triathlon',
            'priority' => 'A', 'target_time_hours' => 1, 'target_time_minutes' => 20,
        ])->assertForbidden();

        $this->assertSame(0, $user->events()->count());
    }

    // ── Triathlon-Ziel ───────────────────────────────────────────────

    public function test_a_triathlon_goal_knows_its_legs(): void
    {
        $olympic = $this->race(['sport' => 'triathlon', 'race_distance' => 'tri_olympic',
            'target_time_hours' => 2, 'target_time_minutes' => 30])->fresh();

        $this->assertTrue($olympic->isTriathlon());
        $this->assertSame('Olympische Distanz', $olympic->distance_label);
        $this->assertSame(['swim_m' => 1500, 'bike_km' => 40.0, 'run_km' => 10.0], $olympic->triathlonLegs());
        $this->assertSame(10.0, $olympic->race_km);
        $this->assertNull($olympic->target_pace_seconds, 'Die Zielzeit ist die Gesamtzeit, kein Lauftempo.');
        $this->assertSame('1.500 m · 40 km · 10 km', TriathlonDistance::legsLabel($olympic->triathlonLegs()));
    }

    public function test_a_volkstriathlon_takes_the_legs_the_athlete_entered(): void
    {
        $volks = $this->race(['sport' => 'triathlon', 'race_distance' => 'tri_volks',
            'swim_m' => 400, 'bike_km' => 18.5, 'run_km' => 4.2])->fresh();
        $this->assertSame(['swim_m' => 400, 'bike_km' => 18.5, 'run_km' => 4.2], $volks->triathlonLegs());

        $suggested = $this->race(['sport' => 'triathlon', 'race_distance' => 'tri_volks'])->fresh();
        $this->assertSame(['swim_m' => 500, 'bike_km' => 20.0, 'run_km' => 5.0], $suggested->triathlonLegs());

        // Bei einer Norm zählen eingetragene Teilstrecken nicht.
        $sprint = $this->race(['sport' => 'triathlon', 'race_distance' => 'tri_sprint', 'swim_m' => 300])->fresh();
        $this->assertSame(750, $sprint->triathlonLegs()['swim_m']);
    }

    public function test_every_distance_shares_its_whole_time(): void
    {
        foreach (TriathlonDistance::DISTANCES as $key => $d) {
            $this->assertEqualsWithDelta(1.0, array_sum($d['shares']), 0.0001, $key);
            $this->assertLessThan($d['peak_hours'][1], $d['peak_hours'][0], $key);
        }
    }

    // ── Wochenstunden ────────────────────────────────────────────────

    public function test_hours_start_from_today_and_grow_eight_percent(): void
    {
        // 4 h heute, Olympisch, Aufbau: 4 × 1,08² = 4,67 → 4,75
        $this->assertSame(4.75, WeeklyHours::target('tri_olympic', 'build', 4.0, null, 2));
        // Wer kaum trainiert, beginnt bei 60 % der unteren Spitze (6 h → 3,6 → 3,5).
        $this->assertSame(3.5, WeeklyHours::target('tri_olympic', 'base', 0.0, null, 0));
    }

    public function test_hours_are_capped_by_availability_distance_and_phase(): void
    {
        // Verfügbar 5 h, Spitze: höchstens 5 h, auch wenn mehr trainiert wurde.
        $this->assertSame(5.0, WeeklyHours::target('tri_olympic', 'peak', 9.0, 5.0, 10));
        // Ohne Verfügbarkeit gilt die obere Spitze der Distanz (Sprint 7 h).
        $this->assertSame(7.0, WeeklyHours::target('tri_sprint', 'peak', 9.0, null, 10));
        // Taper senkt auch unter den heutigen Stand: 10 h × 70 % = 7 h.
        $this->assertSame(7.0, WeeklyHours::target('tri_olympic', 'taper', 9.0, null, 10));
        // Entlastung halbiert.
        $this->assertSame(2.5, WeeklyHours::target('tri_olympic', 'peak', 9.0, 5.0, 10, recovery: true));
        $this->assertNull(WeeklyHours::target('half_marathon', 'peak', 5.0, null, 0));
    }

    public function test_hours_split_into_the_three_sports(): void
    {
        $this->assertSame(['swim' => 72, 'bike' => 162, 'run' => 126], WeeklyHours::split('tri_olympic', 6.0));
    }

    // ── 80/20 und TSS ────────────────────────────────────────────────

    public function test_eighty_twenty_counts_all_three_sports(): void
    {
        $this->assertSame(72, MultisportLoad::hardMinutesCap(60, 180, 120));
    }

    public function test_tss_cap_follows_fitness(): void
    {
        $this->assertSame(210, MultisportLoad::weeklyTssCap(null));
        $this->assertSame(560, MultisportLoad::weeklyTssCap(50.0));
    }

    // ── Mehrsport-Aktivität als Gruppe ───────────────────────────────

    private function activity(int $id, string $type, string $start, int $seconds, float $km = 10): Activity
    {
        return (new Activity)->forceFill([
            'id' => $id, 'type' => $type, 'start_date' => Carbon::parse($start, 'Europe/Berlin'),
            'elapsed_time' => $seconds, 'moving_time' => $seconds, 'distance' => $km * 1000,
        ]);
    }

    public function test_swim_bike_run_close_together_are_one_group(): void
    {
        $groups = MultisportGroups::find([
            $this->activity(3, 'Run', '2027-06-06 10:00:00', 1500, 5),
            $this->activity(1, 'Swim', '2027-06-06 09:00:00', 900, 0.75),
            $this->activity(2, 'Ride', '2027-06-06 09:17:00', 2400, 20),
        ]);

        $this->assertCount(1, $groups);
        $this->assertSame([1, 2, 3], $groups[0]['activity_ids']);
        $this->assertSame(['swim', 'ride', 'run'], $groups[0]['sports']);
        $this->assertSame([120, 180], $groups[0]['transitions']);
        $this->assertSame(60 * 60 + 1500, $groups[0]['elapsed']);
    }

    public function test_what_is_not_a_group(): void
    {
        $this->assertSame([], MultisportGroups::find([
            // Zwei Läufe hintereinander: dieselbe Sportart.
            $this->activity(1, 'Run', '2027-06-06 09:00:00', 1800),
            $this->activity(2, 'Run', '2027-06-06 09:31:00', 1800),
            // Gehen nach dem Lauf ist Alltag.
            $this->activity(3, 'Walk', '2027-06-06 10:02:00', 900, 1),
            // Rad, Lauf erst 20 min später.
            $this->activity(4, 'Ride', '2027-06-07 09:00:00', 3600, 30),
            $this->activity(5, 'Run', '2027-06-07 10:20:00', 1200, 4),
        ]));
    }
}
