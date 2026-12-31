<?php

namespace App\Services\Ride;

use App\Jobs\GenerateSessionReviewJob;
use App\Models\Activity;
use App\Models\TrainingSession;
use App\Models\User;
use App\Services\ActivityImportService;
use App\Services\Run\ActivityStreamStore;
use App\Services\Run\StreamSampler;
use Carbon\Carbon;

/**
 * Zone3 Ride: aus den Messpunkten einer Fahrt wird eine Aktivität.
 *
 * Der Browser bzw. die App schickt je gefahrener Sekunde einen Punkt
 * `[t, watt, puls, tritt, m/s]` (t = Sekunden seit dem Start nach der Uhr;
 * in einer Pause entsteht kein Punkt) und je Abschnitt, von wann bis wann er
 * lief. Alles andere rechnet der Server: Summen, Normalized Power, die
 * Runden mit ihrem Zielbereich in Watt.
 *
 * Der Zielbereich steht fest an der Runde (mit der FTP vom Tag der Fahrt).
 * Eine spätere FTP oder ein geänderter Ablauf ändert das Soll/Ist einer
 * gefahrenen Einheit nicht.
 *
 * Gespeichert wird über {@see ActivityImportService::store()} wie jede
 * andere Quelle: dieselbe Sperre, derselbe Zwillingsabgleich. Kennung ist die
 * Startzeit — dieselbe Fahrt zweimal geschickt (Netz weg, noch einmal) ist
 * eine Zeile.
 */
class RideRecorder
{
    public function __construct(private ActivityImportService $import) {}

    /**
     * @param  array{started_at:int, device?:?string, samples:list<array>, laps:list<array>}  $ride
     */
    public function save(User $user, TrainingSession $session, array $ride): Activity
    {
        $ftp      = RidePlan::reference($user, $session);
        $start    = Carbon::createFromTimestamp((int) $ride['started_at'], config('app.timezone'));
        $samples  = $this->samples($ride['samples']);
        $segments = RidePlan::segments($session, $ftp, RidePlan::ftp($user) !== null);

        $watts = array_column($samples, 'w');
        $hr    = array_values(array_filter(array_column($samples, 'hr')));
        $speed = array_column($samples, 'v');
        $moving   = count($samples);
        $distance = array_sum(array_map(fn ($v) => (float) $v, $speed));
        $np       = self::normalizedPower($watts);

        $attributes = [
            'name'                   => $session->titleWithDayPart(),
            'type'                   => 'VirtualRide',
            'start_date'             => $start,
            'device_name'            => $this->device($ride['device'] ?? null),
            'moving_time'            => $moving,
            'elapsed_time'           => max($moving, (int) end($samples)['t'] + 1),
            'distance'               => round($distance, 1),
            'average_speed'          => $moving > 0 && $distance > 0 ? round($distance / $moving, 3) : null,
            'max_speed'              => $speed ? round(max($speed), 3) : null,
            'average_watts'          => $watts ? round(array_sum($watts) / count($watts), 1) : null,
            'weighted_average_watts' => $np,
            'device_watts'           => true,
            'average_heartrate'      => $hr ? round(array_sum($hr) / count($hr), 1) : null,
            'max_heartrate'          => $hr ? max($hr) : null,
            'laps'                   => $this->laps($ride['laps'], $samples, $segments, (int) $ftp),
            ActivityStreamStore::KEY => $this->stream($samples, $start->getTimestamp()),
        ];

        // FTP-Test: das Ergebnis steht an der Fahrt, übernommen wird es erst
        // mit „Übernehmen“ ({@see \App\Http\Controllers\RideController::acceptFtp()}).
        $test = FtpTest::is($session) ? FtpTest::evaluate($segments, $ride['laps'], $samples) : null;

        $activity = $this->import->store($user->id, Activity::SOURCE_RIDE, $start->getTimestamp(), $attributes);
        // Der Edge am Lenker war schneller, seine Zeile ist gerade zur Fahrt geworden.
        $takenOver = ! $activity->wasRecentlyCreated && $activity->wasChanged('ride_start');

        // Genau diese Einheit wurde gefahren — nicht die, die der Abgleich
        // nach Sportart am Tag fände.
        if ($test && (int) $activity->ride_test_ftp !== $test['ftp']) {
            $activity->forceFill(['ride_test_ftp' => $test['ftp']])->saveQuietly();
        }

        $session->refresh();
        if ($session->isOpen() && $session->activity_id === null) {
            $this->import->linkToSession($activity, $session);
        } elseif ($session->activity_id === $activity->id && in_array($session->sport_type, TrainingSession::BIKE_SPORTS, true)) {
            // Der Edge hatte die Einheit schon erledigt, mit seiner Dauer.
            $session->update([
                'duration_min' => (int) round($activity->moving_time / 60),
                'sport_type'   => $activity->type,
            ]);
        }

        if ($takenOver) {
            $this->reviewAgain($activity);
        }

        if ($activity->wasRecentlyCreated) {
            // Der Athlet sitzt noch auf dem Rad: keine Push „Neue Aktivität“.
            $this->import->processNew($activity, null, notify: false);
            $this->import->dispatchPlanRegenerationIfNeeded($user->id);
        }

        return $activity;
    }

