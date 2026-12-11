<?php

namespace Tests\Feature;

use App\Models\Crew;
use App\Models\CrewMember;
use App\Models\CrewWeek;
use App\Models\Event;
use App\Models\RunnerProfile;
use App\Models\TrainingPlan;
use App\Models\TrainingSession;
use App\Models\User;
use App\Services\Admin\AdminPushService;
use App\Services\Friends\Crews;
use App\Services\Friends\FriendFeed;
use App\Services\Friends\Friends;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia;
use Mockery;
use Tests\TestCase;

/**
 * Freunde, Paket C (Jan, 11.12.2026): die Crew mit Wochenziel.
 *
 * Jans Regeln: feste Gruppe aus Freunden, 3 bis 12 Leute, mit Namen; das
 * Wochenziel ist die gemeinsame Plantreue; Zone3 schlägt es jede Woche vor,
 * der Gründer kann ändern; beliebig viele Crews; beitreten per Einladung
 * oder Anfrage. Die Crew sieht nur Zahlen der Planeinheiten.
 *
 * Heute ist Mittwoch, 09.12.2026.
 */
class CrewsTest extends TestCase
{
    use RefreshDatabase;

    private const TODAY  = '2026-12-09';
    private const MONDAY = '2026-12-07';

    /** @var list<array{to:int,title:string,body:string,url:string}> */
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
        $this->app->instance(AdminPushService::class, $messages);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function crews(): Crews
    {
        return app(Crews::class);
    }

    private function athlete(string $name, bool $plan = true): User
    {
        $user = User::factory()->onboarded()->create(['name' => $name, 'friends_enabled' => true]);
        RunnerProfile::create(['user_id' => $user->id, 'threshold_speed' => 4.5]);
        if ($plan) {
            $event = Event::create([
                'user_id' => $user->id, 'name' => 'HM Hannover', 'event_date' => '2027-04-11',
                'race_distance' => 'half_marathon', 'priority' => 'A', 'plan_start_date' => '2026-11-02',
            ]);
            TrainingPlan::create(['user_id' => $user->id, 'event_id' => $event->id, 'sessions' => [], 'is_active' => true]);
        }

        return $user;
    }

    private function planned(User $user, string $date, string $status = 'planned', array $attributes = []): TrainingSession
    {
        $plan = TrainingPlan::where('user_id', $user->id)->where('is_active', true)->first();

        return TrainingSession::create($attributes + [
            'user_id' => $user->id, 'training_plan_id' => $plan?->id, 'event_id' => $plan?->event_id,
            'planned_date' => $date, 'type' => 'easy_run', 'title' => 'Locker', 'status' => $status,
            'distance_km' => 8, 'duration_min' => 45, 'pace_target' => '5:40', 'intensity' => 'low',
        ]);
    }

    /** Jan gründet, Lena und Tim sind dabei, alle miteinander befreundet. @return array{0:Crew,1:User,2:User,3:User} */
    private function trio(int $target = 80): array
    {
        $jan  = $this->athlete('Jan Anders');
        $lena = $this->athlete('Lena Muster');
        $tim  = $this->athlete('Tim Beispiel');
        $f    = app(Friends::class);
        $f->connect($jan, $lena);
        $f->connect($jan, $tim);
        $f->connect($lena, $tim);

        $crew = $this->crews()->create($jan, 'Morgenläufer', [$lena->id, $tim->id], $target);
        $this->crews()->accept($crew, $lena);
        $this->crews()->accept($crew, $tim);

        return [$crew, $jan, $lena, $tim];
    }

    // ── Gründen, einladen, anfragen ───────────────────────────────────

