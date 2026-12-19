<?php

namespace Tests\Feature;

use App\Models\Event;
use App\Models\User;
use App\Services\AI\TrainingPlanGenerator;
use App\Services\PlanContextBuilder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Der Weg vom Kontext bis zum fertigen Plan, einmal komplett durchlaufen.
 *
 * Diese Strecke war bis hierher voellig ungetestet: Fehler darin zeigten
 * sich erst als "Der Coach konnte gerade keinen Plan erstellen" — die
 * Meldung, mit der der Job jede Exception abfaengt.
 */
class PlanGenerationSmokeTest extends TestCase
{
    use RefreshDatabase;

    private function athlete(): User
    {
        $user = User::factory()->create(['onboarding_completed_at' => now()]);

        $user->runnerProfile()->create([
            'threshold_speed'      => 5.5,
            'threshold_heart_rate' => 165,
            'max_heart_rate'       => 190,
            'weekly_availability'  => collect(['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'])
                ->mapWithKeys(fn ($d) => [$d => ['available' => true, 'duration_min' => 90]])
                ->all(),
        ]);

        return $user->refresh();
    }

    private function event(User $user, string $distance = 'half_marathon'): Event
    {
        return Event::create([
            'user_id'             => $user->id,
            'name'                => 'Testrennen',
            'event_date'          => now()->addDays(60),
            'race_distance'       => $distance,
            'priority'            => 'A',
            'target_time_hours'   => 1,
            'target_time_minutes' => 45,
        ]);
    }

    private function fakeReply(array $sessions): void
    {
        Http::fake([
            'api.openai.com/*' => Http::response([
                'choices' => [[
                    'message'       => ['content' => json_encode($sessions)],
                    'finish_reason' => 'stop',
                ]],
                'usage' => ['prompt_tokens' => 100, 'completion_tokens' => 50, 'total_tokens' => 150],
            ]),
        ]);
    }

    public function test_a_plan_can_be_generated_end_to_end(): void
    {
        $user  = $this->athlete();
        $event = $this->event($user);

        $this->fakeReply([[
            'date'         => now()->toDateString(),
            'type'         => 'easy_run',
            'title'        => 'Lockerer Lauf',
            'description'  => 'Ruhig in Zone 2.',
            'distance_km'  => 8,
            'duration_min' => 45,
            'pace_target'  => '6:00-6:30',
            'zone'         => 2,
            'intensity'    => 'low',
        ]]);

        $context = app(PlanContextBuilder::class)->build($user, $event);
        $result  = app(TrainingPlanGenerator::class)
            ->withCoach(null)
            ->forUser($user->id)
            ->generateEventTrainingPlan($context);

        $this->assertIsArray($result);
        $this->assertNotEmpty($result);
    }

    /**
     * Der Plan-Prompt nennt keine Zahl ein zweites Mal, die das Gerüst
     * schon festlegt. Jans Prompt vom 29.10.2026 hatte rund 26.000 Zeichen
     * und widersprach sich: „kein Long Run" neben 20 km, „TSB frisch: Umfang
     * erhöhen" neben der Pause, drei Zielzeiten für dasselbe Rennen.
     */
    public function test_the_plan_prompt_leaves_the_numbers_to_the_skeleton(): void
    {
        $user  = $this->athlete();
        $event = $this->event($user);
        // Einträge im Gedächtnis: ein uralter, der nicht mehr gilt, und zwei
        // fast gleiche, die zu einem werden.
        \App\Models\MemoryEntry::create(['user_id' => $user->id, 'kind' => 'beschwerde', 'text' => 'Uralte Rückmeldung',
            'source' => 'chat', 'valid_until' => now()->subMonths(6)->toDateString()]);
        \App\Services\Coach\CoachMemory::note($user, 'Hüfte zwickt', 'beschwerde', 'chat');
        \App\Services\Coach\CoachMemory::note($user, 'Hüfte zwickt', 'beschwerde', 'chat');

        $this->fakeReply([]);

        $context = app(PlanContextBuilder::class)->build($user, $event);
        app(TrainingPlanGenerator::class)->withCoach(null)->forUser($user->id)->generateEventTrainingPlan($context);

        $prompt = '';
        Http::assertSent(function ($request) use (&$prompt) {
            $prompt = collect($request['messages'] ?? [])->firstWhere('role', 'user')['content'] ?? '';

            return true;
        });

        foreach (['Leiter der langen Läufe', 'TSB', 'Wochenumfang (nur Läufe)', 'Trainingstempi nach Daniels',
                  'ANDERE RENNEVENTS', 'Vergangene Rennergebnisse', 'von heute bis zum Renntag'] as $gone) {
            $this->assertStringNotContainsString($gone, $prompt);
        }

        $this->assertStringContainsString('VERBINDLICHES WOCHENGERÜST', $prompt);
        $this->assertStringContainsString('Zielzeit 1:45 Std', $prompt);
        $this->assertStringNotContainsString('Uralte Rückmeldung', $prompt);
        $this->assertSame(1, substr_count($prompt, 'Hüfte zwickt'));
        // Das Fenster hat seit 08.12.2026 2 bis 14 Tage (gefragte Wochen), also
        // zählt die Grenze je Tag und nicht für den ganzen Prompt. Gemessen am
        // 14.12.2026: rund 7.500 Zeichen fest und 270 je Tag (8 Tage 9.657,
        // 14 Tage 11.274). Die alte Grenze (6.000 + 430 je Tag) rechnete den
        // festen Teil zu klein und fiel sonntags um, wenn das Fenster nur acht
        // Tage hat, aber zwei Wochen berührt.
        $days = (int) $context->windowFrom->diffInDays($context->windowTo) + 1;
        $this->assertLessThan(8000 + 320 * $days, mb_strlen($prompt));
    }

