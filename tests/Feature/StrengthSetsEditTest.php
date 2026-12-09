<?php

namespace Tests\Feature;

use App\Jobs\ImportGarminActivityFileJob;
use App\Models\Activity;
use App\Models\StrengthExercise;
use App\Models\TrainingSession;
use App\Models\User;
use App\Services\Fit\FitDecoder;
use App\Services\Strength\StrengthSets;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Kraftsätze: Zuordnung über den Workout-Schritt, Fehltipps fallen weg, und
 * der Athlet korrigiert von Hand (Jan, 09.12.2026: Band-Pull-Apart kam als
 * „Cable Crossover“ an, Garmin schreibt Änderungen nicht in die FIT-Datei).
 *
 * Die FIT-Dateien sind nachgebaut, keine echten Athletendaten.
 */
class StrengthSetsEditTest extends TestCase
{
    use RefreshDatabase;

    private const START = 1796022000; // 2026-12-09 07:00:00 UTC

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-09 18:00:00');
        $this->user = User::factory()->onboarded()->create();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private static function ids(string $category, string $name): array
    {
        foreach (StrengthSets::garminIds() as $num => $entry) {
            if ($entry['category'] === $category) {
                return [(int) $num, (int) array_search($name, $entry['exercises'], true)];
            }
        }
        throw new \RuntimeException("{$category} fehlt");
    }

    private static function str(string $s, int $size): string
    {
        return substr(str_pad($s, $size, "\0"), 0, $size);
    }

    /**
     * FIT mit Workout-Schritten (Nachricht 27) und Sätzen (225) mit Schritt.
     *
     * @param list<string> $steps  Beschreibung je Schritt (wie Zone3 sie schickt)
     * @param list<array{0: ?array, 1: int, 2: int, 3: ?int}> $sets [ids|null, Wdh., Dauer s, Schritt|null]
     */
    private static function fit(array $steps, array $sets): string
    {
        $msgs = chr(0x41) . "\x00\x00" . pack('v', 27) . chr(2)
            . chr(254) . chr(2) . chr(0x84) . chr(8) . chr(40) . chr(0x07);
        foreach ($steps as $i => $notes) {
            $msgs .= chr(0x01) . pack('v', $i) . self::str($notes, 40);
        }

        $msgs .= chr(0x40) . "\x00\x00" . pack('v', 225) . chr(7)
            . implode('', array_map(fn ($f) => chr($f[0]) . chr($f[1]) . chr($f[2]), [
                [254, 4, 0x86], [0, 4, 0x86], [3, 2, 0x84], [5, 1, 0x02], [7, 2, 0x84], [8, 2, 0x84], [11, 2, 0x84],
            ]));
        $t = self::START - 631065600;
        foreach ($sets as [$ids, $reps, $secs, $step]) {
            [$cat, $sub] = $ids ?? [65534, 0xFFFF];
            $msgs .= "\x00" . pack('V', $t + $secs) . pack('V', $secs * 1000) . pack('v', $reps ?: 0xFFFF)
                . chr(1) . pack('v', $cat) . pack('v', $sub) . pack('v', $step ?? 0xFFFF);
            $t += $secs + 60;
        }

        return chr(12) . chr(0x20) . pack('v', 2100) . pack('V', strlen($msgs)) . '.FIT' . $msgs . "\x00\x00";
    }

    private function decoded(): array
    {
        $crossover = self::ids('FLYE', 'CABLE_CROSSOVER');

        return (new FitDecoder())->decode(self::fit(
            ['Band-Pull-Apart · 15 · Band'],
            [
                [$crossover, 15, 40, 0],
                [$crossover, 15, 40, 0],
                [null, 0, 2, null],   // verklickt: kein Schritt, keine Wdh., 2 s
                [null, 12, 30, null], // ohne Schritt, aber mit Wdh.: bleibt
            ],
        ));
    }

    private function activity(array $sets): Activity
    {
        return Activity::create([
            'user_id' => $this->user->id, 'garmin_activity_id' => 4712, 'source' => Activity::SOURCE_GARMIN,
            'name' => 'Kraft', 'type' => 'WeightTraining', 'distance' => 0, 'moving_time' => 1200, 'elapsed_time' => 1200,
            'start_date' => Carbon::createFromTimestampUTC(self::START), 'strength_sets' => $sets,
        ]);
    }