    public function test_a_crew_needs_a_name_and_two_friends(): void
    {
        $jan  = $this->athlete('Jan Anders');
        $lena = $this->athlete('Lena Muster');
        $tim  = $this->athlete('Tim Beispiel');
        $ole  = $this->athlete('Ole Fremd');
        app(Friends::class)->connect($jan, $lena);
        app(Friends::class)->connect($jan, $tim);

        // Ein Freund reicht nicht, und wer kein Freund ist, zählt nicht.
        $this->actingAs($jan)->post(route('friends.crews.store'), ['name' => 'Zu klein', 'friends' => [$lena->id], 'target' => 80])->assertSessionHasErrors('friends');
        $this->actingAs($jan)->post(route('friends.crews.store'), ['name' => 'Fremde', 'friends' => [$lena->id, $ole->id], 'target' => 80])->assertSessionHasErrors('friends');
        $this->assertSame(0, Crew::count());

        $this->actingAs($jan)->post(route('friends.crews.store'), ['name' => 'Morgenläufer', 'friends' => [$lena->id, $tim->id], 'target' => 85])
            ->assertRedirect();
        $crew = Crew::firstOrFail();
        $this->assertSame($jan->id, $crew->founder_id);
        $this->assertSame(1, $this->crews()->activeCount($crew));
        $this->assertSame(2, CrewMember::where('crew_id', $crew->id)->where('status', CrewMember::INVITED)->count());
        $this->assertSame(85, $this->crews()->current($crew)->target_pct);
        $this->assertEqualsCanonicalizing([$lena->id, $tim->id], array_column($this->sent, 'to'));
    }

    public function test_an_invitation_is_accepted_or_declined(): void
    {
        $jan  = $this->athlete('Jan Anders');
        $lena = $this->athlete('Lena Muster');
        $tim  = $this->athlete('Tim Beispiel');
        app(Friends::class)->connect($jan, $lena);
        app(Friends::class)->connect($jan, $tim);
        $crew = $this->crews()->create($jan, 'Morgenläufer', [$lena->id, $tim->id], 80);

        $this->actingAs($lena)->get('/freunde?tab=crew')->assertOk()->assertInertia(fn (AssertableInertia $p) => $p
            ->where('crews.invitations.0.name', 'Morgenläufer')->where('crews.invitations.0.by', 'Jan')->has('crews.mine', 0));

        // Vor der Zusage sieht Lena die Crew-Seite nicht.
        $this->actingAs($lena)->get(route('friends.crews.show', $crew))->assertNotFound();
        $this->actingAs($lena)->post(route('friends.crews.accept', $crew))->assertRedirect(route('friends.crews.show', $crew));
        $this->assertTrue($this->crews()->isMember($crew, $lena));

        $this->actingAs($tim)->delete(route('friends.crews.decline', $crew));
        $this->assertFalse(CrewMember::where('crew_id', $crew->id)->where('user_id', $tim->id)->exists());
    }

    public function test_requests_go_to_crews_of_friends_and_the_founder_decides(): void
    {
        [$crew, $jan, $lena] = $this->trio();
        $mia    = $this->athlete('Mia Neu');
        $fremd  = $this->athlete('Ole Fremd');
        app(Friends::class)->connect($mia, $lena);

        // Mia sieht die Crew über Lena, mit nichts als Name und Zahl.
        $this->actingAs($mia)->get('/freunde?tab=crew')->assertInertia(fn (AssertableInertia $p) => $p
            ->where('crews.others.0.name', 'Morgenläufer')->where('crews.others.0.friend', 'Lena')
            ->where('crews.others.0.members', 3)->where('crews.others.0.requested', false)
            ->missing('crews.others.0.pct'));
        $this->actingAs($fremd)->get('/freunde?tab=crew')->assertInertia(fn (AssertableInertia $p) => $p->has('crews.others', 0));
        $this->actingAs($fremd)->post(route('friends.crews.request', $crew))->assertNotFound();

        $this->sent = [];
        $this->actingAs($mia)->post(route('friends.crews.request', $crew))->assertRedirect();
        $this->assertSame($jan->id, $this->sent[0]['to']);
        $this->actingAs($mia)->get(route('friends.crews.show', $crew))->assertNotFound();

        // Nur der Gründer nimmt an.
        $this->actingAs($lena)->post(route('friends.crews.approve', [$crew, $mia]))->assertNotFound();
        $this->actingAs($jan)->get(route('friends.crews.manage', $crew))->assertInertia(fn (AssertableInertia $p) => $p
            ->where('requests.0.first', 'Mia')->where('requests.0.name', 'Mia')->where('requests.0.via', 'Lena'));
        $this->actingAs($jan)->post(route('friends.crews.approve', [$crew, $mia]));
        $this->assertTrue($this->crews()->isMember($crew, $mia));
    }

