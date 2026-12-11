<?php

namespace App\Console\Commands;

use App\Services\Friends\Crews;
use Illuminate\Console\Command;

/**
 * Crew: die Woche schließen und allen Bescheid sagen ({@see Crews::closeDue()}).
 * Läuft am Sonntag um 20:00 (was entschieden ist) und am Montag um 07:00
 * (was noch an offenen Einheiten hing).
 */
class CloseCrewWeeks extends Command
{
    protected $signature = 'friends:crew-weeks';

    protected $description = 'Schließt die Wochen der Crews und meldet das Ergebnis';

    public function handle(Crews $crews): int
    {
        $this->info($crews->closeDue() . ' Woche(n) geschlossen.');

        return self::SUCCESS;
    }
}
