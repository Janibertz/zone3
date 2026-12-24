<?php

namespace Tests\Feature;

use App\Models\Activity;
use App\Models\Event;
use App\Models\LiveActivity;
use App\Models\LiveActivityDevice;
use App\Models\RunnerProfile;
use App\Services\AI\CoachingTextService;
use App\Models\TrainingPlan;
use App\Models\TrainingSession;
use App\Models\User;
use App\Models\WellbeingEntry;
use App\Services\LiveActivity\LiveActivityService;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Live Activity „Heute steht an“ (Mockup „Zone3 Live Activities“, Jan am
 * 12.11.2026): kein Countdown, Start beim ersten Öffnen der App, sonst um
 * 12 Uhr (28.11.2026), an jedem Tag mit Einheit außer Ruhetagen, nach dem
 * Import „Erledigt“.
 */
class LiveActivityTest extends TestCase
{
    use RefreshDatabase;

    /** Ein Donnerstag. */
    private const TODAY = '2026-11-12';

    private const START_TOKEN = 'aa11bb22cc33dd44ee55ff6600112233';
    private const UPDATE_TOKEN = 'ff00ee11dd22cc33bb44aa5599887766';

    protected function setUp(): void
    {
        parent::setUp();
        $this->at('07:00');

        config([
            'services.apns.key_id'  => 'KEY1234567',
            'services.apns.team_id' => 'TEAM123456',
            'services.apns.key'     => $this->p8(),
        ]);
        Http::fake(fn (Request $r) => str_contains($r->url(), '/3/device/' . $this->goneToken)
            ? Http::response(['reason' => 'Unregistered'], 410)
            : Http::response('', 200));
    }

    /** Ein Token, das APNs als abgemeldet beantwortet. */
    private string $goneToken = 'none';

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    private function at(string $time, string $day = self::TODAY): void
    {
        Carbon::setTestNow("{$day} {$time}:00");
        CarbonImmutable::setTestNow("{$day} {$time}:00");
    }

    private function p8(): string
    {
        $key = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
        openssl_pkey_export($key, $pem);

        return $pem;
    }

    /** @return array{0: User, 1: TrainingPlan} */
    private function athlete(): array
    {
        $user  = User::factory()->onboarded()->create(['widget_token' => Str::random(48)]);
        $event = Event::create([
            'user_id' => $user->id, 'name' => 'HM Hannover', 'event_date' => '2027-04-11',
            'race_distance' => 'half_marathon', 'priority' => 'A',
            'target_time_hours' => 1, 'target_time_minutes' => 25,
        ]);
        $plan = TrainingPlan::create(['user_id' => $user->id, 'event_id' => $event->id, 'sessions' => [], 'is_active' => true]);

        return [$user, $plan];
    }

    private function plannedSession(TrainingPlan $plan, array $attrs = []): TrainingSession
    {
        return TrainingSession::create($attrs + [
            'user_id' => $plan->user_id, 'training_plan_id' => $plan->id, 'event_id' => $plan->event_id,
            'planned_date' => self::TODAY, 'type' => 'tempo_run', 'title' => 'Schwelle 3×10 min',
            'distance_km' => 10.5, 'duration_min' => 52, 'pace_target' => '4:20 min/km', 'zone' => 4,
            'intensity' => 'high', 'status' => 'planned',
        ]);
    }

    private function register(User $user): void
    {
        $this->postJson("/widget/{$user->widget_token}/live-activity", ['kind' => 'start', 'token' => self::START_TOKEN])->assertOk();
    }

    private function livePushes(): array
    {
        return collect(Http::recorded())
            ->map(fn ($r) => $r[0])
            ->filter(fn (Request $r) => $r->hasHeader('apns-push-type', 'liveactivity'))
            ->values()
            ->all();
    }

