<?php

use App\Models\User;
use App\Services\Coach\CoachMemory;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Jan hat seine aus dem alten Notizfeld übernommenen Gedächtnis-Einträge von
 * Hand durchgesehen (05.12.2026) und trägt die wenigen, die bleiben sollen,
 * selbst neu ein. Die übernommenen gehen — so, wie „Vergessen“ in der App
 * löscht: hart, samt der Zeile im alten Textfeld.
 *
 * Nur das eine Konto, nur Art „alt“, nur was seit der Übernahme niemand
 * angefasst hat. Kein Text steht hier im Code; welche Einträge es sind,
 * sagt allein die Datenbank.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('coach_memories')) {
            return;
        }

        $user = User::whereKey(1)->where('is_admin', true)->first();
        if (! $user) {
            return;
        }

        $ids = DB::table('coach_memories')
            ->where('user_id', $user->id)
            ->where('kind', 'alt')
            ->where('source', 'alt')
            ->whereNull('replaced_by')
            ->whereColumn('created_at', 'updated_at')
            ->pluck('id');

        foreach ($ids as $id) {
            CoachMemory::forget($user, (int) $id);
        }

        if ($ids->isNotEmpty()) {
            Log::info('Übernommene Gedächtnis-Einträge gelöscht', ['user_id' => $user->id, 'count' => $ids->count()]);
        }
    }

    public function down(): void
    {
        // Gelöscht ist gelöscht.
    }
};
