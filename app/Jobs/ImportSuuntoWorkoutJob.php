<?php

namespace App\Jobs;

use App\Models\SuuntoWebhookEvent;
use App\Models\User;
use App\Services\Suunto\SuuntoActivityImporter;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Ein Training, das Suunto per Webhook gemeldet hat (`WORKOUT_CREATED`). */
class ImportSuuntoWorkoutJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public array $backoff = [60, 300];

    public function __construct(public int $userId, public array $workout, public ?string $device = null, public ?int $eventId = null) {}

    public function handle(SuuntoActivityImporter $importer): void
    {
        $user = User::find($this->userId);
        if (! $user) {
            return;
        }

        $outcome = $importer->importFromWebhook($user, $this->workout, $this->device);

        if ($this->eventId) {
            SuuntoWebhookEvent::whereKey($this->eventId)->update(['outcome' => $outcome]);
        }
    }
}
