<?php

namespace App\Console\Commands;

use App\Services\Friends\Meetups;
use Illuminate\Console\Command;

/**
 * Freunde, Paket B: die Erinnerung eine Stunde vor einem gemeinsamen Lauf
 * ({@see Meetups::remind()}). Läuft alle fünf Minuten.
 */
class RemindMeetups extends Command
{
    protected $signature = 'friends:meetup-reminders';

    protected $description = 'Erinnert an gemeinsame Läufe, die in einer Stunde beginnen';

    public function handle(Meetups $meetups): int
    {
        $this->info($meetups->remind() . ' Lauf/Läufe erinnert.');
        $meetups->pruneGuests();

        return self::SUCCESS;
    }
}
