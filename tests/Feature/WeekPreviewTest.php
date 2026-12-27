<?php

namespace Tests\Feature;

use App\Models\Event;
use App\Models\RunnerProfile;
use App\Models\TrainingPlan;
use App\Models\TrainingSession;
use App\Models\User;
use App\Services\AI\CoachChatService;
use App\Services\Plan\WeekAvailability;
use App\Services\Plan\WeekPreview;
use App\Services\TelegramBriefing;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Die Wochenvorschau ab Donnerstag (Jan, 23.12.2026): ohne Modell aus dem
 * Gerüst, nur mit Vorschau-Schalter, gespeichert wird nichts am Ziel.
 */
class WeekPreviewTest extends TestCase
{
    use RefreshDatabase;

    private const THURSDAY = '2026-12-24 06:00';
    private const MONDAY   = '2026-12-28';

    protected function setUp(): void
    {
        parent::setUp();
        $this->at(self::THURSDAY);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    private function at(string $time): void
    {
        Carbon::setTestNow($time);
        CarbonImmutable::setTestNow($time);
    }

    /** @return array{0: User, 1: Event, 2: TrainingPlan} */
    private function athlete(bool $preview = true): array
    {
        $user = User::factory()->onboarded()->create(['preview_enabled' => $preview]);
        $days = [];
        foreach (['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'] as $i => $d) {
            $days[$d] = ['available' => $i !== 4, 'duration_min' => $i === 6 ? 150 : 60];
        }
        RunnerProfile::create(['user_id' => $user->id, 'threshold_speed' => 4.4, 'weekly_availability' => $days]);
        $event = Event::create([
            'user_id' => $user->id, 'name' => 'HM', 'event_date' => '2027-04-11', 'race_distance' => 'half_marathon',
            'priority' => 'A', 'target_time_hours' => 1, 'target_time_minutes' => 29, 'plan_start_date' => '2026-11-30',
        ]);
        $plan = TrainingPlan::create(['user_id' => $user->id, 'event_id' => $event->id, 'sessions' => []]);
        $plan->forceFill(['is_active' => true])->save();

        return [$user->fresh(), $event, $plan];
    }

    public function test_thursday_shows_next_week_from_the_skeleton_without_saving_to_the_goal(): void
    {
        [$user, $event] = $this->athlete();

        $current = app(WeekPreview::class)->current($user);

        $this->assertNotNull($current);
        $this->assertSame(self::MONDAY, $current['week']);
        $this->assertCount(7, $current['days']);
        $this->assertGreaterThan(0, $current['totals']['runs']);
        // Freitag ist im Raster gesperrt: Ruhe.
        $friday = collect(WeekPreview::present($current)['rows'])->firstWhere('date', '2027-01-01');
        $this->assertSame('rest', $friday['type']);
        // Der lange Lauf steht in km.
        $long = collect(WeekPreview::present($current)['rows'])->firstWhere('long', true);
        $this->assertNotNull($long);
        $this->assertStringEndsWith(' km', $long['amount']);

        $fresh = $event->fresh();
        $this->assertNull($fresh->early_recovery_week);
        $this->assertSame(self::MONDAY, $fresh->week_preview['week']);
        $this->assertSame(0, TrainingSession::where('user_id', $user->id)->count());
    }

    public function test_a_ride_next_to_a_run_keeps_its_own_purpose_and_minutes(): void
    {
        // Jans Samstag am 24.12.2026: Locker 62 min, dazu Rad 55 min. Die Zeile
        // zeigte nur den Zweck des Laufs und die Summe, das Rad hieß „Locker laufen …“.
        $item = fn (array $o) => $o + ['km' => null, 'run' => false, 'hard' => false, 'long' => false, 'note' => '', 'sport' => null];
        $preview = ['week' => self::MONDAY, 'until' => '2027-01-03', 'phase' => 'Grundlage', 'recovery' => false, 'plan_week' => null,
            'totals' => ['runs' => 1, 'run_km' => 11, 'hours' => '2:00', 'minutes' => 117, 'long_km' => null, 'long_weekday' => null, 'hard' => []],
            'days' => [['date' => '2027-01-02', 'weekday' => 'Sa', 'items' => [
                $item(['type' => 'easy_run', 'title' => 'Locker', 'minutes' => 62, 'km' => 10.9, 'run' => true]),
                $item(['type' => 'cross_training', 'sport' => 'VirtualRide', 'title' => 'Rad', 'minutes' => 55]),
            ]]]];

        $row = WeekPreview::present($preview)['rows'][0];

        $this->assertSame('Locker', $row['title']);
        $this->assertSame('ca. 60 min', $row['amount']);
        $this->assertSame(62, $row['minutes']);
        $this->assertSame(117, $row['day_minutes']);
        $this->assertSame('+ Rad · ca. 55 min', $row['note']);
        $this->assertSame('', $row['main_note']);
        $this->assertCount(1, $row['extras']);
        $this->assertSame('ca. 55 min', $row['extras'][0]['amount']);
        $this->assertStringContainsString('Rad', $row['extras'][0]['purpose']);
        $this->assertStringNotContainsString('laufen', $row['extras'][0]['purpose']);
    }

    public function test_without_the_preview_switch_there_is_no_preview(): void
    {
        [$user] = $this->athlete(preview: false);

        $this->assertNull(app(WeekPreview::class)->current($user));
        $this->actingAs($user)->get(route('events.plan.show', Event::first()))
            ->assertInertia(fn ($page) => $page->where('weekPreview', null));
    }

    public function test_before_thursday_there_is_no_preview(): void
    {
        [$user] = $this->athlete();
        $this->at('2026-12-23 12:00');

        $this->assertNull(app(WeekPreview::class)->current($user));
    }

    public function test_the_plan_page_carries_the_preview(): void
    {
        [$user, $event] = $this->athlete();

        $this->actingAs($user)->get(route('events.plan.show', $event))
            ->assertInertia(fn ($page) => $page
                ->where('weekPreview.state', 'preview')
                ->where('weekPreview.week', self::MONDAY)
                ->has('weekPreview.rows', 7));
    }

    public function test_a_written_week_is_compared_with_the_preview_and_names_the_reason(): void
    {
        [$user, $event, $plan] = $this->athlete();
        $first = app(WeekPreview::class)->current($user);
        $rows  = collect(WeekPreview::present($first)['rows']);

        // Ein lockerer Lauf, der wegfällt, und ein freier Tag, auf den er rückt.
        $moved = $rows->first(fn ($r) => $r['type'] === 'easy_run');
        $rest  = $rows->firstWhere('type', 'rest');
        $this->assertNotNull($moved);
        $this->assertNotNull($rest);

        // Sonntag: der Athlet sperrt den Tag, der Plan schreibt die Woche.
        $this->at('2026-12-27 19:05');
        $plan->update(['availability_overrides' => WeekAvailability::save(
            $plan, $user->runnerProfile->weekly_availability, CarbonImmutable::parse(self::MONDAY),
            [['date' => $moved['date'], 'available' => false]]
        )]);
        foreach ($first['days'] as $day) {
            $items = $day['date'] === $moved['date'] ? [] : $day['items'];
            if ($day['date'] === $rest['date']) {
                $items = collect($first['days'])->firstWhere('date', $moved['date'])['items'];
            }
            $items = array_values(array_filter($items, fn ($i) => $i['type'] !== 'rest'));
            if (! $items) {
                $items = [['type' => 'rest', 'sport' => null, 'minutes' => 0, 'km' => null]];
            }
            foreach ($items as $n => $item) {
                TrainingSession::create([
                    'user_id' => $user->id, 'training_plan_id' => $plan->id, 'event_id' => $event->id,
                    'planned_date' => $day['date'], 'type' => $item['type'], 'sport_type' => $item['sport'],
                    'title' => 'Einheit', 'intensity' => 'low', 'status' => 'planned', 'sort_order' => $n,
                    'duration_min' => $item['minutes'] ?: null, 'distance_km' => $item['km'],
                ]);
            }
        }

        $settled = app(WeekPreview::class)->settle($user, $event->fresh());

        $this->assertNotNull($settled);
        $this->assertCount(1, $settled['changes']);
        $change = $settled['changes'][0];
        $this->assertStringContainsString('gesperrt hast', $change['text']);
        $this->assertContains($moved['date'], $change['dates']);
        $this->assertContains($rest['date'], $change['dates']);
        $this->assertStringStartsWith('Anders als die Vorschau: ', WeekPreview::pushLine($settled));

        // Die Planseite zeigt „Deine Woche steht“ mit den geänderten Tagen.
        $this->actingAs($user)->get(route('events.plan.show', $event))
            ->assertInertia(fn ($page) => $page
                ->where('weekPreview.state', 'settled')
                ->where('weekPreview.dates', $change['dates']));
    }

    public function test_a_session_that_only_comes_along_does_not_break_the_plan_page(): void
    {
        // 27.12.2026: Kraft kam am Sonntag dazu, ohne dass an einem anderen
        // Tag Kraft wegfiel. array_shift() auf null warf einen 500 auf der
        // Planseite, und die Mitteilung „Deine Woche steht“ kam ohne Satz.
        [$user, $event, $plan] = $this->athlete();
        $first = app(WeekPreview::class)->current($user);
        $this->assertNotNull($first);
        $day = collect($first['days'])->first(fn ($d) => ! collect($d['items'])->contains('type', 'strength'));

        $this->at('2026-12-27 19:05');
        foreach ($first['days'] as $d) {
            $items = $d['items'];
            if ($d['date'] === $day['date']) {
                $items = array_values(array_filter($items, fn ($i) => $i['type'] !== 'rest'));
                $items[] = ['type' => 'strength', 'sport' => null, 'minutes' => 30, 'km' => null];
            }
            foreach ($items as $n => $item) {
                TrainingSession::create([
                    'user_id' => $user->id, 'training_plan_id' => $plan->id, 'event_id' => $event->id,
                    'planned_date' => $d['date'], 'type' => $item['type'], 'sport_type' => $item['sport'],
                    'title' => 'Einheit', 'intensity' => 'low', 'status' => 'planned', 'sort_order' => $n,
                    'duration_min' => $item['minutes'] ?: null, 'distance_km' => $item['km'],
                ]);
            }
        }

        $settled = app(WeekPreview::class)->settle($user, $event->fresh());

        $this->assertNotNull($settled);
        $this->assertStringContainsString('Die Kraft am', $settled['changes'][0]['text']);
        $this->assertStringContainsString('dazu', $settled['changes'][0]['text']);

        $this->actingAs($user)->get(route('events.plan.show', $event))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('weekPreview.state', 'settled'));
    }

