<?php

namespace Tests\Feature;

use App\Models\Activity;
use App\Models\Event;
use App\Models\Meetup;
use App\Models\MeetupParticipant;
use App\Models\RunnerProfile;
use App\Models\TrainingPlan;
use App\Models\TrainingSession;
use App\Models\User;
use App\Services\Admin\AdminPushService;
use App\Services\Friends\FriendFeed;
use App\Services\Friends\Friends;
use App\Services\Friends\Meetups;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia;
use Mockery;
use Tests\TestCase;

/**
 * Freunde, Paket B (Jan, 09.12.2026): zusammen laufen, Treffpunkt, offener
 * Lauf per Link.
 *
 * Heute ist Mittwoch, 09.12.2026, 09:00. Der Lauf ist am Donnerstag um 18:30.
 */
class MeetupsTest extends TestCase
{
    use RefreshDatabase;

    private const TODAY    = '2026-12-09';
    private const THURSDAY = '2026-12-10';
    private const START    = '2026-12-10 18:30:00';

    /** @var list<array{0: int, 1: string, 2: string}> */
    private array $sent = [];

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(self::TODAY . ' 09:00:00');
        Queue::fake();
        $this->withoutVite();

        // Nachrichten gehen nie raus; der Test merkt sich, wer was bekommen hätte.
        $messages = Mockery::mock(AdminPushService::class);
        $messages->shouldReceive('notify')->andReturnUsing(function (User $u, string $title, string $body, string $url) {
            $this->sent[] = [$u->id, $title, $url];

            return 'push';
        });
        $this->app->instance(AdminPushService::class, $messages);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** @return array{0: User, 1: TrainingPlan} */
    private function athlete(string $name, float $threshold = 4.5, bool $friends = true): array
    {
        $user  = User::factory()->onboarded()->create(['name' => $name, 'friends_enabled' => $friends]);
        $event = Event::create([
            'user_id' => $user->id, 'name' => 'HM Hannover', 'event_date' => '2027-04-11',
            'race_distance' => 'half_marathon', 'priority' => 'A', 'plan_start_date' => '2026-11-30',
        ]);
        $plan = TrainingPlan::create(['user_id' => $user->id, 'event_id' => $event->id, 'sessions' => [], 'is_active' => true]);
        RunnerProfile::create(['user_id' => $user->id, 'threshold_speed' => $threshold]);

        return [$user, $plan];
    }

    private function planned(TrainingPlan $plan, string $date, array $attributes = []): TrainingSession
    {
        return TrainingSession::create($attributes + [
            'user_id' => $plan->user_id, 'training_plan_id' => $plan->id, 'event_id' => $plan->event_id,
            'planned_date' => $date, 'type' => 'easy_run', 'title' => 'Locker', 'status' => 'planned',
            'distance_km' => 8, 'duration_min' => 45, 'pace_target' => '5:40', 'intensity' => 'low',
        ]);
    }

    /** Jan (Gastgeber), Tim (langsamer), Lena. Alle drei befreundet mit Jan. */
    private function crew(): array
    {
        [$jan, $janPlan]   = $this->athlete('Jan Anders', 4.4);
        [$tim, $timPlan]   = $this->athlete('Tim Beispiel', 4.9);
        [$lena, $lenaPlan] = $this->athlete('Lena Muster', 4.6);
        app(Friends::class)->connect($jan, $tim);
        app(Friends::class)->connect($jan, $lena);

        return compact('jan', 'janPlan', 'tim', 'timPlan', 'lena', 'lenaPlan');
    }

    private function meetup(User $host, array $friends, array $extra = []): Meetup
    {
        return app(Meetups::class)->create($host, $extra + [
            'title' => 'Lockerer Lauf', 'type' => 'easy_run', 'duration_min' => 50, 'starts_at' => self::START,
            'place_name' => 'Maschsee Nord', 'lat' => 52.35512, 'lng' => 9.74321, 'friends' => array_map(fn (User $u) => $u->id, $friends),
        ]);
    }

