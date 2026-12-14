<?php

namespace Tests\Feature;

use App\Models\CrewMessage;
use App\Models\Event;
use App\Models\RunnerProfile;
use App\Models\SessionShare;
use App\Models\TrainingPlan;
use App\Models\TrainingSession;
use App\Models\User;
use App\Services\Admin\AdminPushService;
use App\Services\Friends\CrewChat;
use App\Services\Friends\Crews;
use App\Services\Friends\Friends;
use App\Services\Friends\SessionShares;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Mockery;
use Tests\TestCase;

/**
 * Einheiten teilen (Jan, 14.12.2026, „baue alles“): an Freunde und Crews,
 * übernehmen in den eigenen Tempi, öffentlicher Link ohne Tempi.
 *
 * Heute ist Mittwoch, 16.12.2026.
 */
class SessionSharesTest extends TestCase
{
    use RefreshDatabase;

    private const TODAY = '2026-12-16';

    private array $sent = [];

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(self::TODAY . ' 09:00:00');
        Queue::fake();
        $this->withoutVite();

        $messages = Mockery::mock(AdminPushService::class);
        $messages->shouldReceive('notify')->andReturnUsing(function (User $u, string $title, string $body, string $url) {
            $this->sent[] = ['to' => $u->id, 'title' => $title, 'body' => $body, 'url' => $url];

            return 'push';
        });
        $messages->shouldReceive('toAdmins')->andReturnNull()->byDefault();
        $this->app->instance(AdminPushService::class, $messages);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function athlete(string $name, float $threshold = 4.5): User
    {
        $user = User::factory()->onboarded()->create(['name' => $name, 'friends_enabled' => true]);
        RunnerProfile::create(['user_id' => $user->id, 'threshold_speed' => $threshold]);
        $event = Event::create([
            'user_id' => $user->id, 'name' => 'HM Hannover', 'event_date' => '2027-04-11',
            'race_distance' => 'half_marathon', 'priority' => 'A', 'plan_start_date' => '2026-11-02',
        ]);
        TrainingPlan::create(['user_id' => $user->id, 'event_id' => $event->id, 'sessions' => [], 'is_active' => true]);

        return $user;
    }

    private function sess(User $user, string $date, array $attributes = []): TrainingSession
    {
        $plan = TrainingPlan::where('user_id', $user->id)->where('is_active', true)->first();

        return TrainingSession::create($attributes + [
            'user_id' => $user->id, 'training_plan_id' => $plan->id, 'event_id' => $plan->event_id,
            'planned_date' => $date, 'type' => 'tempo_run', 'title' => 'Kontrolliert an die Schwelle', 'status' => 'planned',
            'distance_km' => 11.2, 'duration_min' => 55, 'pace_target' => '4:10', 'intensity' => 'high', 'zone' => 4,
            'workout_variant' => 'schwelle_block',
            'steps' => [
                ['type' => 'warmup', 'duration_min' => 15, 'zone' => 2, 'pace_target' => '5:10-6:00', 'pace_key' => 'easy'],
                ['type' => 'work', 'duration_min' => 25, 'zone' => 4, 'pace_target' => '4:10', 'pace_key' => 'threshold', 'label' => 'Schwelle'],
                ['type' => 'work', 'duration_min' => 5, 'zone' => 4, 'pace_target' => '3:55', 'label' => 'Wunsch'],
                ['type' => 'cooldown', 'duration_min' => 10, 'zone' => 2, 'pace_target' => '5:10-6:00', 'pace_key' => 'easy'],
            ],
        ]);
    }

    /** @return array{0:\App\Models\Crew,1:User,2:User,3:User} */
    private function trio(): array
    {
        $jan  = $this->athlete('Jan Anders', 4.2);
        $lena = $this->athlete('Lena Muster', 5.2);
        $tim  = $this->athlete('Tim Beispiel');
        $f    = app(Friends::class);
        $f->connect($jan, $lena);
        $f->connect($jan, $tim);
        $crews = app(Crews::class);
        $crew  = $crews->create($jan, 'Morgenläufer', [$lena->id, $tim->id], 80);
        $crews->accept($crew, $lena);
        $crews->accept($crew, $tim);

        return [$crew, $jan, $lena, $tim];
    }

