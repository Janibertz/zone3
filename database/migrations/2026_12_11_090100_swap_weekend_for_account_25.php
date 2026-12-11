<?php

use App\Models\TrainingSession;
use Illuminate\Database\Migrations\Migration;

/**
 * Einmalig für Konto 25 (Jan, 11.12.2026: „ja tausche für sie“). Die
 * Athletin hatte den Coach gebeten, am Samstag kurz und am Sonntag lang zu
 * laufen; der Coach änderte Einheiten eines abgeschalteten Plans, im Plan
 * blieb Samstag der lange Lauf (6184) und Sonntag der lockere (6185).
 *
 * Getauscht wird nur, wenn beide Einheiten noch genau so dastehen — hat sie
 * den Plan inzwischen neu berechnet oder selbst etwas geändert, passiert
 * nichts. Beide werden gepinnt, damit keine Neuberechnung sie zurücklegt.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (now()->toDateString() > '2026-12-12') {
            return;
        }

        $long = TrainingSession::find(6184);
        $easy = TrainingSession::find(6185);

        $ok = $long && $easy
            && (int) $long->user_id === 25 && (int) $easy->user_id === 25
            && $long->status === 'planned' && $easy->status === 'planned'
            && $long->type === 'long_run' && $easy->type === 'easy_run'
            && $long->planned_date->toDateString() === '2026-12-12'
            && $easy->planned_date->toDateString() === '2026-12-13'
            && (int) $long->training_plan_id === (int) $easy->training_plan_id
            && TrainingSession::currentFor(25)->whereKey([6184, 6185])->count() === 2;

        if (! $ok) {
            return;
        }

        $easy->forceFill(['planned_date' => '2026-12-12', 'pinned_at' => now()])->save();
        $long->forceFill(['planned_date' => '2026-12-13', 'pinned_at' => now()])->save();
    }

    public function down(): void {}
};
