<?php

namespace App\Console\Commands;

use App\Services\Coach\CoachMemory;
use Illuminate\Console\Command;

/**
 * Gedächtnis des Coaches (Stufe 3): abgelöste und abgelaufene Einträge nach
 * 30 Tagen hart löschen. Solange stehen sie zum Nachsehen eines Fehlers;
 * danach sind sie Gesundheitsangaben ohne Zweck.
 */
class PruneCoachMemories extends Command
{
    protected $signature   = 'coach:prune-memories';
    protected $description = 'Löscht abgelöste und abgelaufene Gedächtnis-Einträge nach 30 Tagen.';

    public function handle(): int
    {
        $this->info(CoachMemory::prune() . ' Gedächtnis-Einträge gelöscht.');

        return self::SUCCESS;
    }
}