    public function test_the_app_registers_tokens_with_the_widget_token_and_without_a_session(): void
    {
        [$user] = $this->athlete();

        $this->register($user);
        $this->postJson("/widget/{$user->widget_token}/live-activity", [
            'kind' => 'update', 'token' => self::UPDATE_TOKEN, 'activity_id' => 'A-1', 'day' => self::TODAY,
        ])->assertOk();

        $this->assertSame($user->id, LiveActivityDevice::firstWhere('start_token', self::START_TOKEN)->user_id);
        $this->assertSame(self::UPDATE_TOKEN, LiveActivity::firstWhere('activity_id', 'A-1')->push_token);

        $this->postJson('/widget/' . Str::random(48) . '/live-activity', ['kind' => 'start', 'token' => self::START_TOKEN])->assertNotFound();
        $this->postJson("/widget/{$user->widget_token}/live-activity", ['kind' => 'start', 'token' => 'kein hex'])->assertUnprocessable();
    }

    public function test_the_same_token_reported_twice_at_once_does_not_break(): void
    {
        // 18.11.2026: die App meldete dasselbe Update-Token zweimal
        // gleichzeitig; beide Anfragen fanden keine Zeile, die zweite lief in
        // den Unique-Index auf activity_id. Nachgestellt: zwischen Suche und
        // Anlegen schreibt die „andere Anfrage“ die Zeile.
        [$user] = $this->athlete();
        $raced = false;
        DB::listen(function ($query) use (&$raced, $user) {
            if ($raced || ! str_starts_with($query->sql, 'select') || ! str_contains($query->sql, 'live_activities')) {
                return;
            }
            $raced = true;
            DB::table('live_activities')->insert([
                'activity_id' => 'A-1', 'user_id' => $user->id, 'day' => self::TODAY,
                'push_token' => 'aa', 'created_at' => now(), 'updated_at' => now(),
            ]);
        });

        $this->postJson("/widget/{$user->widget_token}/live-activity", [
            'kind' => 'update', 'token' => self::UPDATE_TOKEN, 'activity_id' => 'A-1', 'day' => self::TODAY,
        ])->assertOk();

        $this->assertTrue($raced);
        $this->assertSame(1, LiveActivity::where('activity_id', 'A-1')->count());
        $this->assertSame(self::UPDATE_TOKEN, LiveActivity::firstWhere('activity_id', 'A-1')->push_token);
    }

    public function test_it_starts_when_the_app_is_first_opened_and_otherwise_at_noon(): void
    {
        [$user, $plan] = $this->athlete();
        $this->plannedSession($plan);
        $this->register($user);
        $service = app(LiveActivityService::class);

        // Nicht geöffnet: nichts vor 12 Uhr, auch ohne Tagesform um 12.
        $this->assertSame('12:00', $service->startAt($user, CarbonImmutable::today())->format('H:i'));
        $this->at('11:59');
        $service->tick();
        $this->assertCount(0, $this->livePushes());

        $this->at('12:00');
        $service->tick();
        $pushes = $this->livePushes();
        $this->assertCount(1, $pushes);
        $this->assertStringEndsWith('/3/device/' . self::START_TOKEN, $pushes[0]->url());
        $this->assertTrue($pushes[0]->hasHeader('apns-topic', 'run.zone3.app.push-type.liveactivity'));

        $aps = $pushes[0]->data()['aps'];
        $this->assertSame('start', $aps['event']);
        $this->assertSame('TrainingActivityAttributes', $aps['attributes-type']);
        $this->assertSame(['day' => self::TODAY], $aps['attributes']);
        $this->assertSame('Tempolauf', $aps['content-state']['name']);
        $this->assertSame('Tempo', $aps['content-state']['label']);
        $this->assertFalse($aps['content-state']['done']);
        $this->assertSame([['v' => '10,5', 'u' => 'km'], ['v' => '52', 'u' => 'min'], ['v' => '4:20', 'u' => '/km']], $aps['content-state']['metrics']);
        $this->assertNull($aps['content-state']['foot']);
        $this->assertStringNotContainsString('tagesform', $aps['content-state']['url']);

        // Einmal am Tag.
        $this->at('12:01');
        $service->tick();
        $this->assertCount(1, $this->livePushes());
    }

