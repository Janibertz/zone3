<?php

namespace Tests\Feature;

use App\Models\Activity;
use App\Models\RunnerProfile;
use App\Models\User;
use App\Services\TrainingLoadService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * Form ohne Alltag und die Form-Karte in Worten (05.12.2026, Jan).
 *
 * Gehen, kurze Wanderungen und kurze Wege mit dem Rad
 * ({@see Activity::isEveryday()}) zählten als Training: bei Jan kamen 17 %
 * der Belastung aus sechs Wochen vom Gehen. Und die Karte zeigte drei
 * einzeln gerundete Zahlen (24 − 19 = „+6“) unter einem Etikett, das niemand
 * erklärte.
 */
class FormCardTest extends TestCase
{
    use RefreshDatabase;

    private int $seq = 700000;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-05 12:00'); // ein Samstag
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function athlete(): User
    {
        $user = User::factory()->onboarded()->create();
        RunnerProfile::updateOrCreate(['user_id' => $user->id], ['threshold_speed' => 4.5, 'threshold_heart_rate' => 170]);

        return $user->fresh();
    }

    private function add(User $user, string $type, float $km, int $minutes, string $date, array $attrs = []): Activity
    {
        return Activity::create(array_merge([
            'user_id' => $user->id, 'garmin_activity_id' => $this->seq++, 'source' => Activity::SOURCE_GARMIN,
            'name' => $type, 'type' => $type,
            'distance' => $km * 1000, 'moving_time' => $minutes * 60, 'elapsed_time' => $minutes * 60,
            'average_speed' => $km > 0 ? $km * 1000 / ($minutes * 60) : 0,
            'start_date' => Carbon::parse($date),
        ], $attrs));
    }

    /** Sechs Wochen mit drei Läufen je Woche: genug Verlauf für eine Aussage. */
    private function sixWeeksOfRuns(User $user): void
    {
        for ($week = 0; $week < 7; $week++) {
            foreach ([1, 3, 5] as $offset) {
                $this->add($user, 'Run', 8, 44, now()->subDays($week * 7 + $offset)->format('Y-m-d') . ' 07:00');
            }
        }
    }

    private function load(User $user): array
    {
        return app(TrainingLoadService::class)->calculate($user->id);
    }

    private function card(float $ctl, float $atl, ?float $before, bool $enough = true): array
    {
        $method = new \ReflectionMethod(TrainingLoadService::class, 'card');

        return $method->invoke(app(TrainingLoadService::class), $ctl, $atl, $before, $enough);
    }

    // ── Alltag zählt nicht ──────────────────────────────────────────────────

    public function test_walks_short_hikes_and_short_rides_do_not_count(): void
    {
        $user = $this->athlete();
        $this->sixWeeksOfRuns($user);
        $training = $this->load($user);

        // Der Alltag aus Jans Liste: Spaziergänge, der Weg zur Arbeit, eine kurze Wanderung.
        for ($day = 0; $day < 30; $day++) {
            $this->add($user, 'Walk', 4, 50, now()->subDays($day)->format('Y-m-d') . ' 12:30', ['average_heartrate' => 96]);
        }
        $this->add($user, 'Ride', 3.2, 14, now()->subDays(2)->format('Y-m-d') . ' 08:00');
        $this->add($user, 'EBikeRide', 4.9, 16, now()->subDays(4)->format('Y-m-d') . ' 08:00');
        $this->add($user, 'Hike', 3, 45, now()->subDays(6)->format('Y-m-d') . ' 15:00');

        $withEveryday = $this->load($user);

        $this->assertSame($training['ctl'], $withEveryday['ctl']);
        $this->assertSame($training['atl'], $withEveryday['atl']);
        $this->assertSame($training['card'], $withEveryday['card']);
    }

    /** Die Grenze ist die der Aktivitätenliste: eine lange Wanderung, eine echte Fahrt und die Rolle sind Training. */
    public function test_long_hikes_real_rides_and_the_trainer_still_count(): void
    {
        foreach ([
            ['Hike', 9, 120],
            ['Ride', 30, 70],
            ['VirtualRide', 0, 45],
            ['Ride', 0, 45],   // Spinning ohne Sensor: keine Strecke, kein Weg
            ['Swim', 1.5, 40],
        ] as [$type, $km, $minutes]) {
            $user = $this->athlete();
            $this->sixWeeksOfRuns($user);
            $before = $this->load($user)['atl'];

            $this->add($user, $type, $km, $minutes, now()->subDay()->format('Y-m-d') . ' 17:00');

            $this->assertGreaterThan($before, $this->load($user)['atl'], "{$type} mit {$km} km in {$minutes} min zählt");
        }
    }

