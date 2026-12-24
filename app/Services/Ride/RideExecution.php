<?php

namespace App\Services\Ride;

use App\Models\Activity;
use App\Services\Run\WorkoutExecution;

/**
 * Soll und Ist einer Fahrt aus Zone3 Ride, in Watt.
 *
 * Die Zuordnung ist hier geschenkt: jede Runde der Fahrt gehört zu genau
 * einem Abschnitt, und ihr Zielbereich in Watt steht an der Runde
 * ({@see RideRecorder::laps()}). Kein Modell, keine Schätzung.
 *
 * Die Ausgabe hat dieselbe Form wie {@see WorkoutExecution::compare()}, damit
 * die Aktivitätsseite sie ohne zweite Ansicht zeigt (`method = ride`).
 *
 * Bewertung je Abschnitt:
 *
 *   · Im Zielbereich = 100. Ein Abschnitt mit einer einzelnen Zielleistung
 *     (oder einem Bereich schmaler als ±3 %) hat ±3 % Luft — im ERG-Modus
 *     schwankt die Leistung um das Ziel.
 *   · Zu wenig: je Prozent unter dem Bereich 5 Punkte.
 *   · Zu viel: die ersten 5 % über dem Bereich kosten nichts (`quick`),
 *     danach je Prozent 2,5 Punkte — wie beim Laufen kostet zu hart halb
 *     so viel wie zu locker.
 *   · Kürzer gefahren als geplant zählt anteilig (unter 95 % der Zeit).
 *
 * Gesamt: Belastungsblöcke nach ihrer Dauer 80 %, Ein-/Ausfahren und Pausen
 * 20 % — und die lockeren Teile kosten nur, wenn sie zu hart waren. Ohne
 * Belastungsblock (lockere Fahrt) zählt alles nach Dauer.
 */
class RideExecution
{
    /** Luft um eine einzelne Zielleistung. */
    public const TOLERANCE = 0.03;

    /** So viel über dem Bereich kostet noch nichts. */
    public const FREE_ABOVE_PCT = 5;

    public const POINTS_PER_PCT_BELOW = 5;
    public const POINTS_PER_PCT_ABOVE = 2.5;

    /** Ab diesem Wert gilt ein Abschnitt als getroffen. */
    public const DONE_SCORE = 80;

    /**
     * @return array<string, mixed>|null  null, wenn die Aktivität keine Fahrt aus Zone3 Ride ist
     */
    public function compare(Activity $activity): ?array
    {
        $laps = array_values(array_filter($activity->laps ?? [], fn ($l) => isset($l['ride']['target'])));
        if ($activity->ride_start === null || ! $laps) {
            return null;
        }

        // Ein FTP-Test hat kein Soll: gefahren wird, was geht.
        if (array_filter($laps, fn ($l) => ! empty($l['ride']['test']))) {
            return null;
        }

        // Freie Abschnitte (ERG aus: Sprints, Antritte) werden nicht bewertet.
        $laps = array_values(array_filter($laps, fn ($l) => empty($l['ride']['free']))) ?: $laps;

        $rows = array_map(fn ($lap) => $this->row($lap), $laps);
        $work = array_values(array_filter($rows, fn ($r) => $r['kind'] === 'work'));
        $easy = array_values(array_filter($rows, fn ($r) => $r['kind'] !== 'work'));

        // Lockere Teile kosten nur, wenn sie zu hart waren.
        $easyRows = array_map(fn ($r) => in_array($r['status'], ['fast'], true) ? $r : ['score' => 100] + $r, $easy);

        $score = match (true) {
            $work && $easy => 0.8 * $this->weighted($work) + 0.2 * $this->weighted($easyRows),
            (bool) $work   => $this->weighted($work),
            default        => $this->weighted($rows),
        };

        $blocks = $work ?: $rows;
        $n      = 0;

        return [
            'score'    => (int) round($score),
            'sentence' => $this->sentence($blocks, (bool) $work),
            'easy'     => $this->easyNote($easy),
            'blocks'   => array_map(function ($b) use (&$n) {
                $n++;

                return [
                    'n'              => $n,
                    'label'          => $b['label'],
                    'score'          => (int) round($b['score']),
                    'status'         => $b['status'],
                    'off'            => $b['off'],
                    'zone'           => $b['zone'],
                    'target'         => $b['target'],
                    'actual'         => $b['actual'],
                    'hr'             => $b['hr'],
                    'planned_amount' => $b['planned_amount'],
                    'actual_amount'  => $b['actual_amount'],
                    'target_watts'   => $b['target_watts'],
                    'actual_watts'   => $b['watts'],
                ];
            }, $blocks),
            'planned'  => array_map(fn ($r) => $this->part($r['planned'] / 60, $r['zone']), $rows),
            'actual'   => array_map(fn ($r) => $this->part($r['seconds'] / 60, $r['actual_zone']), $rows),
            'method'   => 'ride',
            // Die Verlaufskurve der Aktivität zeichnet ein Pace-Band; für Watt gibt es (noch) keins.
            'windows'  => [],
            'total'    => max(array_sum(array_column($rows, 'planned')), array_sum(array_column($rows, 'seconds'))) / 60,
        ];
    }