    public function test_a_request_can_be_withdrawn_or_rejected(): void
    {
        [$crew, $jan, $lena] = $this->trio();
        $mia = $this->athlete('Mia Neu');
        app(Friends::class)->connect($mia, $lena);

        $this->actingAs($mia)->post(route('friends.crews.request', $crew));
        $this->actingAs($mia)->delete(route('friends.crews.withdraw', $crew));
        $this->assertFalse(CrewMember::where('user_id', $mia->id)->exists());

        $this->actingAs($mia)->post(route('friends.crews.request', $crew));
        $this->actingAs($jan)->delete(route('friends.crews.reject', [$crew, $mia]));
        $this->assertFalse(CrewMember::where('user_id', $mia->id)->exists());
    }

    public function test_a_crew_holds_twelve_people_at_most(): void
    {
        $jan = $this->athlete('Jan Anders', plan: false);
        $ids = [];
        foreach (range(1, 12) as $i) {
            $friend = $this->athlete("Freund {$i} Test", plan: false);
            app(Friends::class)->connect($jan, $friend);
            $ids[]  = $friend->id;
        }

        $this->assertNull($this->crews()->create($jan, 'Zu groß', $ids, 80));
        $crew = $this->crews()->create($jan, 'Voll', array_slice($ids, 0, 11), 80);
        $this->assertSame(0, $this->crews()->seats($crew));
        $this->assertFalse($this->crews()->invite($crew, $jan, User::find($ids[11])));
    }

    public function test_only_the_founder_manages_and_members_can_leave(): void
    {
        [$crew, $jan, $lena, $tim] = $this->trio();

        $this->actingAs($lena)->get(route('friends.crews.manage', $crew))->assertNotFound();
        $this->actingAs($lena)->patch(route('friends.crews.update', $crew), ['target' => 60])->assertNotFound();
        $this->actingAs($lena)->delete(route('friends.crews.remove', [$crew, $tim]))->assertNotFound();
        $this->actingAs($lena)->delete(route('friends.crews.destroy', $crew))->assertNotFound();
        $this->actingAs($lena)->post(route('friends.crews.invite', $crew), ['friends' => [$tim->id]])->assertNotFound();

        // Der Gründer verlässt nicht, er löst auf.
        $this->actingAs($jan)->delete(route('friends.crews.leave', $crew))->assertNotFound();
        $this->actingAs($jan)->delete(route('friends.crews.remove', [$crew, $tim]))->assertRedirect();
        $this->assertFalse($this->crews()->isMember($crew, $tim));

        $this->actingAs($lena)->delete(route('friends.crews.leave', $crew))->assertRedirect();
        $this->assertFalse($this->crews()->isMember($crew, $lena));

        $this->actingAs($jan)->delete(route('friends.crews.destroy', $crew))->assertRedirect();
        $this->assertSame(0, Crew::count());
        $this->assertSame(0, CrewWeek::count());
    }

    public function test_blocking_takes_the_other_out_of_the_own_crew(): void
    {
        [$crew, $jan, $lena, $tim] = $this->trio();

        $this->actingAs($jan)->post(route('friends.block', $lena));
        $this->assertFalse($this->crews()->isMember($crew, $lena));
        $this->assertTrue($this->crews()->isMember($crew, $tim));
        $this->assertFalse($this->crews()->mayRequest($crew, $lena));
    }

    // ── Wochenziel ────────────────────────────────────────────────────

    public function test_the_week_counts_planned_sessions_of_all_members(): void
    {
        [$crew, $jan, $lena, $tim] = $this->trio(80);
        $this->planned($jan, self::MONDAY, 'completed');
        $this->planned($jan, self::TODAY);
        $this->planned($lena, self::MONDAY, 'completed');
        $this->planned($lena, '2026-12-08', TrainingSession::STATUS_MISSED);
        $this->planned($tim, '2026-12-08', 'completed');
        $this->planned($tim, '2026-12-12');
        // Zählt nicht: Ruhetag, ungeplanter Zusatzlauf, die Woche davor.
        $this->planned($jan, '2026-12-10', 'planned', ['type' => 'rest']);
        $this->planned($jan, '2026-12-08', 'completed', ['was_unplanned' => true]);
        $this->planned($jan, '2026-12-06', 'completed');

        $this->actingAs($jan)->get(route('friends.crews.show', $crew))->assertOk()->assertInertia(fn (AssertableInertia $p) => $p
            ->component('Friends/Crew')
            ->where('week.done', 3)->where('week.total', 6)->where('week.open', 2)
            ->where('week.pct', 50)->where('week.target', 80)->where('week.reached', false)
            // 80 % von 6 sind 5: es fehlen zwei, und zwei sind offen.
            ->where('week.need', 2)->where('week.possible', true)
            ->where('people.0.me', true)->where('people.0.done', 1)->where('people.0.total', 2)
            ->where('crew.founder', true));

        $card = $this->crews()->today($jan)[0];
        $this->assertSame(50, $card['pct']);
        $this->assertTrue($card['mine_today']);
    }

