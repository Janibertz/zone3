<?php

namespace App\Services;

use App\Models\Activity;
use App\Models\IgnoredActivity;
use App\Models\TrainingPlan;
use App\Models\TrainingSession;
use Illuminate\Support\Facades\DB;

/**
 * Eine Aktivität löschen — und alles zurückdrehen, was ihr Import angerichtet hat.
 *
 * Ein blosses `$activity->delete()` genügt nicht:
 *
 *   · `training_sessions.activity_id` ist `nullOnDelete`. Eine geplante
 *     Einheit, die dieser Import abgehakt hat, bliebe damit auf
 *     „abgeschlossen" stehen — mit den gelaufenen Werten, aber ohne die
 *     Aktivität, aus der sie stammen. Der Plan behauptete dann etwas, wofür
 *     es keinen Beleg mehr gibt.
 *
 *   · Der manuelle Strava-Abgleich legt sie beim nächsten Lauf wieder an.
 *
 * Was der Import angelegt hat, verschwindet mit ihm. Was er nur überschrieben
 * hat, wird aus dem Schnappschuss wiederhergestellt — genau dafür gibt es ihn.
 */
class ActivityDeletionService
{
    /**
     * @return array{sessions_deleted: int, sessions_restored: int}
     */
    public function delete(Activity $activity): array
    {
        $deleted  = 0;
        $restored = 0;

        DB::transaction(function () use ($activity, &$deleted, &$restored) {
            ['sessions_deleted' => $deleted, 'sessions_restored' => $restored] = $this->unlink($activity);

            // Die Renn-Analyse verweist auf die Aktivität; ohne sie ist der
            // Text nicht mehr belegt.
            TrainingPlan::where('race_analysis_activity_id', $activity->id)->update([
                'race_analysis_text'        => null,
                'race_analysis_activity_id' => null,
            ]);

            // Bestleistungen haengen per cascadeOnDelete an der Aktivitaet und
            // gehen mit ihr; der Grabstein muss sie ueberleben — je Quelle,
            // sonst holt die andere sie wieder herein.
            IgnoredActivity::bury($activity);

            $activity->delete();
        });

        return ['sessions_deleted' => $deleted, 'sessions_restored' => $restored];
    }


    /**
     * Die Einheiten von einer Aktivität lösen — ohne sie zu löschen.
     *
     * Dasselbe Zurückdrehen wie beim Löschen, nur ohne den letzten Schritt.
     * Gebraucht wird es, wenn eine Aktivität bei Strava ihre SPORTART
     * wechselt: dann stimmt die Zuordnung nicht mehr, und sie muss von vorn
     * gemacht werden. Ein Lauf, der sich als Radfahrt herausstellt, darf die
     * geplante Laufeinheit nicht länger als erledigt ausweisen.
     *
     * @return array{sessions_deleted: int, sessions_restored: int}
     */
    public function unlink(Activity $activity): array
    {
        $deleted  = 0;
        $restored = 0;

        foreach (TrainingSession::where('activity_id', $activity->id)->get() as $session) {
            // Die Einheit gab es nur, weil der Import sie angelegt hat.
            if ($session->was_unplanned) {
                $session->delete();
                $deleted++;
                continue;
            }

            $this->restore($session);
            $restored++;
        }

        return ['sessions_deleted' => $deleted, 'sessions_restored' => $restored];
    }

    /**
     * Eine geplante Einheit auf ihren Zustand vor dem Import zurücksetzen.
     *
     * Der Schnappschuss trägt, was der Coach vorgesehen hatte. Fehlt er —
     * bei Einheiten aus der Zeit vor seiner Einführung —, bleiben die
     * gelaufenen Zahlen stehen; sie zu erfinden wäre schlimmer als sie
     * ungenau zu lassen. Der Status geht in jedem Fall auf „geplant" — an
     * einem verstrichenen Tag auf „verpasst", denn gelaufen wurde sie nicht.
     */
    private function restore(TrainingSession $session): void
    {
        $snapshot = $session->planned_snapshot;

        $session->update([
            'status'           => TrainingSession::openStatusOn($session->planned_date, $snapshot['type'] ?? $session->type),
            'activity_id'      => null,
            // Ohne das Rad ist auch der angehängte Koppellauf nicht mehr Teil davon.
            'brick_run_activity_id' => null,
            'planned_snapshot' => null,
            'was_unplanned'    => false,

            'type'         => $snapshot['type']         ?? $session->type,
            // Der Import trägt die Sportart der Uhr ein (Ride statt VirtualRide);
            // Schnappschüsse von vor dem 31.12.2026 kennen das Feld nicht.
            'sport_type'   => array_key_exists('sport_type', $snapshot ?? []) ? $snapshot['sport_type'] : $session->sport_type,
            'title'        => $snapshot['title']        ?? $session->title,
            'distance_km'  => $snapshot['distance_km']  ?? $session->distance_km,
            'duration_min' => $snapshot['duration_min'] ?? $session->duration_min,
            'pace_target'  => $snapshot['pace_target']  ?? $session->pace_target,
            'zone'         => $snapshot['zone']         ?? $session->zone,
            'intensity'    => $snapshot['intensity']    ?? $session->intensity,

            // Das Review beschrieb einen Lauf, den es nicht mehr gibt.
            'coach_review'     => null,
            'review_question'  => null,
            'review_options'   => null,
            'review_feedback'  => null,
            'reviewed_at'      => null,
            'rating'           => null,
            'effort_perceived' => null,
            'feeling_notes'    => null,
        ]);
    }
}
