<?php

use App\Models\TrainingPlan;
use App\Services\Plan\RetiredPlanSessions;
use Illuminate\Database\Migrations\Migration;

/**
 * Bestand zu RetiredPlanSessions (Jan, 11.12.2026): künftige offene Einheiten
 * abgeschalteter Pläne. Ungepinnte fallen weg, gepinnte ziehen in den
 * aktiven Plan des Athleten um, wenn dort am Tag nicht schon dieselbe Sorte
 * steht. Ohne aktiven Plan bleiben gepinnte unangetastet. Erledigtes,
 * Ausgelassenes, Verpasstes und Vergangenes bleiben.
 */
return new class extends Migration
{
    public function up(): void
    {
        $userIds = TrainingPlan::where('is_active', false)
            ->whereHas('trainingSessions', fn ($q) => $q->where('status', 'planned')
                ->whereDate('planned_date', '>=', now()->toDateString()))
            ->distinct()
            ->pluck('user_id');

        foreach ($userIds as $userId) {
            $inactive = TrainingPlan::where('user_id', $userId)->where('is_active', false)->pluck('id');
            $into     = TrainingPlan::where('user_id', $userId)->where('is_active', true)->latest()->first();

            RetiredPlanSessions::settle($inactive, $into);
        }
    }

    public function down(): void {}
};
