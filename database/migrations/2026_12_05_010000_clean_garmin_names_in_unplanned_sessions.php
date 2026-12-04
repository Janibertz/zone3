<?php

use App\Models\Activity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Eine ungeplante Einheit heißt wie ihre Aktivität. Garmin setzt den Ort
 * davor („Hannover Gehen“, „Hannover - Lockerer Erhaltungslauf“); seit dem
 * 04.12.2026 liest der Athlet den Namen ohne Ort
 * ({@see Activity::cleanName()}), und neue ungeplante Einheiten bekommen ihn
 * so. Hier zieht der Bestand nach — nur Einheiten, deren Titel genau der
 * Name der Garmin-Aktivität ist. Ohne Modell-Ereignisse: es sind erledigte
 * Einheiten, keine Uhr muss davon erfahren.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach ($this->rows() as $row) {
            $clean = Activity::cleanName($row->name, Activity::SOURCE_GARMIN);

            if ($clean !== '' && $clean !== $row->title) {
                DB::table('training_sessions')->where('id', $row->id)->update(['title' => $clean]);
            }
        }
    }

    public function down(): void
    {
        foreach ($this->rows(matchClean: true) as $row) {
            if ($row->title === Activity::cleanName($row->name, Activity::SOURCE_GARMIN) && $row->title !== $row->name) {
                DB::table('training_sessions')->where('id', $row->id)->update(['title' => $row->name]);
            }
        }
    }

    private function rows(bool $matchClean = false)
    {
        return DB::table('training_sessions')
            ->join('activities', 'activities.id', '=', 'training_sessions.activity_id')
            ->where('training_sessions.was_unplanned', true)
            ->where('activities.source', Activity::SOURCE_GARMIN)
            ->when(! $matchClean, fn ($q) => $q->whereColumn('training_sessions.title', 'activities.name'))
            ->orderBy('training_sessions.id')
            ->get(['training_sessions.id', 'training_sessions.title', 'activities.name']);
    }
};
