<?php

namespace Tests\Feature;

use App\Models\Event;
use App\Models\TrainingPlan;
use App\Models\TrainingSession;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Ein Lauf auf einen Tag ziehen, an dem schon ein Lauf steht (Jan, 02.01.2027:
 * „Tauschen oder zusätzlich?“). Die Seite fragt mit `ask`, der Server nennt
 * den anderen Lauf; „swap“ legt ihn auf den frei gewordenen Tag, „extra“ lässt
 * beide stehen (wie vorher).
 */
class RunClashMoveTest extends TestCase
{
    use RefreshDatabase;

    private User $user;
    private TrainingPlan $plan;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-10-28 08:00:00');
        Queue::fake();

        $this->user = User::factory()->onboarded()->create(['preview_enabled' => true]);
        $event = Event::create([
            'user_id' => $this->user->id, 'name' => 'HM', 'event_date' => '2026-12-06',
            'race_distance' => 'half_marathon', 'priority' => 'A',
        ]);
        $this->plan = TrainingPlan::create(['user_id' => $this->user->id, 'event_id' => $event->id, 'sessions' => [], 'is_active' => true]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function entry(array $attrs = []): TrainingSession
    {
        return TrainingSession::create($attrs + [
            'user_id' => $this->user->id, 'training_plan_id' => $this->plan->id, 'event_id' => $this->plan->event_id,
            'planned_date' => '2026-10-29', 'type' => 'interval', 'title' => '5×1000 m', 'description' => '',
            'intensity' => 'high', 'status' => 'planned', 'sort_order' => 0,
        ]);
    }

    private function titlesOn(string $date): array
    {
        return TrainingSession::where('user_id', $this->user->id)->whereDate('planned_date', $date)
            ->orderBy('sort_order')->pluck('title')->all();
    }

    public function test_asking_names_the_run_already_on_that_day_and_moves_nothing(): void
    {
        $run = $this->entry();
        $other = $this->entry(['planned_date' => '2026-10-30', 'type' => 'easy_run', 'title' => 'Locker', 'intensity' => 'low']);

        $this->actingAs($this->user)
            ->patchJson(route('training-sessions.move', $run), ['date' => '2026-10-30', 'ask' => true])
            ->assertStatus(409)
            ->assertJsonPath('clash.id', $other->id)
            ->assertJsonPath('clash.title', 'Locker')
            ->assertJsonPath('clash.swap', true);

        $this->assertSame('2026-10-29', $run->fresh()->planned_date->toDateString());
    }

    public function test_swap_puts_the_other_run_on_the_freed_day(): void
    {
        $run = $this->entry();
        $other = $this->entry(['planned_date' => '2026-10-30', 'type' => 'easy_run', 'title' => 'Locker', 'intensity' => 'low']);

        $this->actingAs($this->user)
            ->patchJson(route('training-sessions.move', $run), ['date' => '2026-10-30', 'mode' => 'swap'])
            ->assertOk();

        $this->assertSame(['5×1000 m'], $this->titlesOn('2026-10-30'));
        $this->assertSame(['Locker'], $this->titlesOn('2026-10-29'), 'Kein Ruhetag neben dem getauschten Lauf.');
        $this->assertNotNull($other->fresh()->pinned_at);
    }

    public function test_extra_keeps_both_runs(): void
    {
        $run = $this->entry();
        $this->entry(['planned_date' => '2026-10-30', 'type' => 'easy_run', 'title' => 'Locker', 'intensity' => 'low']);

        $this->actingAs($this->user)
            ->patchJson(route('training-sessions.move', $run), ['date' => '2026-10-30', 'ask' => true, 'mode' => 'extra'])
            ->assertOk();

        $this->assertSame(['Locker', '5×1000 m'], $this->titlesOn('2026-10-30'));
    }

    public function test_strength_next_to_a_run_is_no_clash(): void
    {
        $run = $this->entry();
        $this->entry(['planned_date' => '2026-10-30', 'type' => 'strength', 'title' => 'Kraft', 'intensity' => 'moderate']);

        $this->actingAs($this->user)
            ->patchJson(route('training-sessions.move', $run), ['date' => '2026-10-30', 'ask' => true])
            ->assertOk();

        $this->assertSame(['Kraft', '5×1000 m'], $this->titlesOn('2026-10-30'));
    }

    public function test_a_race_on_the_day_cannot_be_swapped_away(): void
    {
        $run = $this->entry();
        $this->entry(['planned_date' => '2026-10-30', 'type' => 'race_prep', 'title' => 'Stadtlauf', 'intensity' => 'high']);

        $this->actingAs($this->user)
            ->patchJson(route('training-sessions.move', $run), ['date' => '2026-10-30', 'ask' => true])
            ->assertStatus(409)
            ->assertJsonPath('clash.swap', false);

        $this->actingAs($this->user)
            ->patchJson(route('training-sessions.move', $run), ['date' => '2026-10-30', 'mode' => 'swap'])
            ->assertStatus(422);

        $this->assertSame('2026-10-29', $run->fresh()->planned_date->toDateString());
    }

    public function test_no_run_is_added_next_to_a_race(): void
    {
        $run = $this->entry();
        $this->entry(['planned_date' => '2026-10-30', 'type' => 'race_prep', 'title' => 'Stadtlauf', 'intensity' => 'high']);

        $this->actingAs($this->user)
            ->patchJson(route('training-sessions.move', $run), ['date' => '2026-10-30', 'ask' => true])
            ->assertStatus(409)
            ->assertJsonPath('clash.race', true);

        $this->actingAs($this->user)
            ->patchJson(route('training-sessions.move', $run), ['date' => '2026-10-30', 'mode' => 'extra'])
            ->assertStatus(422);

        $this->assertSame('2026-10-29', $run->fresh()->planned_date->toDateString());
    }

    public function test_a_missed_run_brought_forward_can_only_be_added(): void
    {
        // Nachholen von einem verstrichenen Tag: dorthin lässt sich nichts tauschen.
        $missed = $this->entry(['planned_date' => '2026-10-26', 'status' => 'missed']);
        $this->entry(['planned_date' => '2026-10-30', 'type' => 'easy_run', 'title' => 'Locker', 'intensity' => 'low']);

        $this->actingAs($this->user)
            ->patchJson(route('training-sessions.move', $missed), ['date' => '2026-10-30', 'ask' => true])
            ->assertStatus(409)
            ->assertJsonPath('clash.swap', false);
    }

    public function test_a_completed_run_cannot_be_swapped(): void
    {
        $done = $this->entry(['planned_date' => '2026-10-28', 'status' => 'completed']);
        $this->entry(['planned_date' => '2026-10-30', 'type' => 'easy_run', 'title' => 'Locker', 'intensity' => 'low']);

        $this->actingAs($this->user)
            ->patchJson(route('training-sessions.move', $done), ['date' => '2026-10-30', 'mode' => 'swap'])
            ->assertStatus(422);

        $done->refresh();
        $this->assertSame('completed', $done->status);
        $this->assertSame('2026-10-28', $done->planned_date->toDateString());
    }

    public function test_a_race_cannot_be_swapped_onto_another_day(): void
    {
        $race = $this->entry(['type' => 'race_prep', 'title' => 'Stadtlauf']);
        $this->entry(['planned_date' => '2026-10-30', 'type' => 'easy_run', 'title' => 'Locker', 'intensity' => 'low']);

        $this->actingAs($this->user)
            ->patchJson(route('training-sessions.move', $race), ['date' => '2026-10-30', 'mode' => 'swap'])
            ->assertStatus(422);

        $this->assertSame('2026-10-29', $race->fresh()->planned_date->toDateString());
    }

    public function test_nothing_is_swapped_into_the_past(): void
    {
        $run = $this->entry();
        $this->entry(['planned_date' => '2026-10-27', 'type' => 'easy_run', 'title' => 'Locker', 'intensity' => 'low']);

        $this->actingAs($this->user)
            ->patchJson(route('training-sessions.move', $run), ['date' => '2026-10-27', 'mode' => 'swap'])
            ->assertStatus(422);

        $this->assertSame('2026-10-29', $run->fresh()->planned_date->toDateString());
    }

    public function test_half_of_a_double_threshold_is_not_swapped_next_to_the_other_half(): void
    {
        $pm = $this->entry(['type' => 'tempo_run', 'title' => 'Abends', 'sort_order' => 1]);
        $this->entry(['type' => 'tempo_run', 'title' => 'Morgens', 'sort_order' => 0]);
        $this->entry(['planned_date' => '2026-10-30', 'type' => 'easy_run', 'title' => 'Locker', 'intensity' => 'low']);

        $this->actingAs($this->user)
            ->patchJson(route('training-sessions.move', $pm), ['date' => '2026-10-30', 'ask' => true])
            ->assertStatus(409)
            ->assertJsonPath('clash.swap', false);
    }

    public function test_every_account_gets_the_question_without_preview(): void
    {
        $this->user->update(['preview_enabled' => false]);
        $run = $this->entry();
        $this->entry(['planned_date' => '2026-10-30', 'type' => 'easy_run', 'title' => 'Locker', 'intensity' => 'low']);

        $this->actingAs($this->user)
            ->patchJson(route('training-sessions.move', $run), ['date' => '2026-10-30', 'ask' => true])
            ->assertStatus(409)
            ->assertJsonPath('clash.swap', true);

        $this->actingAs($this->user)
            ->patchJson(route('training-sessions.move', $run), ['date' => '2026-10-30', 'mode' => 'swap'])
            ->assertOk();

        $this->assertSame(['5×1000 m'], $this->titlesOn('2026-10-30'));
    }

    public function test_without_ask_the_move_works_as_before(): void
    {
        $run = $this->entry();
        $this->entry(['planned_date' => '2026-10-30', 'type' => 'easy_run', 'title' => 'Locker', 'intensity' => 'low']);

        $this->actingAs($this->user)
            ->patchJson(route('training-sessions.move', $run), ['date' => '2026-10-30'])
            ->assertOk();

        $this->assertSame(['Locker', '5×1000 m'], $this->titlesOn('2026-10-30'));
    }
}
