<?php

namespace Tests\Feature;

use App\Models\RunnerProfile;
use App\Models\SessionRecommendation;
use App\Models\TrainingPlan;
use App\Models\TrainingSession;
use App\Models\User;
use App\Models\WellbeingEntry;
use App\Services\Wellbeing\HarderProposal;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Jan, 04.12.2026: „Wenn die Erholung super ist, warum kommt keine stärkere
 * Einheit?“ — als Vorschlag, für alle, nach Krankheit einige Tage nicht.
 */
class HarderProposalTest extends TestCase
{
    use RefreshDatabase;

    private const SAME = '{"reason":"Passt.","type":"easy_run","title":"Locker","description":"Ruhig.","distance_km":5,"duration_min":30,"pace_target":null,"zone":2,"intensity":"low","workout":"locker"}';

    private const HARDER = '{"reason":"Sehr gute Werte.","type":"tempo_run","title":"Schwelle","description":"Zügig.","distance_km":8,"duration_min":45,"pace_target":null,"zone":4,"intensity":"high","workout":"schwelle_dauer"}';

    private const GREAT = ['energy_level' => 9, 'mood' => 9, 'sleep_quality' => 8, 'muscle_soreness' => 1, 'stress_level' => 2];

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

    /** @return array{0: User, 1: int, 2: TrainingPlan} */
    private function athlete(): array
    {
        $user = User::factory()->create(['onboarding_completed_at' => now()]);
        RunnerProfile::create(['user_id' => $user->id, 'threshold_speed' => 4.4]);
        $plan = TrainingPlan::create(['user_id' => $user->id, 'sessions' => [], 'is_active' => true]);

        return [$user, $this->planned($user, $plan, '2026-12-04', 'easy_run'), $plan];
    }

    private function planned(User $user, TrainingPlan $plan, string $date, string $type): int
    {
        return DB::table('training_sessions')->insertGetId([
            'user_id'          => $user->id,
            'training_plan_id' => $plan->id,
            'planned_date'     => $date,
            'type'             => $type,
            'title'            => $type === 'easy_run' ? 'Locker' : 'Tempo',
            'description'      => 'Ruhig.',
            'distance_km'      => 5,
            'duration_min'     => 30,
            'intensity'        => $type === 'easy_run' ? 'low' : 'high',
            'zone'             => 2,
            'status'           => 'planned',
            'sort_order'       => 0,
            'created_at'       => now(),
            'updated_at'       => now(),
        ]);
    }

    public function test_great_values_bring_a_harder_proposal_without_a_model_call(): void
    {
        [$user, $id] = $this->athlete();
        config(['services.openai.api_key' => 'test-key']);
        Http::fake();

        $this->actingAs($user)->postJson('/api/wellbeing', self::GREAT)->assertOk();

        Http::assertNothingSent();
        $rec = SessionRecommendation::where('training_session_id', $id)->firstOrFail();
        $this->assertSame('tempo_run', $rec->after['type']);
        $this->assertSame('Tempolauf', $rec->after['title']);
        $this->assertSame(30, (int) $rec->after['duration_min']);
        $this->assertNotNull($rec->after['workout_variant']);
        $this->assertStringContainsString('Energie 9/10 und Schlaf 8/10', $rec->reason);

        // Annehmen legt den Ablauf aus dem Katalog an, ablehnen lässt den lockeren Lauf.
        $this->assertTrue($rec->accept());
        $s = TrainingSession::find($id);
        $this->assertSame('tempo_run', $s->type);
        $this->assertNotEmpty($s->steps);
        $this->assertSame(30, (int) $s->duration_min);
    }

    public function test_declining_keeps_the_easy_run(): void
    {
        [$user, $id] = $this->athlete();
        Http::fake();
        $this->actingAs($user)->postJson('/api/wellbeing', self::GREAT);

        SessionRecommendation::where('training_session_id', $id)->firstOrFail()->reject();

        $this->assertSame('easy_run', TrainingSession::find($id)->type);
    }

    public function test_a_hard_session_tomorrow_blocks_it(): void
    {
        [$user, $id, $plan] = $this->athlete();
        $this->planned($user, $plan, '2026-12-05', 'interval');
        $this->fakeModel(self::SAME);

        $this->actingAs($user)->postJson('/api/wellbeing', self::GREAT);

        $this->assertSame(0, SessionRecommendation::where('training_session_id', $id)->count());
    }

    public function test_a_hard_session_missed_yesterday_does_not_block_it(): void
    {
        // Gestern stand ein Intervall im Plan, gelaufen wurde es nicht
        // („verpasst“): daneben darf heute etwas Härteres stehen.
        [$user, $id, $plan] = $this->athlete();
        $missed = $this->planned($user, $plan, '2026-12-03', 'interval');
        DB::table('training_sessions')->where('id', $missed)->update(['status' => 'missed']);
        Http::fake();

        $this->actingAs($user)->postJson('/api/wellbeing', self::GREAT)->assertOk();

        $this->assertSame(1, SessionRecommendation::where('training_session_id', $id)->count());
    }

