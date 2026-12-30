<?php

namespace App\Services\Run;

use App\Models\Activity;
use App\Models\BestEffort;
use App\Models\RunnerProfile;
use App\Models\ThresholdSnapshot;
use App\Models\User;
use App\Services\BestEffortService;
use App\Services\RacePredictionService;
use App\Services\Vdot;
use App\Services\VdotService;
use Carbon\Carbon;

/**
 * Die Schwellenpace im Verlauf — die eine Stelle für die Karte „Schwelle im
 * Verlauf“ unter Statistik → Form (Jan, 30.12.2026).
 *
 * Drei Reihen, alle als Schwellenpace in Sekunden je km:
 *
 * - **Messungen** aus `runner_profiles.threshold_pace_history` — was der
 *   Schwellen-Job aus den Läufen gemessen hat. Gibt es rückwirkend.
 * - **Bestzeiten** der Straßenläufe (5 km, 10 km, Halbmarathon, Marathon),
 *   über {@see Vdot} in eine Schwelle umgerechnet wie in `VdotService`; nur
 *   Bestzeiten, die zu ihrer Zeit die schnellste dieser Distanz waren, und
 *   nur solche, die stimmen können ({@see BestEffortService::implausible()}).
 * - **Geltende Schwelle** aus `threshold_snapshots`: was der Athlet sah
 *   ({@see RunnerProfile::thresholdDisplay()}). Erst ab dem 30.12.2026
 *   gemerkt, vorher lässt sie sich nicht mehr rekonstruieren.
 *
 * Geliefert wird bis ein Jahr zurück; das Filtern nach 3, 6, 12 Monaten macht
 * der Browser. Kein Modell, nur Lesen.
 */
class ThresholdTrend
{
    public const DAYS = 366;

    /**
     * Merkt die geltende Schwelle, wenn sie sich gegenüber dem letzten
     * Eintrag geändert hat. Je Tag eine Zeile, der letzte Stand gewinnt.
     *
     * @return bool ob geschrieben wurde
     */
    public static function record(RunnerProfile $profile): bool
    {
        $now = self::current($profile);
        if (! $now) {
            return false;
        }

        $pace   = $now['pace_sec'];
        $source = (string) ($now['source'] ?? '');
        $label  = (string) ($now['label'] ?? '');
        $today  = now()->toDateString();

        $before = ThresholdSnapshot::where('user_id', $profile->user_id)
            ->whereDate('date', '<', $today)
            ->orderByDesc('date')
            ->first();
        $todays = ThresholdSnapshot::where('user_id', $profile->user_id)->whereDate('date', $today)->first();

        $current = $todays ?? $before;
        if ($current && $current->pace_sec === $pace && $current->source === $source) {
            return false;
        }

        // Heute schon geschrieben und zurück auf den Stand von gestern: dann
        // hat sich über den Tag nichts geändert, der Eintrag fällt weg.
        if ($todays && $before && $before->pace_sec === $pace && $before->source === $source) {
            $todays->delete();

            return true;
        }

        $row = $todays ?? new ThresholdSnapshot(['user_id' => $profile->user_id, 'date' => $today]);
        $row->fill(['pace_sec' => $pace, 'source' => $source, 'label' => mb_substr($label, 0, 160)]);
        $row->save();

        return true;
    }

    /**
     * Daten für die Karte.
     *
     * @return array{now: ?array, measurements: array, bests: array, snapshots: array, series: array, from: string, to: string}
     */
    public static function forUser(User $user): array
    {
        $profile   = $user->runnerProfile;
        $from      = today()->subDays(self::DAYS);
        $now       = self::current($profile);
        $snapshots = ThresholdSnapshot::where('user_id', $user->id)
            ->orderBy('date')
            ->get()
            ->map(fn (ThresholdSnapshot $s) => [
                'date'     => $s->date->toDateString(),
                'pace_sec' => $s->pace_sec,
                'source'   => $s->source,
                'label'    => $s->label,
            ])->values()->all();

        return [
            'now'          => $now,
            'measurements' => self::measurements($profile, $from),
            'bests'        => self::bests($user->id, $from),
            'snapshots'    => array_values(array_filter($snapshots, fn ($s) => $s['date'] >= $from->toDateString())),
            'series'       => self::series($profile, $snapshots, $now, $from),
            'from'         => $from->toDateString(),
            'to'           => today()->toDateString(),
        ];
    }

