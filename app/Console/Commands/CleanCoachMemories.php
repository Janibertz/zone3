<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\Coach\MemoryCleanup;
use Illuminate\Console\Command;

/**
 * Stufe 4: der Coach räumt sein Gedächtnis wöchentlich auf — doppelte und
 * veraltete Einträge, nie „Übernommen“ und nie, was der Athlet selbst
 * eingetragen hat ({@see MemoryCleanup}).
 */
class CleanCoachMemories extends Command
{
    protected $signature   = 'coach:clean-memories {--user=* : Nur diese Athleten}';
    protected $description = 'Der Coach entfernt doppelte und veraltete Gedächtnis-Einträge.';

    public function handle(MemoryCleanup $cleanup): int
    {
        $total = 0;
        User::query()
            ->whereNull('waitlisted_at')
            ->whereHas('runnerProfile')
            ->when($this->option('user'), fn ($q, $ids) => $q->whereIn('id', $ids))
            ->each(function (User $user) use ($cleanup, &$total) {
                try {
                    $total += (int) $cleanup->run($user);
                } catch (\Throwable $e) {
                    report($e);
                }
            });

        $this->info("{$total} Einträge entfernt.");

        return self::SUCCESS;
    }
}