    public function test_sharing_to_a_crew_posts_a_card_and_paces_stay_hidden(): void
    {
        [$crew, $jan, $lena] = $this->trio();
        $s = $this->sess($jan, '2026-12-20');

        $this->actingAs($jan)->postJson(route('shares.send', $s), ['crews' => [$crew->id], 'note' => 'Wer kommt mit?'])
            ->assertOk()->assertJson(['sent' => 1]);

        $msg = CrewMessage::whereNotNull('session_share_id')->first();
        $this->assertSame('Wer kommt mit?', $msg->body);

        $page = app(CrewChat::class)->page($crew, $lena, read: false);
        $card = collect($page['messages'])->firstWhere('share')['share'];
        $this->assertSame('Kontrolliert an die Schwelle', $card['session']['title']);
        $this->assertNull($card['session']['pace_target']);
        foreach ($card['session']['steps'] as $step) {
            $this->assertArrayNotHasKey('pace_target', $step);
        }

        // Der Absender sieht seine Tempi.
        $own = collect(app(CrewChat::class)->page($crew, $jan, read: false)['messages'])->firstWhere('share')['share'];
        $this->assertSame('4:10', $own['session']['pace_target']);
    }

    public function test_only_friends_and_own_crews_can_be_reached(): void
    {
        [$crew, $jan] = $this->trio();
        $ole = $this->athlete('Ole Fremd');
        $s = $this->sess($jan, '2026-12-20');

        $this->actingAs($jan)->postJson(route('shares.send', $s), ['friends' => [$ole->id]])->assertStatus(422);
        $this->actingAs($ole)->postJson(route('shares.send', $s), ['friends' => [$jan->id]])->assertStatus(403);

        $jan->update(['friends_enabled' => false]);
        // Freunde nicht freigeschaltet: wie jede Freunde-Route 404.
        $this->actingAs($jan->fresh())->postJson(route('shares.send', $s), ['crews' => [$crew->id]])->assertNotFound();
    }

    public function test_a_friend_gets_a_message_and_can_open_the_page(): void
    {
        [, $jan, $lena] = $this->trio();
        $ole = $this->athlete('Ole Fremd');
        $s = $this->sess($jan, '2026-12-20');

        $this->actingAs($jan)->postJson(route('shares.send', $s), ['friends' => [$lena->id], 'note' => 'Sonntag?'])->assertOk();
        $this->assertSame('Jan teilt eine Einheit', collect($this->sent)->last()['title']);
        $this->assertSame($lena->id, collect($this->sent)->last()['to']);
        $token = SessionShare::first()->token;

        $this->actingAs($lena)->get('/e/' . $token)->assertOk();
        $this->actingAs($ole)->get('/e/' . $token)->assertNotFound();
        auth()->logout();
        $this->get('/e/' . $token)->assertNotFound();
    }

    public function test_taking_rebuilds_the_paces_for_the_receiver_and_replaces_an_easy_run(): void
    {
        [$crew, $jan, $lena] = $this->trio();
        $s = $this->sess($jan, '2026-12-20');
        $easy = $this->sess($lena, '2026-12-19', ['type' => 'easy_run', 'title' => 'Lockerer Lauf', 'workout_variant' => 'locker', 'steps' => [], 'intensity' => 'low']);

        $this->actingAs($jan)->postJson(route('shares.send', $s), ['crews' => [$crew->id]])->assertOk();
        $token = SessionShare::first()->token;

        $day = $this->actingAs($lena)->getJson("/e/{$token}/tag?date=2026-12-19")->assertOk()->json();
        $this->assertSame($easy->id, $day['instead']);

        $this->actingAs($lena)->postJson("/e/{$token}/uebernehmen", ['date' => '2026-12-19', 'instead' => $easy->id])->assertOk();

        $taken = $easy->fresh();
        $this->assertSame('tempo_run', $taken->type);
        $this->assertNotNull($taken->pinned_at);
        $work = collect($taken->steps)->where('type', 'work')->values();
        $this->assertNotSame('4:10', $work[0]['pace_target']);
        $this->assertArrayNotHasKey('pace_target', $work[1]);   // Wunsch-Tempo ohne Schlüssel fällt weg
        $this->assertSame(1, CrewMessage::where('event', 'took')->count());
        $this->assertSame('Lena hat deine Einheit übernommen', collect($this->sent)->last()['title']);
        // Jans Einheit bleibt.
        $this->assertSame('4:10', $s->fresh()->steps[1]['pace_target']);
    }

    public function test_a_race_is_never_replaced_and_past_days_are_refused(): void
    {
        [$crew, $jan, $lena] = $this->trio();
        $s = $this->sess($jan, '2026-12-20');
        $race = $this->sess($lena, '2026-12-19', ['type' => 'race_prep', 'title' => '10 km']);
        $this->actingAs($jan)->postJson(route('shares.send', $s), ['crews' => [$crew->id]]);
        $token = SessionShare::first()->token;

        $this->actingAs($lena)->postJson("/e/{$token}/uebernehmen", ['date' => '2026-12-19', 'instead' => $race->id])->assertStatus(422);
        $this->actingAs($lena)->postJson("/e/{$token}/uebernehmen", ['date' => '2026-12-15'])->assertStatus(422);

        // Zusätzlich geht.
        $this->actingAs($lena)->postJson("/e/{$token}/uebernehmen", ['date' => '2026-12-19'])->assertOk();
        $this->assertSame(2, TrainingSession::where('user_id', $lena->id)->whereDate('planned_date', '2026-12-19')->count());
    }

