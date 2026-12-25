<?php

namespace App\Services;

use App\Models\Activity;
use Carbon\Carbon;

/**
 * Ist diese Aktivität schon da, nur aus der anderen Quelle?
 *
 * Zone3 nimmt Aktivitäten aus Strava oder aus Garmin, eine Quelle pro
 * Athlet. Trotzdem kann dieselbe Einheit über beide Wege kommen: beim
 * Wechsel der Quelle, oder weil Zwift zu beiden hochlädt. Dann soll die
 * zweite ID an die bestehende Zeile, nicht eine zweite Zeile entstehen —
 * sonst zählt der Lauf doppelt in Umfang, Belastung und Plan.
 *
 * Gesucht wird nur unter Zeilen, denen die ID dieser Quelle noch fehlt.
 * Eine Zeile mit einer anderen Strava-ID ist eine andere Strava-Aktivität,
 * egal wie ähnlich sie aussieht.
 */
class ActivityMatcher
{
    /** Start höchstens so weit auseinander. */
    public const START_TOLERANCE_SECONDS = 120;

    /** Distanz (ohne Distanz: Dauer) höchstens so weit auseinander. */
    public const AMOUNT_TOLERANCE = 0.05;

    /**
     * @param  array  $attributes  die Werte der neuen Aktivität (start_date, type, distance, moving_time)
     * @param  int|null  $otherId  die ID der anderen Quelle, wenn die neue Aktivität sie selbst nennt
     */
    public function findTwin(int $userId, string $source, array $attributes, ?int $otherId = null): ?Activity
    {
        $column      = Activity::ID_COLUMNS[$source];
        // Den Querverweis gibt es nur zwischen Strava und Garmin.
        $otherColumn = match ($source) {
            Activity::SOURCE_STRAVA => Activity::ID_COLUMNS[Activity::SOURCE_GARMIN],
            Activity::SOURCE_GARMIN => Activity::ID_COLUMNS[Activity::SOURCE_STRAVA],
            default                 => null,
        };

        $open = fn () => Activity::where('user_id', $userId)->whereNull($column);

        // Querverweis: eine von Garmin zu Strava hochgeladene Aktivität nennt
        // bei Strava ihre Garmin-ID. Dann braucht es keine Schätzung.
        if ($otherId && $otherColumn) {
            $hit = $open()->where($otherColumn, $otherId)->first();
            if ($hit) {
                return $hit;
            }
        }

        if (empty($attributes['start_date'])) {
            return null;
        }

        // Gespeichert in Berliner Zeit (Activity::startDate()).
        $start  = Carbon::parse($attributes['start_date'])->setTimezone(config('app.timezone'));
        $family = Activity::sportFamily($attributes['type'] ?? null);

        $candidates = $open()
            ->whereBetween('start_date', [
                $start->copy()->subSeconds(self::START_TOLERANCE_SECONDS),
                $start->copy()->addSeconds(self::START_TOLERANCE_SECONDS),
            ])
            ->get();

        foreach ($candidates as $candidate) {
            if (Activity::sportFamily($candidate->type) !== $family) {
                continue;
            }

            if ($this->sameAmount($candidate, $attributes)) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * Die eigene Fahrt aus Zone3 Ride, die als FIT-Datei bei einem anderen
     * Dienst lag und von dort zurückkommt. Die Datei trägt den Start der
     * Fahrt auf die Sekunde, also braucht es keine Schätzung.
     *
     * Anders als bei findTwin() darf die Zeile schon eine ID dieser Quelle
     * tragen: wer die Fahrt drüben löscht und die Datei neu importiert,
     * bekommt dort eine neue ID, und ein Löschen meldet Garmin nicht. Am
     * 25.12.2026 stand Jans Rampentest so zweimal in Zone3.
     */
    public function findOwnRide(int $userId, string $source, array $attributes): ?Activity
    {
        if ($source === Activity::SOURCE_RIDE || empty($attributes['start_date'])) {
            return null;
        }

        $start  = Carbon::parse($attributes['start_date'])->getTimestamp();
        $family = Activity::sportFamily($attributes['type'] ?? null);

        return Activity::where('user_id', $userId)
            ->where('source', Activity::SOURCE_RIDE)
            ->whereBetween('ride_start', [$start - 2, $start + 2])
            ->get()
            ->first(fn (Activity $ride) => Activity::sportFamily($ride->type) === $family);
    }

    /** Gleiche Strecke, ohne GPS (Laufband, Kraft) gleiche Dauer. */
    private function sameAmount(Activity $candidate, array $attributes): bool
    {
        $distance = (float) ($attributes['distance'] ?? 0);

        if ($distance > 0 && $candidate->distance > 0) {
            return $this->close($distance, (float) $candidate->distance);
        }

        $moving = (float) ($attributes['moving_time'] ?? 0);

        return $moving > 0 && $candidate->moving_time > 0
            && $this->close($moving, (float) $candidate->moving_time);
    }

    private function close(float $a, float $b): bool
    {
        return abs($a - $b) <= max($a, $b) * self::AMOUNT_TOLERANCE;
    }
}