    private function toldTo(User $u): array
    {
        return array_values(array_map(fn ($m) => $m[1], array_filter($this->sent, fn ($m) => $m[0] === $u->id)));
    }

    // ── Anlegen und einladen ──────────────────────────────────────────

    public function test_a_meetup_is_created_from_the_hosts_session_and_invites_friends(): void
    {
        $c       = $this->crew();
        $session = $this->planned($c['janPlan'], self::THURSDAY, ['title' => 'Lockerer Lauf', 'duration_min' => 50]);

        $this->actingAs($c['jan'])->post('/freunde/treffen', [
            'session_id' => $session->id, 'starts_at' => self::START, 'place_name' => 'Maschsee Nord',
            'lat' => 52.35512, 'lng' => 9.74321, 'friends' => [$c['tim']->id, $c['lena']->id],
        ])->assertRedirect();

        $meetup = Meetup::firstOrFail();
        $this->assertSame('Lockerer Lauf', $meetup->title);
        $this->assertSame(50, $meetup->duration_min);
        $this->assertSame($session->id, $meetup->training_session_id);
        $this->assertSame(3, $meetup->participants()->count());
        $this->assertSame(['Jan lädt dich ein'], $this->toldTo($c['tim']));
        $this->assertSame(['Jan lädt dich ein'], $this->toldTo($c['lena']));
        $this->assertSame([], $this->toldTo($c['jan']));
    }

    public function test_only_friends_can_be_invited_and_someone_must_be(): void
    {
        $c = $this->crew();
        [$stranger] = $this->athlete('Fremde Person');

        $this->actingAs($c['jan'])->post('/freunde/treffen', [
            'starts_at' => self::START, 'place_name' => 'Maschsee Nord', 'friends' => [],
        ])->assertSessionHasErrors('friends');

        $meetup = $this->meetup($c['jan'], [$c['tim'], $stranger]);
        $this->assertSame(2, $meetup->participants()->count());
        $this->assertFalse(app(Meetups::class)->canSee($meetup, $stranger));
        $this->actingAs($stranger)->get("/freunde/treffen/{$meetup->id}")->assertNotFound();
        // Lena ist Jans Freundin, aber nicht eingeladen.
        $this->actingAs($c['lena'])->get("/freunde/treffen/{$meetup->id}")->assertNotFound();
    }

    public function test_a_meetup_in_the_past_is_refused(): void
    {
        $c = $this->crew();

        $this->actingAs($c['jan'])->post('/freunde/treffen', [
            'starts_at' => '2026-12-09 08:00:00', 'place_name' => 'Maschsee', 'friends' => [$c['tim']->id],
        ])->assertSessionHasErrors('starts_at');
    }

    // ── Antworten ─────────────────────────────────────────────────────

    public function test_yes_instead_rewrites_the_guests_run_with_his_own_paces_and_no_brings_it_back(): void
    {
        $c      = $this->crew();
        $own    = $this->planned($c['timPlan'], self::THURSDAY, ['title' => 'Dauerlauf', 'duration_min' => 40, 'pace_target' => '6:10']);
        $meetup = $this->meetup($c['jan'], [$c['tim']]);

        $this->actingAs($c['tim'])->post("/freunde/treffen/{$meetup->id}/antwort", ['answer' => 'yes', 'how' => 'instead'])->assertRedirect();

        $own->refresh();
        $this->assertSame('Lockerer Lauf', $own->title);
        $this->assertSame(50, (int) $own->duration_min);
        $this->assertNotNull($own->pinned_at);
        $this->assertNotEmpty($own->steps);
        $this->assertSame($c['timPlan']->id, $own->training_plan_id);
        $this->assertSame(1, TrainingSession::where('user_id', $c['tim']->id)->count());
        // Tims Tempo, nicht Jans: Tim ist langsamer.
        $tims = app(Meetups::class)->easyRange($c['tim']);
        $jans = app(Meetups::class)->easyRange($c['jan']);
        $this->assertGreaterThan($jans[0], $tims[0]);
        $this->assertContains('Tim ist dabei', $this->toldTo($c['jan']));

        $this->actingAs($c['tim'])->post("/freunde/treffen/{$meetup->id}/antwort", ['answer' => 'no'])->assertRedirect();

        $own->refresh();
        $this->assertSame('Dauerlauf', $own->title);
        $this->assertSame(40, (int) $own->duration_min);
        $this->assertSame('6:10', $own->pace_target);
        $this->assertNull($own->pinned_at);
        $this->assertNull($meetup->participants()->where('user_id', $c['tim']->id)->first()->joined_session_id);
    }

