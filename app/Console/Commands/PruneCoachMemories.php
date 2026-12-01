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
    protected $description = 'Löscht abgelöste/abgelaufene Gedächtnis-Einträge nach 30 Tagen, Verschiebungen und Wochenrückblicke nach 12 Wochen.';

    public function handle(): int
    {
        $this->info(CoachMemory::prune() . ' Gedächtnis-Einträge gelöscht.');
        // Stufe 4: aufgezeichnete Verschiebungen nach 12 Wochen.
        $this->info(\App\Models\SessionMove::prune() . ' Verschiebungen gelöscht.');
        $this->info(\App\Models\WeeklyReview::prune() . ' Wochenrückblicke gelöscht.');

        return self::SUCCESS;
    }
}
