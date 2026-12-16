<?php

namespace Tests\Feature;

use App\Models\Crew;
use App\Models\CrewMember;
use App\Models\CrewMessage;
use App\Models\Event;
use App\Models\RunnerProfile;
use App\Models\TrainingPlan;
use App\Models\TrainingSession;
use App\Models\User;
use App\Services\Admin\AdminPushService;
use App\Services\Friends\CrewChat;
use App\Services\Friends\Crews;
use App\Services\Friends\FriendFeed;
use App\Services\Friends\Friends;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Mockery;
use Tests\TestCase;

/**
 * Crew-Chat (Jan, 13.12.2026): fortlaufender Chat je Crew, nur Text bis 280
 * Zeichen und Reaktionen; Mitteilung höchstens eine je Crew und Stunde,
 * stummschaltbar; Autor und Gründer löschen, jeder meldet; Zone3 schreibt
 * Zeilen ohne Zahlen und ohne Grund; der Verlauf bleibt unbegrenzt, neue
 * Mitglieder sehen ihn erst ab ihrem Beitritt.
 *
 * Heute ist Mittwoch, 09.12.2026.
 */
class CrewChatTest extends TestCase
{
    use RefreshDatabase;

    private const TODAY = '2026-12-09';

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
        $messages->shouldReceive('toAdmins')->andReturnNull()->byDefault();
        $this->app->instance(AdminPushService::class, $messages);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function chat(): CrewChat
    {
        return app(CrewChat::class);
    }

    private function later(int $minutes): void
    {
        Carbon::setTestNow(Carbon::now()->addMinutes($minutes));
    }

    private function athlete(string $name): User
    {
        $user = User::factory()->onboarded()->create(['name' => $name, 'friends_enabled' => true]);
        RunnerProfile::create(['user_id' => $user->id, 'threshold_speed' => 4.5]);
        $event = Event::create([
            'user_id' => $user->id, 'name' => 'HM Hannover', 'event_date' => '2027-04-11',
            'race_distance' => 'half_marathon', 'priority' => 'A', 'plan_start_date' => '2026-11-02',
        ]);
        TrainingPlan::create(['user_id' => $user->id, 'event_id' => $event->id, 'sessions' => [], 'is_active' => true]);

        return $user;
    }

    private function planned(User $user, string $date, array $attributes = []): TrainingSession
    {
        $plan = TrainingPlan::where('user_id', $user->id)->where('is_active', true)->first();

        return TrainingSession::create($attributes + [
            'user_id' => $user->id, 'training_plan_id' => $plan?->id, 'event_id' => $plan?->event_id,
            'planned_date' => $date, 'type' => 'tempo_run', 'title' => 'Schwelle', 'status' => 'planned',
            'distance_km' => 8, 'duration_min' => 45, 'pace_target' => '4:40', 'intensity' => 'high',
        ]);
    }

    /**
     * Jan gründet, Lena und Tim sind dabei. Lena und Tim sind nur mit Jan
     * befreundet, nicht miteinander. @return array{0:Crew,1:User,2:User,3:User}
     */
    private function trio(): array
    {
        $jan  = $this->athlete('Jan Anders');
        $lena = $this->athlete('Lena Muster');
        $tim  = $this->athlete('Tim Beispiel');
        $f    = app(Friends::class);
        $f->connect($jan, $lena);
        $f->connect($jan, $tim);

        $crews = app(Crews::class);
        $crew  = $crews->create($jan, 'Morgenläufer', [$lena->id, $tim->id], 80);
        $crews->accept($crew, $lena);
        $crews->accept($crew, $tim);
        $this->later(1);

        return [$crew, $jan, $lena, $tim];
    }

    private function texts(Crew $crew, User $viewer): array
    {
        return array_column($this->chat()->page($crew, $viewer, read: false)['messages'], 'text');
    }

    // ── Schreiben und lesen ───────────────────────────────────────────