    public function test_yes_extra_adds_a_run_without_a_plan_and_no_removes_it(): void
    {
        $c      = $this->crew();
        $meetup = $this->meetup($c['jan'], [$c['lena']]);
        $svc    = app(Meetups::class);

        $this->assertNull($svc->fit($meetup, $c['lena'])['instead']);
        $svc->answer($meetup, $c['lena'], 'yes', 'extra');

        $run = TrainingSession::where('user_id', $c['lena']->id)->firstOrFail();
        $this->assertNull($run->training_plan_id);
        $this->assertSame(self::THURSDAY, $run->planned_date->toDateString());
        $this->assertNotNull($run->pinned_at);

        $svc->answer($meetup, $c['lena'], 'maybe');
        $this->assertSame(0, TrainingSession::where('user_id', $c['lena']->id)->count());
    }

    public function test_a_plain_yes_leaves_the_plan_alone_and_a_race_is_never_replaced(): void
    {
        $c      = $this->crew();
        $race   = $this->planned($c['timPlan'], self::THURSDAY, ['type' => 'race_prep', 'title' => 'Nikolauslauf']);
        $meetup = $this->meetup($c['jan'], [$c['tim']]);
        $svc    = app(Meetups::class);

        $this->assertNull($svc->fit($meetup, $c['tim'])['instead']);
        $svc->answer($meetup, $c['tim'], 'yes');
        $this->assertSame('Nikolauslauf', $race->refresh()->title);
        $this->assertSame(1, TrainingSession::where('user_id', $c['tim']->id)->count());

        // „Statt“ ohne ersetzbaren Lauf legt zusätzlich an, das Rennen bleibt.
        $svc->answer($meetup, $c['tim'], 'yes', 'instead');
        $this->assertSame('Nikolauslauf', $race->refresh()->title);
        $this->assertSame(2, TrainingSession::where('user_id', $c['tim']->id)->count());
    }

    public function test_a_finished_run_stays_when_the_guest_declines_afterwards(): void
    {
        $c      = $this->crew();
        $meetup = $this->meetup($c['jan'], [$c['lena']]);
        $svc    = app(Meetups::class);
        $svc->answer($meetup, $c['lena'], 'yes', 'extra');
        TrainingSession::where('user_id', $c['lena']->id)->update(['status' => 'completed']);

        Carbon::setTestNow(self::THURSDAY . ' 19:00:00');
        $svc->answer($meetup, $c['lena'], 'no');

        $this->assertSame(1, TrainingSession::where('user_id', $c['lena']->id)->count());
    }

    public function test_cancelling_tells_everyone_and_gives_the_plans_back(): void
    {
        $c      = $this->crew();
        $own    = $this->planned($c['timPlan'], self::THURSDAY, ['title' => 'Dauerlauf']);
        $meetup = $this->meetup($c['jan'], [$c['tim'], $c['lena']]);
        $svc    = app(Meetups::class);
        $svc->answer($meetup, $c['tim'], 'yes', 'instead');
        $svc->answer($meetup, $c['lena'], 'no');
        $this->sent = [];

        $this->actingAs($c['tim'])->delete("/freunde/treffen/{$meetup->id}")->assertNotFound();
        $this->actingAs($c['jan'])->delete("/freunde/treffen/{$meetup->id}")->assertRedirect();

        $this->assertTrue($meetup->refresh()->isCancelled());
        $this->assertSame('Dauerlauf', $own->refresh()->title);
        $this->assertSame(['Lauf abgesagt'], $this->toldTo($c['tim']));
        $this->assertSame([], $this->toldTo($c['lena']));
        $this->assertNull($svc->answer($meetup, $c['tim'], 'yes'));
    }

