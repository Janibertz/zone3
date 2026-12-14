<?php

namespace App\Jobs;

use App\Models\User;
use App\Services\Coach\CoachCheckins;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Stufe 5: eine Nachricht, mit der sich der Coach von selbst meldet. Läuft in
 * der Queue, weil der Text über Flex kommt und das dauern kann; die Prüfung,
 * ob er sich melden darf, wiederholt {@see CoachCheckins::runFor()} hier.
 */
class CoachCheckinJob implements ShouldQueue, ShouldBeUnique
{
    use Queueable;

    public int $tries     = 1;
    public int $timeout   = 300;
    public int $uniqueFor = 1800;

    public function __construct(public readonly int $userId) {}

    public function uniqueId(): string
    {
        return (string) $this->userId;
    }

    public function handle(CoachCheckins $checkins): void
    {
        $user = User::find($this->userId);
        if ($user) {
            $checkins->runFor($user);
        }
    }
}