    public function test_opening_the_app_starts_it_right_away_but_never_before_five(): void
    {
        [$user, $plan] = $this->athlete();
        $this->plannedSession($plan);
        $this->register($user);
        $service = app(LiveActivityService::class);

        // Geöffnet um 03:10 (nachts): erst um 05:00.
        $this->at('03:10');
        $this->openApp($user);
        $service->tick();
        $this->assertCount(0, $this->livePushes());
        $this->at('05:00');
        $service->tick();
        $this->assertCount(1, $this->livePushes());

        // Am nächsten Tag zählt das Öffnen von gestern nicht.
        $this->at('07:30', '2026-11-13');
        $this->plannedSession($plan, ['planned_date' => '2026-11-13']);
        $service->tick();
        $this->assertCount(1, $this->livePushes());

        // Die Rückkehr in die App um 07:40 meldet den neuen Tag, der nächste Durchlauf startet.
        $this->at('07:40', '2026-11-13');
        $this->openApp($user);
        $this->assertSame('2026-11-13', $user->fresh()->seen_app_on->toDateString());
        $service->tick();
        $this->assertCount(2, $this->livePushes());
    }

    /** Wie die iOS-App beim Öffnen (useUsageBeacon.js). */
    private function openApp(User $user): void
    {
        $this->actingAs($user)->postJson(route('usage.seen'), ['via' => 'app'])->assertNoContent();
        $user->refresh();
    }

    public function test_rest_days_and_days_without_sessions_start_nothing_but_strength_does(): void
    {
        [$user, $plan] = $this->athlete();
        $this->register($user);
        $this->openApp($user);
        $service = app(LiveActivityService::class);

        $rest = $this->plannedSession($plan, ['type' => 'rest', 'title' => 'Ruhetag', 'distance_km' => null, 'duration_min' => null, 'pace_target' => null, 'zone' => null]);
        $service->tick();
        $this->assertCount(0, $this->livePushes());

        $rest->delete();
        $this->plannedSession($plan, ['type' => 'strength', 'title' => 'Beine und Rumpf', 'distance_km' => null, 'duration_min' => 30, 'pace_target' => null, 'zone' => null]);
        $service->tick();

        $state = $this->livePushes()[0]->data()['aps']['content-state'];
        $this->assertSame('Krafttraining', $state['name']);
        $this->assertSame([['v' => '30', 'u' => 'min']], $state['metrics']);
    }

    public function test_before_the_plan_starts_the_server_writes_the_daily_suggestion_once(): void
    {
        [$user, $plan] = $this->athlete();
        $plan->event->update(['plan_start_date' => '2026-11-30']);
        RunnerProfile::create(['user_id' => $user->id]);
        $this->register($user);

        $text = $this->mock(CoachingTextService::class);
        $text->shouldReceive('withCoach')->andReturnSelf();
        $text->shouldReceive('forUser')->andReturnSelf();
        $text->shouldReceive('generateTodayRecommendation')->once()->andReturn([
            'type' => 'easy_run', 'title' => 'Locker halten', 'description' => 'Form halten bis zum Planstart.',
            'distance_km' => 8, 'duration_min' => 45, 'pace_target' => null, 'zone' => 2, 'intensity' => 'low',
        ]);

        $service = app(LiveActivityService::class);
        // Vor dem Öffnen der App (07:00): kein Vorschlag, keine Activity.
        $service->tick();
        $this->assertCount(0, $this->livePushes());

        // Geöffnet, aber ohne Tagesform: der Vorschlag braucht sie.
        $this->openApp($user);
        $service->tick();
        $this->assertCount(0, $this->livePushes());

        $this->checkIn($user);
        $service->tick();
        $service->tick();

        $pushes = $this->livePushes();
        $this->assertCount(1, $pushes);
        $state = $pushes[0]->data()['aps']['content-state'];
        $this->assertSame('Locker halten', $state['title']);
        $this->assertSame('Vorschlag vom Coach', $state['foot']);
        $this->assertFalse($state['done']);
    }

