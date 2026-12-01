<?php

namespace Tests\Feature;

use App\Models\StrengthExercise;
use App\Models\TrainingSession;
use App\Models\User;
use App\Services\Strength\StrengthCatalog;
use App\Services\TrainingPlanValidator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Kraft-Katalog (05.11.2026, seit 01.12.2026 aus RepDB): das Modell wählt
 * Übungen aus dem Katalog, statt Namen zu erfinden; Bilder, Ausführung und
 * Muskeln kommen beim Anzeigen dazu.
 */
class StrengthCatalogTest extends TestCase
{
    use RefreshDatabase;

    private function catalog(): StrengthCatalog
    {
        $c = app(StrengthCatalog::class);
        $c->forget();

        return $c;
    }

    public function test_the_catalog_holds_all_repdb_exercises(): void
    {
        $this->assertSame(708 + 6, StrengthExercise::count(), '708 aus RepDB plus sechs alte ohne Gegenstück');
        $this->assertSame(708, StrengthExercise::whereNotNull('repdb_id')->count());
        $active = StrengthExercise::where('active', true)->count();
        $this->assertGreaterThanOrEqual(95, $active);
        $this->assertLessThanOrEqual(110, $active);

        // Die alten Schlüssel bleiben, Bild und Ausführung kommen von RepDB.
        $squat = StrengthExercise::where('key', 'goblet_squat')->first();
        $this->assertSame('goblet-squat', $squat->repdb_id);
        $this->assertSame('Goblet Squat', $squat->name);
        $this->assertNotEmpty($squat->steps);
        $this->assertSame('/images/exercises/goblet-squat-start.webp', $squat->images()['start']);
        $this->assertSame('/images/exercises/goblet-squat-peak.webp', $squat->images()['end']);
        $this->assertSame('HIP_RAISE/KETTLEBELL_SWING', StrengthExercise::where('key', 'kettlebell_swing')->first()->aliasFor('garmin'));

        // Ohne Gegenstück: aus, aber noch da (alte Einheiten bleiben lesbar).
        $this->assertFalse(StrengthExercise::where('key', 'tibialis_raise')->first()->active);
    }

    public function test_every_image_of_an_exercise_is_in_the_repo(): void
    {
        foreach (StrengthExercise::whereNotNull('repdb_id')->get() as $e) {
            foreach (array_filter($e->images()) as $url) {
                $this->assertFileExists(public_path(ltrim($url, '/')), $e->key);
            }
        }
    }

    public function test_available_respects_equipment_and_experience(): void
    {
        $keys = $this->catalog()->available([], 'beginner')->pluck('key');

        $this->assertContains('squat', $keys);
        $this->assertNotContains('kettlebell_swing', $keys, 'ohne Kettlebell keine Swings');
        $this->assertNotContains('pistol_squat', $keys, 'Einsteiger bekommen keine einbeinige Kniebeuge');

        // Studio bringt Hanteln, Kettlebell und Band mit.
        $gym = $this->catalog()->available(['gym'], 'advanced')->pluck('key');
        $this->assertContains('kettlebell_swing', $gym);
        $this->assertContains('lateral_band_walk', $gym);
        $this->assertContains('deadlift', $gym);
    }

    public function test_inactive_exercises_are_not_offered(): void
    {
        StrengthExercise::where('key', 'squat')->update(['active' => false]);

        $this->assertNotContains('squat', $this->catalog()->available()->pluck('key'));
        $this->assertDoesNotMatchRegularExpression('/(^|[ ,:])squat \(/', $this->catalog()->promptList());
        $this->assertMatchesRegularExpression('/(^|[ ,:])wall_sit \(/', $this->catalog()->promptList());
    }

    public function test_normalize_keeps_catalog_picks_and_the_models_numbers(): void
    {
        $result = $this->catalog()->normalize([
            ['key' => 'goblet_squat', 'sets' => 4, 'reps' => '6', 'load' => '24 kg'],
            ['name' => 'Bird Dog', 'sets' => 2, 'reps' => '12 je Seite'],      // über den Namen
            ['name' => 'Turkish Get-up', 'sets' => 3, 'reps' => '3'],          // nicht im Katalog
            ['key' => 'goblet_squat', 'sets' => 1, 'reps' => '1'],             // doppelt
            ['key' => 'plank', 'sets' => 99, 'reps' => ''],                    // Unsinn → Vorgabe
        ], 'strength', '2026-11-10', ['equipment' => ['kettlebell'], 'experience' => 'intermediate']);

        $this->assertFalse($result['defaulted']);
        $this->assertSame(['Turkish Get-up'], $result['dropped']);
        $this->assertSame(['goblet_squat', 'bird_dog', 'plank'], array_column($result['exercises'], 'key'));

        $this->assertSame(4, $result['exercises'][0]['sets']);
        $this->assertSame('6', $result['exercises'][0]['reps']);
        $this->assertSame('24 kg', $result['exercises'][0]['load']);
        $this->assertSame('Unterarmstütz', $result['exercises'][2]['name']);
        $this->assertSame(3, $result['exercises'][2]['sets']);
        $this->assertSame('45 s', $result['exercises'][2]['reps']);
    }