    /** @return array<string, mixed> */
    private function row(array $lap): array
    {
        $ride    = $lap['ride'];
        $watts   = (float) ($lap['average_watts'] ?? 0);
        $seconds = (int) ($lap['moving_time'] ?? 0);
        $planned = max(1, (int) $ride['planned']);
        $target  = max(1, (int) $ride['target']);

        // Der Bereich, mindestens ±3 % um das Ziel.
        $low  = min((int) $ride['low'], (int) round($target * (1 - self::TOLERANCE)));
        $high = max((int) $ride['high'], (int) round($target * (1 + self::TOLERANCE)));

        $below = $watts < $low ? ($low - $watts) / $target * 100 : 0.0;
        $above = $watts > $high ? ($watts - $high) / $target * 100 : 0.0;

        $score  = 100.0;
        $status = 'ok';

        if ($below > 0) {
            $score -= $below * self::POINTS_PER_PCT_BELOW;
            $status = 'slow';
        } elseif ($above > self::FREE_ABOVE_PCT) {
            $score -= ($above - self::FREE_ABOVE_PCT) * self::POINTS_PER_PCT_ABOVE;
            $status = 'fast';
        } elseif ($above > 0) {
            $status = 'quick';
        }

        $score = max(0.0, $score);

        $share = $seconds / $planned;
        if ($share < 0.95) {
            $score *= $share;
            $status = $status === 'ok' ? 'short' : $status;
        }

        $zone = (int) ($ride['zone'] ?? 2);

        return [
            'kind'           => (string) $ride['kind'],
            'label'          => (string) ($lap['name'] ?? ''),
            'score'          => $score,
            'status'         => $status,
            'off'            => (int) round($watts - $target),
            'zone'           => $zone,
            'actual_zone'    => $zone,
            'planned'        => $planned,
            'seconds'        => $seconds,
            'watts'          => (int) round($watts),
            'target_watts'   => $target,
            'target'         => (int) $ride['low'] === (int) $ride['high']
                ? $target . ' W'
                : (int) $ride['low'] . '–' . (int) $ride['high'] . ' W',
            'actual'         => (int) round($watts) . ' W',
            'hr'             => isset($lap['average_heartrate']) ? (int) round($lap['average_heartrate']) : null,
            'planned_amount' => $this->clock($planned),
            'actual_amount'  => $this->clock($seconds),
        ];
    }

    private function weighted(array $rows): float
    {
        $total = array_sum(array_column($rows, 'planned'));
        if ($total <= 0) {
            return 0.0;
        }

        return array_sum(array_map(fn ($r) => $r['score'] * $r['planned'], $rows)) / $total;
    }

    private function sentence(array $blocks, bool $work): string
    {
        $n    = count($blocks);
        $done = count(array_filter($blocks, fn ($b) => $b['score'] >= self::DONE_SCORE));
        $word = $work ? 'Blöcke' : 'Abschnitte';

        if ($n === 1) {
            return $done === 1 ? 'Genau wie geplant gefahren.' : match ($blocks[0]['status']) {
                'slow'  => 'Unter der geplanten Leistung geblieben.',
                'fast'  => 'Härter gefahren als geplant.',
                'short' => 'Kürzer gefahren als geplant.',
                default => 'Nicht ganz wie geplant gefahren.',
            };
        }

        if ($done === $n) {
            return "Alle {$n} {$word} getroffen.";
        }

        return $done === 0
            ? "Keiner der {$n} {$word} im Zielbereich."
            : "{$done} von {$n} {$word}n getroffen.";
    }

    private function easyNote(array $easy): ?string
    {
        $hard = count(array_filter($easy, fn ($r) => $r['status'] === 'fast'));

        return $hard > 0 ? 'Die lockeren Teile waren härter als geplant.' : null;
    }

    private function part(float $minutes, int $zone): array
    {
        return ['flex' => round($minutes, 2), 'zone' => $zone, 'height' => WorkoutExecution::ZONE_HEIGHT[$zone] ?? WorkoutExecution::ZONE_HEIGHT[2]];
    }

    private function clock(int $seconds): string
    {
        return sprintf('%d:%02d', intdiv($seconds, 60), $seconds % 60);
    }
}
