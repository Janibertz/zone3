<?php

namespace Tests\Feature;

use App\Models\RunnerProfile;
use App\Models\User;
use App\Services\Workouts\WorkoutTemplates;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Wizard „Neues Workout“ (Jan, 08.12.2026): Schritt 2 bietet „Leer beginnen“
 * und Vorlagen aus dem Katalog, gerechnet in den Tempi des Athleten.
 */
class WorkoutTemplatesTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_new_workout_page_offers_templates_and_a_blank_start(): void
    {
        $user = User::factory()->onboarded()->create();
        RunnerProfile::create(['user_id' => $user->id, 'threshold_speed' => 4.35]);

        $this->actingAs($user)->get(route('workouts.create'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Workouts/Builder')
                ->has('templates', count(WorkoutTemplates::running()))
                ->has('templates.0.steps')
                ->where('blank.0.type', 'warmup')
                ->where('blank.1.type', 'cooldown'));
    }

    public function test_editing_shows_no_wizard(): void
    {
        $user = User::factory()->onboarded()->create();
        $workout = \App\Models\Workout::create([
            'user_id' => $user->id, 'name' => 'X', 'type' => 'easy_run',
            'blocks'  => WorkoutTemplates::blank(),
        ]);

        $this->actingAs($user)->get(route('workouts.edit', $workout))
            ->assertInertia(fn (Assert $page) => $page->missing('templates'));
    }

    public function test_every_template_survives_validation_and_resolves_with_paces(): void
    {
        $user = User::factory()->onboarded()->create();
        $profile = RunnerProfile::create(['user_id' => $user->id, 'threshold_speed' => 4.35]);

        foreach (WorkoutTemplates::running() as $t) {
            // So, wie der Builder sie speichert: über den echten Endpunkt.
            $this->actingAs($user)->postJson(route('workouts.store'), [
                'name' => $t['name'], 'type' => $t['type'], 'blocks' => $t['blocks'],
            ])->assertOk();
        }

        foreach (app(WorkoutTemplates::class)->forProfile($profile->fresh()) as $t) {
            $this->assertGreaterThan(0, $t['duration_min'], $t['key']);
            foreach ($t['steps'] as $step) {
                if (($step['type'] ?? '') === 'rest') {
                    continue;
                }
                $this->assertNotEmpty($step['pace_key'] ?? null, $t['key'].': Abschnitt ohne Tempo');
            }
        }

        $this->assertSame(count(WorkoutTemplates::running()), \App\Models\Workout::where('user_id', $user->id)->count());
    }
}