    public function test_exercises_without_the_equipment_are_dropped_in_the_plan(): void
    {
        $result = $this->catalog()->normalize(
            [['key' => 'kettlebell_swing'], ['key' => 'squat']],
            'strength', '2026-11-10', ['equipment' => [], 'experience' => 'beginner'],
        );

        $this->assertSame(['squat'], array_column($result['exercises'], 'key'));
    }

    public function test_nothing_usable_gives_the_default_program(): void
    {
        $context = ['equipment' => [], 'experience' => 'beginner'];
        $a = $this->catalog()->normalize([['name' => 'Erfundene Übung']], 'strength', '2026-11-10', $context);
        $b = $this->catalog()->normalize([], 'strength', '2026-11-10', $context);

        $this->assertTrue($a['defaulted']);
        $this->assertSame($a['exercises'], $b['exercises'], 'gleiches Datum, gleiches Programm');
        $this->assertCount(5, $a['exercises']);

        $groups = StrengthExercise::whereIn('key', array_column($a['exercises'], 'key'))->pluck('group')->sort()->values()->all();
        $this->assertSame(['beine', 'huefte', 'oberkoerper', 'rumpf', 'waden'], $groups);

        $mobility = $this->catalog()->defaultProgram('mobility', '2026-11-10', $context);
        $this->assertSame(['mobilitaet'], StrengthExercise::whereIn('key', array_column($mobility, 'key'))->pluck('group')->unique()->values()->all());
    }

    public function test_present_adds_images_steps_and_muscles(): void
    {
        $shown = $this->catalog()->present([
            ['key' => 'goblet_squat', 'name' => 'Goblet Squat', 'sets' => 3, 'reps' => '10'],
            ['key' => 'plank', 'name' => 'Unterarmstütz', 'sets' => 3, 'reps' => '45 s'],
            ['name' => 'Alte freie Übung', 'sets' => 2, 'reps' => '8'],
        ]);

        $this->assertSame('/images/exercises/goblet-squat-start.webp', $shown[0]['image_url']);
        $this->assertSame('/images/exercises/goblet-squat-peak.webp', $shown[0]['image_end']);
        $this->assertNotEmpty($shown[0]['instructions']);
        $this->assertNotEmpty($shown[0]['steps']);
        $this->assertNotEmpty($shown[0]['tips']);
        $this->assertSame(3, $shown[0]['sets']);
        $this->assertContains('Oberschenkel vorn', $shown[0]['muscles']['primary']);
        $this->assertArrayNotHasKey('credit', $shown[0]);
        $this->assertArrayNotHasKey('easier', $shown[0], 'Alternativen nur mit Athletenkontext');

        // Halteübung: ein Bild, kein Ende.
        $this->assertSame('/images/exercises/plank-main.webp', $shown[1]['image_url']);
        $this->assertNull($shown[1]['image_end']);
        $this->assertTrue($shown[1]['hold']);

        $this->assertSame(['name' => 'Alte freie Übung', 'sets' => 2, 'reps' => '8'], $shown[2]);
    }

    public function test_the_validator_replaces_invented_exercises(): void
    {
        $date = '2026-11-10';
        $skeleton = [
            'days' => [$date => [
                'available' => true, 'finalized' => false, 'max_min' => 60,
                'slots' => [['type' => 'strength', 'hard' => false, 'max_min' => 45]],
            ]],
            'strength' => ['equipment' => [], 'experience' => 'beginner'],
        ];

        $out = app(TrainingPlanValidator::class)->validate([[
            'date' => $date, 'type' => 'strength', 'title' => 'Kraft', 'description' => 'x',
            'distance_km' => 0, 'duration_min' => 40, 'intensity' => 'medium',
            'exercises' => [
                ['name' => 'Turkish Get-up', 'sets' => 3, 'reps' => '3'],
                ['key' => 'wall_sit', 'sets' => 2, 'reps' => '60 s'],
            ],
        ]], $skeleton);

        $strength = collect($out['sessions'])->firstWhere('type', 'strength');
        $this->assertSame(['wall_sit'], array_column($strength['exercises'], 'key'));
        $this->assertSame('60 s', $strength['exercises'][0]['reps']);
        $this->assertTrue(collect($out['report'])->contains(fn ($r) => str_contains($r, 'Turkish Get-up')));
    }

