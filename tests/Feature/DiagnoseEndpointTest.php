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

    public function test_friends_show_what_the_badge_counts_but_no_text(): void
    {
        config(['services.diagnose.token' => self::TOKEN]);
        $jan  = User::factory()->onboarded()->create(['name' => 'Jan Anders', 'friends_enabled' => true]);
        $lena = User::factory()->onboarded()->create(['name' => 'Lena Muster', 'friends_enabled' => true]);
        app(\App\Services\Friends\Friends::class)->connect($jan, $lena);
        $session = \App\Models\TrainingSession::create([
            'user_id' => $jan->id, 'planned_date' => now()->subDay()->toDateString(), 'type' => 'easy_run',
            'title' => 'Locker', 'status' => 'completed', 'duration_min' => 40, 'intensity' => 'low',
        ]);
        \App\Models\SessionComment::create(['training_session_id' => $session->id, 'user_id' => $lena->id, 'body' => 'GEHEIMER KOMMENTAR']);
        \App\Models\Cheer::create(['from_user_id' => $lena->id, 'to_user_id' => $jan->id, 'for_date' => now()->addDay()->toDateString(), 'message' => 'GEHEIMES ANFEUERN']);

        $one = $this->getJson("/diagnose/users/{$jan->id}", ['Authorization' => 'Bearer ' . self::TOKEN])->assertOk();
        $this->assertTrue($one->json('friends.enabled'));
        $this->assertSame(1, $one->json('friends.count'));
        $this->assertSame(2, $one->json('friends.badge'));
        $this->assertEqualsCanonicalizing(['cheer', 'comment'], array_column($one->json('friends.news'), 'kind'));
        $this->assertSame(1, $one->json('friends.last_7_days.comments_received'));
        $this->assertStringNotContainsString('GEHEIM', json_encode($one->json('friends')));
        $this->assertStringNotContainsString('Lena', json_encode($one->json('friends')));
    }

    public function test_the_place_search_probe_shows_what_the_search_finds(): void
    {
        config(['services.diagnose.token' => self::TOKEN]);
        \Illuminate\Support\Facades\Http::fake(['nominatim.openstreetmap.org/*' => \Illuminate\Support\Facades\Http::response([
            ['name' => 'Maschsee', 'lat' => '52.3528136', 'lon' => '9.7443727', 'address' => ['city' => 'Hannover']],
        ])]);

        $this->getJson('/diagnose/place-search?q=Maschsee', ['Authorization' => 'Bearer ' . self::TOKEN])
            ->assertOk()
            ->assertJsonPath('places.0.name', 'Maschsee')
            ->assertJsonPath('places.0.detail', 'Hannover');

        $this->getJson('/diagnose/place-search')->assertNotFound();
    }

    public function test_the_coros_probe_only_calls_allowed_reading_tools(): void
    {
        config(['services.diagnose.token' => self::TOKEN, 'services.coros.enabled' => true, 'services.coros.base_url' => 'https://mcpeu.coros.com']);
        $user = User::factory()->onboarded()->create();
        \App\Models\CorosConnection::create([
            'user_id' => $user->id, 'client_id' => 'c', 'access_token' => 'tok',
            'refresh_token' => 'ref', 'access_token_expires_at' => now()->addDays(20),
        ]);
        $called = [];
        \Illuminate\Support\Facades\Http::fake(['mcpeu.coros.com/mcp' => function ($request) use (&$called) {
            $called[] = [$request['params']['name'], $request['params']['arguments']];

            return \Illuminate\Support\Facades\Http::response(['jsonrpc' => '2.0', 'id' => 1, 'result' => ['content' => [['type' => 'text', 'text' => 'Resting HR: 50 bpm']]]]);
        }]);
        $h = ['Authorization' => 'Bearer ' . self::TOKEN];

        $this->getJson("/diagnose/coros/{$user->id}?tool=queryDailyHealthData&metrics=heartRate&days=99", $h)
            ->assertOk()
            ->assertJsonPath('text', 'Resting HR: 50 bpm')
            ->assertJsonPath('args.days', 7)
            ->assertJsonPath('args.metrics', 'heartRate');

        $this->getJson("/diagnose/coros/{$user->id}?tool=queryMenstruationCycles", $h)->assertStatus(422);
        $this->getJson("/diagnose/coros/{$user->id}?tool=queryActivityFitFileDownloadUrls", $h)->assertStatus(422);
        $this->assertCount(1, $called);
    }

    public function test_the_mailbox_shows_only_open_messages_without_email_or_surname(): void
    {
        config(['services.diagnose.token' => self::TOKEN]);
        $user = User::factory()->onboarded()->create(['name' => 'Erika Muster', 'email' => 'erika@example.com']);

        $open = \App\Models\SupportTicket::create(['user_id' => $user->id, 'subject' => 'Uhr von erika@example.com', 'description' => 'Mein Lauf fehlt', 'type' => 'bug', 'status' => 'open']);
        \App\Models\SupportTicketReply::create(['ticket_id' => $open->id, 'user_id' => $user->id, 'message' => 'Noch da?', 'is_admin' => false]);
        \App\Models\SupportTicket::create(['user_id' => $user->id, 'subject' => 'Alt', 'description' => 'Erledigte Frage', 'type' => 'question', 'status' => 'resolved']);
        \App\Models\ContactMessage::create(['name' => 'Beispiel, Hans', 'email' => 'hans@example.com', 'message' => "Gibt es Android?\nGruß, Hans (hans.beispiel@example.org)"]);
        \App\Models\ContactMessage::create(['name' => 'Alte Nachricht', 'email' => 'alt@example.com', 'message' => 'Schon beantwortet', 'handled_at' => now()]);

        $res = $this->getJson('/diagnose/postfach', ['Authorization' => 'Bearer ' . self::TOKEN])->assertOk()
            ->assertJsonCount(1, 'tickets')->assertJsonCount(1, 'contact')
            ->assertJsonPath('tickets.0.text', 'Mein Lauf fehlt')
            ->assertJsonPath('tickets.0.user.first_name', 'Erika')
            ->assertJsonPath('tickets.0.replies.0.text', 'Noch da?')
            ->assertJsonPath('contact.0.first_name', 'Hans')
            ->assertJsonPath('contact.0.text', "Gibt es Android?\nGruß, Hans ([E-Mail])")
            ->assertJsonPath('tickets.0.answered', false);

        $body = $res->getContent();
        foreach (['erika@example.com', 'hans@example.com', 'Muster', 'Beispiel', 'Erledigte Frage', 'Schon beantwortet'] as $hidden) {
            $this->assertStringNotContainsString($hidden, $body);
        }

        $this->getJson('/diagnose/postfach')->assertNotFound();
    }
}
