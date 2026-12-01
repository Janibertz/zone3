<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\Coach\SettingProposals;
use Illuminate\Console\Command;

/**
 * Stufe 4: Einstellungsvorschläge aus Mustern. `--apply` setzt angenommene
 * um (Sonntag vor `plan:write-week` und nachts), sonst wird je Athlet
 * höchstens ein neuer Vorschlag angelegt (montags).
 */
class CoachSettingProposals extends Command
{
    protected $signature   = 'coach:setting-proposals {--apply : Angenommene Vorschläge umsetzen} {--user=* : Nur diese Athleten}';
    protected $description = 'Legt Einstellungsvorschläge aus Mustern an oder setzt angenommene um.';

    public function handle(SettingProposals $proposals): int
    {
        if ($this->option('apply')) {
            $this->info($proposals->apply() . ' Vorschläge umgesetzt.');

            return self::SUCCESS;
        }

        $made = 0;
        User::query()
            ->whereNull('waitlisted_at')
            ->whereHas('runnerProfile')
            ->when($this->option('user'), fn ($q, $ids) => $q->whereIn('id', $ids))
            ->each(function (User $user) use ($proposals, &$made) {
                try {
                    if ($proposals->proposeFor($user)) {
                        $made++;
                    }
                } catch (\Throwable $e) {
                    report($e);
                }
            });

        $this->info("{$made} Vorschläge angelegt.");

        return self::SUCCESS;
    }
}
