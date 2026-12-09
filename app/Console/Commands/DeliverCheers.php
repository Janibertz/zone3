<?php

namespace App\Console\Commands;

use App\Services\Friends\FriendCheers;
use Illuminate\Console\Command;

/**
 * Freunde: das Anfeuern kommt am Morgen der Einheit an, nicht am Abend
 * davor ({@see FriendCheers}). Läuft täglich um 06:30.
 */
class DeliverCheers extends Command
{
    protected $signature = 'friends:deliver-cheers';

    protected $description = 'Stellt das Anfeuern für die Einheiten von heute zu';

    public function handle(FriendCheers $cheers): int
    {
        $this->info($cheers->deliverToday() . ' Nachricht(en) zugestellt.');

        return self::SUCCESS;
    }
}
