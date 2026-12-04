<?php

namespace Tests\Feature;

use App\Jobs\RecommendForWellbeingJob;
use App\Models\RunnerProfile;
use App\Models\SessionRecommendation;
use App\Models\TrainingPlan;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Jan, 04.12.2026: „Ich weiß nicht, wo ich es auf Heute auslösen kann.“ —
 * die Tagesform lässt sich ändern, das prüft die Einheit neu, und der Admin
 * kann die Prüfung neu starten.
 */
class WellbeingRecheckTest extends TestCase
{
    use RefreshDatabase;

    private const SHORTER = '{"reason":"Viel Muskelkater.","type":"easy_run","title":"Kurz locker","description":"Ganz ruhig.","distance_km":3,"duration_min":20,"pace_target":null,"zone":1,"intensity":"low","workout":"locker"}';

    private const SAME = '{"reason":"Passt.","type":"easy_run","title":"Locker","description":"Ruhig.","distance_km":5,"duration_min":30,"pace_target":null,"zone":2,"intensity":"low","workout":"locker"}';

    private const TIRED = ['energy_level' => 3, 'mood' => 5, 'sleep_quality' => 4, 'muscle_soreness' => 8, 'stress_level' => 6];

    private const FINE = ['energy_level' => 6, 'mood' => 7, 'sleep_quality' => 6, 'muscle_soreness' => 2, 'stress_level' => 5];

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-04 07:05:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** Die Antworten des Modells der Reihe nach, je Prüfung eine. */
    private function fakeModel(string ...$contents): void
    {
        config(['services.openai.api_key' => 'test-key']);
        $sequence = Http::sequence();
        foreach ($contents as $content) {
            $sequence->push([
                'choices' => [['message' => ['content' => $content], 'finish_reason' => 'stop']],
                'usage'   => ['prompt_tokens' => 10, 'completion_tokens' => 2, 'total_tokens' => 12],
            ]);
        }
        Http::fake(['api.openai.com/*' => $sequence]);
    }

    /** @return array{0: User, 1: int} */
    private function athlete(): array
    {
        $user = User::factory()->create(['onboarding_completed_at' => now()]);
        RunnerProfile::create(['user_id' => $user->id, 'threshold_speed' => 4.4]);
        $plan = TrainingPlan::create(['user_id' => $user->id, 'sessions' => [], 'is_active' => true]);

        $id = DB::table('training_sessions')->insertGetId([
            'user_id'          => $user->id,
            'training_plan_id' => $plan->id,
            'planned_date'     => '2026-12-04',
            'type'             => 'easy_run',
            'title'            => 'Locker',
            'description'      => 'Ruhig.',
            'distance_km'      => 5,
            'duration_min'     => 30,
            'intensity'        => 'low',
            'zone'             => 2,
            'status'           => 'planned',
            'sort_order'       => 0,
            'created_at'       => now(),
            'updated_at'       => now(),
        ]);

        return [$user, $id];
    }

    public function test_changing_the_wellbeing_retires_the_old_proposal_even_if_the_new_check_keeps_the_session(): void
    {
        [$user, $id] = $this->athlete();

        $this->fakeModel(self::SHORTER, self::SAME);
        $this->actingAs($user)->postJson('/api/wellbeing', self::TIRED)->assertOk()->assertJson(['plan_adjusted' => true]);
        $first = SessionRecommendation::where('training_session_id', $id)->firstOrFail();
        $this->assertSame(SessionRecommendation::STATUS_PENDING, $first->status);

        $res = $this->actingAs($user)->postJson('/api/wellbeing', self::FINE)->assertOk();

        $this->assertSame(SessionRecommendation::STATUS_EXPIRED, $first->fresh()->status);
        $this->assertSame(0, SessionRecommendation::where('status', SessionRecommendation::STATUS_PENDING)->count());
        $this->assertSame(RecommendForWellbeingJob::STATUS_UNCHANGED, RecommendForWellbeingJob::status($res->json('check_id')));
        $this->assertSame(1, $user->wellbeingEntries()->count());
    }

    public function test_the_form_starts_empty_without_an_entry_and_with_the_saved_values_after(): void
    {
        [$user] = $this->athlete();

        // Ohne Eintrag kein erfundener mit lauter 5en.
        $this->actingAs($user)->getJson('/api/wellbeing/today')->assertOk()->assertExactJson([]);

        $this->fakeModel(self::SAME);
        $this->actingAs($user)->postJson('/api/wellbeing', self::FINE)->assertOk();
        $this->actingAs($user)->getJson('/api/wellbeing/today')
            ->assertOk()
            ->assertJson(['energy_level' => 6, 'muscle_soreness' => 2]);
    }

    public function test_an_admin_can_restart_the_check(): void
    {
        [$user, $id] = $this->athlete();
        $admin = User::factory()->create(['is_admin' => true, 'onboarding_completed_at' => now()]);

        // Ohne Tagesform gibt es nichts zu prüfen.
        $this->actingAs($admin)->post(route('admin.users.recheck-wellbeing', $user->id))
            ->assertSessionHas('error');

        $this->fakeModel(self::SHORTER);
        $this->actingAs($user)->postJson('/api/wellbeing', self::TIRED)->assertOk();
        $first = SessionRecommendation::where('training_session_id', $id)->firstOrFail();

        Queue::fake();
        $this->actingAs($admin)->post(route('admin.users.recheck-wellbeing', $user->id))
            ->assertSessionHas('success');

        Queue::assertPushed(RecommendForWellbeingJob::class, fn ($job) => $job->userId === $user->id);
        $this->assertSame(SessionRecommendation::STATUS_EXPIRED, $first->fresh()->status);
    }

    public function test_only_admins_may_restart_the_check(): void
    {
        [$user] = $this->athlete();
        $other = User::factory()->create(['onboarding_completed_at' => now()]);

        $this->actingAs($other)->post(route('admin.users.recheck-wellbeing', $user->id))->assertForbidden();
    }
}