    public function test_members_write_and_read_and_outsiders_cannot(): void
    {
        [$crew, $jan, $lena] = $this->trio();
        $ole = $this->athlete('Ole Fremd');

        $this->actingAs($lena)->postJson(route('friends.crews.chat.store', $crew), ['text' => "  Morgen 6:30\n am See?  "])->assertOk();
        $this->assertSame('Morgen 6:30 am See?', CrewMessage::where('kind', CrewMessage::TEXT)->value('body'));

        $this->actingAs($lena)->postJson(route('friends.crews.chat.store', $crew), ['text' => str_repeat('a', 281)])->assertStatus(422);
        $this->actingAs($lena)->postJson(route('friends.crews.chat.store', $crew), ['text' => '   '])->assertStatus(422);

        $page = $this->actingAs($jan)->getJson(route('friends.crews.chat', $crew))->assertOk()->json();
        $last = collect($page['messages'])->last();
        $this->assertSame('Morgen 6:30 am See?', $last['text']);
        $this->assertSame('Lena', $last['author']['first']);
        $this->assertFalse($last['mine']);

        $this->actingAs($ole)->getJson(route('friends.crews.chat', $crew))->assertStatus(404);
        $this->actingAs($ole)->postJson(route('friends.crews.chat.store', $crew), ['text' => 'Hallo'])->assertStatus(404);
        $this->assertSame(1, CrewMessage::where('kind', CrewMessage::TEXT)->count());
    }

    public function test_an_invited_member_reads_nothing_until_joining(): void
    {
        [$crew, $jan, $lena] = $this->trio();
        $mia = $this->athlete('Mia Neu');
        app(Friends::class)->connect($jan, $mia);

        $this->chat()->post($crew, $lena, 'Vor Mias Zeit');
        app(Crews::class)->invite($crew, $jan, $mia);
        $this->actingAs($mia)->getJson(route('friends.crews.chat', $crew))->assertStatus(404);

        $this->later(5);
        app(Crews::class)->accept($crew, $mia);
        $this->later(1);
        $this->chat()->post($crew, $lena, 'Willkommen Mia');

        // Jans Regel: der Verlauf beginnt für Neue mit dem Beitritt.
        $texts = $this->texts($crew, $mia);
        $this->assertNotContains('Vor Mias Zeit', $texts);
        $this->assertContains('Willkommen Mia', $texts);
        $this->assertContains('Vor Mias Zeit', $this->texts($crew, $jan));
        // Die anderen lesen, dass sie dabei ist.
        $this->assertContains('Mia ist jetzt dabei.', $this->texts($crew, $jan));
    }

    public function test_unread_counts_other_peoples_messages_until_the_chat_is_opened(): void
    {
        [$crew, $jan, $lena, $tim] = $this->trio();
        $this->chat()->post($crew, $lena, 'Eins');
        $this->later(1);
        $this->chat()->post($crew, $tim, 'Zwei');
        $this->later(1);
        $this->chat()->post($crew, $jan, 'Meine eigene');

        // Wer schreibt, hat gelesen.
        $this->assertSame(0, $this->chat()->unread($crew, $jan));
        $this->assertSame(2, $this->chat()->unread($crew, $lena));
        $this->assertSame(2, $this->chat()->unreadAll($lena));
        $this->assertGreaterThanOrEqual(2, app(FriendFeed::class)->unseen($lena));

        $summary = $this->chat()->summary($crew, $lena);
        $this->assertSame(2, $summary['unread']);
        $this->assertSame('Meine eigene', $summary['last']['text']);

        $page = $this->actingAs($lena)->getJson(route('friends.crews.chat', $crew))->json();
        $this->assertNotNull($page['first_new']);
        $this->assertSame(0, $this->chat()->unread($crew, $lena));
    }

    // ── Reaktionen, löschen, melden ───────────────────────────────────

    public function test_a_reaction_toggles_and_changes(): void
    {
        [$crew, $jan, $lena] = $this->trio();
        $m = $this->chat()->post($crew, $lena, 'Wer kommt?');

        $this->actingAs($jan)->postJson(route('friends.crews.chat.react', [$crew, $m]), ['kind' => 'fire'])->assertOk();
        $this->assertSame('fire', $m->reactions()->where('user_id', $jan->id)->value('kind'));
        $this->actingAs($jan)->postJson(route('friends.crews.chat.react', [$crew, $m]), ['kind' => 'heart'])->assertOk();
        $this->assertSame(['heart'], $m->reactions()->pluck('kind')->all());
        $this->actingAs($jan)->postJson(route('friends.crews.chat.react', [$crew, $m]), ['kind' => 'heart'])->assertOk();
        $this->assertSame(0, $m->reactions()->count());
        $this->actingAs($jan)->postJson(route('friends.crews.chat.react', [$crew, $m]), ['kind' => 'poop'])->assertStatus(422);
    }

