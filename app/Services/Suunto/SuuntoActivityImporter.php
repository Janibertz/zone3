<?php

namespace App\Services\Suunto;

use App\Models\Activity;
use App\Models\IgnoredActivity;
use App\Models\User;
use App\Services\ActivityDeletionService;
use App\Services\ActivityImportService;
use App\Services\BestEffortService;
use App\Services\Fit\FitActivityAttributes;
use App\Services\Fit\FitDecoder;
use App\Services\Fit\FitSport;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Trainings von Suunto (seit 03.12.2026).
 *
 * Zwei Wege, ein Import: der Webhook `WORKOUT_CREATED` (trägt die ganze
 * Zusammenfassung) und `suunto:sync` als Netz. Die FIT-Datei bringt Linie,
 * Runden, Bewegungszeit und Bestzeiten — dieselbe Übersetzung wie COROS,
 * Polar und der FIT-Upload. Ohne FIT gilt die Zusammenfassung.
 *
 * Kennung ist die Startzeit (UTC-Sekunden, `suunto_start`); der
 * `workoutKey` steht daneben. Suunto meldet kein Löschen.
 *
 * Gelesen wird nur, wenn Suunto die gewählte Quelle ist. Die Developer API
 * erlaubt 200 Aufrufe pro Woche — darum holt der Abruf nur die Liste und
 * je neues Training eine FIT-Datei.
 */
class SuuntoActivityImporter
{
    public const FRESH_HOURS = 48;

    /** Nach dem Verbinden einmal so weit zurück. */
    public const BACKFILL_DAYS = 42;

    public const SYNC_DAYS = 3;

    public const MAX_NEW_PER_RUN = 10;

    public function __construct(
        private readonly SuuntoClient $client,
        private readonly FitDecoder $fit,
        private readonly ActivityImportService $activities,
        private readonly BestEffortService $bestEfforts,
        private readonly ActivityDeletionService $deletion,
    ) {}

    public function reads(User $user): bool
    {
        return (bool) $user->suuntoConnection?->readsData() && $user->activitySource() === Activity::SOURCE_SUUNTO;
    }

    /** @return array<string, int>|null null = nicht abgefragt */
    public function sync(User $user): ?array
    {
        if (! $this->reads($user)) {
            return null;
        }

        $connection = $user->suuntoConnection;
        $since      = $connection->activities_synced_at ? now()->subDays(self::SYNC_DAYS) : now()->subDays(self::BACKFILL_DAYS);

        try {
            $list = $this->client->workouts($connection, $since);
        } catch (SuuntoException $e) {
            $this->noteError($user, $e);
            throw $e;
        }

        $known = Activity::where('user_id', $user->id)->whereNotNull('suunto_start')->pluck('suunto_start')->map(fn ($v) => (int) $v)->all();

        $new = array_values(array_filter($list, function ($workout) use ($known, $user) {
            $start = self::startKey($workout);

            return $start !== null && ! in_array($start, $known, true)
                && ! IgnoredActivity::blocks($user->id, Activity::SOURCE_SUUNTO, $start);
        }));

        usort($new, fn ($a, $b) => self::startKey($b) <=> self::startKey($a));
        $batch = array_slice($new, 0, self::MAX_NEW_PER_RUN);

        $outcomes = ['imported' => 0, 'attached' => 0, 'pending' => count($new) - count($batch)];
        $fresh    = false;

        foreach ($batch as $workout) {
            $result = $this->importWorkout($user, $workout);
            $outcomes[$result['result']] = ($outcomes[$result['result']] ?? 0) + 1;
            $fresh = $fresh || $result['fresh'];
        }

        if ($fresh) {
            $this->activities->dispatchPlanRegenerationIfNeeded($user->id);
        }

        // Steht noch etwas aus, beim nächsten Lauf wieder ab dem Rückblick.
        $connection->update([
            'activities_synced_at' => $outcomes['pending'] > 0 ? $connection->activities_synced_at : now(),
            'last_error'           => null,
            'last_error_at'        => null,
        ]);

        return $outcomes;
    }

    /** Ein Training aus dem Webhook; die Zusammenfassung kommt mit. */
    public function importFromWebhook(User $user, array $workout, ?string $device = null): string
    {
        if (! $this->reads($user)) {
            return 'other_source';
        }

        $start = self::startKey($workout);
        if ($start === null) {
            return 'invalid';
        }
        if (IgnoredActivity::blocks($user->id, Activity::SOURCE_SUUNTO, $start)) {
            return 'ignored';
        }
        if (Activity::where('user_id', $user->id)->where('suunto_start', $start)->exists()) {
            return 'known';
        }

        if ($device && $user->suuntoConnection->device_name !== $device) {
            $user->suuntoConnection->update(['device_name' => mb_substr($device, 0, 120)]);
        }

        try {
            $result = $this->importWorkout($user, $workout, $device);
        } catch (SuuntoException $e) {
            $this->noteError($user, $e);
            throw $e;
        }

        if ($result['fresh']) {
            $this->activities->dispatchPlanRegenerationIfNeeded($user->id);
        }

        return $result['result'];
    }