    // ── Tempo und Sichtbarkeit ────────────────────────────────────────

    public function test_the_meetup_shows_only_the_common_pace_and_only_once_someone_runs_along(): void
    {
        $c      = $this->crew();
        $meetup = $this->meetup($c['jan'], [$c['tim']]);
        $svc    = app(Meetups::class);

        $this->assertNull($svc->present($meetup->fresh(), $c['tim'])['pace']);

        $svc->answer($meetup, $c['tim'], 'yes');
        $shown = $svc->present($meetup->fresh(), $c['tim']);
        $jans  = $svc->easyRange($c['jan']);
        $tims  = $svc->easyRange($c['tim']);

        // Der Bereich, in dem beide locker bleiben: Tims schnelles Ende bis Jans langsames.
        $this->assertSame(\App\Services\PaceFormat::fromSeconds($tims[0]) . '–' . \App\Services\PaceFormat::fromSeconds($jans[1]), $shown['pace']);
        $this->assertSame(['Jan', 'Tim'], array_column($shown['people'], 'first'));
    }

    public function test_nothing_a_participant_receives_carries_health_plan_or_single_paces(): void
    {
        $c      = $this->crew();
        $this->planned($c['timPlan'], self::THURSDAY, ['title' => 'Geheimer Dauerlauf', 'skip_reason' => 'Knie']);
        $meetup = $this->meetup($c['jan'], [$c['tim'], $c['lena']]);
        app(Meetups::class)->answer($meetup, $c['tim'], 'yes', 'instead');

        $json = json_encode(app(Meetups::class)->present($meetup->fresh(), $c['lena']));

        foreach (['Geheimer', 'Knie', 'threshold', 'vdot', 'email', 'heart', 'readiness', 'wellbeing', 'joined_session', 'before', 'Beispiel', 'Anders', 'open_token'] as $word) {
            $this->assertStringNotContainsStringIgnoringCase($word, $json, $word);
        }
        $this->assertStringNotContainsString($c['tim']->email, $json);
    }

    public function test_the_preview_before_sending_respects_numbers_and_plan_visibility(): void
    {
        $c   = $this->crew();
        $svc = app(Meetups::class);
        $this->planned($c['timPlan'], self::THURSDAY, ['title' => 'Dauerlauf']);
        app(Friends::class)->settings($c['lena'])->update(['show_numbers' => false]);

        $day  = \Carbon\CarbonImmutable::parse(self::THURSDAY);
        $both = $svc->preview($c['jan'], 'easy_run', $day, [$c['tim']->id, $c['lena']->id]);

        // Tim zeigt Zahlen, aber keinen Plan (Vorgabe „Nichts“); Lena zeigt keine Zahlen.
        $this->assertSame(['Tim'], array_column($both['friends'], 'first'));
        $this->assertNotNull($both['common']);
        $this->assertStringNotContainsString('Dauerlauf', (string) $both['line']);

        app(Friends::class)->setPlanLevel($c['tim'], $c['jan'], 'week');
        $this->assertStringContainsString('Dauerlauf', $svc->preview($c['jan'], 'easy_run', $day, [$c['tim']->id])['line']);

        // Für eine harte Einheit gibt es kein gemeinsames lockeres Tempo.
        $this->assertNull($svc->preview($c['jan'], 'interval', $day, [$c['tim']->id])['common']);
    }

    // ── Am Tag ────────────────────────────────────────────────────────