    public function test_the_percentage_is_rounded_down(): void
    {
        // 26 von 29 sind 89,6 %: keine 90.
        $s = Crews::standing(collect([1]), [1 => ['done' => 26, 'total' => 29, 'open' => 0, 'today' => 0]], 90);
        $this->assertSame(89, $s['pct']);
        $this->assertFalse($s['reached']);

        $s = Crews::standing(collect([1]), [1 => ['done' => 27, 'total' => 29, 'open' => 0, 'today' => 0]], 90);
        $this->assertTrue($s['reached']);
    }

    public function test_a_pause_or_no_plan_keeps_a_member_out_without_a_reason(): void
    {
        [$crew, $jan, $lena, $tim] = $this->trio();
        $ole = $this->athlete('Ole Ohne', plan: false);
        app(Friends::class)->connect($jan, $ole);
        $this->crews()->invite($crew, $jan, $ole);
        $this->crews()->accept($crew, $ole);

        $this->planned($jan, self::MONDAY, 'completed');
        $this->planned($tim, self::MONDAY, 'completed');
        // Lena pausiert: ihre ausgelassenen Einheiten zählen nicht gegen die Crew.
        $lena->runnerProfile->startPause(CarbonImmutable::parse('2026-12-11'), 'Antibiotikum');
        $this->planned($lena, self::TODAY, 'skipped', ['skip_reason' => 'Trainingspause']);
        $this->planned($lena, '2026-12-10', 'skipped', ['skip_reason' => 'Erkältung']);

        $html = $this->actingAs($jan)->get(route('friends.crews.show', $crew))->assertOk()->assertInertia(fn (AssertableInertia $p) => $p
            ->where('week.done', 2)->where('week.total', 2)->where('week.pct', 100)->where('week.reached', true))
            ->getContent();

        foreach (['Antibiotikum', 'Erkältung', 'Trainingspause', '5:40'] as $private) {
            $this->assertStringNotContainsString($private, $html);
        }
    }

    public function test_below_three_members_the_week_does_not_count_yet(): void
    {
        $jan  = $this->athlete('Jan Anders');
        $lena = $this->athlete('Lena Muster');
        $tim  = $this->athlete('Tim Beispiel');
        app(Friends::class)->connect($jan, $lena);
        app(Friends::class)->connect($jan, $tim);
        $crew = $this->crews()->create($jan, 'Morgenläufer', [$lena->id, $tim->id], 80);
        $this->crews()->accept($crew, $lena);
        $this->planned($jan, self::MONDAY, 'completed');

        $this->actingAs($jan)->get(route('friends.crews.show', $crew))->assertInertia(fn (AssertableInertia $p) => $p
            ->where('week.pct', null)->where('week.reached', false)->where('crew.waiting', 1));
    }

    public function test_zone3_suggests_the_target_from_the_last_four_weeks(): void
    {
        [$crew, $jan, $lena, $tim] = $this->trio();
        // Zu wenig Verlauf: 80 %.
        $this->assertSame(80, $this->crews()->suggestFor(collect([$jan->id, $lena->id, $tim->id])));

        // 9 von 10 in den vier Wochen davor: 90 %.
        foreach (range(1, 9) as $i) {
            $this->planned($jan, CarbonImmutable::parse(self::MONDAY)->subDays($i)->toDateString(), 'completed');
        }
        $this->planned($lena, '2026-11-20', TrainingSession::STATUS_MISSED);
        $this->assertSame(90, $this->crews()->suggestFor(collect([$jan->id, $lena->id, $tim->id])));

        // Nächste Woche entsteht mit diesem Vorschlag.
        Carbon::setTestNow('2026-12-14 08:00:00');
        $week = $this->crews()->current($crew);
        $this->assertSame('2026-12-14', $week->week_start->toDateString());
        $this->assertSame($week->suggested_pct, $week->target_pct);
    }

