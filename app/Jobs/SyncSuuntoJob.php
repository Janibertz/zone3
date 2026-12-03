<?php

namespace App\Jobs;

use App\Models\User;
use App\Services\Suunto\SuuntoActivityImporter;
use App\Services\Suunto\SuuntoGuideSync;
use App\Services\Suunto\SuuntoHealthImporter;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/** Nach dem Verbinden: 28 Tage Erholung, 42 Tage Trainings, die Guides der Woche. */
class SyncSuuntoJob implements ShouldQueue, ShouldBeUnique
{
    use Queueable;

    public int $tries = 2;

    public int $timeout = 600;

    public int $uniqueFor = 120;

    public function __construct(public readonly int $userId) {}

    public function uniqueId(): string
    {
        return (string) $this->userId;
    }

    public function handle(SuuntoHealthImporter $health, SuuntoActivityImporter $activities, SuuntoGuideSync $guides): void
    {
        $user = User::find($this->userId);
        if (! $user) {
            return;
        }

        foreach ([fn () => $health->sync($user), fn () => $activities->sync($user), fn () => $guides->sync($user)] as $step) {
            try {
                $step();
            } catch (Throwable $e) {
                report($e);
            }
        }
    }
}
