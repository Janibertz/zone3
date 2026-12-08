<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/*
 * „Face Pull mit Band“ ist seit dem RepDB-Katalog (01.12.2026) ausgeschaltet
 * und hat kein Bild. Geplante Einheiten von vorher hatten sie noch (Jan,
 * 08.12.2026). Ab heute wird sie dort durch Band-Pull-Apart ersetzt: gleiches
 * Band, gleiche Muskeln, Einsteiger. Sätze, Wiederholungen, Last, Notiz und
 * Pause bleiben. Erledigte und vergangene Einheiten bleiben, wie sie waren.
 */
return new class extends Migration
{
    private const OLD = 'band_face_pull';

    private const NEW = 'band_pull_apart';

    public function up(): void
    {
        $new = DB::table('strength_exercises')->where('key', self::NEW)->where('active', true)->first();
        if (! $new) {
            return;
        }

        $changed = [];
        DB::table('training_sessions')
            ->where('status', 'planned')
            ->whereDate('planned_date', '>=', now()->toDateString())
            ->whereNotNull('exercises')
            ->where('exercises', 'like', '%'.self::OLD.'%')
            ->orderBy('id')
            ->each(function ($row) use ($new, &$changed) {
                $list = json_decode($row->exercises, true);
                if (! is_array($list)) {
                    return;
                }
                $keys = array_column($list, 'key');
                $hit = false;
                foreach ($list as $i => $ex) {
                    if (! is_array($ex) || ($ex['key'] ?? null) !== self::OLD) {
                        continue;
                    }
                    if (in_array(self::NEW, $keys, true)) {
                        unset($list[$i]); // stand schon in der Einheit

                        $hit = true;

                        continue;
                    }
                    $list[$i]['key'] = self::NEW;
                    $list[$i]['name'] = $new->name;
                    $hit = true;
                }
                if (! $hit) {
                    return;
                }
                DB::table('training_sessions')->where('id', $row->id)->update([
                    'exercises' => json_encode(array_values($list), JSON_UNESCAPED_UNICODE),
                    'updated_at' => now(),
                ]);
                $changed[] = $row->id;
            });

        Log::info('Face Pull mit Band in geplanten Einheiten ersetzt', ['sessions' => $changed]);
    }

    public function down(): void
    {
        // Nicht umkehrbar: welche Einheit vorher Face Pull hatte, steht nur im Log.
    }
};
