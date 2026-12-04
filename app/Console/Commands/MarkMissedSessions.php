<?php

namespace App\Console\Commands;

use App\Models\TrainingSession;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Was gestern offen blieb, ist „verpasst“ ({@see TrainingSession::markMissed()}).
 *
 * Läuft kurz nach Mitternacht. Kommt der Lauf später doch an (die Uhr
 * synchronisiert erst am Morgen) oder verbindet der Athlet ihn von Hand,
 * erledigt er die Einheit trotzdem — der Abgleich nimmt verpasste Einheiten
 * wie geplante. Kein Push: ein verstrichener Tag ist keine Nachricht wert.
 */
class MarkMissedSessions extends Command
{
    protected $signature = 'sessions:mark-missed {--user= : Nur dieser Athlet}';

    protected $description = 'Setzt offene Einheiten verstrichener Tage auf „verpasst“ (Ruhetage nicht).';

    public function handle(): int
    {
        $count = TrainingSession::markMissed($this->option('user') ? (int) $this->option('user') : null);

        if ($count > 0) {
            Log::info('Offene Einheiten verstrichener Tage auf verpasst gesetzt', ['sessions' => $count]);
        }
        $this->info("{$count} Einheiten auf „verpasst“ gesetzt.");

        return self::SUCCESS;
    }
}