    /**
     * Die eine Reihe dessen, was galt — daraus rechnet die Karte Linie,
     * Veränderung im Zeitraum und „Erste · Schnellste · Jetzt“.
     *
     * Bis zur ersten gemerkten geltenden Schwelle (`threshold_snapshots`,
     * seit 30.12.2026) sind das die Messungen, danach die gemerkten Stände,
     * am Ende die heutige geltende Schwelle. Vor dem Jahr steht nur der
     * letzte Wert, der zu Beginn galt. Vorher verglich die Karte die erste
     * Messung mit der geltenden Schwelle: kam die aus einer Bestzeit, sah
     * der Wechsel der Quelle aus wie ein Formgewinn.
     *
     * @param  array<int, array>  $snapshots  alle gemerkten Stände, nach Datum
     * @return array<int, array{date: string, pace_sec: int, source: ?string, label: ?string}>
     */
    private static function series(?RunnerProfile $profile, array $snapshots, ?array $now, Carbon $from): array
    {
        $firstSnapshot = $snapshots[0]['date'] ?? null;
        $today         = today()->toDateString();

        $points = [];
        foreach (self::measurements($profile, null) as $m) {
            if ($firstSnapshot !== null && $m['date'] >= $firstSnapshot) {
                continue;
            }
            $points[] = ['date' => $m['date'], 'pace_sec' => $m['pace_sec'], 'source' => 'threshold', 'label' => 'aus deinen Läufen'];
        }
        foreach ($snapshots as $s) {
            if ($now && $s['date'] === $today) {
                continue; // heute gilt, was jetzt gilt
            }
            $points[] = $s;
        }
        if ($now) {
            $points[] = $now;
        }

        // Vor dem Jahr nur der letzte Punkt (der Wert, der zu Beginn galt).
        $fromDate = $from->toDateString();
        $before   = array_values(array_filter($points, fn ($p) => $p['date'] < $fromDate));
        $inside   = array_values(array_filter($points, fn ($p) => $p['date'] >= $fromDate));

        return $before ? [end($before), ...$inside] : $inside;
    }

    /**
     * Die geltende Schwelle mit Herkunft, aus {@see RunnerProfile::thresholdDisplay()}
     * — derselben Stelle, die Heute, Ich und das Profil zeigen.
     */
    private static function current(?RunnerProfile $profile): ?array
    {
        $display = $profile?->thresholdDisplay();
        if (! $display) {
            return null;
        }

        return [
            'date'     => today()->toDateString(),
            'pace_sec' => $display['pace_sec'],
            'source'   => $display['source'],
            'label'    => $display['label'],
        ];
    }

    /** Die Messungen des Schwellen-Jobs, ältere Einträge in `d.m.Y`. */
    private static function measurements(?RunnerProfile $profile, ?Carbon $from): array
    {
        $out = [];

        foreach ((array) ($profile?->threshold_pace_history ?? []) as $entry) {
            $pace = (float) ($entry['pace'] ?? 0);
            $date = self::date($entry['date'] ?? null);
            if ($pace <= 0 || ! $date || ($from && $date->lt($from))) {
                continue;
            }

            $out[] = [
                'date'       => $date->toDateString(),
                'pace_sec'   => (int) round($pace * 60),
                'confidence' => $entry['confidence'] ?? null,
            ];
        }

        usort($out, fn ($a, $b) => strcmp($a['date'], $b['date']));

        return $out;
    }

    /**
     * Bestzeiten auf Straßenläufen, die zu ihrer Zeit die schnellste ihrer
     * Distanz waren. Gezählt wird über alle Zeit (sonst wäre die erste im
     * Jahr immer eine), gezeigt nur, was im Jahr liegt.
     */
    private static function bests(int $userId, Carbon $from): array
    {
        $efforts = BestEffort::where('user_id', $userId)
            ->whereIn('distance_key', VdotService::EFFORT_KEYS)
            ->whereNotNull('achieved_at')
            ->with('activity:id,type,distance,moving_time,elapsed_time')
            ->orderBy('achieved_at')
            ->get();

        $fastest = [];
        $out     = [];

        foreach ($efforts as $e) {
            if (! $e->activity || ! Activity::countsForPace($e->activity->type)) {
                continue;
            }

            $meters = $e->distance_m ?: BestEffortService::DISTANCES[$e->distance_key];
            if (BestEffortService::implausible($e->activity, $meters, (int) $e->elapsed_time) !== null) {
                continue;
            }

            $perKm = $e->elapsed_time / ($meters / 1000);
            if (isset($fastest[$e->distance_key]) && $perKm >= $fastest[$e->distance_key]) {
                continue;
            }
            $fastest[$e->distance_key] = $perKm;

            $vdot = Vdot::fromPerformance($meters, $e->elapsed_time);
            if ($vdot === null || $e->achieved_at->lt($from)) {
                continue;
            }

            $out[] = [
                'date'     => $e->achieved_at->toDateString(),
                'pace_sec' => (int) round(Vdot::paceAt($vdot, Vdot::THRESHOLD)),
                'distance' => BestEffortService::LABELS[$e->distance_key],
                'time'     => RacePredictionService::clock((int) $e->elapsed_time),
            ];
        }

        return $out;
    }

    private static function date(?string $value): ?Carbon
    {
        if (! $value) {
            return null;
        }

        foreach (['d.m.Y', 'Y-m-d'] as $format) {
            try {
                $date = Carbon::createFromFormat('!'.$format, $value);
                if ($date && $date->format($format) === $value) {
                    return $date;
                }
            } catch (\Throwable) {
            }
        }

        return null;
    }
}
