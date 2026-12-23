<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\Points\Points;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * Gleicht das Punktebuch ab (Paket P1, nur Konten mit Vorschau). Stündlich als
 * Netz für alles, was ohne einen Besuch auf Heute passiert (Crew-Woche,
 * Wochenbonus, Lauf in der Nacht).
 */
class SyncPoints extends Command
{
    protected $signature = 'points:sync {--user= : nur dieses Konto} {--all : ab dem Starttag statt der letzten 14 Tage}';

    protected $description = 'Punktebuch für Konten mit Vorschau abgleichen';

    public function handle(Points $points): int
    {
        $users = User::where('preview_enabled', true)
            ->when($this->option('user'), fn ($q, $id) => $q->whereKey($id))
            ->get();
        $from = $this->option('all') ? CarbonImmutable::parse(Points::START) : null;

        foreach ($users as $user) {
            $points->sync($user, $from);
        }
        $this->info("Punkte abgeglichen: {$users->count()} Konten");

        return self::SUCCESS;
    }
}
