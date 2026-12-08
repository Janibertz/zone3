<?php

namespace Tests\Feature;

use App\Models\CorosConnection;
use App\Models\GarminConnection;
use App\Models\GarminDailyMetric;
use App\Models\PolarConnection;
use App\Models\SuuntoConnection;
use App\Models\User;
use App\Models\WhoopConnection;
use App\Services\PhoneHealth\PhoneHealthImporter;
use App\Services\PhoneHealth\Platform;
use App\Services\Coros\CorosHealthImporter;
use App\Services\FatigueCheck;
use App\Services\Garmin\GarminDisconnector;
use App\Services\Garmin\GarminHealthImporter;
use App\Services\GarminHealthSummary;
use App\Services\Health\HealthSources;
use App\Services\Polar\PolarHealthImporter;
use App\Services\Suunto\SuuntoHealthImporter;
use App\Services\Whoop\WhoopHealthImporter;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Erholungswerte: eine Rangfolge, eine Tageszeile je Quelle (Befund B12 der
 * Plattform-Analyse, 04.12.2026).
 *
 * Vorher stand die Rangfolge in jedem Importer als eigene Kette, alle Uhren
 * teilten sich eine Zeile je Tag, `source` zeigte den letzten Schreiber,
 * und Garmin trennen löschte auch die Werte der anderen Uhren.
 */
class HealthSourcesTest extends TestCase
{
    use RefreshDatabase;

    private const TODAY = '2026-12-04';

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(self::TODAY . ' 09:00:00');
        $this->withoutVite();
        $this->user = User::factory()->onboarded()->create();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function connect(string $source): void
    {
        $id = $this->user->id;
        match ($source) {
            'garmin' => GarminConnection::create([
                'user_id' => $id, 'garmin_user_id' => 'g-1', 'access_token' => 'a', 'refresh_token' => 'r',
                'access_token_expires_at' => now()->addHours(20), 'permissions' => [GarminConnection::HEALTH], 'ai_consent_at' => now(),
            ]),
            'coros' => CorosConnection::create([
                'user_id' => $id, 'client_id' => 'c', 'access_token' => 't', 'refresh_token' => 'r',
                'access_token_expires_at' => now()->addDays(20), 'ai_consent_at' => now(),
            ]),
            'suunto' => SuuntoConnection::create(['user_id' => $id, 'suunto_username' => 'jan', 'access_token' => 't', 'expires_at' => now()->addDay(), 'ai_consent_at' => now()]),
            'whoop'  => WhoopConnection::create(['user_id' => $id, 'whoop_user_id' => 10129, 'access_token' => 't', 'refresh_token' => 'r', 'expires_at' => now()->addHour(), 'ai_consent_at' => now()]),
            'polar'  => PolarConnection::create(['user_id' => $id, 'polar_user_id' => 1, 'access_token' => 't', 'ai_consent_at' => now()]),
            'apple'  => $this->user->forceFill(['apple_health_consent_at' => now()])->save(),
            'health_connect' => $this->user->forceFill(['health_connect_consent_at' => now()])->save(),
        };
    }

    private function row(string $date, string $source, array $values): GarminDailyMetric
    {
        return GarminDailyMetric::create(['user_id' => $this->user->id, 'date' => $date, 'source' => $source] + $values);
    }

    public function test_the_order_is_garmin_coros_suunto_whoop_polar_then_apple_then_health_connect(): void
    {
        $this->assertNull(HealthSources::leading($this->user));
        $this->assertFalse($this->user->receivesHealthMetrics());

        // Von hinten nach vorn verbinden: jede neue Quelle übernimmt.
        foreach (array_reverse(HealthSources::ORDER) as $source) {
            $this->connect($source);
            $user = $this->user->fresh();

            $this->assertSame($source, HealthSources::leading($user), "{$source} führt, sobald verbunden");
            $this->assertTrue($user->receivesHealthMetrics());
            $this->assertSame(! in_array($source, HealthSources::PHONE, true), $user->receivesWatchHealthMetrics());

            // Genau ein Importer liest.
            $this->assertSame($source === 'suunto', app(SuuntoHealthImporter::class)->reads($user));
            $this->assertSame($source === 'whoop', app(WhoopHealthImporter::class)->reads($user));
            $this->assertSame($source === 'polar', app(PolarHealthImporter::class)->reads($user));
        }

        $this->assertSame('Garmin', HealthSources::label(HealthSources::leading($this->user->fresh())));
    }