    public function test_the_reminder_comes_once_an_hour_before_to_those_who_come(): void
    {
        $c      = $this->crew();
        $meetup = $this->meetup($c['jan'], [$c['tim'], $c['lena']]);
        $svc    = app(Meetups::class);
        $svc->answer($meetup, $c['tim'], 'maybe');
        $svc->answer($meetup, $c['lena'], 'no');
        $this->sent = [];

        Carbon::setTestNow(self::THURSDAY . ' 17:00:00');
        $this->assertSame(0, $svc->remind());

        Carbon::setTestNow(self::THURSDAY . ' 17:32:00');
        $this->artisan('friends:meetup-reminders')->assertSuccessful();
        $this->assertSame(['Gleich: Lockerer Lauf'], $this->toldTo($c['jan']));
        $this->assertSame(['Gleich: Lockerer Lauf'], $this->toldTo($c['tim']));
        $this->assertSame([], $this->toldTo($c['lena']));

        $this->assertSame(0, $svc->remind());
    }

    public function test_i_am_here_works_only_around_the_start_and_tells_the_others(): void
    {
        $c      = $this->crew();
        $meetup = $this->meetup($c['jan'], [$c['tim']]);
        $svc    = app(Meetups::class);
        $svc->answer($meetup, $c['tim'], 'yes');

        $this->assertFalse($svc->arrive($meetup, $c['tim']));

        Carbon::setTestNow(self::THURSDAY . ' 18:20:00');
        $this->sent = [];
        $this->actingAs($c['tim'])->post("/freunde/treffen/{$meetup->id}/da")->assertRedirect();
        $this->assertSame(['Tim ist da'], $this->toldTo($c['jan']));
        $this->assertFalse($svc->arrive($meetup, $c['tim']));
    }

    public function test_run_together_shows_on_the_card_only_when_both_ran_at_that_time(): void
    {
        $c      = $this->crew();
        $meetup = $this->meetup($c['jan'], [$c['tim'], $c['lena']]);
        $svc    = app(Meetups::class);
        $svc->answer($meetup, $c['tim'], 'yes');
        $svc->answer($meetup, $c['lena'], 'yes');

        Carbon::setTestNow(self::THURSDAY . ' 21:00:00');
        $run = fn (User $u, TrainingPlan $plan, string $at) => $this->planned($plan, self::THURSDAY, [
            'status' => 'completed',
            'activity_id' => Activity::create([
                'user_id' => $u->id, 'strava_id' => random_int(1, PHP_INT_MAX), 'source' => 'garmin', 'name' => 'Lauf', 'type' => 'Run',
                'distance' => 8200, 'moving_time' => 2700, 'elapsed_time' => 2750, 'start_date' => self::THURSDAY . ' ' . $at,
            ])->id,
        ]);
        $jans = $run($c['jan'], $c['janPlan'], '18:34:00');
        $tims = $run($c['tim'], $c['timPlan'], '18:36:00');
        // Lena hatte zugesagt, lief aber am Morgen allein.
        $lenas = $run($c['lena'], $c['lenaPlan'], '07:00:00');

        $this->assertSame('Zusammen mit Tim', $svc->together($jans->fresh(), $c['jan'])['line']);
        $this->assertSame('Zusammen mit dir', $svc->together($tims->fresh(), $c['jan'])['line']);
        $this->assertNull($svc->together($lenas->fresh(), $c['jan']));
        // Lena kennt Tim nicht: sie sieht an Jans Lauf keinen Namen.
        $this->assertSame('Zusammen gelaufen', $svc->together($jans->fresh(), $c['lena'])['line']);

        $card = collect(app(FriendFeed::class)->timeline($c['tim']))->firstWhere('id', $jans->id);
        $this->assertSame('Zusammen mit dir', $card['together']['line']);
    }

    // ── Wo es steht ───────────────────────────────────────────────────