    /** Die Readiness über den Tag zieht eine Einheit von heute ab — ein Spaziergang ist keine. */
    public function test_a_walk_today_is_no_session_of_the_day(): void
    {
        $user = $this->athlete();
        $this->add($user, 'Walk', 5, 60, now()->format('Y-m-d') . ' 08:00', ['average_heartrate' => 100]);
        $this->add($user, 'Run', 8, 44, now()->format('Y-m-d') . ' 10:00');

        $sessions = app(TrainingLoadService::class)->sessionsOn($user->id, now());

        $this->assertCount(1, $sessions);
        $this->assertSame('10:44', $sessions[0]['end']->format('H:i'));
    }

    /** „Genug Daten“ misst am ersten Training, nicht am ersten Spaziergang. */
    public function test_walks_alone_are_not_enough_history(): void
    {
        $user = $this->athlete();
        for ($day = 0; $day < 60; $day++) {
            $this->add($user, 'Walk', 4, 50, now()->subDays($day)->format('Y-m-d') . ' 12:30');
        }

        $load = $this->load($user);

        $this->assertFalse($load['enough_data']);
        $this->assertSame(0.0, $load['ctl']);
        $this->assertSame('Noch zu wenig Daten', $load['card']['word']);
    }

    // ── Die Karte in Worten ─────────────────────────────────────────────────

    /** Jans Screenshot: 24 − 19 stand als „+6“ da, weil jede Zahl einzeln gerundet wurde. */
    public function test_the_three_numbers_add_up(): void
    {
        // 24,4 − 18,5 = 5,9: einzeln gerundet stünde 24, 19 und 6 da.
        // Die Karte rechnet die Form aus den Zahlen, die dastehen.
        $card = $this->card(24.4, 18.5, 24.0);

        $this->assertSame(24, $card['fitness']);
        $this->assertSame(19, $card['fatigue']);
        $this->assertSame(5, $card['form']);
        $this->assertSame($card['fitness'] - $card['fatigue'], $card['form']);
    }

    public function test_the_word_follows_the_number_that_is_shown(): void
    {
        foreach ([
            [20, 52, 'Sehr müde',        'sehr müde',    'red'],
            [20, 50, 'Im Training',      'im Training',  'orange'],
            [20, 31, 'Im Training',      'im Training',  'orange'],
            [20, 30, 'Im Gleichgewicht', 'ausgeglichen', 'green'],
            [20, 15, 'Im Gleichgewicht', 'ausgeglichen', 'green'],
            [20, 14, 'Erholt',           'erholt',       'blue'],
            [40, 15, 'Erholt',           'erholt',       'blue'],
            [40, 14, 'Sehr ausgeruht',   'ausgeruht',    'gray'],
        ] as [$ctl, $atl, $word, $formWord, $tone]) {
            $card = $this->card($ctl, $atl, $ctl);

            $this->assertSame($word, $card['word'], "Form {$card['form']}");
            $this->assertSame($formWord, $card['form_word']);
            $this->assertSame($tone, $card['tone']);
        }
    }

    /** Der Pfeil: vier Wochen zurück, erst ab zwei Punkten und fünf Prozent. */
    public function test_the_arrow_compares_with_four_weeks_ago(): void
    {
        $this->assertSame(28, TrainingLoadService::TREND_DAYS);

        foreach ([
            [20, 17, 'up'],     // Jan am 05.12.2026
            [20, 22, 'down'],
            [20, 19, 'flat'],   // ein Punkt ist Rauschen
            [20, 21, 'flat'],
            [83, 80, 'flat'],   // drei Punkte, aber unter fünf Prozent
            [84, 80, 'up'],
            [76, 80, 'down'],
            [2, 0, 'up'],       // vor vier Wochen noch nichts
        ] as [$now, $before, $trend]) {
            $card = $this->card($now, 10, $before);

            $this->assertSame($trend, $card['trend'], "{$before} → {$now}");
            $this->assertSame($before, $card['fitness_before']);
        }
    }

