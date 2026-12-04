<?php

namespace Tests\Feature;

use App\Models\Activity;
use App\Models\User;
use App\Services\ActivityImportService;
use App\Services\ActivityMatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

/**
 * Befund B11 der Plattform-Analyse (04.12.2026): `store()` sucht erst und
 * legt dann an. Zwei Importe desselben Athleten zur selben Zeit (Webhook und
 * Abgleich, oder zwei Quellen für eine Fahrt) endeten in einer Ausnahme oder
 * in zwei Zeilen. Jetzt läuft je Athlet nur einer.
 */
class ImportLockTest extends TestCase
{
    use RefreshDatabase;

    private function ride(array $attributes = []): array
    {
        return $attributes + [
            'name' => 'Zwift', 'type' => 'VirtualRide', 'distance' => 30000,
            'moving_time' => 3600, 'elapsed_time' => 3600, 'start_date' => now()->subHour(),
        ];
    }

    /** Ein Zwilling, der mitten in der Suche auftaucht — so sieht ein zweiter Prozess von innen aus. */
    private function raceDuringSearch(callable $other): void
    {
        $this->app->bind(ActivityMatcher::class, fn () => new class($other) extends ActivityMatcher {
            public function __construct(private $other) {}

            public function findTwin(int $userId, string $source, array $attributes, ?int $otherId = null): ?Activity
            {
                ($this->other)();

                return null;
            }
        });
    }

    public function test_the_import_holds_a_lock_per_athlete_while_it_stores(): void
    {
        $user = User::factory()->create();
        $held = null;

        $this->raceDuringSearch(function () use ($user, &$held) {
            // Während der Suche ist die Sperre vergeben; die eines anderen Athleten nicht.
            $held = [
                'same'  => ! Cache::lock("activity-import:{$user->id}", 5)->get(),
                'other' => ($l = Cache::lock('activity-import:' . ($user->id + 1), 5))->get(),
            ];
            $l->release();
        });

        app(ActivityImportService::class)->store($user->id, Activity::SOURCE_STRAVA, 501, $this->ride());

        $this->assertSame(['same' => true, 'other' => true], $held);

        // Danach ist sie wieder frei.
        $this->assertTrue(Cache::lock("activity-import:{$user->id}", 5)->get());
    }

    public function test_the_lock_is_released_when_the_import_fails(): void
    {
        $user = User::factory()->create();

        $this->raceDuringSearch(fn () => throw new \RuntimeException('kaputt'));

        try {
            app(ActivityImportService::class)->store($user->id, Activity::SOURCE_STRAVA, 502, $this->ride());
            $this->fail('Die Ausnahme hätte durchgehen müssen.');
        } catch (\RuntimeException $e) {
            $this->assertSame('kaputt', $e->getMessage());
        }

        $this->assertTrue(Cache::lock("activity-import:{$user->id}", 5)->get());
    }

    /** Hängt ein anderer Import, kommt der Lauf trotzdem an — mit einer Warnung im Log. */
    public function test_a_stuck_lock_does_not_lose_the_activity(): void
    {
        Log::spy();

        $user  = User::factory()->create();
        $stuck = Cache::lock("activity-import:{$user->id}", 60);
        $this->assertTrue($stuck->get());

        // Nicht acht Sekunden warten: die Wartezeit ist eine Konstante der Klasse.
        $service = app(ActivityImportService::class);
        $wait    = new \ReflectionClassConstant($service, 'LOCK_WAIT_SECONDS');
        $this->assertLessThanOrEqual(10, $wait->getValue());

        Cache::shouldReceive('lock')->once()->with("activity-import:{$user->id}", 30)->andReturn(new class {
            public function block(int $seconds): void
            {
                throw new \Illuminate\Contracts\Cache\LockTimeoutException;
            }
        });

        $activity = $service->store($user->id, Activity::SOURCE_STRAVA, 503, $this->ride());

        $this->assertTrue($activity->wasRecentlyCreated);
        Log::shouldHaveReceived('warning')->withArgs(fn ($message) => str_starts_with($message, 'Import ohne Sperre'));
    }

    /**
     * Ohne Sperre schreibt ein anderer Prozess dieselbe Aktivität zwischen
     * Suche und Anlegen. Vorher: Ausnahme am Unique-Index, der Webhook
     * antwortete mit 500. Jetzt: die Zeile ist da, also kein neuer Lauf.
     */
    public function test_the_same_activity_written_meanwhile_is_taken_over(): void
    {
        $user = User::factory()->create();

        $this->raceDuringSearch(fn () => Activity::create(
            ['user_id' => $user->id, 'strava_id' => 504, 'source' => Activity::SOURCE_STRAVA] + $this->ride(),
        ));

        $activity = app(ActivityImportService::class)->store($user->id, Activity::SOURCE_STRAVA, 504, $this->ride());

        $this->assertFalse($activity->wasRecentlyCreated);
        $this->assertSame(1, Activity::where('user_id', $user->id)->count());
    }

    /** Nacheinander — so wie mit Sperre — hängt sich die zweite Quelle an die Zeile der ersten. */
    public function test_two_sources_one_after_the_other_make_one_row(): void
    {
        $user    = User::factory()->create();
        $service = app(ActivityImportService::class);
        $start   = now()->subHours(2);

        $first  = $service->store($user->id, Activity::SOURCE_STRAVA, 505, $this->ride(['start_date' => $start]));
        $second = $service->store($user->id, Activity::SOURCE_ROUVY, $start->timestamp, $this->ride(['start_date' => $start, 'distance' => 30100]));

        $this->assertTrue($first->wasRecentlyCreated);
        $this->assertFalse($second->wasRecentlyCreated);
        $this->assertSame($first->id, $second->id);
        $this->assertSame(1, Activity::where('user_id', $user->id)->count());
    }
}