    public function test_author_and_founder_delete_others_do_not(): void
    {
        [$crew, $jan, $lena, $tim] = $this->trio();
        $a = $this->chat()->post($crew, $lena, 'Von Lena');
        $b = $this->chat()->post($crew, $lena, 'Noch eine');

        $this->actingAs($tim)->deleteJson(route('friends.crews.chat.destroy', [$crew, $a]))->assertStatus(403);
        $this->assertNotNull(CrewMessage::find($a->id));
        $this->actingAs($lena)->deleteJson(route('friends.crews.chat.destroy', [$crew, $a]))->assertOk();
        $this->assertNull(CrewMessage::find($a->id));
        $this->actingAs($jan)->deleteJson(route('friends.crews.chat.destroy', [$crew, $b]))->assertOk();
        $this->assertNull(CrewMessage::find($b->id));

        // Eine Zeile von Zone3 löscht niemand.
        $system = CrewMessage::where('kind', CrewMessage::SYSTEM)->firstOrFail();
        $this->actingAs($jan)->deleteJson(route('friends.crews.chat.destroy', [$crew, $system]))->assertStatus(403);
    }

    public function test_a_reported_message_hides_for_the_reporter_and_lands_in_the_inbox(): void
    {
        [$crew, $jan, $lena, $tim] = $this->trio();
        $admin = User::factory()->onboarded()->create(['is_admin' => true]);
        $m = $this->chat()->post($crew, $lena, 'Unpassender Satz');

        // Die eigene Nachricht meldet man nicht.
        $this->actingAs($lena)->postJson(route('friends.crews.chat.report', [$crew, $m]))->assertOk();
        $this->assertNull($m->fresh()->reported_at);
        $this->actingAs($tim)->postJson(route('friends.crews.chat.report', [$crew, $m]))->assertOk();

        $this->assertNotContains('Unpassender Satz', $this->texts($crew, $tim));
        $this->assertContains('Unpassender Satz', $this->texts($crew, $jan));
        $this->actingAs($admin)->get('/admin/postfach')->assertOk()->assertSee('Unpassender Satz');

        $this->actingAs($admin)->post(route('admin.inbox.keep-crew-message', $m));
        $this->assertNull($m->fresh()->reported_at);
        $this->assertContains('Unpassender Satz', $this->texts($crew, $tim));

        $this->actingAs($tim)->postJson(route('friends.crews.chat.report', [$crew, $m]))->assertOk();
        $this->actingAs($admin)->delete(route('admin.inbox.delete-crew-message', $m));
        $this->assertNull(CrewMessage::find($m->id));
    }

    public function test_a_blocked_persons_messages_do_not_show(): void
    {
        [$crew, $jan, $lena, $tim] = $this->trio();
        $this->chat()->post($crew, $lena, 'Von Lena');
        app(Friends::class)->block($tim, $lena);

        $this->assertNotContains('Von Lena', $this->texts($crew, $tim));
        $this->assertContains('Von Lena', $this->texts($crew, $jan));
    }

    // ── Zeilen von Zone3 ──────────────────────────────────────────────

    public function test_a_finished_session_writes_a_line_without_numbers(): void
    {
        [$crew, $jan, $lena, $tim] = $this->trio();
        $run = $this->planned($lena, self::TODAY);
        $this->planned($lena, '2026-12-11');
        $run->update(['status' => 'completed', 'actual_distance_km' => 8.2, 'actual_duration_min' => 41]);

        // Jan ist Lenas Freund und sieht die Art, Tim nicht.
        $this->assertContains('Lena hat eine Einheit erledigt: Tempolauf.', $this->texts($crew, $jan));
        $this->assertContains('Lena hat eine Einheit erledigt.', $this->texts($crew, $tim));
        $this->assertContains('Du hast eine Einheit erledigt: Tempolauf.', $this->texts($crew, $lena));

        // Nie Zahlen, nie Gesundheit, nie ein Grund.
        $json = json_encode($this->chat()->page($crew, $tim, read: false));
        foreach (['8.2', '8,2', '4:40', 'pace', 'duration', 'distance', 'wellbeing', 'readiness', 'reason', 'email', 'Muster'] as $word) {
            $this->assertStringNotContainsString($word, $json, $word);
        }

        // Zweimal speichern schreibt keine zweite Zeile, und eine Zeile von Zone3 zählt nicht als neu.
        $run->update(['rating' => 4]);
        $this->assertSame(1, CrewMessage::where('event', 'done')->count());
        $this->assertSame(0, $this->chat()->unread($crew, $tim));

        // Die Aktivität wird gelöscht: die Einheit ist wieder offen, die Zeile weg.
        $run->update(['status' => 'planned']);
        $this->assertSame(0, CrewMessage::where('event', 'done')->count());
    }

