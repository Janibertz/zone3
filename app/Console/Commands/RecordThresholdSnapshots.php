<?php

namespace App\Console\Commands;

use App\Models\RunnerProfile;
use App\Services\Run\ThresholdTrend;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Merkt je Konto die geltende Schwelle, wenn sie sich geändert hat
 * ({@see ThresholdTrend::record()}). Die Schwelle bewegt sich auf vielen
 * Wegen (Messung, Bestzeit kommt oder fällt aus den sechs Wochen, Uhr,
 * Profil); einmal in der Nacht nachzusehen fängt alle.
 */
class RecordThresholdSnapshots extends Command
{
    protected $signature = 'threshold:snapshot {--user= : Nur dieser Athlet}';

    protected $description = 'Merkt die geltende Schwellenpace je Konto, wenn sie sich geändert hat (ohne KI).';

    public function handle(): int
    {
        $written = 0;

        RunnerProfile::query()
            ->whereHas('user', fn ($q) => $q->where('is_active', true))
            ->when($this->option('user'), fn ($q, $id) => $q->where('user_id', $id))
            ->each(function (RunnerProfile $profile) use (&$written) {
                try {
                    $written += ThresholdTrend::record($profile) ? 1 : 0;
                } catch (\Throwable $e) {
                    Log::warning('Schwelle merken fehlgeschlagen', ['user_id' => $profile->user_id, 'error' => $e->getMessage()]);
                }
            });

        $this->info("Gemerkt: {$written}");

        return self::SUCCESS;
    }
}
