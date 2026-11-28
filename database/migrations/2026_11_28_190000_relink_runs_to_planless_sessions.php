<?php

use App\Models\Activity;
use App\Models\TrainingSession;
use App\Services\ActivityImportService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Log;

/**
 * Bis 28.11.2026 fand der Import nur Einheiten des aktiven Plans. Ein Lauf
 * zu einer Einheit OHNE Plan (angenommener Tagesvorschlag, eingeplantes
 * Workout, Coach vor dem Planstart) landete als ungeplante Zusatzeinheit
 * daneben, und die geplante blieb offen.
 *
 * Nach Regel, nicht nach Liste: jede ungeplante Einheit der letzten 60 Tage,
 * für deren Aktivität es heute eine offene passende Einheit am selben Tag
 * gibt, wird mit dieser verbunden — derselbe Weg wie „von Hand verbinden".
 * Ruhetage zählen nicht: dort war der Lauf zu Recht ungeplant.
 */
return new class extends Migration
{
    public function up(): void
    {
        $service = app(ActivityImportService::class);
        $counts  = ['geprueft' => 0, 'verbunden' => 0];

        TrainingSession::where('was_unplanned', true)
            ->where('status', 'completed')
            ->whereNotNull('activity_id')
            ->whereDate('planned_date', '>=', now()->subDays(60)->toDateString())
            ->get()
            ->each(function (TrainingSession $unplanned) use ($service, &$counts) {
                $counts['geprueft']++;
                $activity = Activity::find($unplanned->activity_id);
                if (! $activity || ($unplanned->planned_snapshot['type'] ?? null) === 'rest') {
                    return;
                }

                $target = $service->sessionFor($activity);
                if (! $target || $target->type === 'rest') {
                    return;
                }

                try {
                    $service->linkToSession($activity, $target);
                    $counts['verbunden']++;
                } catch (\Throwable $e) {
                    Log::warning('Nachträgliche Zuordnung fehlgeschlagen', [
                        'activity_id' => $activity->id, 'error' => $e->getMessage(),
                    ]);
                }
            });

        Log::info('Läufe zu Einheiten ohne Plan nachträglich zugeordnet', $counts);
    }

    public function down(): void
    {
        // Eine Zuordnung, die stimmt, wird nicht zurückgenommen.
    }
};