    public function test_the_last_session_of_the_week_and_the_goal_get_their_lines(): void
    {
        [$crew, $jan, $lena, $tim] = $this->trio();
        foreach ([$jan, $lena, $tim] as $u) {
            $this->planned($u, '2026-12-08')->update(['status' => 'completed']);
        }

        $texts = $this->texts($crew, $jan);
        $this->assertContains('Lena hat diese Woche alles geschafft.', $texts);
        $this->assertContains('Wochenziel geschafft.', $texts);
        $this->assertSame(1, CrewMessage::where('event', 'reached')->count());
    }

    public function test_someone_without_a_plan_or_another_week_writes_nothing(): void
    {
        [$crew, $jan, $lena] = $this->trio();
        // Eine Einheit der letzten Woche zählt nicht in diese.
        $this->planned($lena, '2026-12-01')->update(['status' => 'completed']);
        // Ein Ruhetag ist keine Einheit.
        $this->planned($lena, self::TODAY, ['type' => 'rest', 'title' => 'Ruhetag'])->update(['status' => 'completed']);

        $this->assertSame(0, CrewMessage::whereIn('event', ['done', 'all'])->count());
    }

    // ── Mitteilungen ──────────────────────────────────────────────────

    public function test_one_notification_per_crew_and_hour(): void
    {
        [$crew, $jan, $lena, $tim] = $this->trio();
        $this->sent = [];

        $this->chat()->post($crew, $lena, 'Morgen 6:30?');
        // Noch keine Minute alt: wer gerade liest, bekommt nichts.
        $this->assertSame(0, $this->chat()->notifyDue());

        $this->later(2);
        $this->assertSame(2, $this->chat()->notifyDue());
        $toJan = collect($this->sent)->firstWhere('to', $jan->id);
        $this->assertSame('Morgenläufer', $toJan['title']);
        $this->assertSame('Lena: Morgen 6:30?', $toJan['body']);
        $this->assertStringContainsString('tab=chat', $toJan['url']);
        $this->assertNull(collect($this->sent)->firstWhere('to', $lena->id));

        // Innerhalb der Stunde bleibt es still, auch bei weiteren Nachrichten.
        $this->sent = [];
        $this->later(10);
        $this->chat()->post($crew, $lena, 'Oder 7 Uhr?');
        $this->later(1);
        $this->chat()->post($crew, $tim, 'Passt.');
        $this->later(5);
        $this->chat()->notifyDue();
        // Nur Lena erfährt von Tims Antwort, sie hatte in dieser Stunde noch keine Mitteilung.
        $this->assertSame([$lena->id], array_column($this->sent, 'to'));
        $this->sent = [];

        // Nach der Stunde eine Mitteilung für alles zusammen.
        $this->later(50);
        $this->chat()->notifyDue();
        $toJan = collect($this->sent)->where('to', $jan->id)->values();
        $this->assertCount(1, $toJan);
        $this->assertSame('2 neue Nachrichten von Lena und Tim', $toJan[0]['body']);

        // Und danach nichts mehr, solange nichts Neues kommt.
        $this->sent = [];
        $this->later(70);
        $this->assertSame(0, $this->chat()->notifyDue());
    }

