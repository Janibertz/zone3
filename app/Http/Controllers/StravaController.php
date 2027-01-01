<?php

namespace App\Http\Controllers;

use App\Jobs\GenerateSessionReviewJob;
use App\Models\TrainingSession;
use Illuminate\Support\Facades\Log;
use App\Models\Activity;
use App\Models\StravaAccount;
use App\Models\StravaWebhookEvent;
use App\Services\ActivityDeletionService;
use App\Services\ActivityImportService;
use App\Services\BestEffortService;
use App\Services\StravaImportService;
use App\Services\StravaService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

class StravaController extends Controller
{
    /** Cache-Schlüssel für den OAuth-`state` (siehe connect()). */
    private const STATE_KEY = 'strava-oauth-state';

    public function __construct(
        private readonly StravaImportService $importer,
        private readonly ActivityImportService $activities,
    ) {}

    public function connect(Request $request, StravaService $strava): RedirectResponse
    {
        // Strava nur nach Freischaltung (Jan, 03.11.2026) — der Knopf ist dann
        // gar nicht zu sehen; das hier fängt einen alten Link ab.
        if (! $request->user()->canUseStrava()) {
            return redirect()->route('profile.edit', ['section' => 'connections'])
                ->with('error', 'Strava ist für dein Konto nicht freigeschaltet. Verbinde deine Garmin-Uhr.');
        }

        OnboardingController::rememberConnectStep($request);

        // Der `state` bindet den Rückweg an den Athleten, der gestartet hat.
        // Ohne ihn konnte ein fremder Link mit einem fremden `code` ein
        // anderes Strava-Konto an den angemeldeten Athleten hängen. Im Cache
        // statt in der Sitzung: aus der Homescreen-App landet der Rückweg
        // manchmal in Safari, mit eigener Sitzung (wie bei Garmin).
        $state = Str::random(40);
        Cache::put(self::STATE_KEY . ':' . $state, $request->user()->id, now()->addMinutes(10));

        return redirect()->away($strava->getAuthorizationUrl($state));
    }

    public function callback(Request $request, StravaService $strava): RedirectResponse
    {
        $back = $request->user()->onboarding_completed_at
            ? $this->toSettings($request)
            : redirect()->route('onboarding');

        // Einmal benutzbar: der Eintrag ist nach dem ersten Rückweg weg.
        $state     = (string) $request->query('state', '');
        $startedBy = $state !== '' ? Cache::pull(self::STATE_KEY . ':' . $state) : null;

        // Bei Strava abgelehnt („Abbrechen"): kein Fehler, nur zurück.
        if ($request->filled('error')) {
            return $back->with('error', 'Strava wurde nicht verbunden.');
        }

        if ((int) $startedBy !== (int) $request->user()->id) {
            Log::warning('Strava-Rückweg ohne passenden state', ['user_id' => $request->user()->id]);

            return $back->with('error', 'Die Verbindung zu Strava ließ sich nicht zuordnen. Bitte starte sie noch einmal.');
        }

        $request->validate(['code' => 'required|string']);
        abort_unless($request->user()->canUseStrava(), 403);

        $tokenData = $strava->exchangeCodeForToken($request->code);
        $user = $request->user();

        $user->stravaAccount()->updateOrCreate(
            ['strava_id' => $tokenData['athlete']['id']],
            [
                'username'         => $tokenData['athlete']['username'] ?? null,
                'access_token'     => $tokenData['access_token'],
                'refresh_token'    => $tokenData['refresh_token'],
                'token_expires_at' => Carbon::createFromTimestamp($tokenData['expires_at']),
                'scope'            => isset($tokenData['scope']) ? explode(',', $tokenData['scope']) : null,
            ]
        );

        // Aus dem Onboarding zurueck in den Verbinden-Schritt — dort kann
        // noch Garmin dazukommen.
        if (! $user->onboarding_completed_at) {
            return redirect()->route('onboarding');
        }

        return redirect()->route('dashboard')->with('success', 'Strava erfolgreich verbunden.');
    }

