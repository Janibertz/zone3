<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Eine Fahrt aus Zone3 Ride, deren FIT-Datei ein zweites Mal in Garmin
 * Connect importiert wurde, stand bis 25.12.2026 doppelt da: die Fahrt trug
 * schon die Garmin-ID des ersten Imports, also galt die zweite als neu.
 *
 * Die Kopie von Garmin (gleicher Athlet, Start auf zwei Sekunden gleich,
 * dieselbe Sportart) geht mit ihrer ungeplanten Zusatzeinheit; ihre
 * Garmin-ID zieht an die Fahrt. Was an der Kopie hängt und keine
 * Zusatzeinheit ist, bleibt stehen und wird gemeldet.
 */
return new class extends Migration
{
    public function up(): void
    {
        $rides = DB::table('activities')->where('source', 'ride')->whereNotNull('ride_start')->get();

        foreach ($rides as $ride) {
            $copies = DB::table('activities')
                ->where('user_id', $ride->user_id)
                ->where('source', 'garmin')
                ->where('type', $ride->type)
                ->where('id', '!=', $ride->id)
                ->whereNotNull('garmin_activity_id')
                ->whereBetween('start_date', [
                    date('Y-m-d H:i:s', strtotime($ride->start_date) - 2),
                    date('Y-m-d H:i:s', strtotime($ride->start_date) + 2),
                ])
                ->get();

            foreach ($copies as $copy) {
                $planned = DB::table('training_sessions')
                    ->where('activity_id', $copy->id)->where('was_unplanned', false)->exists();

                if ($planned) {
                    Log::warning('Ride-Dublette nicht zusammengeführt: an der Kopie hängt eine Planeinheit', [
                        'ride' => $ride->id, 'copy' => $copy->id,
                    ]);

                    continue;
                }

                DB::transaction(function () use ($ride, $copy) {
                    DB::table('training_sessions')->where('activity_id', $copy->id)->where('was_unplanned', true)->delete();
                    DB::table('activities')->where('id', $copy->id)->delete();
                    DB::table('activities')->where('id', $ride->id)->update(['garmin_activity_id' => $copy->garmin_activity_id]);
                });

                Log::info('Ride-Dublette zusammengeführt', ['ride' => $ride->id, 'copy' => $copy->id]);
            }
        }
    }

    public function down(): void
    {
        // Die gelöschte Kopie kommt nicht zurück.
    }
};