    public function test_a_watch_that_does_not_lead_writes_nothing(): void
    {
        Http::fake();
        $this->connect('garmin');
        $this->connect('coros');
        $this->connect('polar');
        $user = $this->user->fresh();

        $this->assertNull(app(CorosHealthImporter::class)->sync($user));
        $this->assertNull(app(PolarHealthImporter::class)->sync($user));
        Http::assertNothingSent();
        $this->assertSame(0, GarminDailyMetric::count());
    }

    public function test_each_source_has_its_own_row_for_the_day(): void
    {
        // Polar hat heute schon geschrieben, dann verbindet der Athlet
        // Garmin und die Uhr pusht denselben Tag. Vorher: eine Zeile mit
        // Polars Schlaf und Garmins HRV, als „garmin“ beschriftet.
        $this->connect('polar');
        $this->row(self::TODAY, 'polar', ['hrv' => 61.0, 'sleep_hours' => 7.4, 'sleep_score' => 82]);
        $this->connect('garmin');

        app(GarminHealthImporter::class)->import(['hrv' => [[
            'userId' => 'g-1', 'calendarDate' => self::TODAY, 'lastNightAvg' => 48,
        ]]]);

        $rows = GarminDailyMetric::where('user_id', $this->user->id)->orderBy('source')->get();
        $this->assertSame(['garmin', 'polar'], $rows->pluck('source')->all());

        $garmin = $rows->firstWhere('source', 'garmin');
        $this->assertSame(48.0, $garmin->hrv);
        $this->assertNull($garmin->sleep_hours, 'Polars Schlaf steht nicht in Garmins Zeile');

        $polar = $rows->firstWhere('source', 'polar');
        $this->assertSame(61.0, $polar->hrv, 'Polars Zeile bleibt, wie sie war');
        $this->assertSame(82, $polar->sleep_score);

        // Ein zweiter Push desselben Tages füllt Garmins Zeile, legt keine dritte an.
        app(GarminHealthImporter::class)->import(['dailies' => [[
            'userId' => 'g-1', 'calendarDate' => self::TODAY, 'restingHeartRateInBeatsPerMinute' => 47, 'steps' => 4200,
        ]]]);
        $this->assertSame(2, GarminDailyMetric::count());
        $this->assertSame(47, $garmin->fresh()->resting_hr);
    }

    public function test_reading_takes_one_row_per_day_from_the_leading_source(): void
    {
        $this->row('2026-12-01', 'polar', ['hrv' => 60.0]);
        $this->row('2026-12-02', 'polar', ['hrv' => 62.0]);
        $this->row('2026-12-03', 'apple', ['hrv' => 30.0]);
        $this->row('2026-12-03', 'polar', ['hrv' => 64.0]);
        $this->row(self::TODAY, 'polar', ['hrv' => 66.0, 'resting_hr' => 50]);
        $this->row(self::TODAY, 'garmin', ['hrv' => 48.0, 'resting_hr' => 47]);

        $rows = GarminDailyMetric::leading()->where('user_id', $this->user->id)->orderBy('date')->get();

        $this->assertSame(
            ['2026-12-01' => 'polar', '2026-12-02' => 'polar', '2026-12-03' => 'polar', self::TODAY => 'garmin'],
            $rows->mapWithKeys(fn ($r) => [$r->date->toDateString() => $r->source])->all(),
        );

        // Ein anderer Athlet mit einer Garmin-Zeile am selben Tag verdrängt nichts.
        $other = User::factory()->onboarded()->create();
        GarminDailyMetric::create(['user_id' => $other->id, 'date' => '2026-12-01', 'source' => 'garmin', 'hrv' => 99.0]);
        $this->assertSame(4, GarminDailyMetric::leading()->where('user_id', $this->user->id)->count());

        // Der Tagesblick für Coach und Tagesform liest Garmins Zeile.
        $this->connect('garmin');
        $day = app(GarminHealthSummary::class)->forDay($this->user->id, CarbonImmutable::parse(self::TODAY));
        $this->assertTrue($day['has_data']);
        $this->assertSame(47, $day['values']['resting_hr']['value'] ?? null);
        $this->assertSame(48.0, $day['values']['hrv']['value'] ?? null);
    }