    /**
     * Disconnect Strava — removes the account record and all imported activities.
     */
    public function disconnect(Request $request): RedirectResponse
    {
        $user = $request->user();

        // Die Aktivitäten bleiben als Trainingshistorie stehen (Entscheidung
        // vom 27.10.2026). Vorher verschwanden mit dem Trennen alle Läufe —
        // beim Wechsel zu Garmin auch die Wochen, aus denen Umfang,
        // Schwellenpace und Bestzeiten kommen.
        //
        // Vor dem Löschen bei Strava abmelden, solange der Token noch da ist
        // (seit 04.12.2026) — sonst bliebe Zone3 dort als verbundene App
        // stehen und der Athlet belegte weiter einen Platz.
        if ($account = $user->stravaAccount) {
            app(StravaService::class)->revoke($account);
            $account->delete();
        }

        return ($user->seesPreview() ? redirect()->route('more.device', 'strava') : redirect()->route('profile.edit'))
            ->with('status', 'strava-disconnected');
    }

    /**
     * Zurück nach dem Verbinden: mit Vorschau auf die Seite „Strava“ unter
     * Geräte & Apps (Navigation, Teil 2), sonst ins Profil wie bisher.
     */
    private function toSettings(Request $request): RedirectResponse
    {
        return $request->user()->seesPreview()
            ? redirect()->route('more.device', 'strava')
            : redirect()->route('profile.edit', ['section' => 'connections']);
    }

    /**
     * Manual sync: saves activities immediately, dispatches AI job if rate limit allows.
     */
    public function sync(Request $request, StravaService $strava, BestEffortService $bestEfforts): RedirectResponse
    {
        $user    = $request->user();
        $account = $user->stravaAccount;

        if (! $account) {
            return redirect()->route('dashboard')->with('error', 'Strava nicht verbunden.');
        }

        $activities = $strava->fetchRecentActivities($account);

        $newCount      = 0;
        $newRunCount   = 0;
        $lapBackfilled = 0;

        // Was der Athlet geloescht hat, bleibt geloescht. Ohne diese Sperre
        // legt der Abgleich es wieder an.
        $ignored = array_flip(\App\Models\IgnoredActivity::idsFor($user->id, Activity::SOURCE_STRAVA));

        foreach ($activities as $activityData) {
            if (isset($ignored[$activityData['id']])) {
                continue;
            }

            $activity = Activity::where('strava_id', $activityData['id'])
                ->where('user_id', $user->id)
                ->first();

            $isNew = false;

            if ($activity) {
                // Bekannt: nur auffrischen. Stammt die Zeile aus Garmin,
                // ergaenzt Strava nur leere Felder.
                $activity = $this->activities->store(
                    $user->id, Activity::SOURCE_STRAVA, (int) $activityData['id'],
                    $this->importer->attributes($activityData, detail: false),
                );
            } elseif ($user->activitySource() === Activity::SOURCE_STRAVA
                || ($user->activitySource() === Activity::SOURCE_GARMIN && $this->importer->mayBeZwiftUpload($activityData))) {
                // Neu: die Detailansicht traegt Runden, Bestzeiten und den
                // Verweis auf Garmin. Ist dieselbe Einheit schon aus Garmin
                // da, haengt der Import die Strava-ID nur an.
                $detail = $strava->fetchActivity($account, (int) $activityData['id']);

                // Garmin-Athlet: nur Zwift-Uploads, den Rest liefert Garmin.
                if (! $this->importer->accepts($user, $detail ?: $activityData)) {
                    continue;
                }

                $activity = $this->importer->importFromDetail($user->id, $detail ?: $activityData);

                if (! $activity) {
                    continue;
                }

                $isNew = $activity->wasRecentlyCreated;
            } else {
                // Aktivitaeten kommen von Garmin oder COROS; Strava legt
                // nichts an (ausser Zwift-Uploads, siehe oben).
                continue;
            }

            if ($isNew) {
                $newCount++;
                if ($detail) {
                    if (Activity::countsForPace($activity->type)) {
                        $newRunCount++;
                        $newRecords = $bestEfforts->syncFromActivityData($activity, $detail);
                        if (! empty($newRecords)) {
                            $this->activities->flagPendingPr($user->id, $activity->id);
                        }
                    } else {
                        // Mark non-runs as processed so the backfill skips them.
                        $activity->forceFill(['best_efforts_synced_at' => now()])->save();
                    }
                }
            } elseif ($activity->best_efforts_synced_at === null && $lapBackfilled < 10) {
                // Backfill laps + best efforts for activities imported before this feature.
                // No celebration for these historical runs.
                $detail = $strava->fetchActivity($account, (int) $activityData['id']);
                if ($detail) {
                    $this->importer->applyStartCoords($activity, $detail);
                    if ($activity->laps === null) {
                        $activity->laps = ! empty($detail['laps'])
                            ? $this->importer->normalizeLaps($detail['laps'])
                            : [];
                        $activity->save();
                    }
                    if (Activity::countsForPace($activity->type)) {
                        $bestEfforts->syncFromActivityData($activity, $detail);
                    } else {
                        $activity->forceFill(['best_efforts_synced_at' => now()])->save();
                    }
                }
                $lapBackfilled++;
            }

            // Match to plan sessions or create unplanned entry for all activity types
            $this->activities->matchActivityToSession($user->id, $activity);
        }

        $this->activities->dispatchCalculationIfDue($user->id, $newRunCount);
        $this->activities->dispatchPlanRegenerationIfNeeded($user->id);

        if ($newCount === 0) {
            $message = 'Keine neuen Aktivitäten gefunden.';
        } else {
            $message = "{$newCount} neue " . ($newCount === 1 ? 'Aktivität' : 'Aktivitäten') . " importiert.";
        }

        $profile = $user->fresh()->runnerProfile;
        if ($profile?->threshold_pace_calculating) {
            $message .= ' Schwellenpace wird im Hintergrund neu berechnet.';
        }

        return redirect()->route('dashboard')->with('sync_result', $message);
    }



