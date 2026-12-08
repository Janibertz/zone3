<?php

use App\Models\Workout;
use App\Services\Vdot;
use App\Services\WorkoutPaceResolver;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Log;

/**
 * Der Builder hatte neben der Zone ein freies Feld „Pace-Ziel“, das nie
 * jemand las: auf Plan und Uhr kam immer das Tempo der Zone an. Seit dem
 * 08.12.2026 gibt es „Schwelle ±“ (Jan: eigene Pace soll der Schwelle
 * folgen). Ein eingetragenes Pace-Ziel wird zum Abstand zur heutigen
 * Schwelle des Erstellers; ohne Schwelle oder bei unlesbarem Text fällt
 * es weg, und die Zone gilt wie bisher.
 */
return new class extends Migration
{
    public function up(): void
    {
        Workout::query()->with('user.runnerProfile')->get()->each(function (Workout $w) {
            $blocks = $w->blocks ?? [];
            if (! is_array($blocks) || ! str_contains((string) json_encode($blocks), '"pace"')) {
                return;
            }

            $vdot      = $w->user?->runnerProfile?->vdot();
            $threshold = $vdot ? (int) round(Vdot::paceAt($vdot, Vdot::THRESHOLD)) : null;
            $converted = 0;

            $one = function (array $item) use ($threshold, &$converted): array {
                $pace = trim((string) ($item['pace'] ?? ''));
                unset($item['pace']);

                if ($threshold && preg_match('/^(\d{1,2}):([0-5]\d)$/', $pace, $m) && ($item['type'] ?? null) !== 'rest') {
                    $item['pace_mode']        = 'threshold';
                    $item['threshold_offset'] = WorkoutPaceResolver::offset(((int) $m[1] * 60 + (int) $m[2]) - $threshold);
                    $converted++;
                }

                return $item;
            };

            foreach ($blocks as $i => $block) {
                if (! is_array($block)) {
                    continue;
                }
                if (is_array($block['steps'] ?? null) && ($block['type'] ?? null) === 'repeat') {
                    $block['steps'] = array_map(fn ($st) => is_array($st) ? $one($st) : $st, $block['steps']);
                    unset($block['pace']);
                } elseif (! isset($block['steps'])) {
                    $block = $one($block);
                }
                $blocks[$i] = $block;
            }

            $w->forceFill(['blocks' => WorkoutPaceResolver::normalizeBlocks($blocks)])->saveQuietly();

            if ($converted > 0) {
                Log::info('Pace-Ziel im Workout als Abstand zur Schwelle übernommen', [
                    'workout_id' => $w->id,
                    'abschnitte' => $converted,
                ]);
            }
        });
    }

    public function down(): void {}
};
