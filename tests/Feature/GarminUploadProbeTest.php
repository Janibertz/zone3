<?php

namespace Tests\Feature;

use App\Console\Commands\ProbeGarminUpload;
use App\Models\Activity;
use App\Models\ActivityStream;
use App\Models\GarminConnection;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

/** Der vorübergehende Versuch, eine Ride-Fahrt zu Garmin hochzuladen. */
class GarminUploadProbeTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-30 13:00:00');
        config(['services.garmin.api_url' => 'https://apis.garmin.com']);

        $this->user = User::factory()->onboarded()->create();
        $this->user->forceFill(['is_admin' => true])->save();

        GarminConnection::create([
            'user_id'                 => $this->user->id,
            'garmin_user_id'          => 'g-1',
            'access_token'            => 'geheimer-token',
            'refresh_token'           => 'r',
            'access_token_expires_at' => now()->addDay(),
            'permissions'             => ['ACTIVITY_EXPORT'],
            'ai_consent_at'           => now(),
        ]);

        $start = now()->subDay();
        $ride  = Activity::create([
            'user_id'      => $this->user->id,
            'source'       => Activity::SOURCE_RIDE,
            'ride_start'   => $start->timestamp,
            'name'         => 'Rampentest',
            'type'         => 'VirtualRide',
            'start_date'   => $start,
            'distance'     => 1000,
            'moving_time'  => 60,
            'elapsed_time' => 60,
        ]);
        ActivityStream::create([
            'activity_id' => $ride->id,
            'source'      => Activity::SOURCE_RIDE,
            'interval_s'  => 2,
            'points'      => 3,
            'data'        => ['t' => [0, 2, 4], 'w' => [100, 110, 120], 'hr' => [90, 91, 92], 'cad' => [80, 80, 80], 'v' => [8, 8, 8], 'd' => [0, 16, 32]],
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function fake(int $status): void
    {
        Http::fake([
            'apis.garmin.com/wellness-api/rest/user/permissions' => Http::response(['permissions' => ['ACTIVITY_EXPORT']]),
            'apis.garmin.com/*'                                 => Http::response('Antwort', $status),
        ]);
    }

    private function uploads(): array
    {
        return Http::recorded(fn (Request $r) => $r->method() === 'POST')
            ->map(fn ($pair) => parse_url($pair[0]->url(), PHP_URL_PATH))->values()->all();
    }

    public function test_it_tries_three_addresses_with_the_fit_file_and_shows_the_answers(): void
    {
        $this->fake(404);

        $this->artisan('garmin:probe-upload', ['user' => $this->user->id])
            ->expectsOutputToContain('HTTP 404')
            ->doesntExpectOutputToContain('geheimer-token')
            ->assertSuccessful();

        $this->assertSame(ProbeGarminUpload::PATHS, $this->uploads());
        Http::assertSent(fn (Request $r) => $r->method() === 'POST'
            && str_starts_with($r->url(), 'https://apis.garmin.com/')
            && $r->hasHeader('Authorization', 'Bearer geheimer-token')
            && $r->isMultipart()
            && str_contains($r->body(), '.FIT'));
    }

    public function test_it_stops_as_soon_as_garmin_takes_the_ride(): void
    {
        foreach ([201, 409] as $status) {
            Http::swap(new \Illuminate\Http\Client\Factory());
            $this->fake($status);

            $this->artisan('garmin:probe-upload', ['user' => $this->user->id])->assertSuccessful();

            $this->assertSame([ProbeGarminUpload::PATHS[0]], $this->uploads());
        }
    }

    public function test_a_token_sent_back_by_the_server_is_masked(): void
    {
        $lines = [];
        Log::listen(function ($entry) use (&$lines) {
            $lines[] = json_encode($entry->context, JSON_UNESCAPED_UNICODE);
        });
        Http::fake([
            'apis.garmin.com/wellness-api/rest/user/permissions' => Http::response(['permissions' => []]),
            'apis.garmin.com/*'                                 => Http::response('Authorization: Bearer geheimer-token', 401),
        ]);

        $this->artisan('garmin:probe-upload', ['user' => $this->user->id])
            ->expectsOutputToContain('[Token]')
            ->doesntExpectOutputToContain('geheimer-token')
            ->assertSuccessful();

        $this->assertStringContainsString('[Token]', implode('', $lines));
        $this->assertStringNotContainsString('geheimer-token', implode('', $lines));
    }

    public function test_only_an_admin_account_is_used(): void
    {
        $this->fake(404);
        $this->user->forceFill(['is_admin' => false])->save();

        $this->artisan('garmin:probe-upload', ['user' => $this->user->id])->assertFailed();

        Http::assertNothingSent();
    }
}
