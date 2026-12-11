<?php

use App\Models\TrainingPlan;
use App\Services\Plan\RetiredPlanSessions;
use Illuminate\Database\Migrations\Migration;

/**
 * Bestand zu „Plan beenden“ (Jan, 11.12.2026: gepinnte Einheiten werden mit
 * gelöscht): Konten ohne aktiven Plan, deren abgeschaltete Pläne noch
 * künftige offene Einheiten tragen, verlieren sie. Am 11.12. gab es keins
 * (die erste Aufräum-Migration ließ nichts stehen); die Regel gilt trotzdem.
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
            if (TrainingPlan::where('user_id', $userId)->where('is_active', true)->exists()) {
                continue;
            }

            RetiredPlanSessions::clear(TrainingPlan::where('user_id', $userId)->where('is_active', false)->pluck('id'));
        }
    }

    public function down(): void {}
};
