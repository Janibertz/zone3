<?php

namespace Tests\Feature;

use App\Jobs\ImportSuuntoHealthJob;
use App\Jobs\ImportSuuntoWorkoutJob;
use App\Jobs\SyncSuuntoJob;
use App\Models\Activity;
use App\Models\GarminDailyMetric;
use App\Models\SuuntoConnection;
use App\Models\SuuntoScheduledGuide;
use App\Models\TrainingSession;
use App\Models\User;
use App\Services\Suunto\SuuntoActivityImporter;
use App\Services\Suunto\SuuntoClient;
use App\Services\Suunto\SuuntoGuideBuilder;
use App\Services\Suunto\SuuntoGuideSync;
use App\Services\Suunto\SuuntoHealthImporter;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;
use ZipArchive;

/**
 * Suunto Cloud API. Die Antworten haben den Aufbau aus der Doku
 * (apizone.suunto.com, 02.12.2026); ein echter Aufruf stand beim Bau aus.
 */
class SuuntoIntegrationTest extends TestCase
{
    use RefreshDatabase;

    private const NOW = '2026-12-03 12:00:00';

    private const API = 'https://cloudapi.suunto.com';

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(self::NOW);
        Queue::fake();
        config([
            'services.suunto.client_id'        => 'cid',
            'services.suunto.client_secret'    => 'secret',
            'services.suunto.subscription_key' => 'sub',
            'services.suunto.webhook_secret'   => 'hook',
            'services.suunto.public'           => true,
            'services.suunto.redirect'         => 'https://zone3.run/suunto/callback',
            'services.suunto.api_url'          => self::API,
        ]);