    public function test_the_coach_reason_belongs_only_to_the_session_the_athlete_moved(): void
    {
        // 27.12.2026, Jan: „Kraft bitte auf morgen schieben“ – die Kraft belegte
        // den Montag, der Lauf rückte vom Samstag auf Mittwoch. Da stand, der
        // Samstag falle weg, „weil du es so mit dem Coach besprochen hast“.
        [$user, $event, $plan] = $this->athlete();
        $first = app(WeekPreview::class)->current($user);
        $easy  = collect($first['days'])->filter(fn ($d) => collect($d['items'])->pluck('type')->all() === ['easy_run'])->pluck('date')->values();
        $free  = collect($first['days'])->first(fn ($d) => collect($d['items'])->every(fn ($i) => $i['type'] === 'rest'))['date'] ?? null;
        $this->assertGreaterThanOrEqual(2, $easy->count());
        $this->assertNotNull($free);
        [$coachDay, $movedFrom] = [$easy[0], $easy[1]];

        $this->at('2026-12-27 12:32');
        $strength = TrainingSession::create([
            'user_id' => $user->id, 'training_plan_id' => $plan->id, 'event_id' => $event->id,
            'planned_date' => '2026-12-27', 'type' => 'strength', 'title' => 'Kraft', 'intensity' => 'low',
            'status' => 'planned', 'duration_min' => 30,
        ]);
        \App\Models\SessionMove::as('coach', fn () => $strength->update(['planned_date' => $coachDay, 'pinned_at' => now()]));
        \App\Models\CoachChange::create([
            'user_id' => $user->id, 'steps' => [], 'lines' => [], 'created_ids' => [],
            'before' => [['id' => $strength->id, 'planned_date' => '2026-12-27']],
        ]);

        $this->at('2026-12-27 19:05');
        foreach ($first['days'] as $d) {
            $items = match ($d['date']) {
                $coachDay  => [],
                $movedFrom => [['type' => 'rest', 'sport' => null, 'minutes' => null, 'km' => null]],
                $free                 => [['type' => 'easy_run', 'sport' => null, 'minutes' => 30, 'km' => 5]],
                default               => $d['items'],
            };
            foreach ($items as $n => $item) {
                TrainingSession::create([
                    'user_id' => $user->id, 'training_plan_id' => $plan->id, 'event_id' => $event->id,
                    'planned_date' => $d['date'], 'type' => $item['type'], 'sport_type' => $item['sport'],
                    'title' => 'Einheit', 'intensity' => 'low', 'status' => 'planned', 'sort_order' => $n,
                    'duration_min' => $item['minutes'] ?: null, 'distance_km' => $item['km'],
                ]);
            }
        }

        $text = app(WeekPreview::class)->settle($user, $event->fresh())['changes'][0]['text'];
        $day  = fn ($d) => ['', 'Montag', 'Dienstag', 'Mittwoch', 'Donnerstag', 'Freitag', 'Samstag', 'Sonntag'][\Carbon\CarbonImmutable::parse($d)->isoWeekday()];

        $this->assertSame(
            'Die Kraft am ' . $day($coachDay) . ' hast du mit dem Coach verschoben. Dadurch fällt der lockere Lauf am '
            . $day($coachDay) . ' weg und rückt der lockere Lauf vom ' . $day($movedFrom) . ' auf ' . $day($free) . '.',
            $text
        );
        $this->assertStringNotContainsString('weil du', $text);
    }

