<?php

namespace App\Services\Suunto;

use App\Models\User;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Suunto trennen — ein Weg für Profil und Konto löschen.
 *
 * Bevorstehende Guides von der Uhr nehmen, bei Suunto abmelden
 * (`/oauth/deauthorize`), dann Zugang, alle Trainings und Erholungswerte
 * löschen, die von Suunto kamen (Jan, 02.12.2026: wie Polar und COROS).
 */
class SuuntoDisconnector
{
    public function __construct(
        private readonly SuuntoClient $client,
        private readonly SuuntoGuideSync $guides,
        private readonly SuuntoActivityImporter $activities,
        private readonly SuuntoHealthImporter $health,
    ) {}

    public function disconnect(User $user): void
    {
        $connection = $user->suuntoConnection;

        if ($connection) {
            $this->guides->removeAll($user);

            try {
                $this->client->deauthorize($connection);
            } catch (Throwable $e) {
                Log::warning('Suunto-Abmeldung fehlgeschlagen', ['user_id' => $user->id, 'error' => $e->getMessage()]);
            }
        }

        $this->activities->forget($user);
        $this->health->forget($user);
        $connection?->delete();
        $user->unsetRelation('suuntoConnection');
    }
}