    /**
     * Eine bei Strava geaenderte Aktivitaet hier nachziehen.
     *
     * Geholt wird die Aktivitaet frisch ueber die API, statt dem
     * `updates`-Objekt aus dem Rumpf zu vertrauen — das traegt nur, WAS sich
     * geaendert hat, und der Import kennt ohnehin nur den vollen Datensatz.
     *
     * Zwei Faelle, und der Unterschied ist wichtig:
     *
     *  · **Die Sportart hat sich geaendert.** Dann stimmt die Zuordnung nicht
     *    mehr: ein Lauf, der sich als Radfahrt herausstellt, darf die
     *    geplante Laufeinheit nicht laenger als erledigt ausweisen. Die
     *    Einheiten werden geloest und neu zugeordnet — derselbe Weg wie beim
     *    Loeschen, nur ohne die Aktivitaet zu entfernen.
     *
     *  · **Alles andere** — Titel, Beschreibung, korrigierte Distanz. Dann
     *    bleibt die Zuordnung, und nur die Zahlen wandern mit. Der Titel
     *    einer UNGEPLANTEN Einheit ist der Aktivitaetsname und folgt; der
     *    einer geplanten kommt aus dem Trainingsplan und bleibt stehen.
     *
     * Keine Push-Nachricht: der Athlet hat die Aenderung selbst gemacht und
     * muss darueber nicht benachrichtigt werden.
     */
    private function webhookUpdate(
        StravaWebhookEvent $event,
        ?StravaAccount $account,
        int $stravaId,
        StravaService $strava,
        BestEffortService $bestEfforts,
    ): Response {
        if (! $account || ! $stravaId) {
            $event->update(['outcome' => StravaWebhookEvent::OUTCOME_UNKNOWN_OWNER]);

            return response('OK');
        }

        $userId   = $account->user_id;
        $existing = Activity::where('user_id', $userId)->where('strava_id', $stravaId)->first();

        // Nie importiert — dann gibt es auch nichts nachzuziehen. Das
        // nachzuholen waere ein Import, und dafuer ist `create` zustaendig.
        if (! $existing) {
            $event->update([
                'user_id' => $userId,
                'outcome' => StravaWebhookEvent::OUTCOME_DELETE_UNKNOWN,
            ]);

            return response('OK');
        }

        $typeBefore = $existing->type;

        $detail = $strava->fetchActivity($account, $stravaId);

        if (! $detail) {
            $event->update([
                'user_id' => $userId,
                'outcome' => StravaWebhookEvent::OUTCOME_NOT_FETCHABLE,
            ]);

            return response('OK');
        }

        $activity = $this->importer->importFromDetail($userId, $detail);

        if (! $activity) {
            $event->update([
                'user_id' => $userId,
                'outcome' => StravaWebhookEvent::OUTCOME_TOMBSTONED,
            ]);

            return response('OK');
        }

        $reclassified = $activity->type !== $typeBefore;

        if ($reclassified) {
            app(ActivityDeletionService::class)->unlink($activity);
            $this->activities->matchActivityToSession($userId, $activity);

            // Die Zuordnung ist neu, also auch das Urteil darueber. Ein
            // Review, das einen Lauf beschrieb, wurde beim Loesen entfernt.
            TrainingSession::where('user_id', $userId)
                ->where('activity_id', $activity->id)
                ->where('status', 'completed')
                ->whereNull('reviewed_at')
                ->pluck('id')
                ->each(fn ($id) => GenerateSessionReviewJob::dispatch($id)->delay(now()->addSeconds(20)));
        } else {
            $this->activities->syncSessionsWithActivity($activity);
        }

        if (Activity::countsForPace($activity->type)) {
            // Ohne flagPendingPr: eine Korrektur ist kein Anlass zum Feiern.
            $bestEfforts->syncFromActivityData($activity, $detail);
        }

        Log::info('Strava-Aktivitaet aktualisiert', [
            'user_id'      => $userId,
            'strava_id'    => $stravaId,
            'name'         => $activity->name,
            'type_before'  => $typeBefore,
            'type_after'   => $activity->type,
            'reclassified' => $reclassified,
        ]);

        $event->update([
            'user_id' => $userId,
            'outcome' => $reclassified
                ? StravaWebhookEvent::OUTCOME_RECLASSIFIED
                : StravaWebhookEvent::OUTCOME_UPDATED,
            'note'    => $activity->name,
        ]);

        return response('OK');
    }

