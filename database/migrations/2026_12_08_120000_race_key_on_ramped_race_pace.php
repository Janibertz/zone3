<?php

use App\Models\Event;
use App\Models\TrainingSession;
use App\Services\Run\PaceKeys;
use App\Services\Run\RacePaceRefresh;
use Illuminate\Database\Migrations\Migration;

/**
 * Renntempo-Abschnitte auf der Rampe trugen bis 08.12.2026 keinen
 * Schlüssel — eine neue Zielzeit kam bei ihnen nie an. Geplante, ungepinnte
 * Läufe ab heute bekommen an ihren Zielrenntempo-Abschnitten ohne Schlüssel
 * den Schlüssel `race` (hinter einem Pin kann ein Wunsch-Tempo stehen).
 * Danach zieht RacePaceRefresh jedes Rennen mit aktivem Plan auf seine
 * eingetragene Zielzeit nach.
 */
return new class extends Migration
{
    public function up(): void
    {
        TrainingSession::query()
            ->where('status', 'planned')
            ->whereNull('pinned_at')
            ->whereNull('sport_type')
            ->whereNotNull('steps')
            ->whereDate('planned_date', '>=', today())
            ->get()
            ->each(function (TrainingSession $s) {
                $steps = $s->steps;
                if (! is_array($steps)) {
                    return;
                }
                $dirty = false;
                foreach ($steps as $i => $step) {
                    if (is_array($step) && ! isset($step['pace_key']) && ! empty($step['pace_target'])
                        && ($step['type'] ?? '') === 'work' && str_contains((string) ($step['label'] ?? ''), 'Zielrenntempo')) {
                        $steps[$i]['pace_key'] = PaceKeys::RACE;
                        $dirty = true;
                    }
                }
                if ($dirty) {
                    $s->steps = $steps;
                    $s->saveQuietly();
                }
            });

        $refresh = app(RacePaceRefresh::class);
        Event::query()
            ->whereHas('trainingPlans', fn ($q) => $q->where('is_active', true))
            ->get()
            ->each(fn (Event $e) => $refresh->forEvent($e));
    }

    public function down(): void
    {
        // Die Schlüssel stören den alten Code nicht.
    }
};