    public function test_a_restored_strength_slot_gets_the_default_program(): void
    {
        $date = '2026-11-10';
        $skeleton = [
            'days' => [$date => [
                'available' => true, 'finalized' => false, 'max_min' => 60,
                'slots' => [['type' => 'strength', 'hard' => false, 'max_min' => 45]],
            ]],
            'strength' => ['equipment' => ['dumbbells'], 'experience' => 'intermediate'],
        ];

        $out = app(TrainingPlanValidator::class)->validate([], $skeleton);

        $strength = collect($out['sessions'])->firstWhere('type', 'strength');
        $this->assertSame('Krafttraining', $strength['title']);
        $this->assertCount(5, $strength['exercises']);
    }

    public function test_the_coach_gets_catalog_exercises_or_the_default_program(): void
    {
        $user = User::factory()->create();
        $session = new TrainingSession([
            'user_id' => $user->id, 'type' => 'strength', 'planned_date' => '2026-11-10',
            'title' => 'Kraft', 'status' => 'planned',
        ]);

        $this->catalog()->applyTo($session, [['key' => 'kettlebell_swing', 'sets' => 5, 'reps' => '20']]);
        $this->assertSame('kettlebell_swing', $session->exercises[0]['key'], 'im Chat ausdrücklich verlangt — gilt auch ohne Kettlebell im Profil');
        $this->assertSame(5, $session->exercises[0]['sets']);

        $session->exercises = null;
        $this->catalog()->applyTo($session);
        $this->assertNotEmpty($session->exercises);

        $session->type = 'easy_run';
        $this->catalog()->applyTo($session);
        $this->assertNull($session->exercises);
    }

    public function test_only_admins_reach_the_catalog(): void
    {
        $this->actingAs(User::factory()->create())->get('/admin/strength-exercises')->assertForbidden();

        $admin = User::factory()->create(['is_admin' => true]);
        $props = $this->actingAs($admin)->get('/admin/strength-exercises')->assertOk()->viewData('page')['props'];
        $this->assertCount(714, $props['exercises']);
        $this->assertSame('/images/exercises/goblet-squat-start.webp', collect($props['exercises'])->firstWhere('key', 'goblet_squat')['images']['start']);
    }

    public function test_admin_can_no_longer_create_exercises_by_hand(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);

        // Ein Stil: alles kommt aus RepDB, keine Übung von Hand.
        $this->actingAs($admin)->post('/admin/strength-exercises', ['name' => 'Kosakenkniebeuge'])->assertStatus(405);
        $this->assertFalse(\Illuminate\Support\Facades\Route::has('admin.strength-exercises.wger'));
        $this->assertFalse(\Illuminate\Support\Facades\Route::has('exercise-images.show'));
    }

    public function test_admin_switches_an_exercise_off_instead_of_deleting(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $e = StrengthExercise::where('key', 'squat')->first();

        $this->actingAs($admin)->patch("/admin/strength-exercises/{$e->id}/toggle")->assertRedirect();
        $this->assertFalse($e->fresh()->active);
        $this->assertSame(714, StrengthExercise::count());
    }

    public function test_admin_sets_the_muscles_of_an_exercise(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $e = StrengthExercise::where('key', 'squat')->first();
        $form = [
            'name' => $e->name, 'group' => $e->group, 'equipment' => $e->equipment, 'level' => $e->level,
            'default_sets' => 3, 'default_reps' => '10',
        ];

        $this->actingAs($admin)->patch("/admin/strength-exercises/{$e->id}", $form + ['muscles' => ['primary' => ['nose']]])
            ->assertSessionHasErrors('muscles.primary.0');

        // Ein Muskel in beiden Listen zählt als Hauptmuskel.
        $this->actingAs($admin)->patch("/admin/strength-exercises/{$e->id}", $form + ['muscles' => [
            'primary' => ['quads', 'glutes'], 'secondary' => ['glutes', 'calves'],
        ]])->assertSessionHasNoErrors();
        $this->assertSame(['primary' => ['quads', 'glutes'], 'secondary' => ['calves']], $e->fresh()->muscles);

        // Ein Formular ohne Muskeln lässt sie stehen.
        $this->actingAs($admin)->patch("/admin/strength-exercises/{$e->id}", $form)->assertSessionHasNoErrors();
        $this->assertSame(['quads', 'glutes'], $e->fresh()->muscles['primary']);
    }
}
