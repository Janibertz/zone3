<?php

namespace Tests\Feature;

use App\Models\Event;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Bestehende Ziele ohne Rennen bekommen die neuen Namen (05.12.2026) — aber
 * nur, wenn sie noch den automatischen Namen tragen.
 */
class OpenGoalRenameTest extends TestCase
{
    use RefreshDatabase;

    private function goal(User $user, string $focus, string $name, string $type = 'open'): Event
    {
        $event = Event::create(['user_id' => $user->id] + Event::openAttributes($focus, null, true));
        $event->forceFill(['name' => $name, 'goal_type' => $type])->save();

        return $event;
    }

    private function migrate(): void
    {
        (require database_path('migrations/2026_12_05_050000_rename_open_goals_to_new_names.php'))->up();
    }

    public function test_the_automatic_names_become_the_new_ones(): void
    {
        $user     = User::factory()->create();
        $maintain = $this->goal($user, 'maintain', 'Form halten');
        $base     = $this->goal($user, 'base', 'Grundlage aufbauen');

        $this->migrate();

        $this->assertSame('Fit bleiben', $maintain->fresh()->name);
        $this->assertSame('Wieder anfangen', $base->fresh()->name);
    }

    public function test_a_name_the_athlete_chose_stays(): void
    {
        $user = User::factory()->create();
        $own  = $this->goal($user, 'maintain', 'Winter überstehen');

        $this->migrate();

        $this->assertSame('Winter überstehen', $own->fresh()->name);
    }

    /** Der alte Name der einen Ausrichtung an der anderen ist kein automatischer Name. */
    public function test_the_old_name_only_counts_for_its_own_focus(): void
    {
        $user  = User::factory()->create();
        $mixed = $this->goal($user, 'speed', 'Form halten');

        $this->migrate();

        $this->assertSame('Form halten', $mixed->fresh()->name);
    }

    public function test_a_race_with_such_a_name_stays(): void
    {
        $user = User::factory()->create();
        $race = $this->goal($user, 'maintain', 'Form halten', type: 'race');

        $this->migrate();

        $this->assertSame('Form halten', $race->fresh()->name);
    }

    public function test_goals_with_the_new_names_are_untouched(): void
    {
        $user = User::factory()->create();
        $new  = $this->goal($user, 'maintain', 'Fit bleiben');
        $fast = $this->goal($user, 'speed', 'Schneller werden auf 10 km');

        $this->migrate();

        $this->assertSame('Fit bleiben', $new->fresh()->name);
        $this->assertSame('Schneller werden auf 10 km', $fast->fresh()->name);
    }
}