    public function test_a_rest_day_from_the_coach_beats_the_suggestion_and_ends_the_activity(): void
    {
        [$user, $plan] = $this->athlete();
        $plan->event->update(['plan_start_date' => '2026-11-30']);
        RunnerProfile::create([
            'user_id' => $user->id,
            'recommendation_date' => self::TODAY,
            'today_recommendation' => json_encode([
                'type' => 'easy_run', 'title' => 'Locker halten', 'distance_km' => 8, 'duration_min' => 45, 'zone' => 2, 'intensity' => 'low',
            ]),
        ]);
        $this->checkIn($user);
        LiveActivity::create(['user_id' => $user->id, 'activity_id' => 'A-1', 'day' => self::TODAY, 'push_token' => self::UPDATE_TOKEN]);

        $service = app(LiveActivityService::class);
        $this->assertSame('Locker halten', $service->state($user, CarbonImmutable::today())['title']);

        // Der Coach legt einen Ruhetag an (an den Plan gehängt, wie newSessionFor()).
        $this->plannedSession($plan, ['type' => 'rest', 'title' => 'Ruhetag', 'distance_km' => null, 'duration_min' => null, 'pace_target' => null, 'zone' => null]);
        $this->assertNull($service->state($user, CarbonImmutable::today()));

        $service->tick();
        $pushes = $this->livePushes();
        $aps = end($pushes)->data()['aps'];
        $this->assertSame('end', $aps['event']);
        // Ohne content-state verwirft iOS das Ende still.
        $this->assertSame(['done', 'label', 'name', 'accent', 'zone', 'title', 'metrics', 'band', 'foot', 'url'], array_keys($aps['content-state']));
        $this->assertSame('Ruhetag', $aps['content-state']['name']);
        $this->assertNotNull(LiveActivity::first()->ended_at);
    }

    private function checkIn(User $user): void
    {
        WellbeingEntry::create(['user_id' => $user->id, 'date' => self::TODAY, 'energy_level' => 7, 'mood' => 7, 'sleep_quality' => 7, 'muscle_soreness' => 3, 'stress_level' => 3]);
    }

    public function test_an_easier_suggestion_reaches_the_widget_and_the_running_live_activity(): void
    {
        [$user, $plan] = $this->athlete();
        $plan->event->update(['plan_start_date' => '2026-11-30']);
        RunnerProfile::create([
            'user_id' => $user->id,
            'recommendation_date' => self::TODAY,
            'today_recommendation' => json_encode([
                'type' => 'tempo_run', 'title' => 'Tempo antesten', 'distance_km' => 10, 'duration_min' => 50, 'zone' => 4, 'intensity' => 'high',
            ]),
        ]);
        LiveActivity::create(['user_id' => $user->id, 'activity_id' => 'A-1', 'day' => self::TODAY, 'push_token' => self::UPDATE_TOKEN]);

        $text = $this->mock(CoachingTextService::class);
        $text->shouldReceive('withCoach')->andReturnSelf();
        $text->shouldReceive('forUser')->andReturnSelf();
        $text->shouldReceive('adjustTodayRecommendation')->once()->andReturn([
            'type' => 'easy_run', 'title' => 'Lieber locker', 'distance_km' => 7, 'duration_min' => 40, 'zone' => 2, 'intensity' => 'low',
        ]);

        $this->actingAs($user)->postJson(route('ai.recommendation.adjust'), [
            'direction' => 'softer',
            'current'   => ['type' => 'tempo_run', 'title' => 'Tempo antesten'],
        ])->assertOk();

        $stored = json_decode($user->runnerProfile->fresh()->today_recommendation, true);
        $this->assertSame('Lieber locker', $stored['title']);

        app(LiveActivityService::class)->tick();
        $pushes = $this->livePushes();
        $this->assertNotEmpty($pushes);
        $this->assertSame('Lieber locker', end($pushes)->data()['aps']['content-state']['title']);
    }

