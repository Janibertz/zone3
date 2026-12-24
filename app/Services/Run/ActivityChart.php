<?php

namespace App\Services\Run;

use App\Models\Activity;
use App\Models\ActivityStream;
use App\Models\TrainingSession;

/**
 * Die Verlaufskurve der Aktivitätsseite (Mockup „Zone3 Einheiten mit Profil
 * und Soll/Ist“, Etappe 4): Pace, Puls und Höhe über die Zeit — bei einer
 * Fahrt mit Leistungsmesser auch Watt und Trittfrequenz (Jan, 24.12.2026) —, dazu das
 * Zielband aus dem Ablauf und gestrichelt dieselbe Einheit beim letzten Mal.
 *
 * Gespeichert sind Punkte alle 2 s; an die Seite gehen höchstens MAX_POINTS,
 * die Pace über 20 s geglättet — eine Kurve aus 2-s-Tempo zittert, weil GPS
 * zittert.
 */
class ActivityChart
{
    public const MAX_POINTS = 480;

    /** Glättung der Pace in Sekunden. */
    private const PACE_SMOOTH_S = 20;

    /** Schneller als 2:00/km oder langsamer als 15:00/km ist Stehen oder GPS. */
    private const PACE_MIN = 120;
    private const PACE_MAX = 900;

    private const RUN_TYPES = Activity::RUN_TYPES;

    /**
     * @return array{t: list<int>, pace?: list<?int>, hr?: list<?int>, alt?: list<?float>, w?: list<?int>, cad?: list<?int>, duration: int}|null
     */
    public function series(?ActivityStream $stream, bool $run = true): ?array
    {
        $data = $stream?->data;
        if (! $data || empty($data['t'])) {
            return null;
        }

        $t    = $data['t'];
        $n    = count($t);
        $step = max(1, (int) ceil($n / self::MAX_POINTS));
        $win  = max(1, (int) round(self::PACE_SMOOTH_S / max(1, $stream->interval_s)));

        $out = ['t' => [], 'duration' => (int) end($t)];
        $v   = $data['v'] ?? null;
        $hr  = $data['hr'] ?? null;
        $alt = $data['alt'] ?? null;
        $w   = $data['w'] ?? null;
        $cad = $data['cad'] ?? null;

        for ($i = 0; $i < $n; $i += $step) {
            $out['t'][] = (int) $t[$i];

            if ($run && $v) {
                $slice = array_filter(array_slice($v, max(0, $i - $win + 1), $win), fn ($x) => $x !== null && $x > 0);
                $speed = $slice ? array_sum($slice) / count($slice) : null;
                $pace  = $speed ? 1000 / $speed : null;
                $out['pace'][] = $pace !== null && $pace >= self::PACE_MIN && $pace <= self::PACE_MAX ? (int) round($pace) : null;
            }
            if ($hr) {
                $slice = array_filter(array_slice($hr, $i, $step), fn ($x) => $x);
                $out['hr'][] = $slice ? (int) round(array_sum($slice) / count($slice)) : null;
            }
            if ($alt) {
                $out['alt'][] = $alt[$i] ?? null;
            }
            // Watt und Tritt als Mittel des Schritts; 0 Watt (Rollen) zählt mit, fehlende Werte nicht.
            if ($w) {
                $slice = array_filter(array_slice($w, $i, $step), fn ($x) => $x !== null);
                $out['w'][] = $slice ? (int) round(array_sum($slice) / count($slice)) : null;
            }
            if ($cad) {
                $slice = array_filter(array_slice($cad, $i, $step), fn ($x) => $x);
                $out['cad'][] = $slice ? (int) round(array_sum($slice) / count($slice)) : null;
            }
        }

        foreach (['pace', 'hr', 'alt', 'w', 'cad'] as $k) {
            if (isset($out[$k]) && ! array_filter($out[$k], fn ($x) => $x !== null)) {
                unset($out[$k]);
            }
        }

        return count($out) > 2 ? $out : null;
    }

    /**
     * Zielbereiche einer Fahrt in Zone3 Ride für die Watt-Kurve: je Abschnitt
     * von–bis (Sekunden der Fahrt) und der Leistungsbereich mit der FTP der
     * Fahrt. Freie Abschnitte und der FTP-Test haben kein Ziel.
     *
     * @return list<array{from:int, to:int, range:array{0:int,1:int}, zone:int, kind:string}>
     */
    public function powerWindows(Activity $activity): array
    {
        $out = [];
        foreach ($activity->laps ?? [] as $lap) {
            $ride = $lap['ride'] ?? null;
            if (! $ride || ! empty($ride['free']) || ($ride['test'] ?? null) === 'twenty' || empty($ride['high'])) {
                continue;
            }
            $out[] = [
                'from'  => (int) $ride['from'],
                'to'    => (int) $ride['to'],
                'range' => [(int) round($ride['low'] * 0.97), (int) round($ride['high'] * 1.03)],
                'zone'  => (int) ($ride['zone'] ?? 2),
                'kind'  => (string) ($ride['kind'] ?? 'work'),
            ];
        }

        return $out;
    }

    /**
     * Dieselbe Einheit beim letzten Mal (Jan, 25.11.2026): die letzte
     * erledigte Einheit mit demselben Baustein, vor dieser, mit Messpunkten.
     */
    public function comparison(?TrainingSession $session, Activity $activity): ?array
    {
        if (! $session?->workout_variant || ! in_array($activity->type, self::RUN_TYPES, true)) {
            return null;
        }

        $previous = TrainingSession::query()
            ->where('user_id', $session->user_id)
            ->where('workout_variant', $session->workout_variant)
            ->where('status', 'completed')
            ->where('id', '!=', $session->id)
            ->whereNotNull('activity_id')
            ->where('activity_id', '!=', $activity->id)
            ->whereDate('planned_date', '<', $session->planned_date)
            ->whereHas('activity.stream')
            ->orderByDesc('planned_date')
            ->with('activity.stream')
            ->first();

        $series = $previous ? $this->series($previous->activity->stream) : null;
        if (! $series || empty($series['pace'])) {
            return null;
        }

        return [
            'activity_id' => $previous->activity_id,
            'date'        => $previous->planned_date->locale('de')->isoFormat('dd DD.MM.'),
            'title'       => $previous->title,
        ] + $series;
    }
}
