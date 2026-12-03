<?php

namespace App\Services\Suunto;

use App\Models\GarminConnection;
use App\Models\GarminDailyMetric;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Erholungswerte von Suunto in `garmin_daily_metrics` (`source = suunto`).
 *
 * - **Schlaf** (`/247samples/sleep`, Webhook `SUUNTO_247_SLEEP_CREATED`):
 *   Dauer = leicht + tief + REM, `SleepQualityScore` als Schlafwert, `AvgHRV`
 *   (RMSSD in ms wie Garmin), der niedrigste Puls der Nacht (`HRMin`) als
 *   Ruhepuls. Tag ist der Tag des Aufwachens (`BedtimeEnd` in Suuntos
 *   Ortszeit). Nickerchen zählen nicht. `MaxSpo2` bleibt draußen — ein
 *   Höchstwert sagt über die Nacht nichts.
 * - **Ressourcen** (`/247samples/recovery`, `Balance` 0–1): Suuntos
 *   Gegenstück zur Body Battery, also in deren Spalten — Tief, Hoch und der
 *   letzte Stand mit Uhrzeit. Ein späterer Teil desselben Tages erweitert
 *   die Spanne.
 *
 * Reihenfolge der Uhren (Jan, 02.12.2026): Garmin → COROS → Suunto → WHOOP →
 * Polar. Kommen Werte einer vorrangigen Uhr, bleibt Suunto draußen.
 */
class SuuntoHealthImporter
{
    public const SOURCE = 'suunto';

    public const BACKFILL_DAYS = 28;

    public const SYNC_DAYS = 3;

    public function __construct(private readonly SuuntoClient $client) {}

    public function reads(User $user): bool
    {
        return (bool) $user->suuntoConnection?->readsData()
            && ! $user->garminConnection?->allows(GarminConnection::HEALTH)
            && ! $user->corosConnection?->readsData();
    }

    /** @return array<string, int>|null geschriebene Tage je Spalte; null = nicht abgefragt */
    public function sync(User $user): ?array
    {
        if (! $this->reads($user)) {
            return null;
        }

        $connection = $user->suuntoConnection;
        $from       = now()->subDays($connection->health_synced_at ? self::SYNC_DAYS : self::BACKFILL_DAYS)->startOfDay();
        $to         = now();

        $parts = [
            'sleep'    => fn () => $this->sleep($this->client->sleep($connection, $from, $to)),
            'recovery' => fn () => $this->recovery($this->client->recovery($connection, $from, $to)),
        ];

        $byDay  = [];
        $failed = 0;
        foreach ($parts as $part => $fetch) {
            try {
                foreach ($fetch() as $date => $values) {
                    $byDay[$date] = ($byDay[$date] ?? []) + $values;
                }
            } catch (Throwable $e) {
                $failed++;
                if ($e instanceof SuuntoException && $e->revoked()) {
                    $connection->update(['last_error' => 'Suunto nimmt die Verbindung nicht mehr an', 'last_error_at' => now()]);
                }
                Log::warning('Suunto-Erholungswerte: Abruf fehlgeschlagen', ['user_id' => $user->id, 'part' => $part, 'error' => $e->getMessage()]);
            }
        }

        if ($failed === count($parts)) {
            return null;
        }

        $written = $this->write($user, $byDay);
        $connection->update(['health_synced_at' => now()]);

        return $written;
    }

    /**
     * Was ein Webhook mitbringt (`samples`), ohne Abruf bei Suunto.
     *
     * @return array<string, int>|null
     */
    public function fromWebhook(User $user, string $type, array $samples): ?array
    {
        if (! $this->reads($user)) {
            return null;
        }

        $byDay = match ($type) {
            'SUUNTO_247_SLEEP_CREATED'    => $this->sleep($samples),
            'SUUNTO_247_RECOVERY_CREATED' => $this->recovery($samples),
            default                       => [],
        };

        return $this->write($user, $byDay);
    }

