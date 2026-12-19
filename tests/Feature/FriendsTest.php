<?php

namespace Tests\Feature;

use App\Models\Activity;
use App\Models\Cheer;
use App\Models\Event;
use App\Models\Friendship;
use App\Models\RunnerProfile;
use App\Models\SessionComment;
use App\Models\TrainingPlan;
use App\Models\TrainingSession;
use App\Models\User;
use App\Services\Friends\FriendFeed;
use App\Services\Friends\FriendLeaderboard;
use App\Services\Friends\Friends;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * Freunde, Paket A (Jan, 09.12.2026): verbinden, Timeline, Anfeuern,
 * Kommentare, Plan-Sichtbarkeit, Bestenliste.
 *
 * Jans Regeln: je Konto im Admin freigeschaltet; der Plan ist für Freunde
 * in der Vorgabe unsichtbar; erledigte Einheiten werden geteilt (abschaltbar);
 * Zahlen von Anfang an dabei; Plantreue ist die Hauptliste; höchstens 150
 * Freunde. Tagesform und Uhrwerte sieht nie jemand.
 *
 * Heute ist Mittwoch, 09.12.2026.
 */
class FriendsTest extends TestCase
{
    use RefreshDatabase;

    private const TODAY    = '2026-12-09';
    private const TOMORROW = '2026-12-10';
    private const MONDAY   = '2026-12-07';

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(self::TODAY . ' 09:00:00');
        Queue::fake();
        $this->withoutVite();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** @return array{0: User, 1: TrainingPlan} */
    private function athlete(string $name, bool $friends = true): array
    {
        $user  = User::factory()->onboarded()->create(['name' => $name, 'friends_enabled' => $friends]);
        $event = Event::create([
            'user_id' => $user->id, 'name' => 'HM Hannover', 'event_date' => '2027-04-11',
            'race_distance' => 'half_marathon', 'priority' => 'A', 'plan_start_date' => '2026-11-30',
        ]);
        $plan = TrainingPlan::create(['user_id' => $user->id, 'event_id' => $event->id, 'sessions' => [], 'is_active' => true]);
        RunnerProfile::create(['user_id' => $user->id, 'threshold_speed' => 4.5]);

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

    private function done(TrainingPlan $plan, string $date, array $attributes = []): TrainingSession
    {
        $activity = Activity::create([
            'user_id' => $plan->user_id, 'strava_id' => random_int(1, PHP_INT_MAX), 'source' => 'strava',
            'name' => 'Lauf', 'type' => 'Run', 'distance' => 8200, 'moving_time' => 2700, 'elapsed_time' => 2750,
            'start_date' => $date . ' 07:10:00',
        ]);

        return $this->planned($plan, $date, $attributes + ['status' => 'completed', 'activity_id' => $activity->id, 'rating' => 5]);
    }

    /** @return array{0: User, 1: TrainingPlan, 2: User, 3: TrainingPlan} */
    private function pair(): array
    {
        [$jan, $janPlan]   = $this->athlete('Jan Anders');
        [$lena, $lenaPlan] = $this->athlete('Lena Muster');
        $this->assertSame(Friends::CONNECTED, app(Friends::class)->connect($jan, $lena));

        return [$jan, $janPlan, $lena, $lenaPlan];
    }

    // ── Freischaltung ─────────────────────────────────────────────────

    public function test_friends_exist_only_for_enabled_accounts(): void
    {
        [$off] = $this->athlete('Ohne Freunde', friends: false);
        [$on]  = $this->athlete('Mit Freunden');

        $this->actingAs($off)->get('/freunde')->assertNotFound();
        $this->actingAs($off)->get('/dashboard')->assertInertia(fn (AssertableInertia $p) => $p->where('friends', null)->where('auth.friends', false));

        $this->actingAs($on)->get('/freunde')->assertOk();
        $this->actingAs($on)->get('/dashboard')->assertInertia(fn (AssertableInertia $p) => $p->where('friends.count', 0)->where('auth.friends', true));
    }

    /** Seit 19.12.2026 für alle offen: ein neues Konto hat Freunde, ohne dass ein Admin etwas tut. */
    public function test_a_new_account_has_friends_without_an_admin(): void
    {
        $user = User::factory()->onboarded()->create();

        $this->assertTrue($user->fresh()->hasFriends());
        $this->actingAs($user)->get('/freunde')->assertOk();
        $this->actingAs($user)->get('/dashboard')->assertInertia(fn (AssertableInertia $p) => $p->where('auth.friends', true));
    }

    public function test_an_admin_enables_friends_for_one_account(): void
    {
        $admin = User::factory()->onboarded()->create(['is_admin' => true]);
        [$user] = $this->athlete('Tester', friends: false);

        $this->actingAs($admin)->patch("/admin/users/{$user->id}/toggle-friends")->assertRedirect();
        $this->assertTrue($user->fresh()->hasFriends());

        $this->actingAs($admin)->patch("/admin/users/{$user->id}/toggle-friends");
        $this->assertFalse($user->fresh()->hasFriends());
    }

    // ── Verbinden ─────────────────────────────────────────────────────

    public function test_the_link_connects_both_ways_and_starts_with_nothing_visible(): void
    {
        [$jan]  = $this->athlete('Jan Anders');
        [$lena] = $this->athlete('Lena Muster');
        $code   = app(Friends::class)->code($jan);

        $this->actingAs($lena)->get("/freunde/hinzufuegen/{$code}")
            ->assertInertia(fn (AssertableInertia $p) => $p->component('Friends/Join')->where('state', 'ready')->where('owner.first', 'Jan'));

        $this->actingAs($lena)->post("/freunde/hinzufuegen/{$code}")->assertRedirect("/freunde/{$jan->id}");

        $this->assertTrue(app(Friends::class)->areFriends($jan, $lena));
        $this->assertTrue(app(Friends::class)->areFriends($lena, $jan));
        $this->assertSame(['none', 'none'], Friendship::pluck('plan_level')->all());
    }

    /** Freundescode (Jan, 09.12.2026): acht Zeichen zum Abtippen, derselbe Code wie im Link. */
    public function test_a_typed_code_leads_to_the_confirm_page_however_it_is_written(): void
    {
        [$jan]  = $this->athlete('Jan Anders');
        [$lena] = $this->athlete('Lena Meier');
        $code = app(Friends::class)->code($jan);

        $this->assertTrue(Friends::isCode($code));
        $this->assertSame(9, strlen(Friends::display($code)));

        $typed = strtolower(substr($code, 0, 4)) . ' - ' . substr($code, 4);
        $this->actingAs($lena)->post('/freunde/code', ['code' => $typed])->assertRedirect("/freunde/hinzufuegen/{$code}");

        // Eintippen allein verbindet niemanden.
        $this->assertFalse(app(Friends::class)->areFriends($jan, $lena));

        $this->actingAs($lena)->get('/freunde/hinzufuegen/' . strtolower($code))
            ->assertInertia(fn (AssertableInertia $p) => $p->where('state', 'ready')->where('owner.id', $jan->id));
        $this->actingAs($lena)->post("/freunde/hinzufuegen/{$code}")->assertRedirect("/freunde/{$jan->id}");
        $this->assertTrue(app(Friends::class)->areFriends($jan, $lena));
    }

    public function test_a_wrong_or_own_code_says_so(): void
    {
        [$jan] = $this->athlete('Jan Anders');
        $own = app(Friends::class)->code($jan);

        $this->actingAs($jan)->post('/freunde/code', ['code' => 'ZZZZ-ZZZZ'])->assertSessionHasErrors('code');
        $this->actingAs($jan)->post('/freunde/code', ['code' => $own])->assertSessionHasErrors('code');

        // Ohne Freischaltung gibt es das Feld nicht.
        [$guest] = $this->athlete('Gast Ohne', friends: false);
        $this->actingAs($guest)->post('/freunde/code', ['code' => $own])->assertStatus(404);
    }

    public function test_the_page_shows_the_own_code_and_the_admin_sees_it(): void
    {
        [$jan]   = $this->athlete('Jan Anders');
        $code  = Friends::display(app(Friends::class)->code($jan));
        $admin = User::factory()->onboarded()->create(['is_admin' => true]);

        $this->actingAs($jan)->get('/freunde?tab=freunde')
            ->assertInertia(fn (AssertableInertia $p) => $p->where('code', $code));

        $rows = collect(app(\App\Services\Admin\AdminInsights::class)->connections($jan->fresh()));
        $this->assertStringContainsString($code, $rows->firstWhere('name', 'Freunde')['value']);

        $this->actingAs($admin)->get('/admin/users')
            ->assertInertia(fn (AssertableInertia $p) => $p->where('athletes', fn ($a) => collect($a)->firstWhere('id', $jan->id)['friend_code'] === $code));
    }

    public function test_a_renewed_link_kills_the_old_one(): void
    {
        [$jan]  = $this->athlete('Jan Anders');
        [$lena] = $this->athlete('Lena Muster');
        $old    = app(Friends::class)->code($jan);

        $this->actingAs($jan)->post('/freunde/link')->assertRedirect();

        $this->actingAs($lena)->get("/freunde/hinzufuegen/{$old}")->assertInertia(fn (AssertableInertia $p) => $p->where('state', 'invalid'));
        $this->actingAs($lena)->post("/freunde/hinzufuegen/{$old}")->assertNotFound();
    }

    public function test_an_account_without_friends_cannot_connect(): void
    {
        [$jan]   = $this->athlete('Jan Anders');
        [$guest] = $this->athlete('Noch Nicht', friends: false);
        $code    = app(Friends::class)->code($jan);

        $this->actingAs($guest)->get("/freunde/hinzufuegen/{$code}")->assertInertia(fn (AssertableInertia $p) => $p->where('state', 'disabled'));
        $this->actingAs($guest)->post("/freunde/hinzufuegen/{$code}")->assertNotFound();
        $this->assertSame(0, Friendship::count());
    }

    public function test_blocking_disconnects_and_prevents_reconnecting(): void
    {
        [$jan, , $lena] = $this->pair();

        $this->actingAs($jan)->post("/freunde/{$lena->id}/blockieren")->assertRedirect();

        $this->assertFalse(app(Friends::class)->areFriends($jan, $lena));
        $this->assertSame(Friends::BLOCKED, app(Friends::class)->connect($lena, $jan));
        $this->actingAs($lena)->get("/freunde/{$jan->id}")->assertNotFound();
    }

    public function test_the_limit_is_150_friends(): void
    {
        [$jan]  = $this->athlete('Jan Anders');
        [$lena] = $this->athlete('Lena Muster');
        $others = User::factory()->count(Friends::MAX)->create(['friends_enabled' => true]);
        Friendship::insert($others->map(fn (User $u) => ['user_id' => $jan->id, 'friend_id' => $u->id, 'plan_level' => 'none'])->all());

        $this->assertSame(Friends::FULL, app(Friends::class)->connect($lena, $jan));
    }

    // ── Timeline ──────────────────────────────────────────────────────

    public function test_a_completed_session_shows_up_for_friends_with_numbers(): void
    {
        [$jan, , $lena, $lenaPlan] = $this->pair();
        $session = $this->done($lenaPlan, self::TODAY, ['title' => 'Langer Lauf am Kanal', 'type' => 'long_run']);

        $feed = app(FriendFeed::class)->timeline($jan);

        $this->assertCount(1, $feed);
        $this->assertSame($session->id, $feed[0]['id']);
        $this->assertSame('Lena', $feed[0]['user']['first']);
        $this->assertFalse($feed[0]['mine']);
        $this->assertSame(8200.0, $feed[0]['numbers']['distance_m']);
        $this->assertSame(2700, $feed[0]['numbers']['seconds']);
        $this->assertSame(329, $feed[0]['numbers']['pace_s']);
        $this->assertSame(5, $feed[0]['feeling']);
        // Was nur dem Athleten gehört, steht nicht auf der Karte.
        $this->assertArrayNotHasKey('feeling_notes', $feed[0]);
        $this->assertArrayNotHasKey('pace_target', $feed[0]);
        $this->assertNull($feed[0]['href']);
    }

    public function test_numbers_can_be_hidden(): void
    {
        [$jan, , $lena, $lenaPlan] = $this->pair();
        $this->done($lenaPlan, self::TODAY);
        app(Friends::class)->settings($lena)->update(['show_numbers' => false]);

        $this->assertNull(app(FriendFeed::class)->timeline($jan)[0]['numbers']);
        // Die eigenen Zahlen sieht man immer.
        $this->assertNotNull(app(FriendFeed::class)->timeline($lena)[0]['numbers']);
    }

    public function test_sharing_can_be_switched_off_altogether_or_for_one_session(): void
    {
        [$jan, , $lena, $lenaPlan] = $this->pair();
        $a = $this->done($lenaPlan, self::TODAY);
        $b = $this->done($lenaPlan, self::MONDAY);

        // Eine Einheit abwählen.
        $this->actingAs($lena)->patchJson("/freunde/einheit/{$a->id}", ['shared' => false])->assertOk()->assertJsonPath('card.shared', false);
        $this->assertSame([$b->id], array_column(app(FriendFeed::class)->timeline($jan), 'id'));
        // Lena sieht sie weiter und kann sie wieder teilen.
        $this->assertSame([$a->id, $b->id], array_column(app(FriendFeed::class)->timeline($lena), 'id'));
        $this->actingAs($jan)->getJson("/freunde/einheit/{$a->id}")->assertNotFound();

        // Alles abschalten: die einzeln geteilte bleibt.
        $this->actingAs($lena)->patch('/freunde/einstellungen', ['share_sessions' => false]);
        $this->actingAs($lena)->patchJson("/freunde/einheit/{$a->id}", ['shared' => true]);
        $this->assertSame([$a->id], array_column(app(FriendFeed::class)->timeline($jan), 'id'));
    }

    public function test_rest_days_everyday_walks_and_strangers_stay_out(): void
    {
        [$jan, , $lena, $lenaPlan] = $this->pair();
        [, $strangerPlan] = $this->athlete('Fremde Person');

        $this->planned($lenaPlan, self::TODAY, ['type' => 'rest', 'status' => 'completed']);
        $walk = Activity::create(['user_id' => $lena->id, 'strava_id' => 77, 'source' => 'strava', 'name' => 'Gehen', 'type' => 'Walk', 'distance' => 1500, 'moving_time' => 1200, 'elapsed_time' => 1200, 'start_date' => self::TODAY . ' 12:00:00']);
        $this->planned($lenaPlan, self::TODAY, ['type' => 'cross_training', 'sport_type' => 'Walk', 'status' => 'completed', 'activity_id' => $walk->id, 'was_unplanned' => true]);
        $foreign = $this->done($strangerPlan, self::TODAY);

        $this->assertSame([], app(FriendFeed::class)->timeline($jan));
        $this->actingAs($jan)->getJson("/freunde/einheit/{$foreign->id}")->assertNotFound();
        $this->actingAs($jan)->postJson("/freunde/einheit/{$foreign->id}/reaktion", ['kind' => 'fire'])->assertNotFound();
        $this->actingAs($jan)->postJson("/freunde/einheit/{$foreign->id}/kommentare", ['body' => 'Hallo'])->assertNotFound();
    }

    public function test_the_own_sentence_is_shared_but_the_private_note_is_not(): void
    {
        [$jan, , $lena, $lenaPlan] = $this->pair();
        $session = $this->done($lenaPlan, self::TODAY, ['feeling_notes' => 'Knie zwickt']);

        $this->actingAs($lena)->patchJson("/freunde/einheit/{$session->id}", ['note' => 'Mit Gegenwind am Kanal.'])->assertOk();

        $card = app(FriendFeed::class)->timeline($jan)[0];
        $this->assertSame('Mit Gegenwind am Kanal.', $card['note']);
        $this->assertStringNotContainsString('Knie', json_encode($card));
        // Niemand schreibt an einer fremden Einheit.
        $this->actingAs($jan)->patchJson("/freunde/einheit/{$session->id}", ['note' => 'x'])->assertNotFound();
    }

    // ── Reaktionen und Kommentare ─────────────────────────────────────

    public function test_one_reaction_per_friend_and_tapping_again_removes_it(): void
    {
        [$jan, , , $lenaPlan] = $this->pair();
        $session = $this->done($lenaPlan, self::TODAY);

        $this->actingAs($jan)->postJson("/freunde/einheit/{$session->id}/reaktion", ['kind' => 'fire'])
            ->assertOk()->assertJsonPath('card.reactions.total', 1)->assertJsonPath('card.reactions.mine', 'fire');
        $this->actingAs($jan)->postJson("/freunde/einheit/{$session->id}/reaktion", ['kind' => 'respect'])
            ->assertJsonPath('card.reactions.total', 1)->assertJsonPath('card.reactions.mine', 'respect');
        $this->actingAs($jan)->postJson("/freunde/einheit/{$session->id}/reaktion", ['kind' => 'respect'])
            ->assertJsonPath('card.reactions.total', 0);
        $this->actingAs($jan)->postJson("/freunde/einheit/{$session->id}/reaktion", ['kind' => 'boo'])->assertStatus(422);
    }

    public function test_comments_are_short_deletable_and_reportable(): void
    {
        [$jan, , $lena, $lenaPlan] = $this->pair();
        $admin   = User::factory()->onboarded()->create(['is_admin' => true]);
        $session = $this->done($lenaPlan, self::TODAY);

        $this->actingAs($jan)->postJson("/freunde/einheit/{$session->id}/kommentare", ['body' => str_repeat('a', 281)])->assertStatus(422);
        $this->actingAs($jan)->postJson("/freunde/einheit/{$session->id}/kommentare", ['body' => 'Stark!'])->assertOk()->assertJsonCount(1, 'comments');
        $comment = SessionComment::firstOrFail();

        // Lena meldet: sie sieht ihn nicht mehr, der Admin findet ihn im Postfach.
        $this->actingAs($lena)->postJson("/freunde/kommentare/{$comment->id}/melden")->assertOk()->assertJsonCount(0, 'comments');
        $this->actingAs($admin)->get('/admin/postfach')->assertInertia(fn (AssertableInertia $p) => $p->where('items.0.kind', 'comment')->where('counts.report', 1));
        $this->actingAs($admin)->post("/admin/postfach/kommentare/{$comment->id}/keep")->assertRedirect();
        $this->actingAs($lena)->getJson("/freunde/einheit/{$session->id}")->assertJsonCount(1, 'comments');

        // Wem die Einheit gehört, darf löschen; ein Dritter nicht.
        [$tim] = $this->athlete('Tim Dritter');
        $this->actingAs($tim)->deleteJson("/freunde/kommentare/{$comment->id}")->assertNotFound();
        $this->actingAs($lena)->deleteJson("/freunde/kommentare/{$comment->id}")->assertOk();
        $this->assertSame(0, SessionComment::count());
    }

    // ── Plan-Sichtbarkeit ─────────────────────────────────────────────

    public function test_the_plan_is_hidden_until_the_owner_opens_it(): void
    {
        [$jan, , $lena, $lenaPlan] = $this->pair();
        $this->planned($lenaPlan, self::TOMORROW, ['type' => 'tempo_run', 'title' => 'Schwelle 3 × 10 min']);
        $this->planned($lenaPlan, '2026-12-20', ['type' => 'long_run', 'title' => 'Lang']);
        $feed = app(FriendFeed::class);

        $this->assertSame([], $feed->upcoming($jan));
        $this->actingAs($jan)->get("/freunde/{$lena->id}")->assertInertia(fn (AssertableInertia $p) => $p
            ->where('planned', [])->where('goal', null)->where('week.total', null)->where('shows.theirs', 'none'));

        // Lena zeigt Jan die Woche: morgen ja, der 20. nicht.
        $this->actingAs($lena)->patch("/freunde/{$jan->id}", ['plan_level' => 'week'])->assertRedirect();
        $upcoming = $feed->upcoming($jan);
        $this->assertCount(1, $upcoming);
        $this->assertSame('Schwelle 3 × 10 min', $upcoming[0]['title']);
        $this->assertStringNotContainsString('5:40', json_encode($upcoming), 'Geplante Einheiten gehen nie mit Tempo an Freunde.');
        $this->assertCount(1, $feed->planned($lena, $jan, Carbon::today()->toImmutable(), Carbon::parse('2026-12-31')->toImmutable()));

        // Ganzer Plan: auch der 20.
        app(Friends::class)->setPlanLevel($lena, $jan, 'full');
        $this->assertCount(2, $feed->planned($lena, $jan, Carbon::today()->toImmutable(), Carbon::parse('2026-12-31')->toImmutable()));

        // Die Richtung zählt: Jan zeigt Lena weiter nichts.
        $this->assertSame('none', app(Friends::class)->planLevel($jan, $lena));
    }

    public function test_the_default_applies_to_new_friends_only(): void
    {
        [$jan]  = $this->athlete('Jan Anders');
        [$lena] = $this->athlete('Lena Muster');
        [$tim]  = $this->athlete('Tim Dritter');
        app(Friends::class)->connect($jan, $lena);

        $this->actingAs($jan)->patch('/freunde/einstellungen', ['plan_default' => 'week'])->assertRedirect();
        app(Friends::class)->connect($jan, $tim);

        $this->assertSame('none', app(Friends::class)->planLevel($jan, $lena));
        $this->assertSame('week', app(Friends::class)->planLevel($jan, $tim));
        $this->assertSame('none', app(Friends::class)->planLevel($tim, $jan));
    }

    // ── Anfeuern ──────────────────────────────────────────────────────

    public function test_cheering_needs_a_visible_planned_session(): void
    {
        [$jan, , $lena, $lenaPlan] = $this->pair();
        $this->planned($lenaPlan, self::TOMORROW, ['title' => 'Schwelle']);

        // Lena zeigt ihren Plan nicht: nichts anzufeuern.
        $this->actingAs($jan)->postJson("/freunde/{$lena->id}/anfeuern", ['date' => self::TOMORROW])->assertStatus(422);

        app(Friends::class)->setPlanLevel($lena, $jan, 'week');
        $this->actingAs($jan)->postJson("/freunde/{$lena->id}/anfeuern", ['date' => self::TOMORROW, 'message' => 'Zieh durch!'])->assertOk();
        // Ein zweites Mal ändert nur den Satz.
        $this->actingAs($jan)->postJson("/freunde/{$lena->id}/anfeuern", ['date' => self::TOMORROW, 'message' => 'Du schaffst das.'])->assertOk();
        $this->assertSame(1, Cheer::count());
        $this->assertSame('Du schaffst das.', Cheer::first()->message);
        $this->assertNull(Cheer::first()->delivered_at, 'Für morgen kommt es erst am Morgen an.');

        // Ein Tag ohne Einheit, und gestern: nichts.
        $this->actingAs($jan)->postJson("/freunde/{$lena->id}/anfeuern", ['date' => '2026-12-11'])->assertStatus(422);
        $this->actingAs($jan)->postJson("/freunde/{$lena->id}/anfeuern", ['date' => '2026-12-08'])->assertStatus(422);
    }

    public function test_cheers_arrive_on_the_morning_and_stand_on_today(): void
    {
        [$jan, , $lena, $lenaPlan] = $this->pair();
        [$tim] = $this->athlete('Tim Dritter');
        app(Friends::class)->connect($tim, $lena);
        $this->planned($lenaPlan, self::TOMORROW, ['title' => 'Schwelle']);
        app(Friends::class)->setPlanLevel($lena, $jan, 'week');
        app(Friends::class)->setPlanLevel($lena, $tim, 'week');

        $this->actingAs($jan)->postJson("/freunde/{$lena->id}/anfeuern", ['date' => self::TOMORROW, 'message' => 'Zieh durch!']);
        $this->actingAs($tim)->postJson("/freunde/{$lena->id}/anfeuern", ['date' => self::TOMORROW]);

        // Heute steht bei Lena noch nichts.
        $this->assertNull(app(FriendFeed::class)->cheersToday($lena));

        Carbon::setTestNow(self::TOMORROW . ' 06:30:00');
        $this->artisan('friends:deliver-cheers')->assertSuccessful();

        $this->assertSame(0, Cheer::whereNull('delivered_at')->count());
        $cheers = app(FriendFeed::class)->cheersToday($lena);
        $this->assertSame('Jan und Tim feuern dich an', $cheers['line']);
        $this->assertSame(['text' => 'Zieh durch!', 'from' => 'Jan'], $cheers['quote']);

        $this->actingAs($lena)->get('/dashboard')->assertInertia(fn (AssertableInertia $p) => $p->where('friends.cheers.line', 'Jan und Tim feuern dich an'));
    }

    public function test_a_cheer_survives_a_rebuilt_plan(): void
    {
        [$jan, , $lena, $lenaPlan] = $this->pair();
        $old = $this->planned($lenaPlan, self::TOMORROW, ['title' => 'Schwelle']);
        app(Friends::class)->setPlanLevel($lena, $jan, 'week');
        $this->actingAs($jan)->postJson("/freunde/{$lena->id}/anfeuern", ['date' => self::TOMORROW])->assertOk();

        // Die Neuberechnung legt die Einheit neu an.
        $old->delete();
        $this->planned($lenaPlan, self::TOMORROW, ['title' => 'Schwelle neu']);

        $this->assertSame(1, Cheer::count());
        $this->assertTrue(app(FriendFeed::class)->upcoming($jan)[0]['cheered']);
    }

    // ── Bestenliste ───────────────────────────────────────────────────

    public function test_plan_adherence_ranks_by_the_own_plan_not_by_pace(): void
    {
        [$jan, $janPlan, $lena, $lenaPlan] = $this->pair();

        // Jan: 3 von 4 (eine verpasst). Lena: 3 von 3, viel langsamer unterwegs.
        foreach (['2026-12-01', '2026-12-03', '2026-12-05'] as $d) {
            $this->done($janPlan, $d);
            $this->done($lenaPlan, $d);
        }
        $this->planned($janPlan, self::MONDAY, ['status' => TrainingSession::STATUS_MISSED]);
        // Zählt nicht: Ruhetag, die offene Einheit von heute, ein Zusatzlauf, ein Ausfall in der Pause.
        $this->planned($lenaPlan, '2026-12-02', ['type' => 'rest']);
        $this->planned($lenaPlan, self::TODAY);
        $this->done($lenaPlan, '2026-12-06', ['was_unplanned' => true]);
        $lena->runnerProfile->update(['training_paused_from' => '2026-12-07', 'training_paused_until' => '2026-12-08']);
        $this->planned($lenaPlan, '2026-12-08', ['status' => 'skipped']);

        $board = app(FriendLeaderboard::class)->for($jan);

        $this->assertSame('Dezember', $board['month']);
        $this->assertSame(['Lena', 'Jan'], array_column($board['adherence'], 'first'));
        $this->assertSame([100, 75], array_column($board['adherence'], 'pct'));
        $this->assertSame([1, 2], array_column($board['adherence'], 'rank'));
        $this->assertSame([3, 4], array_column($board['adherence'], 'total'));
        $this->assertTrue($board['adherence'][1]['me']);
    }

    public function test_who_opts_out_is_in_no_list(): void
    {
        [$jan, $janPlan, $lena, $lenaPlan] = $this->pair();
        foreach (['2026-12-01', '2026-12-03', '2026-12-05'] as $d) {
            $this->done($lenaPlan, $d);
        }
        $this->actingAs($lena)->patch('/freunde/einstellungen', ['in_leaderboard' => false]);

        $board = app(FriendLeaderboard::class)->for($jan);
        $this->assertSame(['Jan'], array_column($board['adherence'], 'first'));
        $this->assertSame(['Jan'], array_column($board['movement'], 'first'));
        $this->assertFalse(app(FriendLeaderboard::class)->for($lena)['joined']);
    }

    public function test_too_few_planned_sessions_give_no_rank(): void
    {
        [$jan, $janPlan] = $this->pair();
        $this->done($janPlan, '2026-12-01');

        $row = app(FriendLeaderboard::class)->for($jan)['adherence'][0];
        $this->assertNull($row['pct']);
        $this->assertNull($row['rank']);
    }

    // ── Seiten ────────────────────────────────────────────────────────

    public function test_the_pages_render(): void
    {
        [$jan, $janPlan, $lena, $lenaPlan] = $this->pair();
        $this->done($lenaPlan, self::TODAY);
        $this->done($janPlan, self::MONDAY);

        $this->actingAs($jan)->get('/freunde')->assertInertia(fn (AssertableInertia $p) => $p->component('Friends/Index')->where('tab', 'timeline')->has('feed', 2)->where('count', 1));
        $this->actingAs($jan)->get('/freunde?tab=freunde')->assertInertia(fn (AssertableInertia $p) => $p->has('friends', 1)->where('friends.0.first', 'Lena'));
        $this->actingAs($jan)->get('/freunde?tab=bestenliste')->assertInertia(fn (AssertableInertia $p) => $p->has('board.adherence', 2));
        $this->actingAs($jan)->get("/freunde/{$lena->id}")->assertInertia(fn (AssertableInertia $p) => $p->component('Friends/Show')->has('feed', 1)->has('week.days', 7));
        $this->actingAs($jan)->get('/freunde/einstellungen')->assertInertia(fn (AssertableInertia $p) => $p->component('Friends/Settings')
            ->where('settings.plan_default', 'none')->where('settings.share_sessions', true)->where('settings.show_numbers', true)->where('settings.in_leaderboard', true));
        // Wer nicht befreundet ist, hat keine Seite.
        [$tim] = $this->athlete('Tim Dritter');
        $this->actingAs($jan)->get("/freunde/{$tim->id}")->assertNotFound();
    }

    // ── Die Zahl am Freunde-Knopf (Jan, 19.12.2026) ──────────────────

    public function test_a_friends_run_and_reactions_do_not_count_on_the_badge(): void
    {
        [$jan, $janPlan, $lena, $lenaPlan] = $this->pair();
        $this->done($lenaPlan, self::TODAY);
        $mine = $this->done($janPlan, self::TODAY);
        \App\Models\SessionReaction::create(['training_session_id' => $mine->id, 'user_id' => $lena->id, 'kind' => 'fire']);

        $this->assertSame(0, app(FriendFeed::class)->unseen($jan));
        $this->assertSame([], app(FriendFeed::class)->news($jan));
    }

    public function test_the_badge_is_the_sum_of_the_news_lines(): void
    {
        [$jan, $janPlan, $lena] = $this->pair();
        [$tim] = $this->athlete('Tim Dritter');
        app(Friends::class)->connect($jan, $tim);
        $mine = $this->done($janPlan, self::MONDAY, ['type' => 'tempo_run', 'title' => 'Schwelle']);
        SessionComment::create(['training_session_id' => $mine->id, 'user_id' => $lena->id, 'body' => 'Stark!']);
        SessionComment::create(['training_session_id' => $mine->id, 'user_id' => $tim->id, 'body' => 'Wow']);
        Cheer::create(['from_user_id' => $lena->id, 'to_user_id' => $jan->id, 'for_date' => self::TOMORROW, 'message' => 'Hau rein']);

        $news = app(FriendFeed::class)->news($jan);
        $this->assertSame(3, app(FriendFeed::class)->unseen($jan));
        $this->assertCount(2, $news);
        $comment = collect($news)->firstWhere('kind', 'comment');
        $this->assertSame(2, $comment['count']);
        $this->assertSame('Lena und Tim haben deine Einheit „Tempolauf“ kommentiert', $comment['line']);
        $this->assertSame('Wow', $comment['quote']);
        $this->assertStringContainsString('einheit=' . $mine->id, $comment['href']);
        $cheer = collect($news)->firstWhere('kind', 'cheer');
        $this->assertSame('Lena feuert dich morgen an', $cheer['line']);
        $this->assertSame('Hau rein', $cheer['quote']);
    }

    public function test_the_friends_page_shows_the_news_and_then_clears_them(): void
    {
        [$jan, $janPlan, $lena] = $this->pair();
        $mine = $this->done($janPlan, self::MONDAY);
        SessionComment::create(['training_session_id' => $mine->id, 'user_id' => $lena->id, 'body' => 'Stark!']);

        $this->actingAs($jan)->get('/dashboard')->assertInertia(fn (AssertableInertia $p) => $p->where('friends.unseen', 1));
        Carbon::setTestNow(self::TODAY . ' 10:00:00');
        $this->actingAs($jan)->get('/freunde')->assertInertia(fn (AssertableInertia $p) => $p
            ->has('news', 1)->where('news.0.kind', 'comment')->where('news.0.count', 1));
        $this->assertSame(0, app(FriendFeed::class)->unseen($jan));
        $this->actingAs($jan)->get('/freunde')->assertInertia(fn (AssertableInertia $p) => $p->has('news', 0));
    }

    public function test_nothing_a_friend_receives_carries_health_or_coach_data(): void
    {
        [$jan, , $lena, $lenaPlan] = $this->pair();
        $lena->runnerProfile->update(['training_paused_from' => '2026-12-01', 'training_paused_until' => '2026-12-02', 'training_pause_reason' => 'Antibiotikum']);
        $this->done($lenaPlan, self::TODAY, ['coach_review' => 'Puls zu hoch', 'feeling_notes' => 'Schlecht geschlafen', 'skip_reason' => 'Erkältung']);
        $this->planned($lenaPlan, self::TOMORROW, ['description' => 'Geheim', 'pace_target' => '4:21']);
        app(Friends::class)->setPlanLevel($lena, $jan, 'full');

        $all = '';
        foreach (['/freunde', '/freunde?tab=freunde', '/freunde?tab=bestenliste', "/freunde/{$lena->id}"] as $url) {
            $all .= $this->actingAs($jan)->get($url)->assertOk()->getContent();
        }

        foreach (['Antibiotikum', 'Puls zu hoch', 'Schlecht geschlafen', 'Erkältung', 'Geheim', '4:21'] as $private) {
            $this->assertStringNotContainsString($private, $all);
        }
    }

    /** Die Startseite kündigt Freunde an, ohne Schalter (Jan, 09.12.2026). */
    public function test_the_landing_page_no_longer_carries_a_friends_switch(): void
    {
        $this->get('/')->assertOk()->assertInertia(fn ($page) => $page->missing('friends'));
        $this->assertStringContainsString('id="freunde"', file_get_contents(resource_path('js/Pages/Welcome.vue')));
    }
}
