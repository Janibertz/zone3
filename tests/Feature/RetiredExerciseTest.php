<?php

namespace Tests\Feature;

use App\Models\RunnerProfile;
use App\Models\TrainingSession;
use App\Models\User;
use App\Services\Strength\StrengthCatalog;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Ausgeschaltete Übungen aus dem alten Katalog (Jan, 08.12.2026: „Face Pull
 * mit Band“ ohne Grafik und ohne Tauschen). Sie bekommen Ersatz zum Tauschen,
 * und Face Pull wird in geplanten Einheiten durch Band-Pull-Apart ersetzt.
 */
class RetiredExerciseTest extends TestCase
{
    use RefreshDatabase;

    private const DAY = '2026-12-08';

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(self::DAY.' 18:00:00');
        Queue::fake();
        app(StrengthCatalog::class)->forget();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function plannedStrength(User $user, string $date, array $attrs = []): TrainingSession
    {
        return TrainingSession::create(array_merge([
            'user_id' => $user->id, 'planned_date' => $date, 'type' => 'strength', 'title' => 'Stabilität für Hüfte und Rumpf',
            'duration_min' => 30, 'intensity' => 'medium', 'status' => 'planned',
            'exercises' => [
                ['key' => 'bird_dog', 'name' => 'Bird Dog', 'sets' => 3, 'reps' => '8', 'load' => 'Körpergewicht', 'note' => null],
                ['key' => 'band_face_pull', 'name' => 'Face Pull mit Band', 'sets' => 3, 'reps' => '12', 'load' => 'Widerstandsband', 'note' => 'Kontrolliert aus den Schulterblättern ziehen'],
            ],
        ], $attrs));
    }

    public function test_a_retired_exercise_offers_replacements_with_images(): void
    {
        $user = User::factory()->onboarded()->create();
        RunnerProfile::updateOrCreate(['user_id' => $user->id], ['strength_equipment' => ['band']]);
        $session = $this->plannedStrength($user->fresh(), '2026-12-09');

        $catalog = app(StrengthCatalog::class);
        $face = $catalog->presentFor($session->fresh())[1];

        $this->assertTrue($face['retired']);
        $this->assertArrayNotHasKey('easier', $face);
        $this->assertNotEmpty($face['replacements']);
        $this->assertSame('band_pull_apart', $face['replacements'][0]['key'], 'gleiche Muskeln, gleiche Stufe zuerst');
        foreach ($face['replacements'] as $r) {
            $this->assertNotNull($r['image_url'], $r['key']);
            $this->assertTrue($catalog->all()->firstWhere('key', $r['key'])->active);
        }

        // Aktive Übungen bleiben bei Leichter/Schwerer.
        $bird = $catalog->presentFor($session->fresh())[0];
        $this->assertArrayHasKey('easier', $bird);
        $this->assertArrayNotHasKey('retired', $bird);

        // Und der Tausch klappt.
        $this->actingAs($user)->postJson(route('training-sessions.exercises.swap', $session), ['index' => 1, 'key' => $face['replacements'][0]['key']])
            ->assertOk();
        $this->assertSame('band_pull_apart', $session->fresh()->exercises[1]['key']);
    }

    public function test_every_retired_exercise_has_a_way_out(): void
    {
        $catalog = app(StrengthCatalog::class);
        $retired = $catalog->all()->where('active', false)->whereNull('repdb_id');
        $this->assertNotEmpty($retired);

        foreach ($retired as $e) {
            $shown = $catalog->present([['key' => $e->key, 'sets' => 3, 'reps' => '10']], ['equipment' => []]);
            $this->assertNotEmpty($shown[0]['replacements'], "{$e->key} hat keinen Ersatz");
        }
    }

    public function test_the_migration_replaces_face_pull_only_in_open_sessions_from_today(): void
    {
        $user = User::factory()->onboarded()->create();
        $open = $this->plannedStrength($user, '2026-12-09');
        $today = $this->plannedStrength($user, self::DAY);
        $past = $this->plannedStrength($user, '2026-12-07');
        $done = $this->plannedStrength($user, '2026-12-10', ['status' => 'completed']);

        (require database_path('migrations/2026_12_08_190000_replace_face_pull_in_planned_sessions.php'))->up();

        foreach ([$open, $today] as $s) {
            $ex = $s->fresh()->exercises;
            $this->assertSame(['bird_dog', 'band_pull_apart'], array_column($ex, 'key'));
            $this->assertSame('Band-Pull-Apart', $ex[1]['name']);
            $this->assertSame(3, $ex[1]['sets']);
            $this->assertSame('12', $ex[1]['reps']);
            $this->assertSame('Kontrolliert aus den Schulterblättern ziehen', $ex[1]['note']);
        }
        foreach ([$past, $done] as $s) {
            $this->assertSame('band_face_pull', $s->fresh()->exercises[1]['key']);
        }
    }
}