    public function test_today_and_the_friends_page_show_the_meetup_and_an_open_invitation_counts_as_new(): void
    {
        $c      = $this->crew();
        $meetup = $this->meetup($c['jan'], [$c['tim']]);

        $this->actingAs($c['tim'])->get('/dashboard')->assertInertia(fn (AssertableInertia $p) => $p
            ->where('friends.meetups.0.id', $meetup->id)
            ->where('friends.meetups.0.answer', 'invited')
            ->where('friends.meetups.0.when', 'Do, 10. Dez · 18:30')
            ->where('friends.unseen', fn ($n) => $n >= 1));

        $this->actingAs($c['tim'])->get('/freunde')->assertInertia(fn (AssertableInertia $p) => $p->where('meetups.0.id', $meetup->id));

        $this->actingAs($c['tim'])->get("/freunde/treffen/{$meetup->id}")->assertInertia(fn (AssertableInertia $p) => $p
            ->component('Friends/Meetup')
            ->where('meetup.place', 'Maschsee Nord')
            ->where('meetup.point.lat', 52.35512)
            ->where('meetup.mine.answer', 'invited')
            ->where('meetup.is_host', false)
            ->where('meetup.open_url', null));

        app(Meetups::class)->answer($meetup, $c['tim'], 'no');
        $this->actingAs($c['tim'])->get('/dashboard')->assertInertia(fn (AssertableInertia $p) => $p->where('friends.meetups', []));
    }

    public function test_the_sheet_gets_friends_places_and_the_session(): void
    {
        $c       = $this->crew();
        $session = $this->planned($c['janPlan'], self::THURSDAY);
        $this->meetup($c['jan'], [$c['tim']]);

        $this->actingAs($c['jan'])->getJson('/freunde/treffen/optionen?session=' . $session->id)
            ->assertOk()
            ->assertJsonPath('session.id', $session->id)
            ->assertJsonPath('places.0.name', 'Maschsee Nord')
            ->assertJsonCount(2, 'friends');

        $this->actingAs($c['jan'])->getJson('/freunde/treffen/vorschau?type=easy_run&date=' . self::THURSDAY . '&friends[]=' . $c['tim']->id)
            ->assertOk()->assertJsonPath('friends.0.first', 'Tim');
    }

    public function test_ending_a_friendship_drops_the_shared_meetup(): void
    {
        $c      = $this->crew();
        $meetup = $this->meetup($c['jan'], [$c['tim']]);
        app(Meetups::class)->answer($meetup, $c['tim'], 'yes', 'extra');

        $this->actingAs($c['tim'])->delete("/freunde/{$c['jan']->id}")->assertRedirect();

        $this->assertSame(1, $meetup->participants()->count());
        $this->assertSame(0, TrainingSession::where('user_id', $c['tim']->id)->count());
    }

    // ── Offener Lauf ──────────────────────────────────────────────────

    public function test_an_open_run_has_a_public_page_without_names_or_accounts(): void
    {
        $c      = $this->crew();
        $meetup = $this->meetup($c['jan'], [$c['tim']]);

        $this->actingAs($c['tim'])->patch("/freunde/treffen/{$meetup->id}/offen", ['is_open' => true])->assertNotFound();
        $this->actingAs($c['jan'])->patch("/freunde/treffen/{$meetup->id}/offen", ['is_open' => true])->assertRedirect();
        $token = $meetup->refresh()->open_token;
        $this->assertNotNull($token);
        auth()->logout();

        $this->get("/lauf/{$token}")->assertOk()->assertInertia(fn (AssertableInertia $p) => $p
            ->component('Friends/OpenRun')
            ->where('member', false)
            ->where('meetup.host.first', 'Jan')
            ->where('meetup.host.id', null)
            ->where('meetup.counts.yes', 1)
            ->missing('meetup.people')
            ->missing('meetup.open_url'));

        $this->get('/lauf/' . str_repeat('x', 32))->assertNotFound();
        $this->post("/lauf/{$token}/antwort", ['answer' => 'yes'])->assertRedirect('/login');
    }