        $this->user = User::factory()->onboarded()->create(['activity_source' => 'suunto']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function connect(array $extra = []): SuuntoConnection
    {
        return SuuntoConnection::create($extra + [
            'user_id' => $this->user->id, 'suunto_username' => 'johndoe123', 'access_token' => 'tok', 'refresh_token' => 'ref',
            'expires_at' => now()->addDay(), 'ai_consent_at' => now(),
        ]);
    }

    private function workout(array $extra = []): array
    {
        return $extra + [
            'workoutKey' => '67604889401b942184624cb8', 'activityId' => 1,
            'startTime' => Carbon::parse('2026-12-03 07:00:00', 'UTC')->getTimestampMs(),
            'totalTime' => 3000, 'totalDistance' => 10000, 'totalAscent' => 42.5,
            'hrdata' => ['workoutAvgHR' => 145, 'workoutMaxHR' => 171], 'timeOffsetInMinutes' => 60,
        ];
    }

    private function jwt(array $claims): string
    {
        $b64 = fn ($v) => rtrim(strtr(base64_encode(json_encode($v)), '+/', '-_'), '=');

        return $b64(['alg' => 'none']) . '.' . $b64($claims) . '.sig';
    }

    private function postWebhook(array $body, ?string $secret = 'hook')
    {
        $raw     = json_encode($body);
        $headers = ['CONTENT_TYPE' => 'application/json'];
        if ($secret !== null) {
            $headers['HTTP_X_HMAC_SHA256_SIGNATURE'] = hash_hmac('sha256', $raw, $secret);
        }

        return $this->call('POST', '/suunto/webhook', [], [], [], $headers, $raw);
    }

    // ── Verbinden ───────────────────────────────────────────────────────────

    public function test_connecting_needs_consent(): void
    {
        $this->actingAs($this->user)->post(route('suunto.connect'), [])->assertSessionHasErrors('ai_consent');
        $this->assertDatabaseCount('suunto_connections', 0);
    }

    public function test_until_suunto_agrees_only_admins_see_it(): void
    {
        config(['services.suunto.public' => false]);
        $client = app(SuuntoClient::class);

        $this->assertFalse($client->availableFor($this->user));
        $this->assertTrue($client->availableFor(User::factory()->create(['is_admin' => true])));
        $this->assertFalse($client->publiclyListed());
        $this->actingAs($this->user)->post(route('suunto.connect'), ['ai_consent' => true])->assertNotFound();
    }

    public function test_connect_goes_to_suunto(): void
    {
        $response = $this->actingAs($this->user)->post(route('suunto.connect'), ['ai_consent' => true], ['X-Inertia' => 'true']);

        $location = $response->headers->get('X-Inertia-Location');
        $this->assertStringStartsWith('https://cloudapi-oauth.suunto.com/oauth/authorize?', $location);
        $this->assertStringContainsString('client_id=cid', $location);
    }

    public function test_the_connect_url_leads_to_the_connections(): void
    {
        $this->actingAs($this->user)->get('/suunto/connect')->assertRedirectContains('#conn-suunto');
    }

    public function test_the_callback_stores_the_connection_with_the_username_from_the_token(): void
    {
        Http::fake([
            'cloudapi-oauth.suunto.com/oauth/token' => Http::response([
                'access_token' => $this->jwt(['user' => 'johndoe123']), 'refresh_token' => 'ref', 'expires_in' => 86400,
            ]),
        ]);
        Cache::put('suunto-oauth:st', ['user_id' => $this->user->id], now()->addMinutes(10));

        $this->actingAs($this->user)->get('/suunto/callback?state=st&code=abc')->assertRedirect();

        $connection = $this->user->fresh()->suuntoConnection;
        $this->assertSame('johndoe123', $connection->suunto_username);
        $this->assertSame('ref', $connection->refresh_token);
        $this->assertNotNull($connection->ai_consent_at);
        $this->assertSame('suunto', $this->user->fresh()->activitySource());
        Queue::assertPushed(SyncSuuntoJob::class);

        Http::assertSent(fn (Request $r) => $r['grant_type'] === 'authorization_code'
            && $r->hasHeader('Authorization', 'Basic ' . base64_encode('cid:secret')));
    }

    public function test_an_expired_token_is_refreshed(): void
    {
        $connection = $this->connect(['expires_at' => now()->subMinute()]);
        Http::fake(['cloudapi-oauth.suunto.com/oauth/token' => Http::response(['access_token' => 'tok2', 'refresh_token' => 'ref2', 'expires_in' => 86400])]);

        $this->assertSame('tok2', app(SuuntoClient::class)->token($connection));
        $this->assertSame('ref2', $connection->fresh()->refresh_token);
        Http::assertSent(fn (Request $r) => $r['grant_type'] === 'refresh_token' && $r['refresh_token'] === 'ref');
    }

    // ── Trainings ───────────────────────────────────────────────────────────

    public function test_the_sync_imports_workouts_with_the_subscription_key(): void
    {
        $this->connect();
        Http::fake([
            self::API . '/v3/workouts/*/fit' => Http::response('', 404),
            self::API . '/v3/workouts/*'     => Http::response(['error' => null, 'payload' => [$this->workout()]]),
        ]);

        $result = app(SuuntoActivityImporter::class)->sync($this->user->fresh());

        $this->assertSame(1, $result['imported']);
        $activity = Activity::where('user_id', $this->user->id)->sole();
        $this->assertSame('suunto', $activity->source);
        $this->assertSame('Run', $activity->type);
        $this->assertSame(10000.0, (float) $activity->distance);
        $this->assertSame(145, (int) $activity->average_heartrate);
        $this->assertSame('67604889401b942184624cb8', $activity->suunto_workout_key);
        // 07:00 UTC = 08:00 in Berlin.
        $this->assertSame('08:00', $activity->start_date->format('H:i'));

        Http::assertSent(fn (Request $r) => str_contains($r->url(), '/v3/workouts/?')
            && $r->hasHeader('Ocp-Apim-Subscription-Key', 'sub') && $r['filter-by-modification-time'] === 'false');

        // Zweiter Lauf: schon da, kein zweites Mal.
        $again = app(SuuntoActivityImporter::class)->sync($this->user->fresh());
        $this->assertSame(0, $again['imported']);
        $this->assertSame(1, Activity::where('user_id', $this->user->id)->count());
    }

    public function test_start_time_in_seconds_and_milliseconds(): void
    {
        $this->assertSame(1702729200, SuuntoActivityImporter::startKey(['startTime' => 1702729200000]));
        $this->assertSame(1702729200, SuuntoActivityImporter::startKey(['startTime' => 1702729200]));
        $this->assertNull(SuuntoActivityImporter::startKey(['startTime' => null]));
    }

    public function test_activity_ids_map_to_zone3_types(): void
    {
        $this->assertSame('Run', SuuntoActivityImporter::type(['activityId' => 22]));   // Trail
        $this->assertSame('Run', SuuntoActivityImporter::type(['activityId' => 53]));   // Laufband
        $this->assertSame('VirtualRide', SuuntoActivityImporter::type(['activityId' => 52]));
        $this->assertSame('Swim', SuuntoActivityImporter::type(['activityId' => 21]));
        $this->assertSame('WeightTraining', SuuntoActivityImporter::type(['activityId' => 23]));
        $this->assertSame('Workout', SuuntoActivityImporter::type(['activityId' => 999]));
    }

    public function test_nothing_is_read_when_another_source_is_chosen(): void
    {
        $this->connect();
        $this->user->update(['activity_source' => 'polar']);
        \App\Models\PolarConnection::create(['user_id' => $this->user->id, 'polar_user_id' => 1, 'access_token' => 't', 'ai_consent_at' => now()]);
        Http::fake();

        $this->assertNull(app(SuuntoActivityImporter::class)->sync($this->user->fresh()));
        Http::assertNothingSent();
    }

    // ── Erholung ────────────────────────────────────────────────────────────

    public function test_sleep_lands_on_the_wake_day_and_naps_are_skipped(): void
    {
        $this->connect();
        $days = app(SuuntoHealthImporter::class)->sleep([
            ['timestamp' => '2026-12-02T23:10:00.000+01:00', 'entryData' => [
                'DeepSleepDuration' => 3600, 'LightSleepDuration' => 18000, 'REMSleepDuration' => 5400, 'Duration' => 29000,
                'HRMin' => 44, 'HRAvg' => 50, 'SleepQualityScore' => 81, 'AvgHRV' => 52.4, 'IsNap' => false,
                'BedtimeStart' => '2026-12-02T23:10:00.000+01:00', 'BedtimeEnd' => '2026-12-03T07:05:00.000+01:00',
            ]],
            ['timestamp' => '2026-12-03T14:00:00.000+01:00', 'entryData' => ['Duration' => 1200, 'LightSleepDuration' => 1200, 'IsNap' => true]],
        ]);

        $this->assertSame(['2026-12-03'], array_keys($days));
        $this->assertSame(7.5, $days['2026-12-03']['sleep_hours']);
        $this->assertSame(81, $days['2026-12-03']['sleep_score']);
        $this->assertSame(52, $days['2026-12-03']['hrv']);
        $this->assertSame(44, $days['2026-12-03']['resting_hr']);
    }

    public function test_resources_from_a_webhook_extend_the_day(): void
    {
        $this->connect();
        $health = app(SuuntoHealthImporter::class);

        $health->fromWebhook($this->user->fresh(), 'SUUNTO_247_RECOVERY_CREATED', [
            ['timestamp' => '2026-12-03T07:00:00.000+01:00', 'entryData' => ['Balance' => 0.93]],
            ['timestamp' => '2026-12-03T09:00:00.000+01:00', 'entryData' => ['Balance' => 0.71]],
        ]);
        $health->fromWebhook($this->user->fresh(), 'SUUNTO_247_RECOVERY_CREATED', [
            ['timestamp' => '2026-12-03T11:00:00.000+01:00', 'entryData' => ['Balance' => 0.64]],
        ]);

        $day = GarminDailyMetric::where('user_id', $this->user->id)->sole();
        $this->assertSame('suunto', $day->source);
        $this->assertSame(64, (int) $day->body_battery_low);
        $this->assertSame(93, (int) $day->body_battery_high);
        $this->assertSame(64, (int) $day->body_battery_now);
        $this->assertSame('11:00', $day->body_battery_at->format('H:i'));
    }

    public function test_garmin_and_coros_win_over_suunto(): void
    {
        $this->connect();
        $this->assertTrue(app(SuuntoHealthImporter::class)->reads($this->user->fresh()));

        \App\Models\CorosConnection::create(['user_id' => $this->user->id, 'coros_user_id' => 'x', 'client_id' => 'c', 'access_token' => 't', 'refresh_token' => 'r', 'ai_consent_at' => now()]);
        $this->assertFalse(app(SuuntoHealthImporter::class)->reads($this->user->fresh()));
    }

    // ── Webhook ─────────────────────────────────────────────────────────────

    public function test_the_webhook_needs_a_valid_signature(): void
    {
        $this->connect();

        $this->postWebhook(['type' => 'WORKOUT_CREATED', 'username' => 'johndoe123', 'workout' => $this->workout()], 'wrong')->assertStatus(401);
        $this->postWebhook(['type' => 'WORKOUT_CREATED', 'username' => 'johndoe123', 'workout' => $this->workout()], null)->assertStatus(401);

        Queue::assertNothingPushed();
        $this->assertDatabaseHas('suunto_webhook_events', ['outcome' => 'bad_signature']);
    }

    public function test_a_signed_workout_webhook_queues_the_import(): void
    {
        $this->connect();

        $this->postWebhook([
            'type' => 'WORKOUT_CREATED', 'username' => 'johndoe123', 'workout' => $this->workout(),
            'gear' => ['manufacturer' => 'Suunto', 'name' => 'Suunto Race S', 'productType' => 'SPORT_WATCH'],
        ])->assertOk();

        Queue::assertPushed(ImportSuuntoWorkoutJob::class, fn ($job) => $job->device === 'Suunto Race S' && $job->workout['workoutKey'] === '67604889401b942184624cb8');
        $this->assertDatabaseHas('suunto_webhook_events', ['type' => 'WORKOUT_CREATED', 'outcome' => 'queued', 'entity_id' => '67604889401b942184624cb8']);
    }

    public function test_the_webhook_import_takes_the_device_and_needs_only_the_fit_call(): void
    {
        $this->connect();
        Http::fake([self::API . '/v3/workouts/*/fit' => Http::response('', 404)]);

        $outcome = app(SuuntoActivityImporter::class)->importFromWebhook($this->user->fresh(), $this->workout(), 'Suunto Race S');

        $this->assertSame('imported', $outcome);
        $this->assertSame('Suunto Race S', Activity::where('user_id', $this->user->id)->sole()->device_name);
        $this->assertSame('Suunto Race S', $this->user->fresh()->suuntoConnection->device_name);
        Http::assertSentCount(1);
    }

    public function test_a_sleep_webhook_is_stored_without_calling_suunto(): void
    {
        $this->connect();

        $this->postWebhook(['type' => 'SUUNTO_247_SLEEP_CREATED', 'username' => 'johndoe123', 'samples' => [
            ['timestamp' => '2026-12-02T23:10:00.000+01:00', 'entryData' => ['LightSleepDuration' => 20000, 'BedtimeEnd' => '2026-12-03T07:00:00.000+01:00']],
        ]])->assertOk();

        Queue::assertPushed(ImportSuuntoHealthJob::class, fn ($job) => $job->type === 'SUUNTO_247_SLEEP_CREATED' && count($job->samples) === 1);
    }

    public function test_an_unknown_user_is_answered_with_200(): void
    {
        $this->postWebhook(['type' => 'WORKOUT_CREATED', 'username' => 'nobody', 'workout' => $this->workout()])->assertOk();
        $this->assertDatabaseHas('suunto_webhook_events', ['outcome' => 'unknown_user']);
    }

    // ── Guides ──────────────────────────────────────────────────────────────

    private function planned(array $extra = []): TrainingSession
    {
        return TrainingSession::create($extra + [
            'user_id' => $this->user->id, 'planned_date' => '2026-12-04', 'type' => 'interval', 'status' => 'planned',
            'title' => 'Intervalle 5×1000 m', 'intensity' => 'high', 'description' => 'Schnell, aber kontrolliert – für die Ökonomie.',
            'distance_km' => 9.5, 'duration_min' => 55,
            'steps' => [
                ['type' => 'warmup', 'duration_min' => 15, 'pace_target' => '5:30'],
                ['type' => 'work', 'distance_m' => 1000, 'duration_min' => 3.9, 'pace_target' => '3:55', 'repetitions' => 5],
                ['type' => 'recovery', 'duration_min' => 2, 'repetitions' => 5],
                ['type' => 'cooldown', 'open' => true],
            ],
        ]);
    }

    public function test_a_run_becomes_a_guide_the_watch_can_read(): void
    {
        $guide = app(SuuntoGuideBuilder::class)->forSession($this->planned());

        $this->assertSame('sequence', $guide['type']);
        $this->assertSame('Zone3', $guide['owner']);
        $this->assertSame([1], $guide['activities']);
        $this->assertSame('2026-12-04', $guide['localDate']);
        $this->assertSame('Intervalle 5x1000 m', $guide['name']);
        $this->assertStringContainsString('fuer die Oekonomie', $guide['description']);
        $this->assertLessThanOrEqual(23, mb_strlen($guide['shortDescription']));

        [$warmup, $repeat, $cooldown, $done] = $guide['steps'];
        $this->assertSame('stepDuration', $warmup['transitions'][0]['condition']['type']);
        $this->assertSame(900.0, $warmup['transitions'][0]['condition']['value']);
        // Ein- und Auslaufen tragen ihre Pace (Jan, 05.12.2026), nur Pausen nicht.
        $this->assertContains('targetPace', array_column($warmup['fields'], 'type'));

        $this->assertSame('repeat', $repeat['type']);
        $this->assertSame(5, $repeat['times']);
        $work = $repeat['steps'][0];
        $this->assertSame('stepDistance', $work['transitions'][0]['condition']['type']);
        $this->assertTrue($work['createManualLap']);
        $target = collect($work['fields'])->firstWhere('type', 'targetPace');
        $this->assertEqualsWithDelta(1000 / 235 * 0.95, $target['min'], 0.001);
        $this->assertEqualsWithDelta(1000 / 235 * 1.05, $target['max'], 0.001);

        $this->assertSame('manualLap', $cooldown['transitions'][0]['condition']['type']);
        $this->assertSame('Geschafft', $done['title']);

        foreach ([$warmup, $work, $cooldown] as $step) {
            $this->assertLessThanOrEqual(13, mb_strlen($step['title']));
            $this->assertLessThanOrEqual(54, mb_strlen($step['notification']['text']));
        }
    }

    public function test_the_zip_holds_guide_json_and_a_300px_icon(): void
    {
        $builder = app(SuuntoGuideBuilder::class);
        $bytes   = $builder->zip($builder->forSession($this->planned()));

        $path = tempnam(sys_get_temp_dir(), 'zip');
        file_put_contents($path, $bytes);
        $zip = new ZipArchive();
        $zip->open($path);
        $this->assertSame('Zone3', json_decode($zip->getFromName('guide.json'), true)['owner']);
        [$w, $h] = getimagesizefromstring($zip->getFromName('icon.png'));
        $this->assertSame([300, 300], [$w, $h]);
        $zip->close();
        unlink($path);
    }

    public function test_guides_are_created_updated_and_removed_by_hash(): void
    {
        $this->connect();
        $session = $this->planned();
        $race    = $this->planned(['type' => 'race_prep', 'title' => 'Rennen', 'planned_date' => '2026-12-06', 'steps' => null]);
        Http::fake([
            self::API . '/v2/guides/files'   => Http::response(['error' => null, 'payload' => ['id' => 'oxrgorwo']], 201),
            self::API . '/v2/guides/files/*' => Http::response(['error' => null, 'payload' => ['id' => 'oxrgorwo']]),
        ]);
        $sync = app(SuuntoGuideSync::class);

        $this->assertSame(['written' => 1, 'removed' => 0, 'unchanged' => 0], $sync->sync($this->user->fresh()));
        $this->assertSame('oxrgorwo', SuuntoScheduledGuide::sole()->guide_id);
        Http::assertSent(fn (Request $r) => $r->method() === 'POST' && $r->hasHeader('Content-Type', 'application/zip'));

        // Unverändert: kein Aufruf.
        Http::fake();
        $this->assertSame(['written' => 0, 'removed' => 0, 'unchanged' => 1], $sync->sync($this->user->fresh()));
        Http::assertNothingSent();

        // Geändert: PUT auf denselben Guide.
        Http::fake([self::API . '/v2/guides/files/*' => Http::response(['error' => null, 'payload' => ['id' => 'oxrgorwo']])]);
        $session->update(['title' => 'Intervalle 6×1000 m']);
        $this->assertSame(1, $sync->sync($this->user->fresh())['written']);
        Http::assertSent(fn (Request $r) => $r->method() === 'PUT' && str_ends_with($r->url(), '/v2/guides/files/oxrgorwo'));

        // Gelöscht: Guide geht von der Uhr.
        Http::fake([self::API . '/v2/guides/files/*' => Http::response(null, 204)]);
        $session->delete();
        $this->assertSame(1, $sync->sync($this->user->fresh())['removed']);
        $this->assertDatabaseCount('suunto_scheduled_guides', 0);
        Http::assertSent(fn (Request $r) => $r->method() === 'DELETE');
        $this->assertNotNull($race);
    }

    public function test_a_known_external_id_is_updated_instead_of_failing(): void
    {
        $this->connect();
        $session = $this->planned();
        Http::fake([
            self::API . '/v2/guides/files'   => Http::response(['error' => ['description' => "Conflicting 'externalId'"]], 409),
            self::API . '/v2/guides/items'   => Http::response(['payload' => [['id' => 'old1', 'externalId' => 'zone3-session-' . $session->id]]]),
            self::API . '/v2/guides/files/*' => Http::response(['payload' => ['id' => 'old1']]),
        ]);

        app(SuuntoGuideSync::class)->sync($this->user->fresh());

        $this->assertSame('old1', SuuntoScheduledGuide::sole()->guide_id);
    }

    // ── Trennen ─────────────────────────────────────────────────────────────

    public function test_disconnecting_removes_guides_deauthorizes_and_deletes_everything_from_suunto(): void
    {
        $connection = $this->connect();
        $session    = $this->planned();
        SuuntoScheduledGuide::create(['user_id' => $this->user->id, 'training_session_id' => $session->id, 'guide_id' => 'g1', 'planned_date' => '2026-12-04', 'payload_hash' => 'x']);
        Activity::create(['user_id' => $this->user->id, 'source' => 'suunto', 'suunto_start' => 1764745200, 'type' => 'Run', 'name' => 'Lauf', 'distance' => 5000, 'moving_time' => 1500, 'elapsed_time' => 1500, 'start_date' => now()->subDay()]);
        GarminDailyMetric::create(['user_id' => $this->user->id, 'date' => '2026-12-03', 'source' => 'suunto', 'hrv' => 50]);
        Http::fake([
            self::API . '/v2/guides/files/g1'            => Http::response(null, 204),
            'cloudapi-oauth.suunto.com/oauth/deauthorize*' => Http::response(null, 200),
        ]);

        $this->actingAs($this->user)->delete(route('suunto.connection.destroy'))->assertRedirect();

        $this->assertDatabaseCount('suunto_connections', 0);
        $this->assertDatabaseCount('suunto_scheduled_guides', 0);
        $this->assertSame(0, Activity::where('user_id', $this->user->id)->count());
        $this->assertSame(0, GarminDailyMetric::where('user_id', $this->user->id)->count());
        Http::assertSent(fn (Request $r) => str_contains($r->url(), '/oauth/deauthorize?client_id=cid'));
        $this->assertNotNull($connection);
    }

    public function test_the_admin_and_the_device_page_know_suunto(): void
    {
        $this->connect();

        $this->assertContains('Suunto', app(\App\Services\Admin\AdminInsights::class)->deviceNames($this->user->fresh()));
        $this->assertArrayHasKey('suunto', \App\Services\Admin\AdminPushService::GROUPS);
        $this->assertArrayHasKey('suunto', app(\App\Services\SystemHealth::class)->providerWebhooks());
    }
}
