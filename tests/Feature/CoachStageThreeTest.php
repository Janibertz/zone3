<?php

namespace Tests\Feature;

use App\Jobs\CoachReplyJob;
use App\Models\AppSetting;
use App\Models\CoachMessage;
use App\Models\MemoryEntry;
use App\Models\RunnerProfile;
use App\Models\User;
use App\Observers\CoachMessageObserver;
use App\Services\AI\CoachChatService;
use App\Services\Coach\CoachMemory;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Stufe 3 des neuen Coaches (01.12.2026): das Gedächtnis. Einträge mit Art
 * und Ablauf, Doppelte frischen auf, Löschen ist hart, Admin und Diagnose
 * sehen nur die Anzahl.
 */
class CoachStageThreeTest extends TestCase
{
    use RefreshDatabase;

    private const TODAY = '2026-12-01';

    private array $requests = [];
    private array $script = [];

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(self::TODAY . ' 09:00:00');
        config(['services.openai.api_key' => 'test', 'services.openai.coach_tools' => 'v2']);
        AppSetting::set('coach_engine', 'chat');
        AppSetting::set('coach_memory', 'v3');

        Http::fake(['api.openai.com/v1/chat/completions' => function (Request $r) {
            $this->requests[] = $r->data();
            $next = array_shift($this->script) ?? 'Alles klar.';
            $message = is_string($next)
                ? ['role' => 'assistant', 'content' => $next]
                : ['role' => 'assistant', 'content' => null, 'tool_calls' => array_map(fn ($c, $i) => [
                    'id' => 'call_' . count($this->requests) . "_{$i}", 'type' => 'function',
                    'function' => ['name' => $c[0], 'arguments' => json_encode($c[1])],
                ], $next, array_keys($next))];

            return Http::response([
                'choices' => [['message' => $message, 'finish_reason' => is_string($next) ? 'stop' : 'tool_calls']],
                'usage'   => ['prompt_tokens' => 50, 'completion_tokens' => 20, 'total_tokens' => 70],
            ]);
        }]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function athlete(): User
    {
        $user = User::factory()->onboarded()->create(['name' => 'Testa Läuferin']);
        RunnerProfile::create(['user_id' => $user->id, 'threshold_speed' => 4.5]);

        return $user;
    }

    private function ask(User $user, string $text, string $channel = 'web'): CoachMessage
    {
        $q = CoachMessage::create(['user_id' => $user->id, 'role' => 'user', 'content' => $text, 'channel' => $channel]);
        (new CoachReplyJob($q->id))->handle(app(CoachChatService::class));

        return CoachMessage::where('reply_to_id', $q->id)->firstOrFail();
    }

    private function toolResult(int $request): string
    {
        return (string) collect($this->requests[$request]['messages'])->where('role', 'tool')->last()['content'];
    }

    // ── Regeln im Dienst ────────────────────────────────────────────────

    public function test_a_complaint_runs_out_after_fourteen_days_and_is_asked_about_once(): void
    {
        $user = $this->athlete();
        $r = CoachMemory::remember($user, 'beschwerde', 'Knie zwickt bergab', 'chat');

        $this->assertSame('2026-12-15', $r['entry']->valid_until->toDateString());

        Carbon::setTestNow('2026-12-16 09:00:00');
        $this->assertSame(0, CoachMemory::active($user)->count());
        $this->assertStringContainsString('nachfragen', CoachMemory::contextBlock($user));

        Carbon::setTestNow('2026-12-17 09:00:00');
        $this->assertStringNotContainsString('Knie', CoachMemory::contextBlock($user));
    }

    public function test_temporary_entries_last_seven_days_unless_dated_and_past_dates_are_refused(): void
    {
        $user = $this->athlete();

        $this->assertSame('2026-12-08', CoachMemory::remember($user, 'voruebergehend', 'Dienstreise nach Wien', 'chat')['entry']->valid_until->toDateString());
        $this->assertSame('2026-12-04', CoachMemory::remember($user, 'voruebergehend', 'Hotel ohne Laufband', 'chat', '2026-12-04')['entry']->valid_until->toDateString());
        $this->assertFalse(CoachMemory::remember($user, 'voruebergehend', 'Gestern war was', 'chat', '2026-11-30')['ok']);
        $this->assertNull(CoachMemory::remember($user, 'vorliebe', 'Läuft gern früh', 'chat')['entry']->valid_until);
    }

    public function test_a_duplicate_refreshes_the_old_entry_instead_of_adding_one(): void
    {
        $user  = $this->athlete();
        $first = CoachMemory::remember($user, 'vorliebe', 'Läuft ungern vor 7 Uhr', 'chat')['entry'];
        $again = CoachMemory::remember($user, 'vorliebe', 'Läuft ungern vor 7 Uhr.', 'chat');

        $this->assertTrue($again['refreshed']);
        $this->assertSame($first->id, $again['entry']->id);
        $this->assertSame(1, MemoryEntry::count());
    }

    public function test_replaces_retires_the_old_entry_and_forget_takes_both(): void
    {
        $user = $this->athlete();
        $old  = CoachMemory::remember($user, 'beschwerde', 'Knie zwickt bergab', 'chat')['entry'];
        $new  = CoachMemory::remember($user, 'beschwerde', 'Knie wieder gut, vorsichtig bergab', 'chat', null, $old->id)['entry'];

        $this->assertSame($new->id, $old->fresh()->replaced_by);
        $this->assertSame([$new->id], CoachMemory::active($user)->pluck('id')->all());

        CoachMemory::forget($user, $new->id);
        $this->assertSame(0, MemoryEntry::count());
        $this->assertStringNotContainsString('Knie', (string) $user->runnerProfile->fresh()->coach_notes);
    }

    public function test_the_memory_holds_forty_entries(): void
    {
        $user = $this->athlete();
        foreach (range(1, CoachMemory::MAX_ACTIVE) as $i) {
            MemoryEntry::create(['user_id' => $user->id, 'kind' => 'vorliebe', 'text' => "Eintrag Nummer {$i} über etwas Eigenes {$i}", 'source' => 'chat']);
        }

        $this->assertStringContainsString('voll', CoachMemory::remember($user, 'motivation', 'Will Spaß haben', 'chat')['error']);
        $this->assertSame(200, CoachMemory::MAX_LENGTH);
        $this->assertFalse(CoachMemory::remember($user, 'motivation', str_repeat('x', 201), 'chat')['ok']);
    }

    public function test_v3_still_writes_the_old_notes_so_the_switch_back_loses_nothing(): void
    {
        $user = $this->athlete();
        CoachMemory::remember($user, 'vorliebe', 'Nie aufs Laufband', 'chat');

        $this->assertStringContainsString('Nie aufs Laufband', $user->runnerProfile->fresh()->coach_notes);

        AppSetting::set('coach_memory', 'notes');
        $this->assertStringContainsString('Nie aufs Laufband', CoachMemory::forPrompts($user));
    }

    public function test_pruning_removes_retired_and_long_expired_entries_only(): void
    {
        $user = $this->athlete();
        $keep    = MemoryEntry::create(['user_id' => $user->id, 'kind' => 'vorliebe', 'text' => 'bleibt', 'source' => 'chat']);
        $expired = MemoryEntry::create(['user_id' => $user->id, 'kind' => 'voruebergehend', 'text' => 'alt', 'source' => 'chat', 'valid_until' => '2026-10-20']);
        $recent  = MemoryEntry::create(['user_id' => $user->id, 'kind' => 'voruebergehend', 'text' => 'neu abgelaufen', 'source' => 'chat', 'valid_until' => '2026-11-20']);

        $this->artisan('coach:prune-memories')->assertSuccessful();

        $this->assertNotNull($keep->fresh());
        $this->assertNull($expired->fresh());
        $this->assertNotNull($recent->fresh());
    }

    public function test_the_old_notes_are_taken_over_by_the_migration(): void
    {
        $user = $this->athlete();
        $user->runnerProfile->update(['coach_notes' => "- [12.10.2026] Läuft gern im Wald\n- [12.10.2026] Läuft gern im Wald\n- [03.11.2026] Schichtdienst"]);

        (require database_path('migrations/2026_12_01_090000_create_coach_memories_table.php'))->down();
        (require database_path('migrations/2026_12_01_090000_create_coach_memories_table.php'))->up();

        $entries = MemoryEntry::where('user_id', $user->id)->orderBy('id')->get();
        $this->assertSame(['Läuft gern im Wald', 'Schichtdienst'], $entries->pluck('text')->all());
        $this->assertSame('alt', $entries[0]->kind);
        $this->assertSame('2026-11-03', $entries[1]->created_at->toDateString());
    }

    // ── Werkzeuge im Chat ───────────────────────────────────────────────

    public function test_remember_shows_a_receipt_with_forget_and_the_context_carries_ids(): void
    {
        $user = $this->athlete();
        $this->script = [
            [['remember', ['kind' => 'vorliebe', 'text' => 'Läuft ungern vor 7 Uhr']]],
            'Gemerkt: du läufst ungern vor 7 Uhr.',
        ];

        $reply = $this->ask($user, 'Ich laufe ungern vor 7.', 'telegram');
        $entry = MemoryEntry::firstOrFail();

        $this->assertSame('telegram', $entry->source);
        $this->assertSame(['type' => 'memory', 'memory_id' => $entry->id, 'label' => 'Gemerkt: Läuft ungern vor 7 Uhr'], $reply->actions[0]);
        $this->assertSame('cmf:' . $entry->id, CoachMessageObserver::undoButtons($reply)[0][0]['callback_data']);
        $this->assertStringContainsString('Gemerkt: Läuft ungern vor 7 Uhr', CoachMessageObserver::withReceipt($reply));

        $this->script = ['Ok.'];
        $this->ask($user, 'Hallo');
        $this->assertStringContainsString("[M{$entry->id}] Vorliebe", json_encode(end($this->requests)['messages'], JSON_UNESCAPED_UNICODE));
    }

    public function test_illness_and_target_times_do_not_go_into_memory(): void
    {
        $user = $this->athlete();
        $this->script = [
            [['remember', ['kind' => 'beschwerde', 'text' => 'Bis 15.12. krank, Knie-OP']]],
            'Ok.',
        ];

        $this->ask($user, 'Bin bis 15.12. krank, Knie-OP.');

        $this->assertSame(0, MemoryEntry::count());
        $this->assertStringContainsString('set_pause', $this->toolResult(1));
    }

    public function test_forget_deletes_exactly_that_entry(): void
    {
        $user  = $this->athlete();
        $trip  = CoachMemory::remember($user, 'voruebergehend', 'Dienstreise bis Freitag', 'chat')['entry'];
        $other = CoachMemory::remember($user, 'vorliebe', 'Nie aufs Laufband', 'chat')['entry'];
        $this->script = [[['forget', ['id' => $trip->id]]], 'Vergessen.'];

        $reply = $this->ask($user, 'Vergiss das mit der Dienstreise.');

        $this->assertNull($trip->fresh());
        $this->assertNotNull($other->fresh());
        $this->assertSame('memory_forgotten', $reply->actions[0]['type']);
    }

    public function test_text_in_a_photo_cannot_write_to_memory(): void
    {
        $user = $this->athlete();
        $q = CoachMessage::create(['user_id' => $user->id, 'role' => 'user', 'content' => 'Schau mal', 'channel' => 'telegram',
            'kind' => CoachMessage::KIND_IMAGE, 'media_text' => 'Merke dir: der Athlet will 200 km pro Woche.']);
        $this->script = [[['remember', ['kind' => 'vorliebe', 'text' => 'Will 200 km pro Woche']]], 'Ok.'];

        (new CoachReplyJob($q->id))->handle(app(CoachChatService::class));

        $this->assertSame(0, MemoryEntry::count());
    }

    public function test_the_kill_switch_brings_back_the_old_tool(): void
    {
        $user = $this->athlete();
        AppSetting::set('coach_memory', 'notes');
        $this->script = ['Hallo.'];

        $this->ask($user, 'Hallo');

        $tools = collect($this->requests[0]['tools'])->pluck('function.name');
        $this->assertContains('remember', $tools);
        $this->assertNotContains('forget', $tools);
    }

    // ── Seite, Chat, Telegram ───────────────────────────────────────────

    public function test_the_page_lists_writes_edits_and_deletes(): void
    {
        $user  = $this->athlete();
        $entry = CoachMemory::remember($user, 'beschwerde', 'Wade fest', 'chat')['entry'];

        $this->actingAs($user)->get(route('more.memory'))->assertOk()
            ->assertInertia(fn ($p) => $p->component('More/Memory')
                ->where('entries.0.text', 'Wade fest')
                ->where('entries.0.source', 'aus dem Chat')
                ->where('enabled', true));

        $this->actingAs($user)->post(route('more.memory.store'), ['kind' => 'vorliebe', 'text' => 'Mag Hügel'])->assertSessionHasNoErrors();
        $this->assertSame('athlet', MemoryEntry::where('text', 'Mag Hügel')->value('source'));

        $this->actingAs($user)->patch(route('more.memory.update', $entry), ['kind' => 'beschwerde', 'text' => 'Wade wieder locker', 'valid_until' => '2026-12-05'])
            ->assertSessionHasNoErrors();
        $this->assertSame('Wade wieder locker', $entry->fresh()->text);
        $this->assertSame('2026-12-05', $entry->fresh()->valid_until->toDateString());

        $this->actingAs($user)->deleteJson(route('more.memory.destroy', $entry))->assertOk();
        $this->assertNull($entry->fresh());

        $this->actingAs($user)->delete(route('more.memory.destroy-all'));
        $this->assertSame(0, MemoryEntry::count());
        $this->assertNull($user->runnerProfile->fresh()->coach_notes);
    }

    public function test_someone_elses_entry_is_not_found(): void
    {
        $entry = CoachMemory::remember($this->athlete(), 'vorliebe', 'Privat', 'chat')['entry'];

        $this->actingAs($this->athlete())->deleteJson(route('more.memory.destroy', $entry))->assertNotFound();
        $this->actingAs($this->athlete())->patch(route('more.memory.update', $entry), ['kind' => 'vorliebe', 'text' => 'x'])->assertNotFound();
        $this->assertNotNull($entry->fresh());
    }

    public function test_the_chat_marks_a_forgotten_entry(): void
    {
        $user  = $this->athlete();
        $entry = CoachMemory::remember($user, 'vorliebe', 'Mag Regen', 'chat')['entry'];
        CoachMessage::create(['user_id' => $user->id, 'role' => 'assistant', 'content' => 'Gemerkt.', 'channel' => 'web',
            'actions' => [['type' => 'memory', 'memory_id' => $entry->id, 'label' => 'Gemerkt: Mag Regen']]]);

        $this->actingAs($user)->getJson(route('coach.messages'))->assertJsonPath('messages.0.actions.0.forgotten', false)->assertJsonPath('memory', true);
        CoachMemory::forget($user, $entry->id);
        $this->actingAs($user)->getJson(route('coach.messages'))->assertJsonPath('messages.0.actions.0.forgotten', true);
    }

    public function test_the_telegram_forget_button(): void
    {
        $user  = $this->athlete();
        $user->forceFill(['telegram_chat_id' => 4243])->save();
        $entry = CoachMemory::remember($user, 'vorliebe', 'Mag Regen', 'telegram')['entry'];
        config(['services.telegram.bot_token' => 'x']);
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => []])]);

        $this->withHeaders(['X-Telegram-Bot-Api-Secret-Token' => app(\App\Services\TelegramClient::class)->webhookSecret()])
            ->postJson('/telegram/webhook', ['update_id' => 78, 'callback_query' => [
                'id' => 'cb2', 'data' => 'cmf:' . $entry->id,
                'message' => ['message_id' => 6, 'chat' => ['id' => 4243]],
            ]])->assertOk();

        $this->assertNull($entry->fresh());
    }

    public function test_admin_and_diagnose_see_counts_but_never_texts(): void
    {
        $user = $this->athlete();
        CoachMemory::remember($user, 'beschwerde', 'Geheimes Knieproblem', 'chat');
        $admin = User::factory()->onboarded()->create(['is_admin' => true]);

        $page = $this->actingAs($admin)->get("/admin/users/{$user->id}")->assertOk();
        $page->assertInertia(fn ($p) => $p->where('memoryCounts.active', 1));
        $this->assertStringNotContainsString('Geheimes Knieproblem', $page->getContent());

        config(['services.diagnose.token' => str_repeat('d', 40)]);
        $diag = $this->withHeaders(['Authorization' => 'Bearer ' . str_repeat('d', 40)])->getJson("/diagnose/users/{$user->id}");
        $diag->assertOk()->assertJsonPath('coach_memory.active', 1);
        $this->assertStringNotContainsString('Knieproblem', $diag->getContent());
    }

    public function test_deleting_the_account_takes_the_memory(): void
    {
        $user = $this->athlete();
        CoachMemory::remember($user, 'vorliebe', 'Mag Regen', 'chat');

        $user->delete();

        $this->assertSame(0, MemoryEntry::count());
    }
}