    public function test_any_account_can_join_an_open_run_even_without_friends_enabled(): void
    {
        $c         = $this->crew();
        [$guest]   = $this->athlete('Gast Laufclub', 4.7, friends: false);
        $meetup    = $this->meetup($c['jan'], [], ['is_open' => true]);
        $token     = $meetup->open_token;

        $this->actingAs($guest)->post("/lauf/{$token}/antwort", ['answer' => 'yes'])->assertRedirect();

        $row = $meetup->participants()->where('user_id', $guest->id)->firstOrFail();
        $this->assertSame('yes', $row->answer);
        $this->assertFalse($row->invited);
        $this->assertContains('Gast ist dabei', $this->toldTo($c['jan']));

        // Der Gastgeber sieht den Vornamen, keinen Weg zum Profil.
        $shown = collect(app(Meetups::class)->present($meetup->fresh(), $c['jan'])['people'])->firstWhere('first', 'Gast');
        $this->assertFalse($shown['friend']);

        // Ohne den Link kommt niemand dazu.
        [$other] = $this->athlete('Andere Person');
        $this->assertNull(app(Meetups::class)->answer($meetup, $other, 'yes'));

        // Schließt der Gastgeber den Link, ist die Seite weg.
        app(Meetups::class)->setOpen($meetup, false);
        $this->get("/lauf/{$token}")->assertNotFound();
    }

    public function test_a_reported_open_run_lands_in_the_admin_inbox_and_can_be_closed(): void
    {
        $c      = $this->crew();
        $admin  = User::factory()->onboarded()->create(['is_admin' => true]);
        $meetup = $this->meetup($c['jan'], [], ['is_open' => true]);

        auth()->logout();
        $this->post("/lauf/{$meetup->open_token}/melden")->assertRedirect();
        $this->assertNotNull($meetup->refresh()->reported_at);
        $this->assertContains('Offener Lauf gemeldet', $this->toldTo($admin));

        $this->actingAs($admin)->get('/admin/postfach')->assertInertia(fn (AssertableInertia $p) => $p
            ->where('items', fn ($items) => collect($items)->contains(fn ($i) => $i['kind'] === 'meetup' && $i['id'] === $meetup->id)));

        $this->actingAs($admin)->post("/admin/postfach/laeufe/{$meetup->id}/close")->assertRedirect();
        $this->assertFalse($meetup->refresh()->is_open);
        $this->assertNull($meetup->open_token);
        $this->assertNull($meetup->reported_at);
    }

    public function test_meetups_need_the_friends_switch(): void
    {
        [$off] = $this->athlete('Ohne Freunde', 4.5, friends: false);

        $this->actingAs($off)->get('/freunde/treffen/optionen')->assertNotFound();
        $this->actingAs($off)->post('/freunde/treffen', ['starts_at' => self::START, 'place_name' => 'X'])->assertNotFound();
    }

