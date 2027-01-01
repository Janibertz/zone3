<?php

namespace Tests\Feature;

use App\Mail\MonthlyReviewMail;
use App\Models\Activity;
use App\Models\PushSubscription;
use App\Models\User;
use App\Services\WebPushService;
use App\Services\WrappedService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Mockery;
use Tests\TestCase;

/**
 * Der Monatsrückblick am 1. um 09:00 (`review:monthly`). Am 01.01.2027 brach er
 * beim ersten Athleten ab („Undefined array key runs“): der Rückblick rechnet
 * seit dem 18.12.2026 alle Sportarten und kennt keine „Läufe“ mehr, Push und
 * Mail lasen noch die alten Felder. Feste Gegenwart.
 */
class MonthlyReviewCommandTest extends TestCase
{
    use RefreshDatabase;

    private int $seq = 9000;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2027-01-01 09:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function add(User $u, string $type, string $at, int $meters, int $sec): void
    {
        Activity::create([
            'user_id' => $u->id, 'strava_id' => $this->seq++, 'name' => 'Einheit', 'type' => $type,
            'distance' => $meters, 'moving_time' => $sec, 'elapsed_time' => $sec,
            'average_speed' => $meters > 0 ? $meters / $sec : 0, 'start_date' => $at, 'start_lat' => 52.37,
        ]);
    }

    private function athlete(string $name, bool $push): User
    {
        $u = User::factory()->create([
            'name' => $name, 'notify_monthly_review' => true, 'push_notifications_enabled' => $push,
        ]);
        if ($push) {
            PushSubscription::create(['user_id' => $u->id, 'kind' => 'apns', 'endpoint' => 'tok-' . $u->id]);
        }
        return $u;
    }

    public function test_every_athlete_with_december_data_gets_push_and_mail(): void
    {
        Mail::fake();

        $lena = $this->athlete('Lena Test', true);
        $this->add($lena, 'Run', '2026-12-05 08:00:00', 10000, 3000);
        $this->add($lena, 'Ride', '2026-12-12 09:00:00', 40000, 5400);
        $this->add($lena, 'WeightTraining', '2026-12-14 18:00:00', 0, 2400);

        $tim = $this->athlete('Tim Test', true);
        $this->add($tim, 'Run', '2026-12-20 08:00:00', 5000, 1600);

        $ohne = $this->athlete('Ohne Daten', true);

        $pushes = [];
        $push = Mockery::mock(WebPushService::class);
        $push->shouldReceive('sendToUser')->andReturnUsing(function ($user, $title, $body, $url) use (&$pushes) {
            $pushes[$user->id] = compact('title', 'body', 'url');
        });
        $this->app->instance(WebPushService::class, $push);

        $this->artisan('review:monthly')->assertExitCode(0);

        $this->assertSame([$lena->id, $tim->id], array_keys($pushes));
        $this->assertSame('Dein Rückblick: Dezember 2026', $pushes[$lena->id]['title']);
        $this->assertSame('50 km · 3 Einheiten. Tipp hier für deinen Monatsrückblick.', $pushes[$lena->id]['body']);
        $this->assertSame('5 km · 1 Einheit. Tipp hier für deinen Monatsrückblick.', $pushes[$tim->id]['body']);
        $this->assertSame('/rueckblick?jahr=2026&monat=12', $pushes[$lena->id]['url']);

        Mail::assertSent(MonthlyReviewMail::class, 2);
        Mail::assertSent(MonthlyReviewMail::class, fn ($m) => $m->hasTo($lena->email));
        Mail::assertNotSent(MonthlyReviewMail::class, fn ($m) => $m->hasTo($ohne->email));
    }

    public function test_the_mail_renders_with_the_new_review(): void
    {
        $lena = $this->athlete('Lena Test', false);
        $this->add($lena, 'Run', '2026-12-05 08:00:00', 10000, 3000);
        $this->add($lena, 'Swim', '2026-12-06 18:00:00', 2000, 2700);

        $stats = app(WrappedService::class)->generate($lena, 'month', 2026, 12);
        $html  = (new MonthlyReviewMail($stats, $stats['period_label'], 'Lena', 'https://zone3.run/rueckblick?jahr=2026&monat=12', 'https://zone3.run/profile'))->render();

        $this->assertStringContainsString('Dein Rückblick: Dezember 2026', $html);
        $this->assertStringContainsString('Einheiten', $html);
        $this->assertStringContainsString('Längster Lauf', $html);
        $this->assertStringContainsString('jahr=2026&amp;monat=12', $html);
        $this->assertStringNotContainsString('Läufe', $html);
    }

    public function test_one_failing_athlete_does_not_stop_the_others(): void
    {
        Mail::fake();

        $a = $this->athlete('Anna Test', true);
        $this->add($a, 'Run', '2026-12-05 08:00:00', 10000, 3000);
        $b = $this->athlete('Ben Test', true);
        $this->add($b, 'Run', '2026-12-06 08:00:00', 8000, 2500);

        $push = Mockery::mock(WebPushService::class);
        $push->shouldReceive('sendToUser')->andReturnUsing(function ($user) use ($a) {
            if ($user->id === $a->id) {
                throw new \RuntimeException('APNs weg');
            }
        });
        $this->app->instance(WebPushService::class, $push);

        $this->artisan('review:monthly')->assertExitCode(0);

        Mail::assertSent(MonthlyReviewMail::class, fn ($m) => $m->hasTo($b->email));
    }

    public function test_a_strength_only_month_shows_no_kilometres(): void
    {
        $user = $this->athlete('Ole', false);
        $this->add($user, 'WeightTraining', '2026-12-10 18:00:00', 0, 3600);

        $stats = app(\App\Services\WrappedService::class)->generate($user, 'month', 2026, 12);
        $html = (new MonthlyReviewMail($stats, $stats['period_label'], 'Ole', 'https://zone3.run/rueckblick?jahr=2026&monat=12', 'https://zone3.run/profile'))->render();

        $this->assertStringNotContainsString('Kilometer', $html);
        $this->assertStringContainsString('1</div>', $html);
        $this->assertStringContainsString('Stunde<', $html);
        $this->assertStringNotContainsString('Stunden', $html);
    }
}