    public function test_the_founder_changes_the_target_until_monday_evening(): void
    {
        [$crew, $jan] = $this->trio(80);

        // Mittwoch, die Crew ist von heute: am Gründungstag geht es noch.
        $this->actingAs($jan)->patch(route('friends.crews.update', $crew), ['target' => 92])->assertSessionHasNoErrors();
        $this->assertSame(90, $this->crews()->current($crew)->target_pct);

        Carbon::setTestNow('2026-12-14 21:00:00');
        $this->actingAs($jan)->patch(route('friends.crews.update', $crew), ['target' => 70])->assertSessionHasNoErrors();
        $this->assertSame(70, $this->crews()->current($crew)->target_pct);

        Carbon::setTestNow('2026-12-15 08:00:00');
        $this->actingAs($jan)->patch(route('friends.crews.update', $crew), ['target' => 60])->assertSessionHasErrors('target');
        $this->assertSame(70, $this->crews()->current($crew)->target_pct);
        $this->actingAs($jan)->get(route('friends.crews.manage', $crew))->assertInertia(fn (AssertableInertia $p) => $p
            ->where('target.pct', 70)->where('target.can_change', false));
    }

    // ── Sonntagabend ──────────────────────────────────────────────────

    public function test_sunday_evening_closes_a_decided_week_and_tells_everyone(): void
    {
        [$crew, $jan, $lena, $tim] = $this->trio(80);
        foreach ([$jan, $lena, $tim] as $u) {
            $this->planned($u, self::MONDAY, 'completed');
            $this->planned($u, self::TODAY, 'completed');
        }
        $this->planned($tim, '2026-12-11', TrainingSession::STATUS_MISSED);
        $this->sent = [];

        // Sonntag vor 20 Uhr passiert nichts.
        $this->assertSame(0, $this->crews()->closeDue(CarbonImmutable::parse('2026-12-13 19:00:00')));

        Carbon::setTestNow('2026-12-13 20:00:00');
        $this->assertSame(1, $this->crews()->closeDue());
        $week = CrewWeek::where('crew_id', $crew->id)->firstOrFail();
        $this->assertSame(85, $week->pct);
        $this->assertTrue($week->reached);
        $this->assertEqualsCanonicalizing([$jan->id, $lena->id], $week->complete_ids);

        $this->assertCount(3, $this->sent);
        $this->assertSame('Morgenläufer: Ziel geschafft', $this->sent[0]['title']);
        $this->assertSame("/freunde/crew/{$crew->id}/woche/2026-12-07", $this->sent[0]['url']);

        // Ein zweiter Lauf schickt nichts mehr.
        $this->assertSame(0, $this->crews()->closeDue());
        $this->assertCount(3, $this->sent);

        $this->actingAs($lena)->get($this->sent[0]['url'])->assertOk()->assertInertia(fn (AssertableInertia $p) => $p
            ->component('Friends/CrewWeek')->where('week.pct', 85)->where('week.reached', true)
            ->where('week.complete', ['Jan', 'Lena'])->where('next.started', false));
        $this->actingAs($jan)->get(route('friends.crews.show', $crew))->assertInertia(fn (AssertableInertia $p) => $p
            ->where('history.0.pct', 85)->where('history.0.reached', true));
    }

    public function test_an_open_week_waits_for_monday_morning(): void
    {
        [$crew, $jan, $lena, $tim] = $this->trio(80);
        foreach ([$jan, $lena, $tim] as $u) {
            $this->planned($u, self::MONDAY, 'completed');
        }
        $this->planned($jan, '2026-12-13');
        $this->planned($lena, '2026-12-12', TrainingSession::STATUS_MISSED);
        $this->sent = [];

        // 3 von 5, eine offen: mit ihr wären es 80 %. Noch nicht entschieden.
        Carbon::setTestNow('2026-12-13 20:00:00');
        $this->assertSame(0, $this->crews()->closeDue());

        // Der Lauf blieb aus und ist am Montag verpasst.
        TrainingSession::where('status', 'planned')->update(['status' => TrainingSession::STATUS_MISSED]);
        Carbon::setTestNow('2026-12-14 07:00:00');
        $this->assertSame(1, $this->crews()->closeDue());
        $week = CrewWeek::where('crew_id', $crew->id)->whereDate('week_start', self::MONDAY)->firstOrFail();
        $this->assertSame(60, $week->pct);
        $this->assertFalse($week->reached);
        $this->assertCount(3, $this->sent);
        $this->assertSame('Morgenläufer: 60 % von 80 %', $this->sent[0]['title']);
        $this->assertStringContainsString('Letzte Woche hat es nicht gereicht', $this->sent[0]['body']);
    }