    public function test_a_guest_without_an_account_joins_with_a_first_name_and_can_withdraw(): void
    {
        $c      = $this->crew();
        $meetup = $this->meetup($c['jan'], [], ['is_open' => true]);
        $token  = $meetup->open_token;
        auth()->logout();

        // Ohne Namen und mit gefülltem Honigtopf entsteht nichts.
        $this->post("/lauf/{$token}/gast", ['name' => ''])->assertSessionHasErrors('name');
        $this->post("/lauf/{$token}/gast", ['name' => 'Bot', 'website' => 'http://spam.test'])->assertRedirect();
        $this->assertSame(0, $meetup->guests()->count());

        $response = $this->post("/lauf/{$token}/gast", ['name' => ' <b>Mia</b> 123 ']);
        $response->assertRedirect()->assertCookie("zone3_lauf_{$meetup->id}");
        $guest = $meetup->guests()->firstOrFail();
        $this->assertSame('Mia', $guest->name);
        $this->assertContains('Mia ist dabei', $this->toldTo($c['jan']));

        // Ein anderer Browser sieht nur die Zahl.
        $this->get("/lauf/{$token}")->assertInertia(fn (AssertableInertia $p) => $p->where('guest', null)->where('meetup.counts.yes', 2));

        // Derselbe Browser sieht seinen Eintrag und trägt sich nicht doppelt ein.
        $cookie = ["zone3_lauf_{$meetup->id}" => $guest->key];
        $this->withCookies($cookie)->get("/lauf/{$token}")->assertInertia(fn (AssertableInertia $p) => $p
            ->where('guest.name', 'Mia')->where('meetup.counts.yes', 2)->missing('meetup.guests'));
        $this->withCookies($cookie)->post("/lauf/{$token}/gast", ['name' => 'Mia'])->assertRedirect();
        $this->assertSame(1, $meetup->guests()->count());

        // Der Gastgeber sieht den Vornamen.
        $this->assertSame(['Mia'], array_column(app(Meetups::class)->present($meetup->fresh(), $c['jan'])['guests'], 'name'));

        $this->withCookies($cookie)->delete("/lauf/{$token}/gast")->assertRedirect();
        $this->assertSame(0, $meetup->guests()->count());
    }

    public function test_guests_only_join_open_runs_the_host_can_remove_them_and_names_go_after_the_run(): void
    {
        $c      = $this->crew();
        $meetup = $this->meetup($c['jan'], [$c['tim']]);
        $this->assertNull(app(Meetups::class)->addGuest($meetup, 'Mia'));

        $open  = $this->meetup($c['jan'], [$c['tim']], ['is_open' => true]);
        $guest = app(Meetups::class)->addGuest($open, 'Mia');
        $this->assertNotNull($guest);

        // Nur der Gastgeber nimmt jemanden von der Liste.
        $this->actingAs($c['tim'])->delete("/freunde/treffen/{$open->id}/gaeste/{$guest->id}")->assertNotFound();
        $this->assertSame(1, $open->guests()->count());
        $this->actingAs($c['jan'])->delete("/freunde/treffen/{$open->id}/gaeste/{$guest->id}")->assertRedirect();
        $this->assertSame(0, $open->guests()->count());

        // Einen Tag nach dem Lauf sind die Vornamen gelöscht.
        app(Meetups::class)->addGuest($open, 'Ole');
        Carbon::setTestNow($open->starts_at->addDay()->addHour());
        $this->artisan('friends:meetup-reminders')->assertSuccessful();
        $this->assertSame(0, $open->guests()->count());
    }

    public function test_the_joined_run_shows_in_week_widget_calendar_feed_and_today(): void
    {
        $c      = $this->crew();
        $meetup = $this->meetup($c['jan'], [$c['lena']]);
        app(Meetups::class)->answer($meetup, $c['lena'], 'yes', 'extra');
        $day = \Carbon\CarbonImmutable::parse(self::THURSDAY);

        // Woche, Widget und Kalender-Abo lesen dieselbe Einheit.
        $titles = app(\App\Services\Plan\TrainingWeek::class)->sessions($c['lena'], $day, $day)->pluck('title')->all();
        $this->assertSame([$meetup->title], $titles);
        $this->assertSame([$meetup->title], array_column(app(\App\Services\Widget\WidgetPayload::class)->itemsOn($c['lena'], $day), 'title'));
        $this->assertTrue(TrainingSession::currentFor($c['lena'])->whereDate('planned_date', self::THURSDAY)->exists());

        // Am Tag selbst steht sie auf Heute vorn (und damit in der Live Activity).
        Carbon::setTestNow($day->setTime(8, 0));
        $lead = app(\App\Services\Plan\TrainingToday::class)->leadSession($c['lena']);
        $this->assertSame($meetup->title, $lead?->title);
        $this->actingAs($c['lena'])->get('/dashboard')->assertOk();
        $this->actingAs($c['lena'])->get('/calendar')->assertOk();
    }
}