    public function test_the_dashboard_shows_each_day_once_and_names_the_leading_source(): void
    {
        $this->connect('polar');
        $this->connect('garmin');
        $this->row('2026-12-03', 'polar', ['hrv' => 64.0]);
        $this->row(self::TODAY, 'polar', ['hrv' => 66.0]);
        $this->row(self::TODAY, 'garmin', ['hrv' => 48.0]);

        $this->actingAs($this->user->fresh())->get('/dashboard')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('body.metrics.source', 'Garmin')
                ->has('body.metrics.series', 2)
                ->where('body.metrics.latest.hrv', 48));
    }

    public function test_fatigue_does_not_count_a_day_twice(): void
    {
        // Zwei Zeilen am selben Tag dürfen den Schnitt nicht doppelt füllen.
        foreach (range(1, 20) as $back) {
            $this->row(CarbonImmutable::parse(self::TODAY)->subDays($back + 7)->toDateString(), 'garmin', ['hrv' => 60.0, 'resting_hr' => 50]);
        }
        foreach (range(0, 6) as $back) {
            $date = CarbonImmutable::parse(self::TODAY)->subDays($back)->toDateString();
            $this->row($date, 'garmin', ['hrv' => 60.0, 'resting_hr' => 50]);
            // Eine zweite, rangniedere Quelle mit schlechten Werten.
            $this->row($date, 'apple', ['hrv' => 20.0, 'resting_hr' => 70]);
        }
        $this->connect('garmin');

        $signals = app(FatigueCheck::class)->signals($this->user->fresh(), CarbonImmutable::parse(self::TODAY));

        $this->assertSame([], $signals, 'Apples Werte zählen nicht neben Garmins');
    }

    public function test_disconnecting_garmin_deletes_only_what_garmin_wrote(): void
    {
        $this->connect('garmin');
        $this->connect('polar');
        $this->row('2026-11-20', 'polar', ['hrv' => 60.0]);
        $this->row(self::TODAY, 'polar', ['hrv' => 66.0]);
        $this->row(self::TODAY, 'garmin', ['hrv' => 48.0]);

        app(GarminDisconnector::class)->disconnect($this->user->fresh(), atGarmin: false);

        $this->assertSame(['polar', 'polar'], GarminDailyMetric::where('user_id', $this->user->id)->pluck('source')->all());
        // Polar führt wieder und sein Wert von heute gilt.
        $this->assertSame('polar', HealthSources::leading($this->user->fresh()));
        $this->assertSame(66.0, GarminDailyMetric::leading()->where('user_id', $this->user->id)->whereDate('date', self::TODAY)->value('hrv'));
    }

    public function test_forgetting_a_source_leaves_the_others_alone(): void
    {
        $this->row(self::TODAY, 'garmin', ['hrv' => 48.0]);
        $this->row(self::TODAY, 'whoop', ['hrv' => 55.0, 'recovery_score' => 71]);
        $this->row(self::TODAY, 'apple', ['hrv' => 30.0]);

        app(WhoopHealthImporter::class)->forget($this->user);
        $this->assertSame(['apple', 'garmin'], GarminDailyMetric::orderBy('source')->pluck('source')->all());

        app(PhoneHealthImporter::class)->forget(Platform::apple(), $this->user);
        $this->assertSame(['garmin'], GarminDailyMetric::pluck('source')->all());
        $this->assertSame(48.0, GarminDailyMetric::first()->hrv);
    }

    public function test_one_row_per_day_and_source_and_no_row_without_a_source(): void
    {
        $this->row(self::TODAY, 'garmin', ['hrv' => 48.0]);
        $this->row(self::TODAY, 'polar', ['hrv' => 60.0]);

        // Ohne Angabe ist es Garmin: so stand jede Zeile vor COROS da.
        $old = GarminDailyMetric::create(['user_id' => $this->user->id, 'date' => '2026-10-01', 'hrv' => 50.0]);
        $this->assertSame('garmin', $old->fresh()->source);

        $this->expectException(QueryException::class);
        $this->row(self::TODAY, 'garmin', ['hrv' => 49.0]);
    }

    public function test_the_order_is_written_in_one_place(): void
    {
        // Die Kette „nicht, wenn Garmin … und nicht, wenn COROS …“ stand in
        // fünf Importern, in User und in der Dashboard-Route.
        $files = collect(File::allFiles(app_path()))->push(new \SplFileInfo(base_path('routes/web.php')));

        $chains = $files->filter(fn ($f) => $f->getExtension() === 'php'
            && ! str_ends_with($f->getPathname(), 'Health/HealthSources.php')
            && preg_match('/(coros|suunto|whoop|polar)Connection\?->readsData\(\)[^;]*(coros|suunto|whoop|polar|garmin)Connection\?->/s', File::get($f->getPathname()))
            && preg_match('/GarminDailyMetric|HealthMetrics|Health/', File::get($f->getPathname())))
            ->map(fn ($f) => str_replace(base_path() . '/', '', $f->getPathname()))
            ->reject(fn ($path) => $path === 'app/Models/User.php') // usableActivitySources(): Aktivitäten, nicht Erholung
            ->values()->all();

        $this->assertSame([], $chains, 'Die Rangfolge der Erholungsquellen steht nur in HealthSources.');

        // Wer Erholungswerte liest, liest über leading(): sonst zählt ein
        // Tag mit zwei Quellen doppelt.
        $allowed = [
            'app/Models/GarminDailyMetric.php',
            'app/Services/Health/HealthSources.php',
            // schreiben bzw. löschen die eigene Quelle
            'app/Services/Garmin/GarminHealthImporter.php',
            'app/Services/Garmin/GarminDisconnector.php',
            'app/Services/Coros/CorosHealthImporter.php',
            'app/Services/Suunto/SuuntoHealthImporter.php',
            'app/Services/Whoop/WhoopHealthImporter.php',
            'app/Services/Polar/PolarHealthImporter.php',
            'app/Services/PhoneHealth/PhoneHealthImporter.php',
            // zeigt bewusst jede Zeile mit ihrer Quelle
            'app/Http/Controllers/Diagnose/DiagnoseController.php',
            // fragt nur, wer heute überhaupt Werte hat
            'app/Console/Commands/CheckReadiness.php',
        ];

        $unscoped = $files->filter(function ($f) {
            if ($f->getExtension() !== 'php') {
                return false;
            }
            foreach (preg_split('/\R/', File::get($f->getPathname())) as $line) {
                if (preg_match('/GarminDailyMetric::(?!leading\(|rowFor\(|class)/', $line)) {
                    return true;
                }
            }

            return false;
        })->map(fn ($f) => str_replace(base_path() . '/', '', $f->getPathname()))
            ->reject(fn ($path) => in_array($path, $allowed, true))
            ->values()->all();

        $this->assertSame([], $unscoped, 'Erholungswerte werden über GarminDailyMetric::leading() gelesen.');
    }
}
