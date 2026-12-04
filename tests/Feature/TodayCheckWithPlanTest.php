<?php

namespace Tests\Feature;

use App\Jobs\RecommendForWellbeingJob;
use App\Models\AiLog;
use App\Models\RunnerProfile;
use App\Models\TrainingPlan;
use App\Models\User;
use App\Models\WellbeingEntry;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Gemeldet von Jan am 04.12.2026: nach der Tagesform „passt deine Einheit
 * an …“, auf Heute blieb „30 min locker“, im KI-Log stand für ihn
 * „6 × 800 m für den Silvesterlauf“.
 *
 * Zwei Aufrufe: die Prüfung der Planeinheit (ohne Änderung, ohne Konto im
 * Log) und der Tagesvorschlag, den Heute bei einer Planeinheit nie zeigt.
 */
class TodayCheckWithPlanTest extends TestCase
{
    use RefreshDatabase;

    private const SAME = '{"reason":"Alles im grünen Bereich.","type":"easy_run","title":"Locker","description":"Ruhig.","distance_km":5,"duration_min":30,"pace_target":null,"zone":2,"intensity":"low","workout":"locker"}';

    private const SHORTER = '{"reason":"Stress 8/10.","type":"easy_run","title":"Locker kurz","description":"Ruhig.","distance_km":3.5,"duration_min":20,"pace_target":null,"zone":2,"intensity":"low","workout":"locker"}';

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

    private function fakeModel(string $content): void
    {
        config(['services.openai.api_key' => 'test-key']);
        Http::fake(['api.openai.com/*' => Http::response([
            'choices' => [['message' => ['content' => $content], 'finish_reason' => 'stop']],
            'usage'   => ['prompt_tokens' => 10, 'completion_tokens' => 2, 'total_tokens' => 12],
        ], 200)]);
    }

    /** @return array{0: User, 1: ?int} */
    private function athlete(bool $withSession = true): array
    {
        $user = User::factory()->create(['onboarding_completed_at' => now()]);
        RunnerProfile::create(['user_id' => $user->id, 'threshold_speed' => 4.4]);
        $plan = TrainingPlan::create(['user_id' => $user->id, 'sessions' => [], 'is_active' => true]);

        $id = $withSession ? DB::table('training_sessions')->insertGetId([
            'user_id'          => $user->id,
            'training_plan_id' => $plan->id,
            'planned_date'     => '2026-12-04',
            'type'             => 'easy_run',
            'title'            => 'Morgens: Locker mit Lauf-ABC',
            'description'      => 'Ruhig.',
            'distance_km'      => 5,
            'duration_min'     => 30,
            'intensity'        => 'low',
            'zone'             => 2,
            'status'           => 'planned',
            'sort_order'       => 0,
            'created_at'       => now(),
            'updated_at'       => now(),
        ]) : null;

        return [$user, $id];
    }

    private function checkin(User $user): array
    {
        // Mittelmäßig: bei sehr guten Werten schlägt der Code ohne Modell
        // etwas Härteres vor ({@see HarderProposalTest}).
        return ['energy_level' => 6, 'mood' => 7, 'sleep_quality' => 6, 'muscle_soreness' => 2, 'stress_level' => 5];
    }

    public function test_no_suggestion_and_no_model_call_when_a_plan_session_is_today(): void
    {
        [$user] = $this->athlete();
        WellbeingEntry::create(['user_id' => $user->id, 'date' => '2026-12-04'] + $this->checkin($user));
        config(['services.openai.api_key' => 'test-key']);
        Http::fake();

        $this->actingAs($user)->getJson('/api/ai/recommendation/today')
            ->assertOk()
            ->assertJsonPath('recommendation', null)
            ->assertJsonPath('wellbeing_exists', true);

        Http::assertNothingSent();
        $this->assertNull($user->runnerProfile->fresh()->today_recommendation);
    }

    public function test_an_active_plan_without_a_session_today_shows_no_suggestion_either(): void
    {
        // Heute zeigt dann die nächste Planeinheit, nie den Vorschlag.
        [$user] = $this->athlete(withSession: false);
        WellbeingEntry::create(['user_id' => $user->id, 'date' => '2026-12-04'] + $this->checkin($user));
        config(['services.openai.api_key' => 'test-key']);
        Http::fake();

        $this->actingAs($user)->getJson('/api/ai/recommendation/today')
            ->assertOk()->assertJsonPath('recommendation', null);

        Http::assertNothingSent();
    }

    public function test_without_a_plan_the_suggestion_still_comes(): void
    {
        $user = User::factory()->create(['onboarding_completed_at' => now()]);
        RunnerProfile::create(['user_id' => $user->id, 'threshold_speed' => 4.4]);
        WellbeingEntry::create(['user_id' => $user->id, 'date' => '2026-12-04'] + $this->checkin($user));
        $this->fakeModel('{"type":"easy_run","title":"Locker","description":"Ruhig.","distance_km":6,"duration_min":35,"pace_target":"5:30","zone":2,"intensity":"low"}');

        $this->actingAs($user)->postJson('/api/ai/recommendation/today')
            ->assertOk()->assertJsonPath('recommendation.type', 'easy_run');
    }

    public function test_the_check_reports_unchanged_and_logs_under_the_athlete(): void
    {
        [$user] = $this->athlete();
        $this->fakeModel(self::SAME);

        $res = $this->actingAs($user)->postJson('/api/wellbeing', $this->checkin($user))
            ->assertOk()->assertJsonPath('plan_adjusted', true);
        $id = $res->json('check_id');
        $this->assertNotNull($id);

        $this->actingAs($user)->getJson("/api/wellbeing/{$id}/check")
            ->assertOk()->assertJsonPath('status', RecommendForWellbeingJob::STATUS_UNCHANGED);

        $this->assertSame(1, AiLog::where('call_type', 'adjust_session')->where('user_id', $user->id)->count());
    }

    public function test_the_check_reports_a_proposal(): void
    {
        [$user] = $this->athlete();
        $this->fakeModel(self::SHORTER);

        $id = $this->actingAs($user)->postJson('/api/wellbeing', $this->checkin($user))->json('check_id');

        $this->actingAs($user)->getJson("/api/wellbeing/{$id}/check")
            ->assertOk()->assertJsonPath('status', RecommendForWellbeingJob::STATUS_CHANGED);
    }

    public function test_nobody_else_reads_the_check(): void
    {
        [$user] = $this->athlete();
        $this->fakeModel(self::SAME);
        $id = $this->actingAs($user)->postJson('/api/wellbeing', $this->checkin($user))->json('check_id');

        $this->actingAs(User::factory()->create(['onboarding_completed_at' => now()]))
            ->getJson("/api/wellbeing/{$id}/check")->assertNotFound();
    }
}