    /**
     * Die Zielzeit ist seit dem Onboarding in vier Schritten freiwillig
     * (05.12.2026). Ohne sie stand „Zielzeit 0 Min“ im Prompt.
     */
    public function test_a_race_without_a_target_time_is_named_as_such(): void
    {
        $user  = $this->athlete();
        $event = $this->event($user);
        $event->update(['target_time_hours' => 0, 'target_time_minutes' => 0]);

        $this->fakeReply([]);

        $context = app(PlanContextBuilder::class)->build($user, $event->fresh());
        app(TrainingPlanGenerator::class)->withCoach(null)->forUser($user->id)->generateEventTrainingPlan($context);

        $prompt = '';
        Http::assertSent(function ($request) use (&$prompt) {
            $prompt = collect($request['messages'] ?? [])->firstWhere('role', 'user')['content'] ?? '';

            return true;
        });

        $this->assertStringContainsString('ohne Zielzeit', $prompt);
        $this->assertStringNotContainsString('Zielzeit 0 Min', $prompt);
        $this->assertStringNotContainsString('Es gilt diese Zielzeit', $prompt);
    }

    /** Plan ohne Rennen: der Prompt spricht vom Block, nicht von einem Renntag. */
    public function test_an_open_goal_prompt_names_the_block_and_the_test(): void
    {
        $user  = $this->athlete();
        $event = Event::create(array_merge(
            Event::openAttributes('speed', '5km', true),
            ['user_id' => $user->id],
        ));

        $this->fakeReply([]);

        $context = app(PlanContextBuilder::class)->build($user, $event);
        app(TrainingPlanGenerator::class)->withCoach(null)->forUser($user->id)->generateEventTrainingPlan($context);

        $prompt = '';
        Http::assertSent(function ($request) use (&$prompt) {
            $prompt = collect($request['messages'] ?? [])->firstWhere('role', 'user')['content'] ?? '';

            return true;
        });

        $this->assertStringContainsString('Schneller werden', $prompt);
        $this->assertStringContainsString('5-km-Test', $prompt);
        $this->assertStringNotContainsString('Zielzeit 0:00', $prompt);
    }

    /**
     * Der Coach-Chat ruft OpenAI mit Werkzeugen auf und ging deshalb einen
     * eigenen Weg am Transport vorbei — beim Zerlegen fiel ihm dabei der
     * Zugangsschluessel weg, ohne dass ein Test es gemerkt haette.
     */
    public function test_the_coach_chat_reaches_the_api(): void
    {
        $user = $this->athlete();

        Http::fake([
            'api.openai.com/*' => Http::response([
                'choices' => [[
                    'message'       => ['content' => 'Alles klar, viel Erfolg!'],
                    'finish_reason' => 'stop',
                ]],
                'usage' => ['prompt_tokens' => 80, 'completion_tokens' => 20, 'total_tokens' => 100],
            ]),
        ]);

        $result = app(\App\Services\AI\CoachChatService::class)
            ->forUser($user->id)
            ->chatWithCoachTools($user, [], 'Wie läuft es?');

        $this->assertSame('Alles klar, viel Erfolg!', $result['reply']);
    }

    /** Der Backyard-Zweig baut einen voellig anderen Prompt. */
    public function test_the_backyard_branch_also_works(): void
    {
        $user  = $this->athlete();
        $event = $this->event($user, 'backyard_ultra');
        $event->update(['target_yards' => 24]);

        $this->fakeReply([[
            'date'         => now()->toDateString(),
            'type'         => 'time_on_feet',
            'title'        => 'Lockere Stunde',
            'description'  => 'Sehr ruhig.',
            'distance_km'  => 9,
            'duration_min' => 60,
            'pace_target'  => '7:00',
            'zone'         => 2,
            'intensity'    => 'low',
        ]]);

        $context = app(PlanContextBuilder::class)->build($user, $event->refresh());
        $result  = app(TrainingPlanGenerator::class)
            ->forUser($user->id)
            ->generateEventTrainingPlan($context);

        $this->assertIsArray($result);
    }
}