    public function test_the_sentence_names_state_and_trend(): void
    {
        foreach ([
            [20, 11, 17, 'Erholt, und deine Fitness ist in vier Wochen gestiegen.'],
            [34, 22, 41, 'Erholt, aber deine Fitness ist in vier Wochen gesunken.'],
            [34, 22, 34, 'Erholt, deine Fitness hält sich.'],
            [38, 52, 33, 'Du steckst mitten im Training, und deine Fitness ist in vier Wochen gestiegen.'],
            [38, 52, 38, 'Du steckst mitten im Training, deine Fitness hält sich.'],
            [38, 52, 45, 'Müde von den letzten Tagen. Deine Fitness liegt noch unter der von vor vier Wochen.'],
            [40, 40, 35, 'Im Gleichgewicht, und deine Fitness ist in vier Wochen gestiegen.'],
            [40, 40, 40, 'Im Gleichgewicht, deine Fitness hält sich.'],
            [40, 40, 46, 'Im Gleichgewicht, aber deine Fitness ist in vier Wochen gesunken.'],
            [40, 80, 30, 'Sehr müde: du hast in den letzten Tagen deutlich mehr trainiert als gewohnt.'],
            [40, 5, 52, 'Sehr ausgeruht. Du hast zuletzt wenig trainiert, deine Fitness sinkt.'],
            [40, 5, 40, 'Sehr ausgeruht, deine Fitness hält sich.'],
            [40, 5, 30, 'Sehr ausgeruht, und deine Fitness ist in vier Wochen gestiegen.'],
        ] as [$ctl, $atl, $before, $sentence]) {
            $this->assertSame($sentence, $this->card($ctl, $atl, $before)['sentence']);
        }
    }

    /** Unter vier Wochen Verlauf: Zahlen ja, aber kein Urteil und kein Pfeil. */
    public function test_too_little_history_says_so(): void
    {
        $user = $this->athlete();
        foreach ([1, 3, 6, 9] as $back) {
            $this->add($user, 'Run', 8, 44, now()->subDays($back)->format('Y-m-d') . ' 07:00');
        }

        $card = $this->load($user)['card'];

        $this->assertSame('Noch zu wenig Daten', $card['word']);
        $this->assertSame('gray', $card['tone']);
        $this->assertNull($card['trend']);
        $this->assertNull($card['fitness_before']);
        $this->assertNull($card['form_word']);
        $this->assertStringStartsWith('Noch zu wenig Daten.', $card['sentence']);
        $this->assertSame($card['fitness'] - $card['fatigue'], $card['form']);
    }

    /** Aus echten Läufen: der Vergleichswert ist die Fitness am Tag vor vier Wochen. */
    public function test_the_value_of_four_weeks_ago_comes_from_the_history(): void
    {
        $user = $this->athlete();
        $this->sixWeeksOfRuns($user);

        $load = $this->load($user);
        $then = collect($load['history'])->firstWhere('date', now()->subDays(28)->toDateString());

        $this->assertNotNull($then);
        $this->assertSame((int) round($then['ctl']), $load['card']['fitness_before']);
        $this->assertSame((int) round($load['ctl']), $load['card']['fitness']);
        $this->assertSame((int) round($load['atl']), $load['card']['fatigue']);
    }

    /** Die Statistik reicht die Karte fertig an die Seite. */
    public function test_the_statistics_page_gets_the_card(): void
    {
        $user = $this->athlete();
        $this->sixWeeksOfRuns($user);

        $this->actingAs($user)->get('/statistics?tab=form')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('form.load.card.form', fn ($form) => is_int($form))
                ->where('form.load.card.sentence', fn ($s) => is_string($s) && $s !== '')
                ->has('form.load.card.word')
                ->etc());
    }

    /** Die Prompts lesen weiter die alten Wörter — ihre Legende im Plan-Prompt nennt sie. */
    public function test_the_label_for_prompts_stays(): void
    {
        $user = $this->athlete();
        $this->sixWeeksOfRuns($user);

        $this->assertContains($this->load($user)['form_label'], ['Übermüdet', 'Belastet', 'Optimal', 'Frisch', 'Ausgeruht']);
    }
}