    public function test_with_a_running_plan_and_nothing_today_no_suggestion_is_written(): void
    {
        [$user] = $this->athlete();
        RunnerProfile::create(['user_id' => $user->id]);
        $this->register($user);

        $this->mock(CoachingTextService::class)->shouldNotReceive('generateTodayRecommendation');

        app(LiveActivityService::class)->tick();
        $this->assertCount(0, $this->livePushes());
    }

    public function test_after_the_import_it_shows_done_with_the_real_numbers_and_ends(): void
    {
        [$user, $plan] = $this->athlete();
        $session = $this->plannedSession($plan);
        WellbeingEntry::create(['user_id' => $user->id, 'date' => self::TODAY, 'energy_level' => 7, 'mood' => 7, 'sleep_quality' => 7, 'muscle_soreness' => 3, 'stress_level' => 3]);
        LiveActivity::create(['user_id' => $user->id, 'activity_id' => 'A-1', 'day' => self::TODAY, 'push_token' => self::UPDATE_TOKEN]);
        $service = app(LiveActivityService::class);

        // Erster Lauf: der aktuelle Stand geht einmal raus, danach nichts mehr.
        $service->tick();
        $service->tick();
        $pushes = $this->livePushes();
        $this->assertCount(1, $pushes);
        $this->assertSame('update', $pushes[0]->data()['aps']['event']);
        $this->assertNull($pushes[0]->data()['aps']['content-state']['foot']);

        $this->at('18:47');
        $activity = Activity::create([
            'user_id' => $user->id, 'strava_id' => 99, 'name' => 'Schwelle', 'type' => 'Run',
            'start_date' => self::TODAY . ' 17:00:00', 'distance' => 10700, 'moving_time' => 2782,
            'elapsed_time' => 2800, 'average_speed' => 10700 / 2782,
        ]);
        $session->update(['status' => 'completed', 'activity_id' => $activity->id]);

        $service->tick();
        $aps = $this->livePushes()[1]->data()['aps'];
        $this->assertSame('end', $aps['event']);
        $this->assertTrue($aps['content-state']['done']);
        $this->assertSame([['v' => '10,7', 'u' => 'km'], ['v' => '46:22', 'u' => 'Zeit'], ['v' => '4:20', 'u' => '/km']], $aps['content-state']['metrics']);
        $this->assertStringEndsWith("/activities/{$activity->id}", $aps['content-state']['url']);
        $this->assertSame(CarbonImmutable::now()->addHours(3)->timestamp, $aps['dismissal-date']);
        $this->assertNotNull(LiveActivity::first()->ended_at);

        $service->tick();
        $this->assertCount(2, $this->livePushes());
    }

    public function test_yesterdays_activity_is_ended_and_gone_tokens_are_dropped(): void
    {
        [$user, $plan] = $this->athlete();
        $this->plannedSession($plan);
        LiveActivity::create(['user_id' => $user->id, 'activity_id' => 'A-0', 'day' => '2026-11-11', 'push_token' => self::UPDATE_TOKEN]);
        $this->register($user);
        $this->openApp($user);

        $this->goneToken = self::START_TOKEN;

        app(LiveActivityService::class)->tick();

        $this->assertNotNull(LiveActivity::firstWhere('activity_id', 'A-0')->ended_at);
        $this->assertSame(0, LiveActivityDevice::count());
    }

