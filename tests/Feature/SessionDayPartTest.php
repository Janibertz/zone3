<?php

namespace Tests\Feature;

use App\Models\CoachChange;
use App\Models\Event;
use App\Models\TrainingPlan;
use App\Models\TrainingSession;
use App\Models\User;
use App\Services\CalendarFeed;
use App\Services\Garmin\GarminWorkoutBuilder;
use App\Services\TelegramBriefing;
use App\Services\Watch\WorkoutKitPayload;
use App\Services\Widget\WidgetPayload;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Die Tageszeit steht an der Einheit, nicht im Titel (Design-Prüfung,
 * Befund 9, Jan am 04.12.2026: „Go“).
 *
 * Stehen Lauf und Kraft am selben Tag, schreibt das Modell „Morgens: …“ und
 * „Abends: …“ in den Titel. In der App kürzte das jeden Titel („Morgens:
 * Locker mit L…“). Der Titel-Setter trennt beides; die App zeigt die
 * Tageszeit als Label vor dem Typ, und alles ohne eigenes Label (Uhr,
 * Kalender-Abo, Telegram, Coach) sieht aus wie vorher.
 */
class SessionDayPartTest extends TestCase
{
    use RefreshDatabase;

    private const TODAY = '2026-12-04';

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(self::TODAY . ' 07:00:00');
        CarbonImmutable::setTestNow(self::TODAY . ' 07:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    /** @return array{0: User, 1: TrainingPlan} */
    private function athlete(): array
    {
        $user  = User::factory()->onboarded()->create();
        $event = Event::create([
            'user_id' => $user->id, 'name' => 'HM Hannover', 'event_date' => '2027-04-11',
            'race_distance' => 'half_marathon', 'priority' => 'A',
            'target_time_hours' => 1, 'target_time_minutes' => 25,
        ]);
        $plan = TrainingPlan::create(['user_id' => $user->id, 'event_id' => $event->id, 'sessions' => [], 'is_active' => true]);

        return [$user, $plan];
    }

    private function unit(TrainingPlan $plan, array $attrs = []): TrainingSession
    {
        return TrainingSession::create($attrs + [
            'user_id' => $plan->user_id, 'training_plan_id' => $plan->id, 'event_id' => $plan->event_id,
            'planned_date' => self::TODAY, 'type' => 'easy_run', 'title' => 'Morgens: Locker mit Lauf-ABC',
            'distance_km' => 8.2, 'duration_min' => 50, 'pace_target' => '5:20-6:10', 'zone' => 2,
            'intensity' => 'low', 'status' => 'planned', 'sort_order' => 0,
            'steps' => [['type' => 'work', 'duration_min' => 50, 'zone' => 2, 'pace_target' => '5:20-6:10']],
        ]);
    }

    /** Jans Freitag: Lauf morgens, Kraft abends. @return array{0: TrainingSession, 1: TrainingSession} */
    private function runAndStrength(TrainingPlan $plan): array
    {
        return [
            $this->unit($plan),
            $this->unit($plan, [
                'type' => 'strength', 'title' => 'Abends: Laufkraft aufbauen', 'distance_km' => null,
                'duration_min' => 30, 'pace_target' => null, 'zone' => null, 'steps' => null, 'sort_order' => 1,
            ]),
        ];
    }

    // ── Der Setter ───────────────────────────────────────────────────────────

    public function test_the_day_part_leaves_the_title(): void
    {
        [, $plan] = $this->athlete();
        [$run, $strength] = $this->runAndStrength($plan);

        $this->assertSame(['Locker mit Lauf-ABC', 'am'], [$run->fresh()->title, $run->fresh()->day_part]);
        $this->assertSame(['Laufkraft aufbauen', 'pm'], [$strength->fresh()->title, $strength->fresh()->day_part]);
        $this->assertSame('Morgens', $run->fresh()->dayPartLabel());
        $this->assertSame('Morgens: Locker mit Lauf-ABC', $run->fresh()->titleWithDayPart());
    }

    public function test_spelling_does_not_matter_and_a_word_inside_the_title_stays(): void
    {
        $this->assertSame(['am', 'Locker'], TrainingSession::splitDayPart('morgens:Locker'));
        $this->assertSame(['pm', 'Kraft'], TrainingSession::splitDayPart('  Abends :  Kraft '));
        $this->assertSame([null, 'Locker am Morgen'], TrainingSession::splitDayPart('Locker am Morgen'));
        $this->assertSame([null, 'Morgens locker'], TrainingSession::splitDayPart('Morgens locker'));
        // Ohne Titel dahinter bleibt es, wie es ist: ein leerer Titel hülfe niemandem.
        $this->assertSame([null, 'Morgens:'], TrainingSession::splitDayPart('Morgens:'));
        $this->assertSame([null, null], TrainingSession::splitDayPart(null));
    }

    public function test_a_title_without_day_part_stays_as_it_is(): void
    {
        [, $plan] = $this->athlete();
        $run = $this->unit($plan, ['title' => 'Lockerer Lauf']);

        $this->assertSame('Lockerer Lauf', $run->fresh()->title);
        $this->assertNull($run->fresh()->day_part);
        $this->assertNull($run->fresh()->dayPartLabel());
        $this->assertSame('Lockerer Lauf', $run->fresh()->titleWithDayPart());
    }

    /** Der Coach schreibt einen neuen Titel: es bleibt der Lauf vor der Kraft am Abend. */
    public function test_a_new_title_keeps_the_day_part_and_a_rest_day_drops_it(): void
    {
        [, $plan] = $this->athlete();
        $run = $this->unit($plan);

        $run->update(['title' => 'Tempolauf mit Kontrolle', 'type' => 'tempo_run']);
        $this->assertSame(['Tempolauf mit Kontrolle', 'am'], [$run->fresh()->title, $run->fresh()->day_part]);

        $run->update(['title' => 'Abends: Tempolauf']);
        $this->assertSame(['Tempolauf', 'pm'], [$run->fresh()->title, $run->fresh()->day_part]);

        $run->update(['title' => 'Ruhetag', 'type' => 'rest']);
        $this->assertNull($run->fresh()->day_part);
        $this->assertSame('Ruhetag', $run->fresh()->titleWithDayPart());
    }

    // ── Der Bestand ──────────────────────────────────────────────────────────

    public function test_the_migration_moves_existing_prefixes(): void
    {
        [, $plan] = $this->athlete();
        [$run, $strength] = $this->runAndStrength($plan);
        $plain = $this->unit($plan, ['title' => 'Morgenlauf am Kanal', 'planned_date' => '2026-12-05']);

        // Der Stand vor der Migration: Tageszeit im Titel, keine Spalte.
        Schema::table('training_sessions', fn ($t) => $t->dropColumn('day_part'));
        DB::table('training_sessions')->where('id', $run->id)->update(['title' => 'Morgens: Locker mit Lauf-ABC']);
        DB::table('training_sessions')->where('id', $strength->id)->update(['title' => 'abends: Laufkraft aufbauen']);

        (require database_path('migrations/2026_12_05_000000_add_the_day_part_to_training_sessions.php'))->up();

        $rows = DB::table('training_sessions')->orderBy('id')->get(['title', 'day_part'])->map(fn ($r) => [$r->title, $r->day_part])->all();
        $this->assertSame([
            ['Locker mit Lauf-ABC', 'am'],
            ['Laufkraft aufbauen', 'pm'],
            ['Morgenlauf am Kanal', null],
        ], $rows);
        $this->assertSame('Morgenlauf am Kanal', $plain->fresh()->title);
    }

    /** Ein Rückgängig mit einer Zeile von vor der Umstellung schreibt die Tageszeit nicht zurück in den Titel. */
    public function test_undoing_an_old_coach_change_does_not_bring_the_prefix_back(): void
    {
        [$user, $plan] = $this->athlete();
        $run = $this->unit($plan, ['planned_date' => '2026-12-06']);

        $before = (array) DB::table('training_sessions')->where('id', $run->id)->first();
        unset($before['day_part']);
        $before['title'] = 'Morgens: Locker mit Lauf-ABC';

        $run->update(['title' => 'Kurzer Lauf', 'duration_min' => 30]);
        $change = CoachChange::create(['user_id' => $user->id, 'steps' => [], 'lines' => [], 'before' => [$before], 'created_ids' => []]);

        $this->assertTrue($change->undo());

        $raw = DB::table('training_sessions')->where('id', $run->id)->first();
        $this->assertSame(['Locker mit Lauf-ABC', 'am', 50], [$raw->title, $raw->day_part, (int) $raw->duration_min]);
    }

    // ── Ohne eigenes Label: wie vorher ───────────────────────────────────────

    public function test_watch_and_calendar_feed_keep_the_day_part_in_the_name(): void
    {
        [$user, $plan] = $this->athlete();
        [$run] = $this->runAndStrength($plan);

        $this->assertSame('Morgens: Locker mit Lauf-ABC', app(GarminWorkoutBuilder::class)->forSession($run->fresh())['workoutName']);
        $this->assertSame('Morgens: Locker mit Lauf-ABC', app(WorkoutKitPayload::class)->forSession($run->fresh())['name']);

        $user->forceFill(['calendar_token' => str_repeat('a', 40)])->save();
        $feed = app(CalendarFeed::class)->build($user->fresh());
        $this->assertStringContainsString('SUMMARY:Morgens: Locker mit Lauf-ABC', $feed);
        $this->assertStringContainsString('SUMMARY:Abends: Laufkraft aufbauen', $feed);
    }

    public function test_telegram_names_the_day_part_once(): void
    {
        [$user, $plan] = $this->athlete();
        $this->runAndStrength($plan);

        $text = app(TelegramBriefing::class)->today($user->fresh());

        $this->assertStringContainsString('**Morgens: Locker mit Lauf-ABC', $text);
        $this->assertStringContainsString('**Abends: Laufkraft aufbauen', $text);
        $this->assertStringNotContainsString('Heute: Morgens', $text);
        $this->assertStringNotContainsString('Morgens: Morgens', $text);
    }

    // ── In der App: Label statt Titel ────────────────────────────────────────

    public function test_today_plan_calendar_and_sheet_carry_the_label_beside_a_clean_title(): void
    {
        [$user, $plan] = $this->athlete();
        [$run, $strength] = $this->runAndStrength($plan);
        $next = $this->unit($plan, ['planned_date' => '2026-12-06', 'title' => 'Morgens: Ruhige Kilometer']);

        $this->actingAs($user)->get('/dashboard')->assertInertia(fn ($page) => $page
            ->where('today.hero.slides.0.title', 'Locker mit Lauf-ABC')
            ->where('today.hero.slides.0.day_part', 'Morgens')
            ->where('today.hero.slides.1.title', 'Laufkraft aufbauen')
            ->where('today.hero.slides.1.day_part', 'Abends')
            ->where('today.next.0.title', 'Laufkraft aufbauen')
            ->where('today.next.0.day_part', 'Abends')
            ->where('today.next.1.title', 'Ruhige Kilometer')
            ->where('today.next.1.day_part', 'Morgens'));

        $this->actingAs($user)->get("/events/{$plan->event_id}/plan")->assertInertia(function ($page) use ($run, $strength) {
            $sessions = collect($page->toArray()['props']['sessions'])->keyBy('id');
            $this->assertSame(['Locker mit Lauf-ABC', 'Morgens'], [$sessions[$run->id]['title'], $sessions[$run->id]['day_part']]);
            $this->assertSame(['Laufkraft aufbauen', 'Abends'], [$sessions[$strength->id]['title'], $sessions[$strength->id]['day_part']]);
        });

        $this->actingAs($user)->get('/calendar')->assertInertia(function ($page) use ($run) {
            $session = collect($page->toArray()['props']['trainingSessions'])->firstWhere('id', $run->id);
            $this->assertSame(['Locker mit Lauf-ABC', 'Morgens'], [$session['title'], $session['day_part']]);
        });

        $this->actingAs($user)->getJson(route('training-sessions.show', $next))
            ->assertOk()
            ->assertJsonPath('session.title', 'Ruhige Kilometer')
            ->assertJsonPath('session.day_part', 'Morgens');
    }

    public function test_a_session_without_day_part_carries_none(): void
    {
        [$user, $plan] = $this->athlete();
        $this->unit($plan, ['title' => 'Lockerer Lauf']);

        $this->actingAs($user)->get('/dashboard')->assertInertia(fn ($page) => $page
            ->where('today.hero.slides.0.title', 'Lockerer Lauf')
            ->where('today.hero.slides.0.day_part', null));
    }

    // ── Widget und Live Activity ─────────────────────────────────────────────

    /** Lauf und Kraft tragen verschiedene Labels: der Titel steht sauber da. */
    public function test_the_widget_shows_a_clean_title_beside_a_different_session(): void
    {
        [$user, $plan] = $this->athlete();
        $this->runAndStrength($plan);

        $titles = array_column(app(WidgetPayload::class)->itemsOn($user->fresh(), CarbonImmutable::today()), 'title');

        $this->assertSame(['Locker mit Lauf-ABC', 'Laufkraft aufbauen'], $titles);
    }

    /** Doppel-Schwelle: beide heißen gleich und tragen dasselbe Label — dort bleibt die Tageszeit im Titel. */
    public function test_the_widget_keeps_the_day_part_on_a_day_with_two_runs(): void
    {
        [$user, $plan] = $this->athlete();
        $this->unit($plan, ['type' => 'tempo_run', 'title' => 'Morgens: Sub-Schwelle']);
        $this->unit($plan, ['type' => 'tempo_run', 'title' => 'Abends: Sub-Schwelle', 'sort_order' => 1]);

        $titles = array_column(app(WidgetPayload::class)->itemsOn($user->fresh(), CarbonImmutable::today()), 'title');

        $this->assertSame(['Morgens: Sub-Schwelle', 'Abends: Sub-Schwelle'], $titles);
    }
}
