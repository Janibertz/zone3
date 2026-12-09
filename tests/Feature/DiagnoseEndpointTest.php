<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DiagnoseEndpointTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = 'diag-0123456789abcdef0123456789abcdef';

    public function test_without_a_configured_token_the_endpoint_does_not_exist(): void
    {
        config(['services.diagnose.token' => null]);
        $this->getJson('/diagnose/system', ['Authorization' => 'Bearer ' . self::TOKEN])->assertNotFound();
    }

    public function test_a_wrong_or_missing_token_gets_a_404(): void
    {
        config(['services.diagnose.token' => self::TOKEN]);
        $this->getJson('/diagnose/system')->assertNotFound();
        $this->getJson('/diagnose/system', ['Authorization' => 'Bearer falsch'])->assertNotFound();
    }

    public function test_a_short_token_is_never_accepted(): void
    {
        config(['services.diagnose.token' => 'kurz']);
        $this->getJson('/diagnose/system', ['Authorization' => 'Bearer kurz'])->assertNotFound();
    }

    public function test_the_reports_answer_and_leak_no_email(): void
    {
        config(['services.diagnose.token' => self::TOKEN]);
        $user = User::factory()->onboarded()->create(['name' => 'Erika Muster', 'email' => 'erika@example.com']);
        $h = ['Authorization' => 'Bearer ' . self::TOKEN];

        $this->getJson('/diagnose/system', $h)->assertOk()->assertJsonStructure(['summary', 'queues', 'live_activities']);
        $this->getJson('/diagnose/logs?q=x', $h)->assertOk();

        $users = $this->getJson('/diagnose/users', $h)->assertOk();
        $users->assertJsonFragment(['first_name' => 'Erika']);
        $this->assertStringNotContainsString('erika@example.com', $users->getContent());
        $this->assertStringNotContainsString('Muster', $users->getContent());

        $one = $this->getJson("/diagnose/users/{$user->id}?day=2026-11-14", $h)->assertOk()
            ->assertJsonStructure(['profile', 'sessions', 'widget_items', 'live_activity' => ['state', 'start_at', 'rows'], 'coach_messages', 'ai_logs']);
        $this->assertStringNotContainsString('erika@example.com', $one->getContent());
    }

    public function test_the_activity_report_shows_laps_pauses_and_the_comparison(): void
    {
        config(['services.diagnose.token' => self::TOKEN]);
        $user     = User::factory()->onboarded()->create(['name' => 'Erika Muster', 'email' => 'erika@example.com']);
        $activity = \App\Models\Activity::create([
            'user_id' => $user->id, 'source' => \App\Models\Activity::SOURCE_COROS, 'coros_label_id' => 4711, 'name' => 'Lauf', 'type' => 'Run',
            'distance' => 5000, 'moving_time' => 1500, 'elapsed_time' => 1800, 'average_speed' => 3.3, 'start_date' => now()->subHour(),
            'laps' => [['index' => 1, 'distance' => 5000, 'moving_time' => 1500, 'elapsed_time' => 1800, 'average_heartrate' => 150]],
            'polyline' => ['polyline' => 'abc'],
        ]);
        \App\Services\Run\ActivityStreamStore::keep($activity, \App\Models\Activity::SOURCE_COROS, ['t' => [0, 2, 4, 400, 402], 'hr' => [120, 121, 122, 130, 131]]);

        $res = $this->getJson("/diagnose/activities/{$activity->id}", ['Authorization' => 'Bearer ' . self::TOKEN])->assertOk()
            ->assertJsonPath('laps.0.elapsed_time', 1800)
            ->assertJsonPath('stream.gaps.0.seconds', 396)
            ->assertJsonPath('user.first_name', 'Erika');
        $this->assertStringNotContainsString('erika@example.com', $res->getContent());
        $this->assertStringNotContainsString('polyline', $res->getContent());
    }

    /** Die Systemseite trägt volle Namen (Plan-Lücken, Live Activities, Webhooks) — der Bericht nicht. */
    public function test_the_system_report_names_athletes_by_first_name_only(): void
    {
        config(['services.diagnose.token' => self::TOKEN]);
        $user  = User::factory()->onboarded()->create(['name' => 'Erika Muster']);
        $event = \App\Models\Event::create([
            'user_id' => $user->id, 'name' => 'HM', 'event_date' => now()->addDays(60),
            'race_distance' => 'half_marathon', 'priority' => 'A',
        ]);
        $plan = \App\Models\TrainingPlan::create(['user_id' => $user->id, 'event_id' => $event->id, 'sessions' => []]);
        $plan->forceFill(['is_active' => true])->save();
        foreach ([1, 4] as $offset) {
            \App\Models\TrainingSession::create([
                'user_id' => $user->id, 'training_plan_id' => $plan->id, 'event_id' => $event->id,
                'planned_date' => now()->addDays($offset)->toDateString(), 'type' => 'easy_run',
                'title' => 'Locker', 'status' => 'planned', 'intensity' => 'easy',
            ]);
        }

        $report = $this->getJson('/diagnose/system', ['Authorization' => 'Bearer ' . self::TOKEN])->assertOk();

        $this->assertNotEmpty($report->json('plan_health.gaps'), 'Vorbedingung: die Lücke steht im Bericht');
        $this->assertStringContainsString('Erika', $report->getContent());
        $this->assertStringNotContainsString('Muster', $report->getContent());
    }

    public function test_coach_learning_shows_counts_but_no_text(): void
    {
        config(['services.diagnose.token' => self::TOKEN]);
        $user = User::factory()->onboarded()->create(['name' => 'Erika Muster']);
        $h    = ['Authorization' => 'Bearer ' . self::TOKEN];

        \App\Models\WeeklyReview::create(['user_id' => $user->id, 'week_start' => '2026-11-30', 'content' => 'GEHEIMER RÜCKBLICK']);
        \App\Models\SettingProposal::create([
            'user_id' => $user->id, 'kind' => \App\Models\SettingProposal::KIND_DROP_WEEKDAY,
            'payload' => ['weekday' => 'mon'], 'question' => 'GEHEIME FRAGE', 'reason' => 'GEHEIMER GRUND',
        ]);
        $entry = \App\Models\MemoryEntry::create(['user_id' => $user->id, 'kind' => 'vorliebe', 'text' => 'GEHEIMER EINTRAG', 'source' => 'coach']);
        \App\Services\Coach\CoachMemory::retire($user, $entry);
        \App\Models\MemoryEntry::create(['user_id' => $user->id, 'kind' => 'vorliebe', 'text' => 'ANDERER', 'source' => 'coach', 'valid_until' => now()->subDays(2)->toDateString()]);

        $one = $this->getJson("/diagnose/users/{$user->id}", $h)->assertOk();
        $this->assertSame('2026-11-30', $one->json('coach_learning.weekly_reviews.0.week_start'));
        $this->assertSame('pending', $one->json('coach_learning.setting_proposals.0.status'));
        $this->assertSame(1, $one->json('coach_learning.memory_cleanup.removed_30d'), 'nur, was das Aufräumen entfernt hat');

        $system = $this->getJson('/diagnose/system', $h)->assertOk();
        $this->assertSame(1, $system->json('coach_learning.reviews_latest_week'));
        $this->assertSame(['pending' => 1], $system->json('coach_learning.proposals_7d'));
        $this->assertSame(['removed' => 1, 'users' => 1], $system->json('coach_learning.cleanup_7d'));

        foreach ([$one, $system] as $r) {
            $this->assertStringNotContainsString('GEHEIM', $r->json('coach_learning') ? json_encode($r->json('coach_learning')) : '');
        }
    }

    public function test_the_place_search_probe_reports_each_way(): void
    {
        config(['services.diagnose.token' => self::TOKEN, 'services.photon.url' => 'https://photon.komoot.io']);
        \Illuminate\Support\Facades\Http::fake(['photon.komoot.io/*' => \Illuminate\Support\Facades\Http::response([
            'features' => [['properties' => ['name' => 'Maschsee']]],
        ]), 'nominatim.openstreetmap.org/*' => \Illuminate\Support\Facades\Http::response([['name' => 'Maschsee']])]);

        $this->getJson('/diagnose/place-search?q=Maschsee', ['Authorization' => 'Bearer ' . self::TOKEN])
            ->assertOk()
            ->assertJsonPath('ways.ipv4.status', 200)
            ->assertJsonPath('ways.ipv4.first', 'Maschsee');

        $this->getJson('/diagnose/place-search')->assertNotFound();
    }
}