    public function test_after_apples_eight_hours_a_change_starts_a_fresh_activity_on_new_builds(): void
    {
        [$user, $plan] = $this->athlete();
        $session = $this->plannedSession($plan, ['type' => 'easy_run', 'title' => 'Locker', 'distance_km' => 8.7, 'duration_min' => 48, 'zone' => 2, 'intensity' => 'low']);
        $this->checkIn($user);
        $this->postJson("/widget/{$user->widget_token}/live-activity", ['kind' => 'start', 'token' => self::START_TOKEN, 'replaces' => '1'])->assertOk();
        LiveActivityDevice::query()->update(['started_on' => self::TODAY]);
        LiveActivity::create(['user_id' => $user->id, 'activity_id' => 'A-1', 'day' => self::TODAY, 'push_token' => self::UPDATE_TOKEN, 'state_hash' => 'alt']);

        // iOS hat die Activity nach 8 h beendet: APNs lehnt das Update ab.
        $this->at('17:26');
        $this->goneToken = self::UPDATE_TOKEN;
        Http::fake(fn (Request $r) => str_contains($r->url(), '/3/device/' . self::UPDATE_TOKEN)
            ? Http::response(['reason' => 'ExpiredToken'], 410)
            : Http::response('', 200));
        $session->update(['distance_km' => 5.5, 'duration_min' => 30]);

        $service = app(LiveActivityService::class);
        $service->tick();
        $this->assertNotNull(LiveActivity::first()->ended_at);

        $service->tick();
        $start = collect($this->livePushes())->last()->data()['aps'];
        $this->assertSame('start', $start['event']);
        $this->assertSame('5,5', $start['content-state']['metrics'][0]['v']);
        $this->assertStringStartsWith('Geändert: ', $start['alert']['title']);

        // Danach kein weiterer Start.
        $service->tick();
        $this->assertCount(1, collect($this->livePushes())->filter(fn ($r) => $r->data()['aps']['event'] === 'start'));
    }

    public function test_old_builds_get_no_second_activity_after_the_eight_hours(): void
    {
        [$user, $plan] = $this->athlete();
        $session = $this->plannedSession($plan);
        $this->checkIn($user);
        $this->register($user);
        LiveActivityDevice::query()->update(['started_on' => self::TODAY]);
        LiveActivity::create(['user_id' => $user->id, 'activity_id' => 'A-1', 'day' => self::TODAY, 'push_token' => self::UPDATE_TOKEN, 'state_hash' => 'alt']);

        $this->at('17:26');
        Http::fake(fn (Request $r) => str_contains($r->url(), '/3/device/' . self::UPDATE_TOKEN)
            ? Http::response(['reason' => 'ExpiredToken'], 410)
            : Http::response('', 200));
        $session->update(['distance_km' => 5.5]);

        $service = app(LiveActivityService::class);
        $service->tick();
        $service->tick();
        $this->assertCount(0, collect($this->livePushes())->filter(fn ($r) => $r->data()['aps']['event'] === 'start'));
    }

    /** Ein Lauf, der erst nach Apples 8 Stunden ankommt (29.11.2026). */
    private function lateRun(bool $replaces, string $time = '17:09'): array
    {
        [$user, $plan] = $this->athlete();
        $session = $this->plannedSession($plan, ['type' => 'easy_run', 'title' => 'Lockerer Erhaltungslauf', 'distance_km' => 6, 'duration_min' => 35, 'zone' => 2, 'intensity' => 'low']);
        $this->checkIn($user);
        $this->postJson("/widget/{$user->widget_token}/live-activity", ['kind' => 'start', 'token' => self::START_TOKEN] + ($replaces ? ['replaces' => '1'] : []))->assertOk();
        LiveActivityDevice::query()->update(['started_on' => self::TODAY]);
        LiveActivity::create(['user_id' => $user->id, 'activity_id' => 'A-1', 'day' => self::TODAY, 'push_token' => self::UPDATE_TOKEN, 'state_hash' => 'alt']);

        $this->at($time);
        $this->goneToken = self::UPDATE_TOKEN;
        Http::fake(fn (Request $r) => str_contains($r->url(), '/3/device/' . self::UPDATE_TOKEN)
            ? Http::response(['reason' => 'ExpiredToken'], 410)
            : Http::response('', 200));
        $activity = Activity::create([
            'user_id' => $user->id, 'strava_id' => 77, 'name' => 'Erhaltungslauf', 'type' => 'Run',
            'start_date' => self::TODAY . ' 16:33:00', 'distance' => 6100, 'moving_time' => 2100,
            'elapsed_time' => 2110, 'average_speed' => 6100 / 2100,
        ]);
        $session->update(['status' => 'completed', 'activity_id' => $activity->id]);

        return [$user, $activity];
    }