    public function test_no_notification_when_read_muted_or_only_zone3_wrote(): void
    {
        [$crew, $jan, $lena, $tim] = $this->trio();
        $this->sent = [];

        $this->actingAs($tim)->patchJson(route('friends.crews.chat.mute', $crew), ['muted' => true])->assertOk();
        $this->assertTrue(CrewMember::where('crew_id', $crew->id)->where('user_id', $tim->id)->value('chat_muted'));

        $this->chat()->post($crew, $lena, 'Hallo zusammen');
        $this->later(1);
        $this->actingAs($jan)->getJson(route('friends.crews.chat', $crew))->assertOk(); // Jan hat gelesen
        $this->later(2);
        $this->assertSame(0, $this->chat()->notifyDue());
        $this->assertSame([], $this->sent);

        // Eine Zeile von Zone3 allein löst nichts aus.
        $this->later(120);
        $this->planned($lena, self::TODAY)->update(['status' => 'completed']);
        $this->later(5);
        $this->assertSame(0, $this->chat()->notifyDue());
    }

    // ── Seiten ────────────────────────────────────────────────────────

    public function test_the_crew_page_and_today_carry_the_chat(): void
    {
        [$crew, $jan, $lena] = $this->trio();
        $this->planned($jan, self::TODAY);
        $this->chat()->post($crew, $lena, 'Wer läuft morgen?');

        $this->actingAs($jan)->get(route('friends.crews.show', ['crew' => $crew->id, 'tab' => 'chat']))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Friends/Crew')
                ->where('tab', 'chat')
                ->where('chat.unread', 1)
                ->where('chat.last.text', 'Wer läuft morgen?')
                ->where('chat.last.author.first', 'Lena'));

        $cards = app(Crews::class)->today($jan);
        $this->assertSame(1, $cards[0]['chat']['unread']);
    }

    /**
     * Jan, 16.12.2026: bei mehreren Crews sah man nicht, wo Neues steht.
     * Zahl am Reiter „Crew“ (ohne stumme Crews), Crews mit Ungelesenem oben.
     */
    public function test_the_crew_tab_shows_unread_and_lists_those_crews_first(): void
    {
        [$crew, $jan, $lena, $tim] = $this->trio();
        $crews = app(Crews::class);
        // Alphabetisch vor „Morgenläufer“, aber ohne Neues.
        $quiet = $crews->create($jan, 'Abendrunde', [$lena->id, $tim->id], 80);
        $crews->accept($quiet, $lena);
        $crews->accept($quiet, $tim);
        $this->later(1);

        $this->chat()->post($crew, $lena, 'Wer läuft morgen?');
        $this->chat()->post($crew, $tim, 'Ich!');

        // Auf jedem Reiter, auch der Timeline.
        $this->actingAs($jan)->get(route('friends.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('crewUnread', 2));

        $this->actingAs($jan)->get(route('friends.index', ['tab' => 'crew']))
            ->assertInertia(fn ($page) => $page
                ->where('crewUnread', 2)
                ->where('crews.mine.0.name', 'Morgenläufer')
                ->where('crews.mine.0.chat.unread', 2)
                ->where('crews.mine.1.name', 'Abendrunde'));

        // Stumm geschaltet: zählt am Reiter und am Freunde-Knopf nicht, an der Crew schon.
        CrewMember::where('crew_id', $crew->id)->where('user_id', $jan->id)->update(['chat_muted' => true]);
        $this->assertSame(0, $this->chat()->unreadAll($jan));
        $this->actingAs($jan)->get(route('friends.index', ['tab' => 'crew']))
            ->assertInertia(fn ($page) => $page
                ->where('crewUnread', 0)
                ->where('crews.mine.0.chat.unread', 2));
    }

    public function test_leaving_the_crew_or_deleting_the_account_takes_the_messages_along(): void
    {
        [$crew, $jan, $lena, $tim] = $this->trio();
        $this->chat()->post($crew, $lena, 'Von Lena');
        $this->chat()->post($crew, $tim, 'Von Tim');

        // Wer geht, nimmt seine Nachrichten und seine Zeilen mit (so steht es in /privacy).
        $this->assertTrue(app(Crews::class)->leave($crew, $tim));
        $this->assertSame(['Von Lena'], CrewMessage::where('kind', CrewMessage::TEXT)->pluck('body')->all());
        $this->assertSame(0, CrewMessage::where('subject_id', $tim->id)->count());

        $lena->delete();
        $this->assertSame(0, CrewMessage::where('kind', CrewMessage::TEXT)->count());

        $crew->delete();
        $this->assertSame(0, CrewMessage::count());
    }
}
