<?php

namespace App\Services;

use App\Models\Activity;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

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

    /** Zone3 Ride: so viel der kürzeren Aufzeichnung muss zur selben Zeit laufen. */
    public const RIDE_OVERLAP = 0.5;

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
     * Die eigene Fahrt aus Zone3 Ride, die ein anderes Gerät mitgeschrieben
     * hat (Edge am Lenker) oder die als FIT-Datei von einem anderen Dienst
     * zurückkommt.
     *
     * Verglichen wird die ZEIT, nie die Strecke: auf der Rolle rechnet jedes
     * Gerät seine eigene, und der Edge wird von Hand gestartet und gestoppt.
     * Zwei Fahrten desselben Menschen zur selben Zeit gibt es nicht.
     *
     * Anders als bei findTwin() darf die Zeile schon eine ID dieser Quelle
     * tragen: wer die Fahrt drüben löscht und die Datei neu importiert,
     * bekommt dort eine neue ID, und ein Löschen meldet Garmin nicht. Am
     * 25.12.2026 stand Jans Rampentest so zweimal in Zone3.
     */
    public function findOwnRide(int $userId, string $source, array $attributes): ?Activity
    {
        if ($source === Activity::SOURCE_RIDE) {
            return null;
        }

        return $this->overlapping($attributes, Activity::where('user_id', $userId)->where('source', Activity::SOURCE_RIDE))->first();
    }

    /**
     * Die andere Reihenfolge: der Edge war schneller als der Laptop, seine
     * Aufzeichnung steht schon da, wenn die Fahrt aus Zone3 Ride gespeichert
     * wird. Es können mehrere sein (am Edge gestoppt, gespeichert, neu
     * gestartet; oder zwei Uhren) — die längste zuerst.
     *
     * @return Collection<int, Activity>
     */
    public function findRecordingsOf(int $userId, array $ride): Collection
    {
        return $this->overlapping($ride, Activity::where('user_id', $userId)
            ->whereNull(Activity::ID_COLUMNS[Activity::SOURCE_RIDE]));
    }

    /**
     * Die Aktivitäten derselben Sportfamilie, die zur selben Zeit liefen; die
     * mit der längsten gemeinsamen Zeit zuerst.
     *
     * @return Collection<int, Activity>
     */
    private function overlapping(array $attributes, Builder $query): Collection
    {
        if (empty($attributes['start_date'])) {
            return collect();
        }

        $start  = Carbon::parse($attributes['start_date'])->setTimezone(config('app.timezone'));
        $from   = $start->getTimestamp();
        $length = self::seconds($attributes['elapsed_time'] ?? null, $attributes['moving_time'] ?? null);
        $family = Activity::sportFamily($attributes['type'] ?? null);

        $shared = function (Activity $candidate) use ($from, $length): int {
            $other       = $candidate->start_date->getTimestamp();
            $otherLength = self::seconds($candidate->elapsed_time, $candidate->moving_time);
            $time        = min($from + $length, $other + $otherLength) - max($from, $other);

            return $time >= min($length, $otherLength) * self::RIDE_OVERLAP ? max(0, $time) : 0;
        };

        return $query->whereBetween('start_date', [
            $start->copy()->subDay(),
            $start->copy()->addSeconds($length),
        ])->orderBy('id')->get()
            ->filter(fn (Activity $a) => Activity::sportFamily($a->type) === $family && $shared($a) > 0)
            ->sortByDesc($shared)
            ->values();
    }

    /** Dauer nach der Uhr; mindestens eine Sekunde, damit eine leere nie überall passt. */
    private static function seconds(mixed $elapsed, mixed $moving): int
    {
        return max(1, (int) $elapsed, (int) $moving);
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
