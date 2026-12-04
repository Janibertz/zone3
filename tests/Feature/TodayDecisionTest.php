<?php

namespace Tests\Feature;

use App\Models\Event;
use App\Models\RunnerProfile;
use App\Models\TrainingPlan;
use App\Models\TrainingSession;
use App\Models\User;
use App\Services\AI\CoachChatService;
use App\Services\LiveActivity\LiveActivityService;
use App\Services\Plan\TrainingToday;
use App\Services\TelegramBriefing;
use App\Services\Widget\WidgetPayload;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Was heute ansteht, entscheidet eine Stelle: `TrainingToday::decide()`
 * (04.12.2026, Paket 2 der Plattform-Analyse, Etappe 4). Die Reihenfolge
 * Pause → Einheiten → Ruhetag → fester Termin → Tagesvorschlag → nichts
 * stand vorher je einmal in Live Activity, Telegram, Coach-Kontext und
 * Widget.
 *
 * Heute ist Mittwoch, 02.12.2026.
 */
class TodayDecisionTest extends TestCase
{
    use RefreshDatabase;

    private const TODAY = '2026-12-02';

    /** @var list<array> */
    private array $requests = [];

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(self::TODAY . ' 09:00:00');
        CarbonImmutable::setTestNow(self::TODAY . ' 09:00:00');
        config(['services.openai.api_key' => 'test']);
        $this->withoutVite();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    /** Ein Athlet ohne Plan (oder mit Plan ab dem 14.12.), jeden Tag verfügbar. */
    private function athlete(array $profile = [], bool $planLater = false, array $fixed = []): User
    {
        $user = User::factory()->onboarded()->create(['name' => 'Jan Test']);
        $week = [];
        foreach (['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'] as $d) {
            $week[$d] = ['available' => true, 'duration_min' => 90] + (isset($fixed[$d]) ? ['fixed' => $fixed[$d]] : []);
        }
        RunnerProfile::create(['user_id' => $user->id, 'threshold_speed' => 4.3, 'weekly_availability' => $week] + $profile);

        if ($planLater) {
            $event = Event::create(['user_id' => $user->id, 'name' => 'HM', 'event_date' => '2027-04-11', 'race_distance' => 'half_marathon', 'priority' => 'A', 'plan_start_date' => '2026-12-14']);
            TrainingPlan::create(['user_id' => $user->id, 'event_id' => $event->id, 'sessions' => [], 'is_active' => true]);
        }

        return $user->fresh();
    }

    private function suggestion(array $extra = []): array
    {
        return [
            'recommendation_date'  => self::TODAY,
            'today_recommendation' => json_encode(['type' => 'easy_run', 'title' => 'Lockerer Erhalt-Lauf', 'distance_km' => 5.7, 'duration_min' => 30, 'zone' => 2, 'intensity' => 'low']),
        ] + $extra;
    }

    private function unit(User $user, string $type, string $status = 'planned', array $extra = []): TrainingSession
    {
        return TrainingSession::create($extra + [
            'user_id' => $user->id, 'description' => '', 'planned_date' => self::TODAY, 'type' => $type,
            'title' => ucfirst($type), 'intensity' => 'low', 'status' => $status, 'sort_order' => 1, 'duration_min' => 40,
        ]);
    }

    private function kind(User $user): string
    {
        return app(TrainingToday::class)->decide($user->fresh())['kind'];
    }

    private function coachPrompt(User $user): string
    {
        $this->requests = [];
        Http::fake(['api.openai.com/v1/chat/completions' => function (Request $r) {
            $this->requests[] = $r->data();

            return Http::response([
                'choices' => [['message' => ['role' => 'assistant', 'content' => 'Alles klar.'], 'finish_reason' => 'stop']],
                'usage'   => ['prompt_tokens' => 50, 'completion_tokens' => 20, 'total_tokens' => 70],
            ]);
        }]);
        app(CoachChatService::class)->chatWithCoachTools($user->fresh(), [], 'Was steht heute an?');

        return $this->requests[0]['instructions'] ?? $this->requests[0]['messages'][0]['content'];
    }

