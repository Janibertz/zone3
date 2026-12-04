<?php

namespace Tests\Feature;

use App\Models\Event;
use App\Models\RunnerProfile;
use App\Models\TrainingPlan;
use App\Models\TrainingSession;
use App\Models\User;
use App\Services\AI\CoachChatService;
use App\Services\CalendarFeed;
use App\Services\Coach\CoachTools;
use App\Services\Plan\TrainingWeek;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Symfony\Component\Finder\Finder;
use Tests\TestCase;

/**
 * „Welche Einheiten gelten für diesen Athleten?“ — eine Abfrage
 * (`TrainingSession::currentFor()`, 04.12.2026, Paket 2 der Plattform-Analyse):
 * die des aktiven Plans und die eingeplanten ohne Plan. Vorher stand die
 * Bedingung zwölfmal im Code, und drei Ansichten hatten eine andere:
 * das Kalender-Abo (nur aktiver Plan), der Coach-Kontext und `get_plan`
 * (alles, auch alte Pläne und Ausgelassenes).
 *
 * Heute ist Mittwoch, 02.12.2026.
 */
class CurrentSessionsTest extends TestCase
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
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    /**
     * Ein Athlet mit aktivem Plan, einem alten abgeschalteten Plan und je
     * einer Einheit: im Plan, ohne Plan, im alten Plan.
     *
     * @return array{0: User, 1: TrainingPlan, 2: TrainingPlan}
     */
    private function athlete(bool $withPlan = true): array
    {
        $user = User::factory()->onboarded()->create(['calendar_token' => Str::random(48)]);
        RunnerProfile::create(['user_id' => $user->id]);
        $event = Event::create(['user_id' => $user->id, 'name' => 'HM', 'event_date' => '2027-04-11', 'race_distance' => 'half_marathon', 'priority' => 'A']);
        $old   = TrainingPlan::create(['user_id' => $user->id, 'event_id' => $event->id, 'sessions' => [], 'is_active' => false]);
        $plan  = TrainingPlan::create(['user_id' => $user->id, 'event_id' => $event->id, 'sessions' => [], 'is_active' => $withPlan]);

        return [$user->fresh(), $plan, $old];
    }

    private function unit(User $user, ?TrainingPlan $plan, string $date, string $title, string $status = 'planned', string $type = 'easy_run'): TrainingSession
    {
        static $order = 0;

        return TrainingSession::create([
            'user_id' => $user->id, 'training_plan_id' => $plan?->id, 'event_id' => $plan?->event_id, 'description' => '',
            'planned_date' => $date, 'type' => $type, 'title' => $title, 'intensity' => 'low',
            'status' => $status, 'sort_order' => ++$order, 'duration_min' => 45, 'distance_km' => 8,
        ]);
    }

    // ── Die Abfrage selbst ───────────────────────────────────────────────

    public function test_active_plan_and_planless_count_an_old_plan_never(): void
    {
        [$user, $plan, $old] = $this->athlete();
        $this->unit($user, $plan, self::TODAY, 'Im Plan');
        $this->unit($user, null, self::TODAY, 'Ohne Plan');
        $this->unit($user, $old, self::TODAY, 'Alter Plan');

        $stranger = User::factory()->onboarded()->create();
        $this->unit($stranger, null, self::TODAY, 'Fremd');

        $titles = fn ($q) => $q->orderBy('id')->pluck('title')->all();

        $this->assertSame(['Im Plan', 'Ohne Plan'], $titles(TrainingSession::currentFor($user)));
        // Mit der Konto-ID dasselbe (Import, Aktivitätsseite).
        $this->assertSame(['Im Plan', 'Ohne Plan'], $titles(TrainingSession::currentFor($user->id)));
        // Und TrainingWeek liest dieselbe Abfrage.
        $this->assertSame(['Im Plan', 'Ohne Plan'], $titles(app(TrainingWeek::class)->query($user)));
    }

    public function test_without_an_active_plan_only_planless_sessions_count(): void
    {
        [$user, $plan, $old] = $this->athlete(withPlan: false);
        $this->unit($user, $plan, self::TODAY, 'Abgeschaltet');
        $this->unit($user, $old, self::TODAY, 'Alter Plan');
        $this->unit($user, null, self::TODAY, 'Ohne Plan');

        $this->assertSame(['Ohne Plan'], TrainingSession::currentFor($user)->pluck('title')->all());
        $this->assertSame(['Ohne Plan'], TrainingSession::currentFor($user->id)->pluck('title')->all());
    }

    public function test_the_condition_is_written_in_one_place(): void
    {
        // Wer „aktiver Plan oder ohne Plan“ noch einmal von Hand schreibt,
        // baut die nächste Ansicht, die etwas anderes zeigt. Erlaubt bleiben
        // Stellen, die ausdrücklich NUR Einheiten ohne Plan meinen.
        $onlyPlanless = [
            'app/Models/TrainingSession.php',            // die Abfrage selbst
            'app/Services/SystemHealth.php',             // Admin: Einheiten ohne Plan auflisten
            'app/Services/SessionScheduleService.php',   // „Heute leer“ gilt nur für Einheiten ohne Plan
            'app/Http/Controllers/TrainingPlanController.php', // Planseite: die ohne Plan getrennt
        ];

        $found = [];
        foreach ((new Finder)->files()->in([app_path(), base_path('routes')])->name('*.php') as $file) {
            $path = Str::after($file->getRealPath(), base_path() . '/');
            if (in_array($path, $onlyPlanless, true)) {
                continue;
            }
            if (preg_match('/[wW]hereNull\(\s*[\'"](?:training_sessions\.)?training_plan_id[\'"]/', $file->getContents())) {
                $found[] = $path;
            }
        }

        $this->assertSame([], $found, 'Diese Dateien fragen „ohne Plan“ von Hand ab — TrainingSession::currentFor() benutzen.');
    }

    // ── Kalender-Abo (B22) ───────────────────────────────────────────────

    public function test_the_calendar_feed_shows_what_the_calendar_shows(): void
    {
        [$user, $plan, $old] = $this->athlete();
        $this->unit($user, $plan, '2026-12-03', 'Im Plan');
        $this->unit($user, null, '2026-12-04', 'Builder-Workout');
        $this->unit($user, $old, '2026-12-05', 'Alter Plan');
        $this->unit($user, null, '2026-12-06', 'Ausgelassen ohne Plan', 'skipped');
        $this->unit($user, null, '2026-12-07', 'Ruhetag ohne Plan', 'planned', 'rest');

        $ics = app(CalendarFeed::class)->build($user);

        $this->assertStringContainsString('SUMMARY:Im Plan', $ics);
        $this->assertStringContainsString('SUMMARY:Builder-Workout', $ics);
        $this->assertStringNotContainsString('Alter Plan', $ics);
        $this->assertStringNotContainsString('Ausgelassen ohne Plan', $ics);
        $this->assertStringNotContainsString('Ruhetag ohne Plan', $ics);
    }

    public function test_the_calendar_feed_works_without_a_plan(): void
    {
        // Vorher: ohne aktiven Plan war das Abo leer, auch wenn der Coach
        // oder der Builder etwas eingeplant hatte.
        [$user] = $this->athlete(withPlan: false);
        $this->unit($user, null, '2026-12-04', 'Vom Coach eingeplant');

        $ics = $this->get(route('calendar-feed.show', $user->calendar_token))->assertOk()->getContent();

        $this->assertStringContainsString('SUMMARY:Vom Coach eingeplant', $ics);
    }

    // ── Coach (B5) ───────────────────────────────────────────────────────

    private function prompt(User $user): string
    {
        Http::fake(['api.openai.com/v1/chat/completions' => function (Request $r) {
            $this->requests[] = $r->data();

            return Http::response([
                'choices' => [['message' => ['role' => 'assistant', 'content' => 'Alles klar.'], 'finish_reason' => 'stop']],
                'usage'   => ['prompt_tokens' => 50, 'completion_tokens' => 20, 'total_tokens' => 70],
            ]);
        }]);

        app(CoachChatService::class)->chatWithCoachTools($user, [], 'Was steht an?');

        return $this->requests[0]['instructions'] ?? $this->requests[0]['messages'][0]['content'];
    }

    public function test_the_coach_sees_only_planned_sessions_in_the_next_days(): void
    {
        // In einer Pause standen die ausgelassenen Einheiten als „Nächste 7
        // Tage“ im Kontext, dazu Überbleibsel alter Pläne.
        [$user, $plan, $old] = $this->athlete();
        $this->unit($user, $plan, '2026-12-03', 'Schwelle ausgelassen', 'skipped', 'tempo_run');
        $next    = $this->unit($user, $plan, '2026-12-04', 'Lockerer Lauf');
        $builder = $this->unit($user, null, '2026-12-05', 'Builder 6×800', 'planned', 'interval');
        $this->unit($user, $old, '2026-12-06', 'Alter Plan Longrun', 'planned', 'long_run');

        $prompt = $this->prompt($user);

        $this->assertStringContainsString("[ID:{$next->id}] Lockerer Lauf", $prompt);
        $this->assertStringContainsString("[ID:{$builder->id}] Builder 6×800", $prompt);
        $this->assertStringNotContainsString('Schwelle ausgelassen', $prompt);
        $this->assertStringNotContainsString('Alter Plan Longrun', $prompt);
    }

    public function test_the_coach_sees_todays_sessions_like_heute_does(): void
    {
        [$user, $plan, $old] = $this->athlete();
        $run   = $this->unit($user, $plan, self::TODAY, 'Lockerer Lauf');
        $extra = $this->unit($user, null, self::TODAY, 'Rumpf eingeplant', 'planned', 'core');
        $this->unit($user, $old, self::TODAY, 'Alter Plan Tempo', 'planned', 'tempo_run');

        $prompt = $this->prompt($user);

        $this->assertStringContainsString('HEUTE (2 Einheiten', $prompt);
        $this->assertStringContainsString("[ID:{$run->id}]", $prompt);
        $this->assertStringContainsString("[ID:{$extra->id}]", $prompt);
        $this->assertStringNotContainsString('Alter Plan Tempo', $prompt);
    }

    public function test_get_plan_shows_what_counts_from_today_and_history_before(): void
    {
        [$user, $plan, $old] = $this->athlete();
        $history = $this->unit($user, $old, '2026-11-25', 'Früherer Plan, gelaufen', 'completed');
        $today   = $this->unit($user, $plan, self::TODAY, 'Im Plan');
        $builder = $this->unit($user, null, '2026-12-04', 'Builder-Workout');
        $stale   = $this->unit($user, $old, '2026-12-05', 'Alter Plan, noch offen');
        $this->unit($user, $plan, '2026-12-06', 'Ausgelassen', 'skipped');

        $result = app(CoachTools::class)->execute($user, 'get_plan', ['from' => '2026-11-20', 'to' => '2026-12-10']);
        $ids    = array_column(json_decode($result['message'], true)['sessions'], 'id');

        // Was vorbei ist, bleibt Verlauf — auch aus einem früheren Plan.
        $this->assertSame([$history->id, $today->id, $builder->id], $ids);
        $this->assertNotContains($stale->id, $ids);
    }
}