    public function test_the_step_decides_over_the_guess_of_the_watch(): void
    {
        $this->assertNotNull(StrengthExercise::where('key', 'band_pull_apart')->first());
        $decoded = $this->decoded();
        $sets = StrengthSets::fromFit($decoded['sets'], Activity::SOURCE_GARMIN, $decoded['steps']);

        $this->assertCount(3, $sets, 'Der 2-s-Satz ohne Schritt und ohne Wiederholungen fällt weg');
        $this->assertSame('Band-Pull-Apart', $sets[0]['step_name']);

        $activity = $this->activity($sets);
        $session = TrainingSession::create([
            'user_id' => $this->user->id, 'planned_date' => '2026-12-09', 'type' => 'strength', 'title' => 'Stabilität',
            'duration_min' => 30, 'intensity' => 'moderate', 'status' => 'completed', 'activity_id' => $activity->id,
            'exercises' => [['key' => 'band_pull_apart', 'name' => 'Band-Pull-Apart', 'sets' => 2, 'reps' => '15']],
        ]);

        $p = app(StrengthSets::class)->present($activity->fresh()->strength_sets, $session);
        $this->assertSame('Band-Pull-Apart', $p['exercises'][0]['label']);
        $this->assertSame(2, $p['exercises'][0]['sets']);
        $this->assertSame('done', $p['comparison']['rows'][0]['status']);
        $this->assertCount(3, $p['sets']);
    }

    public function test_the_athlete_corrects_and_deletes_sets(): void
    {
        $crossover = self::ids('FLYE', 'CABLE_CROSSOVER');
        $decoded = (new FitDecoder())->decode(self::fit([], [[$crossover, 15, 40, null], [$crossover, 15, 40, null], [null, 8, 20, null]]));
        $activity = $this->activity(StrengthSets::fromFit($decoded['sets'], Activity::SOURCE_GARMIN));

        $this->actingAs($this->user)->put(route('activities.strength-sets', $activity), ['sets' => [
            ['index' => 0, 'exercise' => 'band_pull_apart', 'reps' => 15, 'duration_s' => 40, 'weight_kg' => null],
            ['index' => 1, 'exercise' => 'band_pull_apart', 'reps' => 12, 'duration_s' => 35, 'weight_kg' => 2.5],
        ]])->assertRedirect();

        $fresh = $activity->fresh();
        $this->assertNotNull($fresh->strength_sets_edited_at);
        $this->assertCount(2, $fresh->strength_sets);
        $this->assertSame(12, $fresh->strength_sets[1]['reps']);

        $p = app(StrengthSets::class)->present($fresh->strength_sets);
        $this->assertCount(1, $p['exercises']);
        $this->assertSame('Band-Pull-Apart', $p['exercises'][0]['label']);
        $this->assertSame(2, $p['exercises'][0]['sets']);
    }

    public function test_only_the_owner_edits_and_only_catalog_exercises(): void
    {
        $activity = $this->activity(StrengthSets::fromFit((new FitDecoder())->decode(self::fit([], [[null, 8, 20, null]]))['sets'], Activity::SOURCE_GARMIN));
        $set = ['index' => 0, 'exercise' => 'band_pull_apart', 'reps' => 8];

        $this->actingAs(User::factory()->onboarded()->create())
            ->put(route('activities.strength-sets', $activity), ['sets' => [$set]])->assertForbidden();

        $this->actingAs($this->user)
            ->put(route('activities.strength-sets', $activity), ['sets' => [['exercise' => 'gibt_es_nicht'] + $set]])
            ->assertSessionHasErrors();
        $this->actingAs($this->user)
            ->put(route('activities.strength-sets', $activity), ['sets' => [['index' => 5] + $set]])
            ->assertSessionHasErrors();
        $this->actingAs($this->user)
            ->put(route('activities.strength-sets', $activity), ['sets' => []])
            ->assertSessionHasErrors();

        $this->assertNull($activity->fresh()->strength_sets_edited_at);
    }

    public function test_an_import_never_overwrites_the_corrected_sets(): void
    {
        $activity = $this->activity([StrengthSets::row('garmin', ['reps' => 15, 'exercise' => 'band_pull_apart'])]);
        $activity->forceFill(['strength_sets_edited_at' => now()])->save();
        $before = $activity->fresh()->strength_sets;

        app(\App\Services\ActivityImportService::class)->store($this->user->id, Activity::SOURCE_GARMIN, 4712, [
            'name' => 'Kraft', 'type' => 'WeightTraining', 'distance' => 0, 'moving_time' => 1200, 'elapsed_time' => 1200,
            'start_date' => Carbon::createFromTimestampUTC(self::START), 'strength_sets' => [['reps' => 99]],
        ]);

        $this->assertSame($before, $activity->fresh()->strength_sets);
    }
}