    /** @return array{result: string, fresh: bool} */
    private function importWorkout(User $user, array $workout, ?string $device = null): array
    {
        $start      = self::startKey($workout);
        $key        = (string) ($workout['workoutKey'] ?? $workout['key'] ?? '');
        $attributes = $this->attributes($workout, $device ?? $user->suuntoConnection->device_name);
        $decoded    = $this->fitFor($user, $key);

        if ($decoded) {
            $session = $decoded['session'] ?? [];
            if (isset($session['sport'])) {
                $attributes['type'] = FitSport::toInternal($session['sport'], $session['sub_sport'] ?? null);
            }
            $attributes = array_merge($attributes, FitActivityAttributes::fromDecoded($decoded, Activity::SOURCE_SUUNTO));
        }

        $activity = $this->activities->store($user->id, Activity::SOURCE_SUUNTO, $start, $attributes);

        if ($key !== '' && ! $activity->suunto_workout_key) {
            $activity->update(['suunto_workout_key' => mb_substr($key, 0, 64)]);
        }

        if (! $activity->wasRecentlyCreated) {
            return ['result' => 'attached', 'fresh' => false];
        }

        $efforts = $decoded ? BestEffortService::effortsFromStream(FitActivityAttributes::stream($decoded['records'] ?? [])) : [];
        $fresh   = $start >= now()->subHours(self::FRESH_HOURS)->timestamp;

        if ($fresh) {
            $this->activities->processNew(
                $activity,
                $decoded ? fn (Activity $a) => $this->bestEfforts->syncFromActivityData($a, ['best_efforts' => $efforts]) : null,
            );
        } elseif ($decoded && Activity::countsForPace($activity->type)) {
            $this->bestEfforts->syncFromActivityData($activity, ['best_efforts' => $efforts]);
        }

        Log::info('Suunto-Training importiert', [
            'user_id'      => $user->id,
            'suunto_start' => $start,
            'type'         => $activity->type,
            'fresh'        => $fresh,
            'fit'          => (bool) $decoded,
        ]);

        return ['result' => 'imported', 'fresh' => $fresh];
    }

    /** Was die Zusammenfassung hergibt, in Zone3s Namen. */
    public function attributes(array $workout, ?string $device = null): array
    {
        $start    = self::startKey($workout);
        $duration = (int) round((float) ($workout['totalTime'] ?? 0));
        $distance = (float) ($workout['totalDistance'] ?? 0);
        $type     = self::type($workout);
        $hr       = (array) ($workout['hrdata'] ?? []);

        return array_filter([
            'name'                 => filled($workout['workoutName'] ?? null) ? mb_substr((string) $workout['workoutName'], 0, 120) : FitSport::defaultName($type),
            'type'                 => $type,
            'distance'             => $distance,
            'moving_time'          => $duration,
            'elapsed_time'         => $duration,
            'average_speed'        => $duration > 0 && $distance > 0 ? round($distance / $duration, 3) : 0,
            'average_heartrate'    => ($hr['workoutAvgHR'] ?? $hr['avg'] ?? 0) > 0 ? ($hr['workoutAvgHR'] ?? $hr['avg']) : null,
            'max_heartrate'        => ($hr['workoutMaxHR'] ?? $hr['max'] ?? 0) > 0 ? ($hr['workoutMaxHR'] ?? $hr['max']) : null,
            'total_elevation_gain' => isset($workout['totalAscent']) ? round((float) $workout['totalAscent'], 1) : null,
            // UTC; `Activity::startDate()` rechnet in Berliner Zeit um.
            'start_date'           => $start !== null ? Carbon::createFromTimestampUTC($start) : null,
            'device_name'          => $device,
        ], fn ($v) => $v !== null);
    }

    /**
     * Startzeit in UTC-Sekunden. Die Doku sagt Sekunden, das Webhook-Beispiel
     * schickt Millisekunden — beides wird angenommen.
     */
    public static function startKey(array $workout): ?int
    {
        $raw = $workout['startTime'] ?? null;
        if (! is_numeric($raw) || $raw <= 0) {
            return null;
        }
        $value = (int) $raw;

        return $value > 100_000_000_000 ? intdiv($value, 1000) : $value;
    }

    /**
     * Sportart aus Suuntos `activityId` (Liste „Activities.pdf“), solange die
     * FIT-Datei fehlt. Unbekanntes wird `Workout`, nie ein Lauf.
     */
    public static function type(array $workout): string
    {
        return match ((int) ($workout['activityId'] ?? -1)) {
            1, 22, 59, 103, 115   => 'Run',
            53                    => 'Run',
            2, 10, 99, 109, 114   => 'Ride',
            105, 106              => 'Ride',
            52                    => 'VirtualRide',
            21, 85                => 'Swim',
            23, 63, 104           => 'WeightTraining',
            11, 70, 83            => 'Hike',
            0, 24                 => 'Walk',
            51, 121               => 'Yoga',
            120                   => 'Pilates',
            default               => 'Workout',
        };
    }

    private function fitFor(User $user, string $key): ?array
    {
        if ($key === '') {
            return null;
        }

        try {
            $bytes = $this->client->fit($user->suuntoConnection, $key);

            return $bytes ? $this->fit->decode($bytes) : null;
        } catch (Throwable $e) {
            Log::warning('Suunto: FIT-Datei nicht geladen', ['user_id' => $user->id, 'workout' => $key, 'error' => $e->getMessage()]);

            return null;
        }
    }

    private function noteError(User $user, SuuntoException $e): void
    {
        if ($e->revoked()) {
            $user->suuntoConnection?->update(['last_error' => 'Suunto nimmt die Verbindung nicht mehr an', 'last_error_at' => now()]);
        }
    }

    /** Beim Trennen: was Suunto angelegt hat, geht (wie bei COROS und Polar). */
    public function forget(User $user): int
    {
        $count = 0;

        foreach (Activity::where('user_id', $user->id)->whereNotNull('suunto_start')->get() as $activity) {
            if ($activity->source !== Activity::SOURCE_SUUNTO) {
                $activity->update(['suunto_start' => null, 'suunto_workout_key' => null]);
                continue;
            }

            $this->deletion->unlink($activity);
            $activity->delete();
            $count++;
        }

        return $count;
    }
}