    /** @return array<string, array> */
    public function sleep(array $samples): array
    {
        $out = [];
        foreach ($samples as $sample) {
            $entry = (array) ($sample['entryData'] ?? []);
            if ($entry === [] || ! empty($entry['IsNap'])) {
                continue;
            }

            $date = self::localDate($entry['BedtimeEnd'] ?? $sample['timestamp'] ?? null);
            if (! $date) {
                continue;
            }

            $seconds = (int) ($entry['LightSleepDuration'] ?? 0) + (int) ($entry['DeepSleepDuration'] ?? 0) + (int) ($entry['REMSleepDuration'] ?? 0);

            $values = [
                'sleep_hours' => $seconds > 0 ? round($seconds / 3600, 2) : null,
                'sleep_score' => ($entry['SleepQualityScore'] ?? 0) > 0 ? (int) round($entry['SleepQualityScore']) : null,
                'hrv'         => ($entry['AvgHRV'] ?? 0) > 0 ? (int) round($entry['AvgHRV']) : null,
                'resting_hr'  => ($entry['HRMin'] ?? 0) > 0 ? (int) round($entry['HRMin']) : null,
            ];

            // Zwei Hauptschlafe am selben Tag: der längere gilt.
            if (isset($out[$date]) && ($out[$date]['sleep_hours'] ?? 0) >= ($values['sleep_hours'] ?? 0)) {
                continue;
            }
            $out[$date] = $values;
        }

        return $out;
    }

    /** @return array<string, array> */
    public function recovery(array $samples): array
    {
        $out = [];
        foreach ($samples as $sample) {
            $balance = $sample['entryData']['Balance'] ?? null;
            $at      = self::moment($sample['timestamp'] ?? null);
            if (! is_numeric($balance) || ! $at) {
                continue;
            }

            $value = (int) round(max(0, min(1, (float) $balance)) * 100);
            $date  = $at->toDateString();
            $day   = $out[$date] ?? ['body_battery_low' => $value, 'body_battery_high' => $value, 'body_battery_now' => $value, 'body_battery_at' => $at];

            $day['body_battery_low']  = min($day['body_battery_low'], $value);
            $day['body_battery_high'] = max($day['body_battery_high'], $value);
            if ($at->gte($day['body_battery_at'])) {
                $day['body_battery_now'] = $value;
                $day['body_battery_at']  = $at;
            }
            $out[$date] = $day;
        }

        return $out;
    }

    /** @param array<string, array> $byDay */
    private function write(User $user, array $byDay): array
    {
        $written = [];
        foreach ($byDay as $date => $values) {
            $values = array_filter($values, fn ($v) => $v !== null);
            if ($values === []) {
                continue;
            }

            // whereDate, nicht where: SQLite speichert das Datum mit Uhrzeit.
            $metric = GarminDailyMetric::where('user_id', $user->id)->whereDate('date', $date)->first()
                ?? new GarminDailyMetric(['user_id' => $user->id, 'date' => $date]);

            // Ressourcen kommen in Teilen: die Spanne des Tages wächst, der Stand bleibt der neueste.
            if (isset($values['body_battery_low']) && $metric->exists && $metric->source === self::SOURCE) {
                if ($metric->body_battery_low !== null) {
                    $values['body_battery_low'] = min($metric->body_battery_low, $values['body_battery_low']);
                }
                if ($metric->body_battery_high !== null) {
                    $values['body_battery_high'] = max($metric->body_battery_high, $values['body_battery_high']);
                }
                if ($metric->body_battery_at && $metric->body_battery_at->gt($values['body_battery_at'])) {
                    unset($values['body_battery_now'], $values['body_battery_at']);
                }
            }

            $metric->fill($values + ['source' => self::SOURCE])->save();

            foreach (array_keys($values) as $column) {
                $written[$column] = ($written[$column] ?? 0) + 1;
            }
        }

        return $written;
    }

    /** Ein Zeitpunkt mit Zone, in App-Zeit (Berlin). */
    private static function moment(mixed $iso): ?Carbon
    {
        if (! is_string($iso) || $iso === '') {
            return null;
        }

        try {
            return Carbon::parse($iso)->setTimezone(config('app.timezone'));
        } catch (Throwable) {
            return null;
        }
    }

    /** Der Kalendertag in der Ortszeit, die Suunto mitschreibt. */
    private static function localDate(mixed $iso): ?string
    {
        if (! is_string($iso) || $iso === '') {
            return null;
        }

        try {
            return Carbon::parse($iso)->toDateString();
        } catch (Throwable) {
            return null;
        }
    }

    /** Beim Trennen: nur was von Suunto kam. */
    public function forget(User $user): void
    {
        GarminDailyMetric::where('user_id', $user->id)->where('source', self::SOURCE)->delete();
    }
}