    /**
     * Die Coach-Nachricht zur Aufzeichnung des Edge kannte weder die
     * Abschnitte noch das Ergebnis eines FTP-Tests: sie wird neu geschrieben.
     */
    private function reviewAgain(Activity $activity): void
    {
        foreach (TrainingSession::where('activity_id', $activity->id)->where('status', 'completed')->get() as $session) {
            $session->update(['coach_review' => null, 'review_question' => null, 'review_options' => null, 'reviewed_at' => null]);
            GenerateSessionReviewJob::dispatch($session->id)->delay(now()->addSeconds(20));
        }
    }

    /**
     * Normalized Power: 30-Sekunden-Mittel, vierte Potenz, Mittel, vierte
     * Wurzel. Unter 30 Punkten gibt es keine.
     *
     * @param  list<int|float>  $watts  je Sekunde
     */
    public static function normalizedPower(array $watts): ?int
    {
        $n = count($watts);
        if ($n < 30) {
            return null;
        }

        $sum = array_sum(array_slice($watts, 0, 30));
        $acc = ($sum / 30) ** 4;
        $k   = 1;

        for ($i = 30; $i < $n; $i++) {
            $sum += $watts[$i] - $watts[$i - 30];
            $acc += ($sum / 30) ** 4;
            $k++;
        }

        return (int) round(($acc / $k) ** 0.25);
    }

    /**
     * Die Punkte geprüft und sortiert, höchstens einer je Sekunde.
     *
     * @return list<array{t:int, w:int, hr:?int, cad:?int, v:float}>
     */
    private function samples(array $raw): array
    {
        $out = [];

        foreach ($raw as $p) {
            $t = (int) ($p[0] ?? -1);
            if ($t < 0) {
                continue;
            }

            $hr  = isset($p[2]) ? (int) $p[2] : 0;
            $cad = isset($p[3]) ? (int) $p[3] : null;

            $out[$t] = [
                't'   => $t,
                'w'   => max(0, min(2500, (int) ($p[1] ?? 0))),
                // Außerhalb von 30–230 ist es kein Puls, sondern ein Gurt, der gerade sucht.
                'hr'  => $hr >= 30 && $hr <= 230 ? $hr : null,
                'cad' => $cad !== null && $cad >= 0 && $cad <= 250 ? $cad : null,
                'v'   => max(0.0, min(30.0, (float) ($p[4] ?? 0))),
            ];
        }

        ksort($out);

        return array_values($out);
    }

    /**
     * Je Abschnitt eine Runde, in der Form der Uhr-Runden plus dem, was
     * {@see RideExecution} braucht (`ride`).
     */
    private function laps(array $raw, array $samples, array $segments, int $ftp): array
    {
        $out = [];

        foreach ($raw as $lap) {
            $seg  = $segments[(int) ($lap['i'] ?? -1)] ?? null;
            $from = (int) ($lap['from'] ?? 0);
            $to   = (int) ($lap['to'] ?? 0);
            if (! $seg || $to <= $from) {
                continue;
            }

            $in = array_values(array_filter($samples, fn ($p) => $p['t'] >= $from && $p['t'] < $to));
            if (! $in) {
                continue;
            }

            $n    = count($in);
            $hr   = array_values(array_filter(array_column($in, 'hr')));
            $cad  = array_values(array_filter(array_column($in, 'cad')));
            $dist = array_sum(array_column($in, 'v'));

            $out[] = [
                'index'             => count($out) + 1,
                'name'              => $seg['label'] ?: null,
                'elapsed_time'      => $to - $from,
                'moving_time'       => $n,
                'distance'          => round($dist, 1),
                'average_speed'     => round($dist / $n, 3),
                'average_heartrate' => $hr ? round(array_sum($hr) / count($hr), 1) : null,
                'average_watts'     => round(array_sum(array_column($in, 'w')) / $n, 1),
                'average_cadence'   => $cad ? (int) round(array_sum($cad) / count($cad)) : null,
                'ride'              => [
                    'step'    => $seg['i'],
                    'kind'    => $seg['kind'],
                    'zone'    => $seg['zone'],
                    'planned' => $seg['seconds'],
                    'low'     => (int) round($seg['low'] * $ftp),
                    'high'    => (int) round($seg['high'] * $ftp),
                    'target'  => (int) round(($seg['from'] + $seg['to']) / 2 * $ftp),
                    'from'    => $from,
                    'to'      => $to,
                    'test'    => $seg['test'] ?? null,
                    'free'    => (bool) ($seg['free'] ?? false),
                ],
            ];
        }

        return $out;
    }

    /** Die Messpunkte alle zwei Sekunden, mit Watt und Trittfrequenz. */
    private function stream(array $samples, int $startedAt): ?array
    {
        $d = 0.0;

        return StreamSampler::sample(array_map(function ($p) use (&$d, $startedAt) {
            $d += $p['v'];

            return ['t' => $startedAt + $p['t'], 'd' => round($d, 1), 'v' => $p['v'], 'hr' => $p['hr'], 'w' => $p['w'], 'cad' => $p['cad']];
        }, $samples));
    }

    private function device(?string $name): string
    {
        $name = trim(preg_replace('/[^\p{L}\p{N} ._+\-]/u', '', (string) $name) ?? '');

        return $name !== '' ? mb_substr($name, 0, 60) : 'Zone3 Ride';
    }
}
