<?php

namespace Tests\Feature;

use App\Services\Release\BigUpdate;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Jan, 30.12.2026: „Also es soll am 31.12. um 23:59:59 live gehen.“ Den
 * Zeitpunkt des großen Updates trägt eine Migration ein, aber nur in der
 * Produktion: Tests und die Browser-Test-Datenbank laufen dieselben
 * Migrationen, und mit gesetztem Zeitpunkt wäre dort ab dem 01.01.2027
 * alles „live“, ohne dass jemand Code angefasst hat.
 */
class BigUpdateScheduleTest extends TestCase
{
    use RefreshDatabase;

    private const MIGRATION = 'database/migrations/2026_12_30_060000_schedule_big_update.php';

    private const DROP = '2026-12-31 23:59:59';

    protected function setUp(): void
    {
        parent::setUp();
        $this->at('2026-12-30 09:00:00');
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
        // Der Zeitpunkt liegt 30 s im Cache; die Uhr der Tests springt.
        app(BigUpdate::class)->forget();
    }

    private function migrate(string $environment): void
    {
        $this->app->detectEnvironment(fn () => $environment);
        (require base_path(self::MIGRATION))->up();
        app(BigUpdate::class)->forget();
    }

    public function test_the_test_database_has_no_date_after_migrating(): void
    {
        // RefreshDatabase hat die Migration schon laufen lassen.
        $this->assertNull(app(BigUpdate::class)->liveAt());
    }

    public function test_outside_production_the_migration_sets_nothing(): void
    {
        foreach (['testing', 'local', 'staging'] as $environment) {
            $this->migrate($environment);

            $this->assertNull(app(BigUpdate::class)->liveAt(), $environment);
        }
    }

    public function test_in_production_it_schedules_new_years_eve_in_berlin_time(): void
    {
        $this->migrate('production');

        $at = app(BigUpdate::class)->liveAt();

        $this->assertNotNull($at);
        $this->assertSame('Europe/Berlin', $at->getTimezone()->getName());
        $this->assertSame(self::DROP, $at->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-31 22:59:59', $at->copy()->utc()->format('Y-m-d H:i:s'));
    }

    public function test_a_date_jan_already_set_stays(): void
    {
        app(BigUpdate::class)->set('2027-01-05 08:00');

        $this->migrate('production');

        $this->assertSame('2027-01-05 08:00:00', app(BigUpdate::class)->liveAt()->format('Y-m-d H:i:s'));
    }

    public function test_it_goes_live_at_the_last_second_of_the_year_not_before(): void
    {
        $this->migrate('production');

        $this->at('2026-12-31 23:59:58');
        $this->assertFalse(app(BigUpdate::class)->live());
        $this->assertFalse(app(BigUpdate::class)->bold(null));

        $this->at(self::DROP);
        $this->assertTrue(app(BigUpdate::class)->live());
        $this->assertTrue(app(BigUpdate::class)->bold(null));
        $this->assertTrue(app(BigUpdate::class)->points(null));
    }

    public function test_rolling_back_leaves_the_date_alone(): void
    {
        $this->migrate('production');

        (require base_path(self::MIGRATION))->down();
        app(BigUpdate::class)->forget();

        $this->assertSame(self::DROP, app(BigUpdate::class)->liveAt()->format('Y-m-d H:i:s'));
    }
}