    private function starts(): \Illuminate\Support\Collection
    {
        return collect($this->livePushes())->filter(fn ($r) => $r->data()['aps']['event'] === 'start')->values();
    }

    public function test_a_run_after_apples_eight_hours_starts_a_fresh_done_card(): void
    {
        [$user, $activity] = $this->lateRun(replaces: true);
        $service = app(LiveActivityService::class);

        // Das Ende erreicht die abgelaufene Karte nicht mehr (410).
        $service->tick();
        $this->assertNotNull(LiveActivity::first()->ended_at);

        $service->tick();
        $this->assertCount(1, $this->starts());
        $aps = $this->starts()[0]->data()['aps'];
        $this->assertTrue($aps['content-state']['done']);
        $this->assertSame('6,1', $aps['content-state']['metrics'][0]['v']);
        $this->assertStringStartsWith('Erledigt: ', $aps['alert']['title']);

        // Die App meldet die neue Activity; der Server beendet sie mit 3 h Sichtbarkeit.
        $this->postJson("/widget/{$user->widget_token}/live-activity", ['kind' => 'update', 'token' => 'cc' . self::UPDATE_TOKEN, 'activity_id' => 'A-2', 'day' => self::TODAY])->assertOk();
        $service->tick();
        $end = collect($this->livePushes())->last()->data()['aps'];
        $this->assertSame('end', $end['event']);
        $this->assertTrue($end['content-state']['done']);
        $this->assertSame(CarbonImmutable::now()->addHours(3)->timestamp, $end['dismissal-date']);

        $service->tick();
        $this->assertCount(1, $this->starts());
    }

    public function test_old_builds_get_no_done_card(): void
    {
        $this->lateRun(replaces: false);
        $service = app(LiveActivityService::class);
        $service->tick();
        $service->tick();
        $this->assertCount(0, $this->starts());
    }

    public function test_no_done_card_after_nine_in_the_evening(): void
    {
        $this->lateRun(replaces: true, time: '21:05');
        $service = app(LiveActivityService::class);
        $service->tick();
        $service->tick();
        $this->assertCount(0, $this->starts());
    }

    // ── „Zone3 mutig“ (24.12.2026, nur in der Vorschau) ───────────────────

    public function test_the_card_carries_the_session_colour_only_in_the_preview(): void
    {
        [$user, $plan] = $this->athlete();
        $this->plannedSession($plan);
        $day = CarbonImmutable::parse(self::TODAY);

        $old = app(LiveActivityService::class)->state($user, $day);
        $this->assertArrayNotHasKey('fill', $old);
        $this->assertArrayNotHasKey('ink', $old);

        $user->forceFill(['preview_enabled' => true])->save();
        $new = app(LiveActivityService::class)->state($user->fresh(), $day);

        $this->assertSame(['#FFC21A', '#0B0B12'], [$new['fill'], $new['ink']]);
        // Alles andere ist dasselbe: ein älterer App-Build zeichnet daraus die dunkle Karte.
        $this->assertSame($old, array_diff_key($new, ['fill' => 1, 'ink' => 1]));
    }

    public function test_a_finished_session_is_yellow_green_in_the_preview(): void
    {
        [$user, $plan] = $this->athlete();
        $user->forceFill(['preview_enabled' => true])->save();
        $this->plannedSession($plan, ['status' => 'completed']);

        $state = app(LiveActivityService::class)->state($user->fresh(), CarbonImmutable::parse(self::TODAY));

        $this->assertTrue($state['done']);
        $this->assertSame(['#C6F432', '#0B0B12'], [$state['fill'], $state['ink']]);
    }

    /** Die Felder der Activity sind ein Vertrag mit der App. */
    public function test_the_swift_content_state_knows_the_new_fields(): void
    {
        $swift = file_get_contents(base_path('ios/App/Shared/TrainingActivity.swift'));

        $this->assertStringContainsString('var fill: String?', $swift);
        $this->assertStringContainsString('var ink: String?', $swift);
    }
}
