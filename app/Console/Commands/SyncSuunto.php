<?php

namespace App\Console\Commands;

use App\Models\SuuntoWebhookEvent;
use App\Models\User;
use App\Services\Suunto\SuuntoActivityImporter;
use App\Services\Suunto\SuuntoGuideSync;
use App\Services\Suunto\SuuntoHealthImporter;
use Illuminate\Console\Command;
use Throwable;

/**
 * Netz unter dem Suunto-Webhook: Trainings (Vorgabe), Schlaf und Ressourcen
 * (`--health`) oder die Guides der Woche (`--guides`). Hält nebenbei die
 * Tokens frisch.
 */
class SyncSuunto extends Command
{
    protected $signature = 'suunto:sync {--health : Schlaf und Ressourcen statt Trainings} {--guides : die Läufe der Woche als Guides auf die Uhr} {--user= : nur dieser Athlet}';

    protected $description = 'Holt Trainings bzw. Erholungswerte von Suunto oder gleicht die Guides ab';

    public function handle(SuuntoActivityImporter $activities, SuuntoHealthImporter $health, SuuntoGuideSync $guides): int
    {
        $users = User::whereHas('suuntoConnection', fn ($q) => $q->whereNotNull('ai_consent_at'))
            ->when($this->option('user'), fn ($q, $id) => $q->whereKey($id))
            ->get();

        foreach ($users as $user) {
            try {
                $result = match (true) {
                    (bool) $this->option('guides') => $guides->sync($user),
                    (bool) $this->option('health') => $health->sync($user),
                    default                        => $activities->sync($user),
                };
                $this->line("{$user->id}: " . json_encode($result));
            } catch (Throwable $e) {
                report($e);
                $this->warn("{$user->id}: {$e->getMessage()}");
            }
        }

        if ($this->option('health')) {
            SuuntoWebhookEvent::where('created_at', '<', now()->subDays(30))->delete();
        }

        return self::SUCCESS;
    }
}