    /** Was Widget, Live Activity, Telegram und Coach über heute sagen. */
    private function views(User $user): array
    {
        $user   = $user->fresh();
        $widget = app(WidgetPayload::class)->build($user);

        return [
            'widget_items'      => collect($widget['days'])->firstWhere('date', self::TODAY)['items'] ?? [],
            'widget_suggestion' => $widget['suggestion'],
            'live'              => app(LiveActivityService::class)->state($user, CarbonImmutable::today()),
            'telegram'          => app(TelegramBriefing::class)->today($user),
            'coach'             => $this->coachPrompt($user),
        ];
    }

    // ── Die Reihenfolge ──────────────────────────────────────────────────

    public function test_the_order_of_the_decision(): void
    {
        // Nichts.
        $user = $this->athlete();
        $this->assertSame(TrainingToday::KIND_NONE, $this->kind($user));

        // Der gespeicherte Tagesvorschlag.
        $user->runnerProfile->update($this->suggestion());
        $this->assertSame(TrainingToday::KIND_SUGGESTION, $this->kind($user));

        // Ein Ruhetag im Kalender schlägt ihn.
        $rest = $this->unit($user, 'rest');
        $this->assertSame(TrainingToday::KIND_REST, $this->kind($user));

        // Eine Einheit schlägt den Ruhetag; eine ausgelassene zählt nicht.
        $run = $this->unit($user, 'easy_run', 'skipped');
        $this->assertSame(TrainingToday::KIND_REST, $this->kind($user));
        $run->update(['status' => 'planned']);
        $this->assertSame(TrainingToday::KIND_SESSIONS, $this->kind($user));
        $this->assertSame($run->id, app(TrainingToday::class)->decide($user->fresh())['lead']->id);

        // Die Pause schlägt alles.
        $user->runnerProfile->update(['training_paused_until' => '2026-12-05']);
        $decision = app(TrainingToday::class)->decide($user->fresh());
        $this->assertSame(TrainingToday::KIND_PAUSE, $decision['kind']);
        $this->assertNull($decision['suggestion']);
        $rest->delete();
    }

    public function test_the_fixed_appointment_comes_before_the_suggestion(): void
    {
        $user = $this->athlete($this->suggestion(), planLater: true, fixed: ['wednesday' => ['type' => 'interval', 'label' => 'Laufclub', 'duration_min' => 75]]);

        $decision = app(TrainingToday::class)->decide($user);
        $this->assertSame(TrainingToday::KIND_APPOINTMENT, $decision['kind']);
        $this->assertNull($decision['suggestion']);

        $v = $this->views($user);
        $this->assertSame('Laufclub', collect($v['widget_items'])->firstWhere('lead', true)['title']);
        $this->assertSame('Laufclub', $v['live']['title']);
        $this->assertStringContainsString('Laufclub', $v['telegram']);
        $this->assertStringNotContainsString('Vorschlag für heute', $v['telegram']);
    }

    // ── Der Tagesvorschlag ───────────────────────────────────────────────

    public function test_the_stored_suggestion_is_the_same_everywhere(): void
    {
        $user = $this->athlete($this->suggestion());

        $v = $this->views($user);
        $this->assertSame('Lockerer Erhalt-Lauf', $v['widget_suggestion']['title']);
        $this->assertSame('Lockerer Erhalt-Lauf', $v['live']['title']);
        $this->assertSame('Vorschlag vom Coach', $v['live']['foot']);
        $this->assertStringContainsString('Vorschlag für heute: Lockerer Erhalt-Lauf', $v['telegram']);
        $this->assertStringContainsString('Lockerer Erhalt-Lauf', $v['coach']);
    }

