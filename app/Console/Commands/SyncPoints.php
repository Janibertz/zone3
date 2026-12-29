<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\Points\Points;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Gleicht das Punktebuch ab (Paket P1, nur Konten mit Vorschau). Stündlich als
 * Netz für alles, was ohne einen Besuch auf Heute passiert (Crew-Woche,
 * Wochenbonus, Lauf in der Nacht).
 */
class SyncPoints extends Command
{
    protected $signature = 'points:sync {--user= : nur dieses Konto} {--all : ab dem Starttag statt der letzten 14 Tage}';

    protected $description = 'Punktebuch für alle Konten mit Punkten abgleichen';

    public function handle(Points $points): int
    {
        // Wer Punkte bekommt, sagt nur `Points::enabledFor()`: wird die
        // Vorschau für alle freigeschaltet, zieht dieser Lauf von selbst mit.
        $users = User::query()
            ->where(fn ($q) => $q->whereNull('is_active')->orWhere('is_active', true))
            ->whereNull('waitlisted_at')
            ->when($this->option('user'), fn ($q, $id) => $q->whereKey($id))
            ->get()
            ->filter(fn (User $user) => $points->enabledFor($user));
        $from = $this->option('all') ? CarbonImmutable::parse(Points::START) : null;

        // Ein Konto, das scheitert, hält die anderen nicht auf; gescheiterte
        // stehen am Ende als Fehler im Log (Sofort-Push an die Admins).
        $failed = [];
        foreach ($users as $user) {
            if (! $points->sync($user, $from)) {
                $failed[] = $user->id;
            }
        }
        if ($failed) {
            Log::error('Punkte: Abgleich für Konten gescheitert', ['user_ids' => $failed]);
        }
        $this->info("Punkte abgeglichen: {$users->count()} Konten");

        return self::SUCCESS;
    }
}
