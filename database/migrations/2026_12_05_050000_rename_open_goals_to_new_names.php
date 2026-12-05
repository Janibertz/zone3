<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Ziele ohne Rennen heißen seit 05.12.2026 „Fit bleiben“ und „Wieder
 * anfangen“. Ein Ziel, das vorher angelegt wurde, trug weiter den alten
 * automatischen Namen („Form halten“, „Grundlage aufbauen“) — auf Heute, im
 * Plan-Tab und unter Rennen stand also ein Wort, das es sonst nirgends mehr
 * gibt (Jan, 05.12.2026).
 *
 * Umbenannt wird nur, was noch genau den automatischen Namen trägt. Wer sein
 * Ziel selbst benannt hat, behält den Namen.
 */
return new class extends Migration
{
    private const RENAMED = [
        'base'     => ['Grundlage aufbauen', 'Wieder anfangen'],
        'maintain' => ['Form halten', 'Fit bleiben'],
    ];

    public function up(): void
    {
        foreach (self::RENAMED as $focus => [$old, $new]) {
            DB::table('events')
                ->where('goal_type', 'open')
                ->where('open_focus', $focus)
                ->where('name', $old)
                ->update(['name' => $new]);
        }
    }

    public function down(): void
    {
        // Bewusst leer: nach der Umbenennung lässt sich ein altes Ziel nicht
        // mehr von einem neu angelegten unterscheiden.
    }
};