    public function test_a_day_the_athlete_emptied_shows_no_suggestion_anywhere(): void
    {
        // „Heute steht nichts an“: die letzte eingeplante Einheit ohne Plan
        // gelöscht. Heute zeigte dann keinen Vorschlag mehr — Widget, Live
        // Activity, Telegram und Coach zeigten den gespeicherten weiter.
        $user = $this->athlete($this->suggestion(['today_cleared_on' => self::TODAY]));

        $this->assertSame(TrainingToday::KIND_NONE, $this->kind($user));
        $this->actingAs($user)->getJson(route('ai.recommendation.today'))->assertOk()
            ->assertJsonPath('recommendation', null)
            ->assertJsonPath('cleared', true);

        $v = $this->views($user);
        $this->assertNull($v['widget_suggestion']);
        $this->assertNull($v['live']);
        $this->assertStringNotContainsString('Lockerer Erhalt-Lauf', $v['telegram']);
        $this->assertStringNotContainsString('Lockerer Erhalt-Lauf', $v['coach']);
        $this->assertStringContainsString('HEUTIGES TRAINING: Kein Training geplant.', $v['coach']);
        // Auch das Werkzeug des Coaches nennt ihn nicht (Eval 31 fiel daran durch).
        $plan = app(\App\Services\Coach\CoachTools::class)->execute($user->fresh(), 'get_plan', ['from' => self::TODAY, 'to' => self::TODAY]);
        $this->assertStringNotContainsString('Erhalt-Lauf', $plan['message']);

        // „Doch einen Vorschlag holen“ bringt ihn überall zurück.
        $user->runnerProfile->update(['today_cleared_on' => null]);
        $v = $this->views($user);
        $this->assertSame('Lockerer Erhalt-Lauf', $v['widget_suggestion']['title']);
        $this->assertSame('Lockerer Erhalt-Lauf', $v['live']['title']);
        $this->assertStringContainsString('Lockerer Erhalt-Lauf', $v['coach']);
        $plan = app(\App\Services\Coach\CoachTools::class)->execute($user->fresh(), 'get_plan', ['from' => self::TODAY, 'to' => self::TODAY]);
        $this->assertStringContainsString('Erhalt-Lauf', $plan['message']);
    }

    public function test_yesterdays_emptied_day_does_not_hide_todays_suggestion(): void
    {
        $user = $this->athlete($this->suggestion(['today_cleared_on' => '2026-12-01']));

        $this->assertSame(TrainingToday::KIND_SUGGESTION, $this->kind($user));
    }

    public function test_a_rest_day_in_the_calendar_beats_the_suggestion_everywhere(): void
    {
        $user = $this->athlete($this->suggestion());
        $this->unit($user, 'rest', 'planned', ['title' => 'Ruhetag', 'pinned_at' => now()]);

        $v = $this->views($user);
        $this->assertNull($v['live']);
        $this->assertStringContainsString('Heute: Ruhetag', $v['telegram']);
        $this->assertSame('rest', collect($v['widget_items'])->firstWhere('lead', true)['type']);
    }

    // ── Eine Stelle ──────────────────────────────────────────────────────

    public function test_the_views_ask_the_decision(): void
    {
        $read = fn (string $path) => file_get_contents(app_path($path));

        $this->assertStringContainsString('->decide(', $read('Services/LiveActivity/LiveActivityService.php'));
        $this->assertStringContainsString('->decide(', $read('Services/TelegramBriefing.php'));
        $this->assertStringContainsString('->decide(', $read('Services/Today/TodayView.php'));
        // Den gespeicherten Vorschlag liest nur noch TrainingToday — und
        // AIController, der ihn schreibt (die Diagnose zeigt ihn roh).
        $owners = ['app/Services/Plan/TrainingToday.php', 'app/Http/Controllers/AIController.php', 'app/Http/Controllers/Diagnose/DiagnoseController.php'];
        $found  = [];
        foreach ((new \Symfony\Component\Finder\Finder)->files()->in(app_path())->name('*.php') as $file) {
            $path = \Illuminate\Support\Str::after($file->getRealPath(), base_path() . '/');
            if (! in_array($path, $owners, true) && preg_match('/json_decode\([^)]*today_recommendation/', $file->getContents())) {
                $found[] = $path;
            }
        }
        $this->assertSame([], $found, 'Diese Dateien lesen den Tagesvorschlag selbst — TrainingToday::storedSuggestion() benutzen.');
    }
}
