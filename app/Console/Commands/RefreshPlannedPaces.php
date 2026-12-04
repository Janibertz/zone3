<?php

namespace App\Console\Commands;

use App\Models\TrainingSession;
use App\Services\Run\PaceRefresh;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Geplante Läufe folgen einer neuen Schwelle — das nächtliche Netz.
 *
 * Der VDOT ändert sich auf vielen Wegen (neue Schwelle, neue Bestzeit, eine
 * Bestzeit fällt aus den sechs Wochen, die Uhr, das Profil von Hand). Statt
 * jeden Weg einzeln zu verdrahten, sieht dieses Kommando einmal in der Nacht
 * bei jedem nach, der geplante Läufe hat ({@see PaceRefresh}). Nach einer
 * neu berechneten Schwelle läuft dasselbe sofort.
 */
class RefreshPlannedPaces extends Command
{
    protected $signature = 'paces:refresh
        {--user=  : Nur dieser Athlet}
        {--force  : Auch unter 1,5 % Änderung}';

    protected $description = 'Zieht die Tempi geplanter Läufe nach, wenn sich die Schwelle um 1,5 % bewegt hat (ohne KI).';

    public function handle(PaceRefresh $refresh): int
    {
        $userIds = TrainingSession::where('status', 'planned')
            ->whereDate('planned_date', '>=', now()->toDateString())
            ->whereNull('sport_type')
            ->whereNotNull('steps')
            ->when($this->option('user'), fn ($q, $id) => $q->where('user_id', $id))
            ->distinct()
            ->pluck('user_id');

        $total = 0;

        foreach ($userIds as $userId) {
            try {
                $result = $refresh->forUser((int) $userId, (bool) $this->option('force'));
            } catch (\Throwable $e) {
                // Einer, bei dem es hakt, hält die anderen nicht auf.
                Log::warning('Tempi nachziehen fehlgeschlagen', ['user_id' => $userId, 'error' => $e->getMessage()]);

                continue;
            }

            if ($result['sessions'] > 0) {
                $this->line("#{$userId}: Schwelle {$result['from']} → {$result['to']}, {$result['sessions']} Einheiten");
                $total += $result['sessions'];
            }
        }

        $this->info("Nachgezogen: {$total}");

        return self::SUCCESS;
    }
}