    public function test_a_week_without_sessions_closes_silently(): void
    {
        [$crew] = $this->trio();
        $this->sent = [];

        Carbon::setTestNow('2026-12-13 20:00:00');
        $this->crews()->closeDue();
        $this->assertNotNull(CrewWeek::where('crew_id', $crew->id)->firstOrFail()->closed_at);
        $this->assertSame([], $this->sent);
        $this->assertSame([], $this->crews()->history($crew));
    }

    // ── Was wer sieht ─────────────────────────────────────────────────

    public function test_the_next_session_shows_only_with_plan_visibility(): void
    {
        [$crew, $jan, $lena, $tim] = $this->trio();
        $this->planned($lena, self::TODAY, 'planned', ['title' => 'Tempolauf']);
        $this->planned($tim, self::TODAY, 'planned', ['title' => 'Geheimer Lauf']);
        app(Friends::class)->setPlanLevel($lena, $jan, 'week');

        $html = $this->actingAs($jan)->get(route('friends.crews.show', $crew))->assertOk()->getContent();
        $this->assertStringContainsString('Tempolauf', $html);
        $this->assertStringNotContainsString('Geheimer Lauf', $html);
    }

    public function test_a_member_who_is_no_friend_shows_with_the_first_name_only(): void
    {
        [$crew, $jan, $lena] = $this->trio();
        $mia = $this->athlete('Mia Nachname');
        app(Friends::class)->connect($jan, $mia);
        $this->crews()->invite($crew, $jan, $mia);
        $this->crews()->accept($crew, $mia);

        $html = $this->actingAs($lena)->get(route('friends.crews.show', $crew))->assertOk()->getContent();
        $this->assertStringNotContainsString('Nachname', $html);
    }

    public function test_the_tab_today_and_pages_render(): void
    {
        [$crew, $jan, $lena] = $this->trio();
        $this->planned($jan, self::TODAY);

        $this->actingAs($jan)->get('/freunde?tab=crew')->assertOk()->assertInertia(fn (AssertableInertia $p) => $p
            ->where('tab', 'crew')->where('crews.mine.0.name', 'Morgenläufer')->where('crews.mine.0.founder', true)
            ->where('crews.can_create', true));
        $this->actingAs($jan)->get(route('friends.crews.create'))->assertOk()->assertInertia(fn (AssertableInertia $p) => $p
            ->component('Friends/CrewCreate')->has('friends', 2)->where('suggested', 80));
        $this->actingAs($jan)->get(route('friends.crews.manage', $crew))->assertOk()->assertInertia(fn (AssertableInertia $p) => $p
            ->component('Friends/CrewManage')->has('members', 3)->where('target.can_change', true));

        $today = app(FriendFeed::class)->today($jan);
        $this->assertSame('Morgenläufer', $today['crews'][0]['name']);
        $this->actingAs($jan)->get('/dashboard')->assertOk()->assertInertia(fn (AssertableInertia $p) => $p
            ->where('friends.crews.0.name', 'Morgenläufer'));

        // Ohne Freischaltung gibt es keine Crew-Seiten.
        $aus = User::factory()->onboarded()->create(['friends_enabled' => false]);
        $this->actingAs($aus)->get(route('friends.crews.create'))->assertNotFound();
    }

    public function test_a_reported_crew_name_lands_in_the_admin_inbox(): void
    {
        [$crew, $jan, $lena] = $this->trio();
        $admin = User::factory()->onboarded()->create(['is_admin' => true]);

        $this->actingAs($lena)->post(route('friends.crews.report', $crew))->assertRedirect();
        $this->assertNotNull($crew->fresh()->reported_at);
        $this->actingAs($admin)->get('/admin/postfach')->assertOk()->assertSee('Morgenl');

        $this->actingAs($admin)->post(route('admin.inbox.keep-crew', $crew));
        $this->assertNull($crew->fresh()->reported_at);

        $this->actingAs($lena)->post(route('friends.crews.report', $crew));
        $this->actingAs($admin)->delete(route('admin.inbox.dissolve-crew', $crew));
        $this->assertNull(Crew::find($crew->id));
    }
}
