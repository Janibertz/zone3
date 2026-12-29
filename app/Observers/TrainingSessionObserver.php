<?php

namespace App\Observers;

use App\Jobs\SyncCorosWorkoutsJob;
use App\Jobs\SyncGarminWorkoutsJob;
use App\Jobs\SyncIntervalsWorkoutsJob;
use App\Models\TrainingSession;

/**
 * Jede Aenderung an einer Einheit — Coach, Tagesform-Vorschlag, Tausch,
 * Neuberechnung — zieht den Garmin- und den COROS-Kalender nach. Ein Weg fuer alle
 * Ausloeser, statt an jeder Stelle daran zu denken.
 *
 * Massen-Updates und -Loeschungen (`->delete()` auf einer Abfrage) laufen an
 * Beobachtern vorbei. Die Plan-Jobs legen danach aber neue Einheiten an, und
 * das meldet sich; fuer den Rest gibt es den stuendlichen Lauf.
 */
class TrainingSessionObserver
{
    /** Stufe 4: jede Verschiebung aufzeichnen (Muster daraus erst später). */
    public function updated(TrainingSession $session): void
    {
        if ($session->wasChanged('planned_date')) {
            \App\Models\SessionMove::record($session);
        }

        // Crew-Chat: eine erledigte Planeinheit ist eine Zeile von Zone3, und
        // sie geht wieder, wenn die Einheit doch nicht erledigt ist.
        if (($session->wasChanged('status') || $session->wasRecentlyCreated)) {
            $chat = app(\App\Services\Friends\CrewChat::class);
            if ($session->status === 'completed') {
                $chat->sessionDone($session);
            } elseif ($session->getOriginal('status') === 'completed') {
                $chat->sessionUndone($session);
            }
        }
    }

    public function saved(TrainingSession $session): void
    {
        // Frisch erledigt: Heute gleicht die Punkte gleich ab, nicht erst
        // nach der 10-min-Drosselung (Karte „Punkte nach der Einheit“).
        if ($session->status === 'completed' && $session->wasChanged('status')) {
            \Illuminate\Support\Facades\Cache::forget("points-today:{$session->user_id}");
        }
        $this->queue($session);
    }

    public function deleted(TrainingSession $session): void
    {
        if ($session->status === 'completed') {
            app(\App\Services\Friends\CrewChat::class)->sessionUndone($session);
        }
        $this->queue($session);
    }

    private function queue(TrainingSession $session): void
    {
        $user = $session->user;

        if ($user?->sendsWorkoutsViaGarminApi()) {
            SyncGarminWorkoutsJob::dispatch($user->id)->delay(now()->addSeconds(SyncGarminWorkoutsJob::DELAY_SECONDS));
        }

        if ($user?->corosConnection) {
            SyncCorosWorkoutsJob::dispatch($user->id)->delay(now()->addSeconds(SyncCorosWorkoutsJob::DELAY_SECONDS));
        }

        // intervals.icu nur fuer Radeinheiten (Zwift); alles andere geht dort nicht hin.
        if ($user?->intervalsConnection && ($session->hasBikeSteps() || $session->wasChanged('steps') || ! $session->exists)) {
            SyncIntervalsWorkoutsJob::dispatch($user->id)->delay(now()->addSeconds(SyncIntervalsWorkoutsJob::DELAY_SECONDS));
        }

        // ROUVY ebenso nur fuer Radeinheiten.
        if ($user?->rouvyConnection && ($session->hasBikeSteps() || $session->wasChanged('steps') || ! $session->exists)) {
            \App\Jobs\SyncRouvyWorkoutsJob::dispatch($user->id)->delay(now()->addSeconds(\App\Jobs\SyncRouvyWorkoutsJob::DELAY_SECONDS));
        }

        // Suunto: Läufe der Woche als SuuntoPlus Guides.
        if ($user?->suuntoConnection) {
            \App\Jobs\SyncSuuntoGuidesJob::dispatch($user->id)->delay(now()->addSeconds(\App\Jobs\SyncSuuntoGuidesJob::DELAY_SECONDS));
        }
    }
}