    public function test_the_public_link_shows_no_paces_and_counts_as_signup_source(): void
    {
        [, $jan] = $this->trio();
        $s = $this->sess($jan, '2026-12-20');

        $url = $this->actingAs($jan)->postJson(route('shares.link', $s))->assertOk()->json('url');
        $token = basename($url);
        auth()->logout();

        $this->get('/e/' . $token)->assertOk()->assertInertia(fn ($p) => $p
            ->component('Share/Session')
            ->where('share.from.first', 'Jan')
            ->where('share.session.pace_target', null)
            ->where('share.signup', '/login?ref=einheit')
            ->missing('share.session.steps.1.pace_target'));

        $this->actingAs($jan)->postJson(route('shares.link', $s), ['open' => false]);
        auth()->logout();
        $this->get('/e/' . $token)->assertNotFound();
    }

    public function test_a_done_run_on_the_public_link_shows_no_pace(): void
    {
        [, $jan] = $this->trio();
        $start = \Carbon\CarbonImmutable::parse('2026-12-13 08:00');
        $run = \App\Models\Activity::create([
            'user_id' => $jan->id, 'source' => \App\Models\Activity::SOURCE_FILE, 'file_start' => $start->getTimestamp(),
            'name' => 'Lauf', 'type' => 'Run', 'distance' => 10000, 'moving_time' => 2700, 'elapsed_time' => 2700, 'start_date' => $start,
        ]);
        $s = $this->sess($jan, '2026-12-13', ['status' => 'completed', 'activity_id' => $run->id]);

        $token = basename($this->actingAs($jan)->postJson(route('shares.link', $s))->assertOk()->json('url'));
        auth()->logout();

        $this->get('/e/' . $token)->assertOk()->assertInertia(fn ($p) => $p
            ->where('share.kind', 'done')
            ->where('share.session.result.distance_km', 10)
            ->where('share.session.result.pace_sec', null));
    }

    public function test_joining_tells_the_sender(): void
    {
        [$crew, $jan, $lena] = $this->trio();
        $s = $this->sess($jan, '2026-12-20');
        $this->actingAs($jan)->postJson(route('shares.send', $s), ['crews' => [$crew->id], 'meet' => ['time' => '09:30', 'place' => 'Maschsee Nord']]);
        $token = SessionShare::first()->token;

        $this->actingAs($lena)->postJson("/e/{$token}/mitlaufen")->assertOk();
        $this->assertSame('Lena kommt mit', collect($this->sent)->last()['title']);
        $card = collect(app(CrewChat::class)->page($crew, $jan, read: false)['messages'])->firstWhere('share')['share'];
        $this->assertSame(['Lena'], $card['coming']);
        $this->assertSame(['time' => '09:30', 'place' => 'Maschsee Nord'], $card['meet']);
    }

    public function test_without_offer_there_is_no_joining(): void
    {
        [$crew, $jan, $lena] = $this->trio();
        $s = $this->sess($jan, '2026-12-20');
        $this->actingAs($jan)->postJson(route('shares.send', $s), ['crews' => [$crew->id], 'meet' => null])->assertOk();
        $token = SessionShare::first()->token;

        $this->actingAs($lena)->postJson("/e/{$token}/mitlaufen")->assertStatus(422);
        $this->assertNull(SessionShare::first()->meet());
    }

    public function test_the_suggested_day_avoids_hard_neighbours(): void
    {
        [, $jan, $lena] = $this->trio();
        // Do lockerer Lauf neben Fr Intervall, Sa lockerer Lauf frei.
        $this->sess($lena, '2026-12-17', ['type' => 'easy_run', 'title' => 'Locker Do', 'steps' => []]);
        $this->sess($lena, '2026-12-18', ['type' => 'interval', 'title' => 'Intervalle']);
        $this->sess($lena, '2026-12-20', ['type' => 'easy_run', 'title' => 'Locker So', 'steps' => []]);
        $snap = app(SessionShares::class)->snapshot($this->sess($jan, '2026-12-20'));

        $suggest = app(SessionShares::class)->suggest($lena, $snap);
        $this->assertSame('2026-12-20', $suggest['date']);
    }
}
