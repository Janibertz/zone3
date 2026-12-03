<?php

namespace App\Jobs;

use App\Models\SuuntoWebhookEvent;
use App\Models\User;
use App\Services\Suunto\SuuntoHealthImporter;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Schlaf oder Ressourcen aus einem Suunto-Webhook. Die Werte stehen im
 * Webhook selbst — kein Abruf bei Suunto, das schont die 200 Aufrufe pro
 * Woche der Developer API.
 */
class ImportSuuntoHealthJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 2;

    public function __construct(public int $userId, public string $type, public array $samples, public ?int $eventId = null) {}

    public function handle(SuuntoHealthImporter $health): void
    {
        $user = User::find($this->userId);
        if (! $user) {
            return;
        }

        $written = $health->fromWebhook($user, $this->type, $this->samples);

        if ($this->eventId) {
            SuuntoWebhookEvent::whereKey($this->eventId)->update(['outcome' => $written === null ? 'other_source' : 'stored']);
        }
    }
}