    /**
     * Eine bei Strava geloeschte Aktivitaet auch hier entfernen.
     *
     * Ueber `ActivityDeletionService`, nie mit einem blossen `delete()`:
     * eine abgehakte Einheit haengt daran und stuende sonst weiter auf
     * „abgeschlossen" — mit den gelaufenen Zahlen, aber ohne Beleg. Eine
     * geplante wird aus dem Schnappschuss wiederhergestellt, eine
     * ungeplante verschwindet mit.
     *
     * Der Grabstein ist hier streng genommen ueberfluessig — was bei Strava
     * geloescht ist, liefert auch der Abgleich nicht mehr. Er kostet nichts
     * und macht den Weg identisch zu dem, den der Athlet selbst ausloest.
     *
     * **Geloescht wird erst, wenn Strava es bestaetigt** (seit 04.12.2026).
     * Strava signiert seine Webhooks nicht: wer die Adresse und eine
     * Aktivitaets-ID kennt oder raet, konnte mit einem gefaelschten Aufruf
     * den Lauf eines Athleten loeschen. Jetzt fragt Zone3 nach — nur ein
     * 404 von Strava loescht. Ist Strava nicht erreichbar, bleibt der Lauf.
     */
    private function webhookDelete(
        StravaWebhookEvent $event,
        ?StravaAccount $account,
        int $stravaId,
        StravaService $strava,
    ): Response {
        if (! $account || ! $stravaId) {
            $event->update(['outcome' => StravaWebhookEvent::OUTCOME_UNKNOWN_OWNER]);

            return response('OK');
        }

        $activity = Activity::where('user_id', $account->user_id)
            ->where('strava_id', $stravaId)
            ->first();

        if (! $activity) {
            $event->update([
                'user_id' => $account->user_id,
                'outcome' => StravaWebhookEvent::OUTCOME_DELETE_UNKNOWN,
            ]);

            return response('OK');
        }

        if ($strava->activityIsGone($account, $stravaId) !== true) {
            Log::warning('Strava-Webhook: Loeschung nicht bestaetigt, Aktivitaet bleibt', [
                'user_id'   => $account->user_id,
                'strava_id' => $stravaId,
            ]);

            $event->update([
                'user_id' => $account->user_id,
                'outcome' => StravaWebhookEvent::OUTCOME_DELETE_UNCONFIRMED,
                'note'    => $activity->name,
            ]);

            return response('OK');
        }

        // Stammt die Zeile aus Garmin und Strava hatte nur seine ID
        // angehaengt, verschwindet bei Strava nur die Kopie. Der Lauf bleibt.
        if ($activity->source !== Activity::SOURCE_STRAVA) {
            $activity->update(['strava_id' => null]);

            $event->update([
                'user_id' => $account->user_id,
                'outcome' => StravaWebhookEvent::OUTCOME_DETACHED,
                'note'    => $activity->name,
            ]);

            return response('OK');
        }

        $name   = $activity->name;
        $result = app(ActivityDeletionService::class)->delete($activity);

        Log::info('Strava-Aktivitaet bei Strava geloescht, hier entfernt', [
            'user_id'   => $account->user_id,
            'strava_id' => $stravaId,
            'name'      => $name,
        ] + $result);

        $event->update([
            'user_id' => $account->user_id,
            'outcome' => StravaWebhookEvent::OUTCOME_DELETED,
            'note'    => $name,
        ]);

        return response('OK');
    }