    public function test_the_model_cannot_make_it_harder_on_its_own(): void
    {
        [$user, $id] = $this->athlete();
        $this->fakeModel(self::HARDER);

        $this->actingAs($user)->postJson('/api/wellbeing', ['energy_level' => 6, 'mood' => 7, 'sleep_quality' => 6, 'muscle_soreness' => 2, 'stress_level' => 5]);

        $this->assertSame(0, SessionRecommendation::where('training_session_id', $id)->count());
    }

    public function test_after_an_illness_pause_nothing_harder_for_as_long_as_it_lasted(): void
    {
        // Jans Fall: Antibiotikum 30.11.–03.12. = 4 Tage → bis Montag 07.12. gesperrt.
        [$user, $id] = $this->athlete();
        $user->runnerProfile->update(['illness_pause_from' => '2026-11-30', 'illness_pause_until' => '2026-12-03']);
        $this->fakeModel(self::SAME);

        $this->actingAs($user)->postJson('/api/wellbeing', self::GREAT);

        $this->assertSame(0, SessionRecommendation::where('training_session_id', $id)->count());
        $guard = app(HarderProposal::class);
        $this->assertSame('2026-12-07', $guard->blockedUntil($user->fresh(), CarbonImmutable::parse('2026-12-04'))?->toDateString());
        $this->assertNull($guard->blockedUntil($user->fresh(), CarbonImmutable::parse('2026-12-08')));
    }

    public function test_block_is_at_least_three_and_at_most_seven_days(): void
    {
        [$user] = $this->athlete();
        $guard = app(HarderProposal::class);

        $user->runnerProfile->update(['illness_pause_from' => '2026-12-01', 'illness_pause_until' => '2026-12-01']);
        $this->assertSame('2026-12-04', $guard->blockedUntil($user->fresh(), CarbonImmutable::parse('2026-12-04'))?->toDateString());

        $user->runnerProfile->update(['illness_pause_from' => '2026-11-14', 'illness_pause_until' => '2026-11-30']);
        $this->assertSame('2026-12-07', $guard->blockedUntil($user->fresh(), CarbonImmutable::parse('2026-12-04'))?->toDateString());
    }

    public function test_sick_days_in_the_daily_check_count_too(): void
    {
        [$user] = $this->athlete();
        foreach (['2026-11-29', '2026-11-30'] as $d) {
            WellbeingEntry::create(['user_id' => $user->id, 'date' => $d, 'is_sick' => true] + self::GREAT);
        }
        // Ein einzelner Kranktag davor gehört nicht zur Strecke.
        WellbeingEntry::create(['user_id' => $user->id, 'date' => '2026-11-26', 'is_sick' => true] + self::GREAT);

        $guard = app(HarderProposal::class);
        $this->assertSame('2026-12-03', $guard->blockedUntil($user, CarbonImmutable::parse('2026-12-02'))?->toDateString());
        $this->assertNull($guard->blockedUntil($user, CarbonImmutable::parse('2026-12-04')));
    }

    public function test_pauses_remember_illness_but_not_holidays(): void
    {
        [$user] = $this->athlete();
        $profile = $user->runnerProfile;

        $profile->startPause('2026-12-10', 'Urlaub');
        $this->assertNull($profile->fresh()->illness_pause_from);

        $profile->startPause('2026-12-10', 'Antibiotikum');
        $this->assertSame('2026-12-04', $profile->fresh()->illness_pause_from->toDateString());
        $this->assertSame('2026-12-10', $profile->fresh()->illness_pause_until->toDateString());

        // Früher beendet: die Krankheitspause endete gestern, die Sperre bleibt.
        Carbon::setTestNow('2026-12-07 08:00:00');
        $profile->fresh()->endPause();
        $p = $profile->fresh();
        $this->assertFalse($p->isPausedOn());
        $this->assertSame('2026-12-06', $p->training_paused_until->toDateString(), 'Die Pausentage bleiben für die Woche sichtbar');
        $this->assertSame('2026-12-06', $p->illness_pause_until->toDateString());
    }

    public function test_a_note_about_pain_blocks_it(): void
    {
        [$user, $id] = $this->athlete();
        $this->fakeModel(self::SAME);

        $this->actingAs($user)->postJson('/api/wellbeing', self::GREAT + ['notes' => 'Leichte Halsschmerzen']);

        $this->assertSame(0, SessionRecommendation::where('training_session_id', $id)->count());
    }
}
