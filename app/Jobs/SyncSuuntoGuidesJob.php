<?php

namespace App\Jobs;

use App\Models\User;
use App\Services\Suunto\SuuntoGuideSync;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Nach einer Planänderung: die Guides der Woche abgleichen (60 s verzögert, einmal je Athlet). */
class SyncSuuntoGuidesJob implements ShouldQueue, ShouldBeUnique
{
    use Queueable;

    public const DELAY_SECONDS = 60;

    public int $tries = 2;

    public int $uniqueFor = 120;

    public function __construct(public readonly int $userId) {}

    public function uniqueId(): string
    {
        return (string) $this->userId;
    }

    public function handle(SuuntoGuideSync $guides): void
    {
        $user = User::find($this->userId);
        if ($user) {
            $guides->sync($user);
        }
    }
}
