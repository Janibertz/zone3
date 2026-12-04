<?php

namespace App\Console\Commands;

use App\Models\TrainingSession;
use App\Services\Run\SessionStructure;
use Illuminate\Console\Command;

/**
 * Den Ablauf geplanter Läufe einmal aus dem Katalog neu bauen.
 *
 * Bis 29.10.2026 erfand ein KI-Aufruf die Abschnitte beim ersten Öffnen
 * der Details, und sie passten oft nicht zu Dauer und Distanz der Einheit.
 * Seitdem baut sie {@see \App\Services\Run\RunWorkouts}. Dieser Befehl zieht
 * den Bestand nach — ohne Modellaufruf, also kostenlos.
 *
 * Gepinnte Einheiten bleiben stehen: dahinter steckt eine Entscheidung des
 * Athleten, oft ein geteiltes Workout mit eigener Struktur, und die lässt
 * sich an der Zeile nicht von einer Coach-Änderung unterscheiden.
 *
 * `--pinned` nimmt gepinnte Läufe mit, wenn sie einen Baustein aus dem
 * Katalog tragen und der neue Ablauf dieselben Abschnitte hat — dann ändert
 * sich nur die Pace. Gebraucht, wenn sich der VDOT eines Athleten nach einem
 * Fehler deutlich verschiebt (03.12.2026 Apple-Bestzeiten, 04.12.2026
 * „eigene Läufe schlagen die Uhr"): der Coach hatte die Läufe gepinnt, die
 * Tempi darin stammten trotzdem aus dem falschen Wert.
 */
class RebuildSessionSteps extends Command
{
    protected $signature = 'sessions:rebuild-steps
        {--user=   : Nur dieser Athlet}
        {--pinned  : Auch gepinnte Läufe mit Katalog-Baustein, wenn der Ablauf seine Form behält}
        {--dry-run : Nur anzeigen, nichts speichern}';

    protected $description = 'Baut den Ablauf geplanter Laeufe aus dem Katalog neu (ohne KI).';

    public function handle(SessionStructure $structure): int
    {
        $query = TrainingSession::where('status', 'planned')
            ->whereDate('planned_date', '>=', now()->toDateString())
            ->whereNull('sport_type')
            ->with('user.runnerProfile');

        if (! $this->option('pinned')) {
            $query->whereNull('pinned_at');
        }

        if ($userId = $this->option('user')) {
            $query->where('user_id', $userId);
        }

        $done = 0;

        foreach ($query->orderBy('planned_date')->get() as $session) {
            if (! $structure->supports($session)) {
                continue;
            }

            $pinned = $session->pinned_at !== null;

            // Ohne Baustein steht hinter dem Pin eine eigene Struktur
            // (Builder, geteiltes Workout) — die bleibt.
            if ($pinned && $session->workout_variant === null) {
                continue;
            }

            $before = sprintf('%s km / %d min', $session->distance_km, $session->duration_min);
            $shape  = self::shape($session->steps);

            // Die alten Schritte bleiben bis hierhin stehen: `apply()` liest
            // aus ihnen, ob Ein- oder Auslaufen offen ist (Lap-Taste).
            if (! $structure->apply($session)) {
                continue;
            }

            if ($pinned && self::shape($session->steps) !== $shape) {
                continue;
            }

            $this->line(sprintf(
                '#%d  %s  %-14s %s → %s km / %d min  (%s)',
                $session->id,
                $session->planned_date->format('Y-m-d'),
                $session->type,
                $before,
                $session->distance_km,
                $session->duration_min,
                $session->workout_variant,
            ));

            if (! $this->option('dry-run')) {
                $session->save();
            }
            $done++;
        }

        $this->info(($this->option('dry-run') ? 'Würde neu bauen: ' : 'Neu gebaut: ') . $done);

        return self::SUCCESS;
    }

    /** Art und Wiederholungen der Abschnitte — ohne Dauer und Pace. */
    private static function shape(mixed $steps): string
    {
        return implode(',', array_map(
            fn ($s) => ($s['type'] ?? '?') . 'x' . ($s['repetitions'] ?? 1),
            is_array($steps) ? array_values($steps) : [],
        ));
    }
}