    public function test_an_unchanged_week_has_no_push_line(): void
    {
        $this->assertNull(WeekPreview::pushLine(['changes' => []]));
        $this->assertNull(WeekPreview::pushLine(null));
    }

    public function test_telegram_names_the_preview_only_on_thursday(): void
    {
        [$user] = $this->athlete();
        $briefing = app(TelegramBriefing::class);

        $text = $briefing->today($user, morning: true);
        $this->assertStringContainsString('Vorschau nächste Woche:', $text);
        $this->assertStringContainsString('Genau kommt sie Sonntagabend.', $text);
        $this->assertSame('Vorschau ansehen', $briefing->morningButtons($user)[0][0]['text']);

        $this->at('2026-12-25 06:00');
        $this->assertStringNotContainsString('Vorschau', $briefing->today($user, morning: true));
    }

    public function test_telegram_says_nothing_without_the_switch(): void
    {
        [$user] = $this->athlete(preview: false);

        $this->assertStringNotContainsString('Vorschau', app(TelegramBriefing::class)->today($user, morning: true));
    }

    public function test_the_coach_reads_the_preview(): void
    {
        [$user] = $this->athlete();

        $line = (fn () => $this->weekPreviewLine($user))->call(app(CoachChatService::class));

        $this->assertStringStartsWith('VORSCHAU NÄCHSTE WOCHE (noch nicht fest, nur lesen', $line);
        $this->assertStringContainsString('Fr 01.01.: Ruhe', $line);
    }

    public function test_the_sunday_question_shows_the_preview(): void
    {
        [$user] = $this->athlete();
        $this->at('2026-12-27 18:30');

        $this->actingAs($user)->get(route('dashboard'))
            ->assertInertia(fn ($page) => $page
                ->where('weekCheck.weekStart', self::MONDAY)
                ->where('weekCheck.preview.week', self::MONDAY));
    }
}
