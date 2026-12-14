<?php

namespace App\Console\Commands;

use App\Jobs\CoachCheckinJob;
use App\Models\User;
use App\Services\Coach\CoachCheckins;
use Illuminate\Console\Command;

/**
 * Stufe 5: stündlich von 9 bis 20 Uhr. Schaut je Athlet, ob sich der Coach
 * melden soll (drei Tage still, zwei Tage vor einem Rennen, harte Einheit
 * verpasst) und darf; der Text entsteht in {@see CoachCheckinJob}.
 */
class CoachCheckinsCommand extends Command
{
    protected $signature   = 'coach:check-ins {--user=* : Nur diese Athleten} {--dry-run : Nur zeigen, wer dran wäre}';
    protected $description = 'Der Coach meldet sich von selbst (Stufe 5).';

    public function handle(CoachCheckins $checkins): int
    {
        $queued = 0;
        CoachCheckins::eligibleUsers()
            ->when($this->option('user'), fn ($q, $ids) => $q->whereIn('id', $ids))
            ->each(function (User $user) use ($checkins, &$queued) {
                try {
                    if ($checkins->blockedBecause($user) !== null || ! ($next = $checkins->next($user))) {
                        return;
                    }
                    if ($this->option('dry-run')) {
                        $this->line("{$user->id}: {$next['kind']} ({$next['ref']})");
                    } else {
                        CoachCheckinJob::dispatch($user->id);
                    }
                    $queued++;
                } catch (\Throwable $e) {
                    report($e);
                }
            });

        $this->info("{$queued} Athleten dran.");

        return self::SUCCESS;
    }
}
