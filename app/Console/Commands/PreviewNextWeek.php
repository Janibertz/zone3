<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\Plan\WeekPreview;
use Illuminate\Console\Command;

/**
 * Donnerstag früh: die Vorschau auf die nächste Woche rechnen
 * ({@see WeekPreview}). Sie hält den ersten Stand fest, gegen den der
 * Sonntag vergleicht, auch wenn der Athlet die Planseite bis dahin nicht
 * öffnet. Ohne Modell, ohne Mitteilung (Jan: Telegram nennt sie nur im
 * Morgen-Briefing).
 */
class PreviewNextWeek extends Command
{
    protected $signature = 'plan:preview-week {--user=* : Nur diese Nutzer-IDs}';

    protected $description = 'Rechnet die Vorschau auf die nächste Trainingswoche (Donnerstag).';

    public function handle(WeekPreview $preview): int
    {
        $query = User::where('preview_enabled', true)->whereHas('activeTrainingPlan');
        if ($ids = $this->option('user')) {
            $query->whereIn('id', $ids);
        }

        $done = 0;
        foreach ($query->get() as $user) {
            try {
                if ($preview->current($user)) {
                    $done++;
                }
            } catch (\Throwable $e) {
                report($e);
            }
        }
        $this->info("Vorschau für {$done} Athleten gerechnet.");

        return self::SUCCESS;
    }
}