    /**
     * Strava webhook verification (GET).
     */
    public function webhookVerify(Request $request): \Illuminate\Http\JsonResponse|Response
    {
        $verifyToken = config('services.strava.webhook_verify_token', 'zone3_webhook');

        if (
            $request->get('hub_mode') === 'subscribe' &&
            $request->get('hub_verify_token') === $verifyToken
        ) {
            return response()->json(['hub.challenge' => $request->get('hub_challenge')]);
        }

        return response('Unauthorized', 401);
    }

    /**
     * Strava-Webhook (POST) — ein neues Ereignis von Strava.
     *
     * Der Import laeuft wieder HIER, im Request, wie vor dem Umbau.
     *
     * Der Umbau in einen Job war technisch gut begruendet — der Webserver
     * ist einthreadig, und ein Import mit zwei HTTP-Aufrufen blockiert ihn.
     * Nur: danach kamen keine Aktivitaeten mehr an, und nach zwei Anlaeufen
     * (eigene Queue, eigener Worker) kamen sie immer noch nicht. Ein
     * Kernfeature, das nicht funktioniert, wiegt schwerer als ein Request,
     * der ein paar Sekunden dauert. Also zurueck auf den Stand, der lief.
     *
     * Was NICHT zurueckgebaut ist: die Import- und Zuordnungslogik liegt
     * weiterhin in `StravaImportService`. Sie ist dieselbe wie vorher, nur
     * an einer Stelle statt in zwei Kopien — daran lag nichts.
     *
     * Ebenfalls neu und bewusst geblieben: die Logzeile ganz oben. Sie ist
     * die einzige Moeglichkeit, die Frage "ruft Strava ueberhaupt an?" ohne
     * Raten zu beantworten. Genau die hat bei der Suche gefehlt.
     */
    public function webhook(
        Request $request,
        StravaService $strava,
        BestEffortService $bestEfforts,
    ): Response {
        $data = $request->all();

        // Vor jeder Filterung: dass ueberhaupt jemand angeklopft hat, ist
        // die erste Information, die man bei einer Stoerung braucht.
        // In die DATENBANK, nicht nur ins Log: Produktion schreibt in den
        // Container-Stream, nicht in eine Datei. Die Frage „ruft Strava
        // ueberhaupt an?" war deshalb tagelang nicht zu beantworten.
        $event = StravaWebhookEvent::create([
            'object_type' => $data['object_type'] ?? null,
            'aspect_type' => $data['aspect_type'] ?? null,
            'owner_id'    => $data['owner_id'] ?? null,
            'object_id'   => $data['object_id'] ?? null,
        ]);

        Log::info('Strava-Webhook empfangen', $event->only(
            'object_type', 'aspect_type', 'owner_id', 'object_id',
        ));

        if (($data['object_type'] ?? '') !== 'activity') {
            $event->update(['outcome' => StravaWebhookEvent::OUTCOME_WRONG_TYPE]);

            return response('OK');
        }

        $account = StravaAccount::where('strava_id', $data['owner_id'] ?? null)->first();

        // Was der Athlet bei Strava loescht, soll auch hier verschwinden.
        // Vorher blieb es stehen: der Handler kannte nur `create`, und die
        // Aktivitaet zaehlte weiter in Wochenumfang, Belastung und
        // Schwellenpace — fuer einen Lauf, den es nicht mehr gibt.
        if (($data['aspect_type'] ?? '') === 'delete') {
            return $this->webhookDelete($event, $account, (int) ($data['object_id'] ?? 0), $strava);
        }

        // Strava fuehrt. Wer dort den Titel korrigiert oder die Sportart
        // richtigstellt, tut das mit Absicht — und Zone3 hat zu folgen.
        if (($data['aspect_type'] ?? '') === 'update') {
            return $this->webhookUpdate($event, $account, (int) ($data['object_id'] ?? 0), $strava, $bestEfforts);
        }

        if (($data['aspect_type'] ?? '') !== 'create') {
            $event->update(['outcome' => StravaWebhookEvent::OUTCOME_WRONG_TYPE]);

            return response('OK');
        }

        if (! $account) {
            Log::warning('Strava-Webhook: kein Konto zu dieser owner_id', [
                'owner_id' => $data['owner_id'] ?? null,
            ]);

            $event->update(['outcome' => StravaWebhookEvent::OUTCOME_UNKNOWN_OWNER]);

            return response('OK');
        }

        // Eine Quelle pro Athlet: kommen die Aktivitaeten von Garmin oder
        // COROS, legt Strava nichts an — sonst stuende jeder Lauf zweimal im
        // Plan. Ausnahme: Zwift-Uploads bei Garmin-Athleten, die liefert
        // Garmin nicht (StravaImportService::accepts()). Ob es einer ist,
        // sagt erst die Detailantwort.
        $source = $account->user?->activitySource();

        if ($source !== Activity::SOURCE_STRAVA && $source !== Activity::SOURCE_GARMIN) {
            $event->update([
                'user_id' => $account->user_id,
                'outcome' => StravaWebhookEvent::OUTCOME_OTHER_SOURCE,
            ]);

            return response('OK');
        }

        $activityData = $strava->fetchActivity($account, (int) $data['object_id']);

        if ($activityData && ! $this->importer->accepts($account->user, $activityData)) {
            $event->update([
                'user_id' => $account->user_id,
                'outcome' => StravaWebhookEvent::OUTCOME_OTHER_SOURCE,
                'note'    => $activityData['name'] ?? null,
            ]);

            return response('OK');
        }

        if (! $activityData) {
            Log::warning('Strava-Webhook: Aktivitaet nicht abrufbar', [
                'user_id'   => $account->user_id,
                'object_id' => $data['object_id'] ?? null,
            ]);

            $event->update([
                'user_id' => $account->user_id,
                'outcome' => StravaWebhookEvent::OUTCOME_NOT_FETCHABLE,
            ]);

            return response('OK');
        }

        $userId   = $account->user_id;
        $activity = $this->importer->importFromDetail($userId, $activityData);

        // Der Athlet hat sie in Zone3 geloescht — der Grabstein haelt sie
        // draussen.
        if (! $activity) {
            $event->update([
                'user_id' => $userId,
                'outcome' => StravaWebhookEvent::OUTCOME_TOMBSTONED,
            ]);

            return response('OK');
        }

        // Schon da — ein zweites Zustellen desselben Ereignisses, oder
        // dieselbe Einheit kam schon aus Garmin. Dann kein zweites Review,
        // keine zweite Push.
        if (! $activity->wasRecentlyCreated) {
            $event->update([
                'user_id' => $userId,
                'outcome' => $activity->source === Activity::SOURCE_STRAVA
                    ? StravaWebhookEvent::OUTCOME_UPDATED
                    : StravaWebhookEvent::OUTCOME_ATTACHED,
                'note'    => $activity->name,
            ]);

            return response('OK');
        }

        // Die Detailantwort traegt `best_efforts` — die Aktivitaetsliste nicht.
        $this->activities->processNew(
            $activity,
            fn (Activity $a) => $bestEfforts->syncFromActivityData($a, $activityData),
        );
        $this->activities->dispatchPlanRegenerationIfNeeded($userId);

        Log::info('Strava-Aktivitaet importiert', [
            'user_id'   => $userId,
            'strava_id' => $activity->strava_id,
            'type'      => $activity->type,
            'name'      => $activity->name,
        ]);

        $event->update([
            'user_id' => $userId,
            'outcome' => StravaWebhookEvent::OUTCOME_IMPORTED,
            'note'    => $activity->name,
        ]);

        return response('OK');
    }

}
