<?php

namespace Tests\Feature;

use App\Jobs\RegeneratePlanJob;
use App\Models\Event;
use App\Models\TrainingPlan;
use App\Models\TrainingSession;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Das Fensterende sprang dienstags eine Woche weiter: `plan:auto-update`
 * sah um 05:00 eine Lücke und rechnete jeden Plan per Modell neu, zwei Tage
 * nachdem `plan:write-week` ihn am Sonntag geschrieben hatte. Und die
 * übernächste Woche stand im Plan, bevor nach ihrer Verfügbarkeit gefragt
 * war (Jan, 08.12.2026: „nur die gefragte Woche“). Jetzt plant das Fenster
 * die laufende Woche, sonntags dazu die nächste, in der ersten Planwoche
 * auch die danach.
 */
class PlanWindowAskedWeeksTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function setup_plan(string $coveredThrough): TrainingPlan
    {
        $user = User::factory()->onboarded()->create();
        $event = Event::create([
            'user_id' => $user->id, 'name' => 'Halbmarathon', 'event_date' => '2027-04-11',
            'race_distance' => 'half_marathon', 'priority' => 'A', 'target_time_hours' => 1, 'target_time_minutes' => 29,
        ]);
        $plan = TrainingPlan::create(['user_id' => $user->id, 'event_id' => $event->id, 'sessions' => [], 'is_active' => true]);

        // Plan seit dem 30.11., also nicht mehr in der ersten Woche.
        for ($d = Carbon::parse('2026-11-30'); $d->lte($coveredThrough); $d->addDay()) {
            TrainingSession::create([
                'user_id' => $user->id, 'training_plan_id' => $plan->id, 'event_id' => $event->id,
                'planned_date' => $d->toDateString(), 'type' => 'easy_run', 'title' => 'Locker',
                'description' => '', 'intensity' => 'low', 'status' => 'planned',
            ]);
        }
        $plan->forceFill(['updated_at' => now()->subDays(2)])->saveQuietly();

        return $plan;
    }

    public function test_the_window_covers_only_the_asked_weeks(): void
    {
        $user  = User::factory()->onboarded()->create();
        $event = Event::create([
            'user_id' => $user->id, 'name' => 'Halbmarathon', 'event_date' => '2027-04-11',
            'race_distance' => 'half_marathon', 'priority' => 'A', 'target_time_hours' => 1, 'target_time_minutes' => 29,
        ]);
        // Plan seit dem 30.11. (Montag)
        TrainingSession::create([
            'user_id' => $user->id, 'event_id' => $event->id, 'planned_date' => '2026-11-30',
            'type' => 'easy_run', 'title' => 'Locker', 'description' => '', 'intensity' => 'low', 'status' => 'completed',
        ]);

        // So 06.12. → bis So 13.12. (nächste Woche gefragt), Mo–Sa → nur bis So 13.12.
        foreach ([
            '2026-12-06' => '2026-12-13', '2026-12-07' => '2026-12-13', '2026-12-08' => '2026-12-13',
            '2026-12-10' => '2026-12-13', '2026-12-12' => '2026-12-13', '2026-12-13' => '2026-12-20',
        ] as $today => $end) {
            Carbon::setTestNow($today . ' 05:00:00');
            $this->assertSame($end, $event->planWindowEnd()->toDateString(), "heute {$today}");
        }
    }

    public function test_a_new_plan_covers_its_first_week_and_the_next(): void
    {
        Carbon::setTestNow('2026-12-10 12:00:00'); // Donnerstag, noch keine Einheit
        $user  = User::factory()->onboarded()->create();
        $event = Event::create([
            'user_id' => $user->id, 'name' => 'Halbmarathon', 'event_date' => '2027-04-11',
            'race_distance' => 'half_marathon', 'priority' => 'A', 'target_time_hours' => 1, 'target_time_minutes' => 29,
        ]);

        $this->assertSame('2026-12-20', $event->planWindowEnd()->toDateString());

        // Einen Tag später steht der erste Plan, die erste Woche läuft noch.
        TrainingSession::create([
            'user_id' => $user->id, 'event_id' => $event->id, 'planned_date' => '2026-12-10',
            'type' => 'easy_run', 'title' => 'Locker', 'description' => '', 'intensity' => 'low', 'status' => 'planned',
        ]);
        Carbon::setTestNow('2026-12-13 05:00:00'); // Sonntag der ersten Woche
        $this->assertSame('2026-12-20', $event->planWindowEnd()->toDateString());
        Carbon::setTestNow('2026-12-14 05:00:00'); // Montag der zweiten Woche
        $this->assertSame('2026-12-20', $event->planWindowEnd()->toDateString());
        Carbon::setTestNow('2026-12-20 05:00:00');
        $this->assertSame('2026-12-27', $event->planWindowEnd()->toDateString());
    }

    public function test_a_later_start_covers_its_first_week_and_the_next(): void
    {
        Carbon::setTestNow('2026-12-08 12:00:00');
        $event = Event::create([
            'user_id' => User::factory()->onboarded()->create()->id, 'name' => 'HM', 'event_date' => '2027-04-11',
            'race_distance' => 'half_marathon', 'priority' => 'A', 'target_time_hours' => 1, 'target_time_minutes' => 29,
            'plan_start_date' => '2026-12-17',
        ]);

        $this->assertSame('2026-12-27', $event->planWindowEnd()->toDateString());
    }

    public function test_tuesday_after_the_sunday_write_needs_no_rebuild(): void
    {
        Queue::fake();
        Carbon::setTestNow('2026-12-08 05:00:00'); // Dienstag
        // Am Sonntag 06.12. um 19:00 bis zum 13.12. geschrieben.
        $this->setup_plan('2026-12-13');

        $this->artisan('plan:auto-update')->assertSuccessful();

        Queue::assertNotPushed(RegeneratePlanJob::class);
    }

    public function test_sunday_morning_leaves_the_new_week_to_the_evening(): void
    {
        Queue::fake();
        Carbon::setTestNow('2026-12-13 05:00:00'); // Sonntag, Ende jetzt 20.12.
        $this->setup_plan('2026-12-13');

        $this->artisan('plan:auto-update')->assertSuccessful();

        Queue::assertNotPushed(RegeneratePlanJob::class);
    }

    public function test_a_real_gap_on_sunday_still_counts(): void
    {
        Queue::fake();
        Carbon::setTestNow('2026-12-13 05:00:00');
        $plan = $this->setup_plan('2026-12-13');
        TrainingSession::where('training_plan_id', $plan->id)->whereDate('planned_date', '2026-12-13')->delete();

        $this->artisan('plan:auto-update')->assertSuccessful();

        Queue::assertPushed(RegeneratePlanJob::class);
    }
}
