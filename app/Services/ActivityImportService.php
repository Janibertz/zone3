<?php

namespace App\Services;

use App\Jobs\CalculateThresholdPaceJob;
use App\Jobs\GenerateSessionReviewJob;
use App\Jobs\RegeneratePlanJob;
use App\Models\Activity;
use App\Models\IgnoredActivity;
use App\Models\RunnerProfile;
use App\Models\TrainingPlan;
use App\Models\TrainingSession;
use App\Models\User;
use App\Services\Ride\RideTotals;
use App\Services\Run\ActivityStreamStore;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Was mit einer Aktivität geschieht, egal woher sie kommt.
 *
 * Bis zum 28.10.2026 stand das alles in `StravaImportService`. Mit Garmin
 * als zweiter Quelle wäre es sonst in einer zweiten Fassung entstanden —
 * und zwei Fassungen derselben Zuordnung laufen auseinander. Hier liegt,
 * was nicht nach Strava fragt: eine Zeile anlegen oder an eine bestehende
 * hängen, die Zuordnung zur geplanten Einheit, Review, Push, Schwellenpace.
 * `StravaImportService` übersetzt nur noch Stravas Antwort.
 *
 * Alles hier ist wiederholbar. Strava stellt einen Webhook mehrfach zu,
 * wenn die Antwort auf sich warten lässt, und ein Job wird nach einem
 * Fehlschlag erneut versucht. Die Suche über die ID der Quelle, die
 * Prüfung auf ein bereits verknüpftes `activity_id` und das
 * `reviewed_at`-Kriterium tragen das: der zweite Durchlauf schreibt
 * dieselben Werte und legt nichts doppelt an.
 */
class ActivityImportService
{
    public function __construct(
        private readonly ActivityMatcher $matcher,
        private readonly WebPushService $webPush,
    ) {}

    /**
     * Eine Aktivität aus einer Quelle anlegen, auffrischen oder anhängen.
     *
     * 1. Gibt es die ID dieser Quelle schon, wird die Zeile aufgefrischt.
     * 2. Gibt es dieselbe Einheit aus der anderen Quelle (`ActivityMatcher`),
     *    bekommt diese Zeile die zweite ID — keine neue Zeile.
     * 3. Sonst wird sie angelegt.
     *
     * Wessen Zahlen gelten, sagt `source` an der Zeile: die Quelle, die sie
     * angelegt hat. Eine zweite Quelle ergänzt nur leere Felder.
     *
     * `wasRecentlyCreated` an der Rückgabe sagt dem Aufrufer, ob die
     * Aktivität neu ist. Nur dann laufen Zuordnung, Review und Push —
     * sonst bekäme ein Athlet beim Quellenwechsel jeden Lauf zweimal
     * besprochen.
     */
    public function store(int $userId, string $source, int $externalId, array $attributes, ?int $otherId = null): Activity
    {
        $stream   = $attributes[ActivityStreamStore::KEY] ?? null;
        unset($attributes[ActivityStreamStore::KEY]);

        $activity = $this->locked($userId, fn () => $this->storeRow($userId, $source, $externalId, $attributes, $otherId));

        if ($stream) {
            ActivityStreamStore::keep($activity, $source, $stream);
        }

        return $activity;
    }

    /** So lange wartet ein Import auf einen anderen desselben Athleten. */
    private const LOCK_WAIT_SECONDS = 8;

    /**
     * Je Athlet nur ein Import zur selben Zeit (Befund B11 der Plattform-Analyse,
     * 04.12.2026). `storeRow()` sucht erst und legt dann an. Dazwischen konnte
     * ein zweiter Prozess dieselbe Suche machen: Webhook und `strava:sync`
     * gleichzeitig endeten in einer Ausnahme am Unique-Index, zwei Quellen
     * gleichzeitig (Zwift über Strava und ROUVY) in zwei Zeilen für eine
     * Fahrt — doppelte Kilometer, zwei Reviews. Mit der Sperre sieht der
     * zweite die Zeile des ersten und frischt auf bzw. hängt sich an.
     *
     * Bekommt ein Import die Sperre nicht, läuft er ohne sie weiter wie
     * vorher: ein Lauf, der nicht ankommt, wäre schlimmer als der seltene
     * Doppelte.
     */
    private function locked(int $userId, callable $work): Activity
    {
        $lock = Cache::lock("activity-import:{$userId}", 30);

        try {
            $lock->block(self::LOCK_WAIT_SECONDS);
        } catch (LockTimeoutException) {
            Log::warning('Import ohne Sperre: ein anderer Import desselben Athleten läuft noch', ['user_id' => $userId]);

            return $work();
        }

        try {
            return $work();
        } finally {
            $lock->release();
        }
    }

    private function storeRow(int $userId, string $source, int $externalId, array $attributes, ?int $otherId): Activity
    {
        $column = Activity::ID_COLUMNS[$source];

        $existing = Activity::where('user_id', $userId)->where($column, $externalId)->first();

        if ($existing) {
            // Von Hand korrigierte Kraftsätze überschreibt kein Import.
            if ($existing->strength_sets_edited_at) {
                unset($attributes['strength_sets']);
            }
            // Dieselbe Fahrt noch einmal geschickt: übernommene Summen bleiben.
            if ($source === Activity::SOURCE_RIDE && RideTotals::borrowed($existing)) {
                $attributes = array_diff_key($attributes, array_flip(RideTotals::FIELDS));
            }
            $existing->source === $source
                ? $existing->fill($attributes)
                : $this->fillEmpty($existing, $attributes);
            $existing->save();
            if ($existing->source === Activity::SOURCE_RIDE && $source !== Activity::SOURCE_RIDE) {
                $this->shareTotals($existing, $attributes, settle: true);
            }

            return $existing;
        }

        if ($source === Activity::SOURCE_RIDE) {
            $recordings = $this->matcher->findRecordingsOf($userId, $attributes);
            $this->returnBorrowedTotals($userId, $attributes);
            if ($recordings->isNotEmpty()) {
                return $this->becomeRide($recordings, $externalId, $attributes);
            }
        }

        $ride = $this->matcher->findOwnRide($userId, $source, $attributes);
        $twin = $ride ?? $this->matcher->findTwin($userId, $source, $attributes, $otherId);

        if ($twin) {
            // Eine zweite Datei derselben Fahrt: die erste Kennung kommt nicht wieder.
            if ($twin->{$column} && (int) $twin->{$column} !== $externalId) {
                IgnoredActivity::firstOrCreate(['user_id' => $userId, 'source' => $source, 'external_id' => $twin->{$column}]);
            }
            $twin->{$column} = $externalId;
            $this->fillEmpty($twin, $attributes);
            $twin->save();
            if ($ride) {
                $this->shareTotals($ride, $attributes);
            }

            Log::info('Aktivitaet aus zweiter Quelle angehaengt', [
                'user_id'     => $userId,
                'activity_id' => $twin->id,
                'source'      => $source,
                $column       => $externalId,
            ]);

            return $twin;
        }

        try {
            return Activity::create(['user_id' => $userId, $column => $externalId, 'source' => $source] + $attributes);
        } catch (UniqueConstraintViolationException $e) {
            // Ohne Sperre (Wartezeit abgelaufen) hat ein anderer Prozess die
            // Zeile zwischen Suche und Anlegen geschrieben. Sie ist da, also
            // ist das hier ein Auffrischen und kein neuer Lauf.
            $existing = Activity::where('user_id', $userId)->where($column, $externalId)->first();

            if (! $existing) {
                throw $e;
            }

            Log::info('Aktivität gleichzeitig angelegt, bestehende Zeile übernommen', [
                'user_id' => $userId, 'activity_id' => $existing->id, 'source' => $source,
            ]);

            return $existing;
        }
    }

    /**
     * Der Edge am Lenker war schneller als der Laptop: seine Zeile wird zur
     * Fahrt aus Zone3 Ride. Deren Zahlen gelten, weil nur sie die Abschnitte
     * mit ihrem Ziel in Watt tragen.
     *
     * Weitere Aufzeichnungen derselben Zeit (am Edge gestoppt und neu
     * gestartet) fallen weg, ihre Einheiten stehen wieder offen. Mit
     * Grabstein, damit keine zurückkommt, auch wenn die Fahrt gelöscht wird.
     *
     * @param  \Illuminate\Support\Collection<int, Activity>  $recordings  die längste zuerst
     */
    private function becomeRide(\Illuminate\Support\Collection $recordings, int $rideStart, array $attributes): Activity
    {
        return \Illuminate\Support\Facades\DB::transaction(function () use ($recordings, $rideStart, $attributes) {
            // Bleibt eine viel länger als die Fahrt, zählt ihre Dauer.
            $longest = $recordings->sortByDesc('moving_time')->first();
            $totals  = $this->matcher->secondsOutsideRides($longest->user_id, $longest, $attributes) > RideTotals::REST_SECONDS
                ? RideTotals::of($longest)
                : [];

            $ride = $recordings->shift();
            $ids  = [];

            foreach ($recordings as $other) {
                foreach (Activity::ID_COLUMNS as $from => $column) {
                    if ($other->{$column} && $ride->{$column} === null && ! isset($ids[$column])) {
                        $ids[$column] = $other->{$column};
                    } elseif ($other->{$column}) {
                        IgnoredActivity::firstOrCreate(['user_id' => $other->user_id, 'source' => $from, 'external_id' => $other->{$column}]);
                    }
                }
                app(ActivityDeletionService::class)->unlink($other);
                $other->delete();
            }

            Log::info('Aufzeichnung eines anderen Geräts wird zur Fahrt aus Zone3 Ride', [
                'user_id' => $ride->user_id, 'activity_id' => $ride->id, 'recorded_by' => $ride->source,
                'merged'  => $recordings->pluck('id')->all(),
            ]);

            $this->fillEmpty($ride, $ids);
            $ride->fill($totals + array_filter($attributes, fn ($value) => $value !== null));
            $ride->ride_start = $rideStart;
            $ride->source     = Activity::SOURCE_RIDE;
            $ride->save();

            return $ride;
        });
    }

    /**
     * Welche Summen gelten, wenn ein anderes Gerät mitschrieb: läuft es viel
     * länger weiter als alle Fahrten aus Zone3 Ride zusammen, seine — sonst
     * die der Fahrt. `$settle` nimmt Übernommenes auch wieder zurück (Garmins
     * Details nennen nach der Zusammenfassung die wirklich gefahrene Zeit).
     */
    private function shareTotals(Activity $ride, array $recording, bool $settle = false): void
    {
        if (empty($recording['start_date']) || empty($recording['moving_time'])) {
            return;
        }

        $rest = $this->matcher->secondsOutsideRides($ride->user_id, $recording);

        if ($rest > RideTotals::REST_SECONDS) {
            $ride->fill(RideTotals::of($recording));
        } elseif ($settle && RideTotals::borrowed($ride)) {
            $ride->fill(RideTotals::own($ride->laps));
        }

        if ($ride->isDirty(RideTotals::FIELDS)) {
            $ride->save();
            $this->alignRideSessions($ride);
        }
    }

    /**
     * Eine weitere Fahrt aus Zone3 Ride beginnt in der Zeit, die eine frühere
     * nur vom durchlaufenden Edge übernommen hatte: die frühere bekommt ihre
     * eigenen Summen zurück, sonst zählte die Zeit doppelt.
     */
    private function returnBorrowedTotals(int $userId, array $ride): void
    {
        $start = \Carbon\Carbon::parse($ride['start_date']);

        Activity::where('user_id', $userId)
            ->where('source', Activity::SOURCE_RIDE)
            ->whereBetween('start_date', [$start->copy()->subDay(), $start])
            ->get()
            ->filter(fn (Activity $a) => RideTotals::borrowed($a)
                && $a->start_date->copy()->addSeconds((int) $a->elapsed_time)->gt($start))
            ->each(function (Activity $a) {
                $a->fill(RideTotals::own($a->laps))->save();
                $this->alignRideSessions($a);
            });
    }

    /**
     * Die Einheiten einer Fahrt ihren Zahlen angleichen, nachdem Zone3 Ride
     * und ein anderes Gerät zusammengelegt wurden. Eine Koppel behält ihre Art.
     */
    public function alignRideSessions(Activity $activity): void
    {
        foreach (TrainingSession::where('activity_id', $activity->id)->get() as $session) {
            if (! in_array($session->sport_type, TrainingSession::BIKE_SPORTS, true)) {
                continue;
            }
            $session->update([
                'duration_min' => (int) round($activity->moving_time / 60),
                'sport_type'   => $activity->type,
            ] + ($session->was_unplanned ? ['title' => $activity->display_name] : []));
        }
    }

    /**
     * Was eine neue Aktivität auslöst: Schwellenpace, Zuordnung zur
     * geplanten Einheit, Review, Bestzeiten und die Push-Nachricht.
     *
     * Die Bestzeiten kommen von der Quelle (Strava liefert sie mit, Garmin
     * nicht), deshalb als Rückruf. Er gibt die neuen Rekorde zurück.
     *
     * Die Neuberechnung des Plans löst der Aufrufer aus, nach dem letzten
     * Import eines Durchgangs — sie soll alles Neue sehen.
     */
    public function processNew(Activity $activity, ?callable $syncBestEfforts = null, bool $notify = true): void
    {
        $userId = $activity->user_id;
        $isRun  = Activity::countsForPace($activity->type);

        $this->dispatchCalculationIfDue($userId, $isRun ? 1 : 0);
        $this->matchActivityToSession($userId, $activity);

        // Ein Review fuer jede Einheit, die diese Aktivitaet abgeschlossen hat.
        TrainingSession::where('user_id', $userId)
            ->where('activity_id', $activity->id)
            ->where('status', 'completed')
            ->whereNull('reviewed_at')
            ->pluck('id')
            ->each(fn ($id) => GenerateSessionReviewJob::dispatch($id)->delay(now()->addSeconds(20)));

        if ($isRun && $syncBestEfforts) {
            $newRecords = $syncBestEfforts($activity);
            if (! empty($newRecords)) {
                $this->flagPendingPr($userId, $activity->id);
            }
        }

        // Wer die Datei selbst hochlädt, braucht keine Push-Nachricht dazu.
        $user = $notify ? User::find($userId) : null;
        if ($user && $user->push_notifications_enabled) {
            $distKm = $activity->distance > 0 ? round($activity->distance / 1000, 1) . ' km' : '';
            $body   = trim($activity->display_name . ($distKm ? " · {$distKm}" : ''));

            $this->webPush->sendToUser($user, 'Neue Aktivität importiert 🏃', $body, '/activities');
        }
    }

    /**
     * Nur leere Felder ergänzen. Die Zahlen der Quelle, die die Zeile
     * angelegt hat, bleiben stehen — zwei Uhren messen nie genau gleich, und
     * ein Lauf soll nicht bei jedem Abgleich seine Distanz wechseln.
     */
    private function fillEmpty(Activity $activity, array $attributes): void
    {
        foreach ($attributes as $key => $value) {
            $current = $activity->{$key};

            if (($current === null || $current === '' || $current === []) && $value !== null) {
                $activity->{$key} = $value;
            }
        }
    }

    /**
     * Die verknuepften Einheiten den geaenderten Aktivitaetsdaten angleichen.
     *
     * Fuer den Fall, dass sich bei Strava etwas geaendert hat, ABER nicht die
     * Sportart: ein korrigierter Titel, eine nachgemessene Distanz. Dann
     * bleibt die Zuordnung richtig, und nur die Zahlen wandern mit.
     *
     * Der Titel folgt nur bei einer UNGEPLANTEN Einheit — dort ist er der
     * Aktivitaetsname. Bei einer geplanten steht dort, was der Coach
     * vorgesehen hat („Schwelle mit Kontrolle"); den durch „Morning Run" zu
     * ersetzen waere ein Verlust, kein Abgleich.
     *
     * Der Schnappschuss wird nicht angefasst: er beschreibt, was GEPLANT war,
     * und daran aendert eine Korrektur bei Strava nichts.
     */
    public function syncSessionsWithActivity(Activity $activity): int
    {
        $isRunLike = in_array($activity->type, TrainingSession::RUN_SPORTS, true);

        $distKm = $activity->distance > 0 ? round($activity->distance / 1000, 2) : null;
        $durMin = $activity->moving_time > 0 ? (int) round($activity->moving_time / 60) : null;
        $pace   = $this->paceFromSpeed($activity->average_speed);

        $touched = 0;

        foreach (TrainingSession::where('activity_id', $activity->id)->get() as $session) {
            $update = [
                // Nur Laufkilometer zaehlen in den Wochenumfang — dieselbe
                // Regel wie bei der Zuordnung.
                'distance_km'  => $isRunLike ? ($distKm ?? $session->distance_km) : null,
                'duration_min' => $durMin ?? $session->duration_min,
                // NULL heisst Laufen; alles andere traegt seine Sportart.
                'sport_type'   => $activity->type === 'Run' ? null : $activity->type,
            ];

            if ($isRunLike) {
                $update['pace_target'] = $pace ?? $session->pace_target;
            }

            if ($session->was_unplanned) {
                $update['title'] = $activity->display_name;
            }

            $session->update($update);
            $touched++;
        }

        return $touched;
    }

    /**
     * Die offenen Einheiten eines Tages, die eine Aktivität erfüllen darf.
     *
     * Bis 28.11.2026 zählten nur Einheiten des AKTIVEN Plans
     * (`whereHas('trainingPlan', is_active)`). Eine Einheit ohne Plan fiel
     * damit still heraus — und davon gibt es mehrere Sorten: der angenommene
     * Tagesvorschlag vor dem Planstart oder ganz ohne Plan
     * (`AIController::acceptRecommendation()`), eingeplante Builder-Workouts
     * (`WorkoutController::schedule()`), was der Coach vor dem Planstart
     * einträgt, und die laufende Woche nach einer Übergabe an ein Rennen.
     * Gemeldet von Jan: „Lockerer Formhaltelauf" 5,5 km geplant, 5,5 km
     * gelaufen — die Einheit blieb offen, daneben stand der Lauf als
     * ungeplante Zusatzeinheit.
     *
     * Was an einem ALTEN, abgeschalteten Plan hängt, bleibt draußen: das sind
     * Überbleibsel, keine Verabredung.
     */
    public function openSessionsOn(int $userId, string $date): \Illuminate\Support\Collection
    {
        return TrainingSession::currentFor($userId)
            ->whereDate('planned_date', $date)
            // Auch „verpasst“: die Uhr synchronisiert oft erst am nächsten Morgen.
            ->whereIn('status', TrainingSession::OPEN)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();
    }

    /**
     * Welche offene Einheit des Tages diese Aktivität erfüllt, oder null.
     *
     * Ein Lauf erfüllt einen geplanten Lauf — eine Laufeinheit geht vor einem
     * Ruhetag (sonst löschte ein Ruhetag aus dem Plan neben einem
     * eingeplanten Lauf ohne Plan genau den Lauf weg). Kraft erfüllt Kraft,
     * Rumpf, Mobilität; Rad die Radeinheit, Schwimmen die Schwimmeinheit.
     */
    public function sessionFor(Activity $activity): ?TrainingSession
    {
        $open = $this->openSessionsOn($activity->user_id, $activity->start_date->toDateString());

        // Ein Triathlon-Rennen ist keine Laufeinheit; es nimmt die erste
        // Aktivität des Renntags aus Schwimmen, Rad oder Laufen.
        $race = $open->first(fn ($s) => $s->sport_type === TrainingSession::SPORT_TRIATHLON);
        $open = $open->reject(fn ($s) => $s->sport_type === TrainingSession::SPORT_TRIATHLON)->values();

        if (in_array($activity->type, TrainingSession::RUN_SPORTS, true)) {
            return $open->first(fn ($s) => ! in_array($s->type, ['rest', 'strength', 'core', 'mobility', 'cross_training'], true))
                ?? $race
                ?? $open->first(fn ($s) => $s->type === 'rest');
        }

        if (in_array($activity->type, ['WeightTraining', 'Workout'], true)) {
            return $open->first(fn ($s) => in_array($s->type, ['strength', 'core', 'mobility'], true))
                ?? $this->guidedStrengthOn($activity->user_id, $activity->start_date->toDateString());
        }

        $family = match (true) {
            in_array($activity->type, TrainingSession::BIKE_SPORTS, true) => TrainingSession::BIKE_SPORTS,
            in_array($activity->type, TrainingSession::SWIM_SPORTS, true) => TrainingSession::SWIM_SPORTS,
            default => null,
        };

        if (! $family) {
            return null;
        }

        return $open->first(fn ($s) => $s->type === 'cross_training' && in_array($s->sport_type, $family, true))
            // Das Rad einer Koppel erfüllt die Koppel; der Lauf danach hängt sich an.
            ?? ($family === TrainingSession::BIKE_SPORTS
                ? $open->first(fn ($s) => $s->sport_type === TrainingSession::SPORT_BRICK)
                : null)
            ?? $race;
    }

    /**
     * Kam der Lauf der Koppel vor dem Rad an, steht er als ungeplante
     * Einheit da: er wandert in die Koppel, die Zusatzeinheit fällt weg.
     */
    private function attachBrickRun(TrainingSession $brick): void
    {
        if ($brick->brick_run_activity_id) {
            return;
        }

        $runs = Activity::where('user_id', $brick->user_id)
            ->whereIn('type', TrainingSession::RUN_SPORTS)
            ->whereDate('start_date', $brick->planned_date->toDateString())
            ->orderBy('start_date')
            ->get();

        foreach ($runs as $run) {
            if ($this->brickFor($run)?->id !== $brick->id) {
                continue;
            }
            $holder = TrainingSession::where('user_id', $brick->user_id)->where('activity_id', $run->id)->first();
            if ($holder && ! $holder->was_unplanned) {
                continue; // erfüllt eine geplante Einheit, die bleibt
            }
            $holder?->delete();
            $brick->update(['brick_run_activity_id' => $run->id]);

            return;
        }
    }

    /**
     * Die Koppel, zu der dieser Lauf gehört: am selben Tag mit dem Rad
     * erledigt, und der Lauf beginnt höchstens 15 min nach dessen Ende
     * (dieselbe Grenze wie {@see \App\Services\Multisport\MultisportGroups}).
     */
    public function brickFor(Activity $activity): ?TrainingSession
    {
        if (! in_array($activity->type, TrainingSession::RUN_SPORTS, true)) {
            return null;
        }

        $brick = TrainingSession::where('user_id', $activity->user_id)
            ->whereDate('planned_date', $activity->start_date->toDateString())
            ->where('sport_type', TrainingSession::SPORT_BRICK)
            ->where('status', 'completed')
            ->whereNotNull('activity_id')
            ->whereNull('brick_run_activity_id')
            ->with('activity')
            ->first();

        $ride = $brick?->activity;
        if (! $ride || ! $ride->start_date) {
            return null;
        }

        $end = $ride->start_date->copy()->addSeconds((int) ($ride->elapsed_time ?: $ride->moving_time));
        $gap = $end->diffInSeconds($activity->start_date, false);

        return $gap >= -60 && $gap <= \App\Services\Multisport\MultisportGroups::MAX_GAP_SECONDS ? $brick : null;
    }

    /**
     * Eine Krafteinheit, die heute schon im geführten Training erledigt wurde
     * und noch keine Aktivität hat (Jan, 01.12.2026: „Erledigt, Uhr hängt sich
     * an"). Die Aufzeichnung der Uhr bringt Puls und Dauer dazu, das
     * Protokoll der Sätze bleibt.
     */
    private function guidedStrengthOn(int $userId, string $date): ?TrainingSession
    {
        return TrainingSession::where('user_id', $userId)
            ->whereDate('planned_date', $date)
            ->where('status', 'completed')
            ->whereNull('activity_id')
            ->whereNotNull('strength_log')
            ->whereIn('type', ['strength', 'core', 'mobility'])
            ->orderBy('sort_order')
            ->orderBy('id')
            ->first();
    }

    /**
     * Eine geplante Einheit mit dieser Aktivität als erledigt markieren.
     *
     * Der Plan wird von den echten Werten überschrieben; vorher hält der
     * Schnappschuss fest, was geplant war — sonst lässt sich hinterher nicht
     * mehr sagen, ob die Einheit so gelaufen wurde wie vorgesehen.
     * Dieselbe Stelle für den Import und das Verbinden von Hand.
     */
    public function completeSession(TrainingSession $session, Activity $activity): void
    {
        $isRunLike = in_array($activity->type, TrainingSession::RUN_SPORTS, true);
        $distKm    = $activity->distance > 0 ? round($activity->distance / 1000, 2) : null;
        $durMin    = $activity->moving_time > 0 ? (int) round($activity->moving_time / 60) : null;

        $update = [
            'planned_snapshot' => $session->planned_snapshot ?? [
                'type'         => $session->type,
                'sport_type'   => $session->sport_type,
                'title'        => $session->title,
                'distance_km'  => $session->distance_km,
                'duration_min' => $session->duration_min,
                'pace_target'  => $session->pace_target,
                'zone'         => $session->zone,
                'intensity'    => $session->intensity,
            ],
            'status'       => 'completed',
            'activity_id'  => $activity->id,
            'duration_min' => $durMin ?? $session->duration_min,
        ];

        if ($isRunLike && in_array($session->type, \App\Services\TrainingPlanValidator::RUN_TYPES, true)) {
            $update['distance_km'] = $distKm ?? $session->distance_km;
            $update['pace_target'] = $this->paceFromSpeed($activity->average_speed) ?? $session->pace_target;
            // NULL heißt Laufen; ein Trail- oder Laufbandlauf trägt seine Art.
            $update['sport_type']  = $activity->type === 'Run' ? null : $activity->type;
        } else {
            // Koppel und Triathlon-Rennen bleiben, was sie sind: das Rad bzw.
            // die erste Disziplin erfüllt sie nur.
            $keeps = in_array($session->sport_type, [TrainingSession::SPORT_BRICK, TrainingSession::SPORT_TRIATHLON], true);
            $update['sport_type']  = $keeps ? $session->sport_type : $activity->type;
            // Nur Laufkilometer zählen in den Wochenumfang.
            $update['distance_km'] = $isRunLike && ! $keeps ? ($distKm ?? $session->distance_km) : null;
        }

        $session->update($update);

        if ($session->sport_type === TrainingSession::SPORT_BRICK) {
            $this->attachBrickRun($session->fresh());
        }

        // Testlauf erledigt: Schwelle sofort neu rechnen, ohne Wartezeit.
        if ($session->type === 'test_run') {
            $this->dispatchCalculationForTestRun($session->user_id);
        }
    }

    /**
     * Eine Aktivität von Hand mit einer geplanten Einheit verbinden
     * (Jan, 28.11.2026) — der Rückfall, falls der Import danebenliegt.
     *
     * Eine bestehende Zuordnung wird zuerst gelöst (eine vom Import angelegte
     * Zusatzeinheit verschwindet, eine andere geplante steht wieder offen).
     * Bewertung und Coach-Review ziehen mit um: sie beschreiben den Lauf,
     * nicht den Eintrag. Lag die Einheit auf einem anderen Tag, rückt sie auf
     * den Tag der Aktivität; der leere Plantag bekommt einen Ruhetag.
     */
    public function linkToSession(Activity $activity, TrainingSession $session): void
    {
        if ($session->activity_id === $activity->id) {
            return;
        }

        $this->reassign($activity, $session);

        Log::info('Aktivität von Hand mit Einheit verbunden', [
            'user_id' => $activity->user_id, 'activity_id' => $activity->id, 'session_id' => $session->id,
        ]);
    }

    /**
     * Eine Aktivität an eine andere Einheit hängen: alte Zuordnung lösen,
     * Bewertung und Review mitnehmen, die Einheit mit Schnappschuss erledigen.
     * Der gemeinsame Kern für das Verbinden von Hand und den Abgleich nach
     * einem Planbau ({@see matchWindow()}).
     */
    private function reassign(Activity $activity, TrainingSession $session): void
    {
        \Illuminate\Support\Facades\DB::transaction(function () use ($activity, $session) {
            $carry = [];
            $old   = TrainingSession::where('activity_id', $activity->id)->get();
            foreach (['coach_review', 'review_question', 'review_options', 'review_feedback', 'reviewed_at',
                      'rating', 'effort_perceived', 'feeling_notes'] as $field) {
                $value = $old->first(fn ($s) => $s->{$field} !== null)?->{$field};
                if ($value !== null && $session->{$field} === null) {
                    $carry[$field] = $value;
                }
            }

            app(ActivityDeletionService::class)->unlink($activity);

            $session->refresh();
            $from = $session->planned_date->toDateString();
            $to   = $activity->start_date->toDateString();

            $this->completeSession($session, $activity);

            $session->update(array_merge($carry, $from !== $to ? ['planned_date' => $to] : []));

            if ($from !== $to) {
                app(SessionScheduleService::class)->sealVacatedDay($session->user, $from, 'an einem anderen Tag gelaufen');
            }
        });
    }

    /**
     * Nach einem Planbau: die Aktivitäten im Planfenster mit den Einheiten
     * abgleichen — nach derselben Regel wie beim Import.
     *
     * Bis 04.12.2026 hatten beide Plan-Jobs dafür je einen eigenen Block
     * („Retroactive run matching"), der an drei Stellen von der Regel des
     * Imports abwich:
     *
     *   · er schrieb KEINEN Schnappschuss — eine so erledigte Einheit ließ
     *     sich nicht mehr auf „geplant" zurückdrehen (Aktivität gelöscht,
     *     Sportart geändert) und hatte kein Soll für die Woche;
     *   · er LÖSCHTE jede andere Einheit, an der die Aktivität hing — auch
     *     ein eingeplantes Builder-Workout oder einen angenommenen
     *     Tagesvorschlag samt Bewertung und Coach-Nachricht;
     *   · an einem Ruhetag legte er eine zweite Einheit für denselben Lauf
     *     an, wenn der Import schon eine angelegt hatte.
     *
     * Jetzt gilt für jede Aktivität im Fenster:
     *
     *   1. Hängt sie an keiner Einheit, läuft der normale Abgleich
     *      ({@see matchActivityToSession()}), als wäre sie eben importiert.
     *   2. Hängt sie an einer GEPLANTEN Einheit, bleibt das so. Eine Einheit
     *      eines früheren Plans zieht in den neuen Plan um, eine Einheit ohne
     *      Plan bleibt ohne Plan.
     *   3. Hängt sie nur an einer Zusatzeinheit des Imports und steht im
     *      neuen Plan jetzt eine passende offene Einheit, erfüllt sie diese —
     *      mit Schnappschuss; Bewertung und Review ziehen mit um.
     *
     * Gelöscht wird nur, was der Import selbst angelegt hat, und ein offener
     * Ruhetag, an dem tatsächlich gelaufen wurde.
     */
    public function matchWindow(User $user, TrainingPlan $plan, string $from, string $to): void
    {
        $activities = Activity::where('user_id', $user->id)
            ->whereDate('start_date', '>=', $from)
            ->whereDate('start_date', '<=', $to)
            ->orderBy('start_date')
            ->orderBy('id')
            ->get(Activity::SUMMARY_COLUMNS);

        foreach ($activities as $activity) {
            $own = TrainingSession::where('user_id', $user->id)->where('activity_id', $activity->id)->get();

            if ($own->isEmpty()) {
                $this->matchActivityToSession($user->id, $activity, flagPlan: false);

                continue;
            }

            if ($own->every(fn ($s) => (bool) $s->was_unplanned)) {
                $target = $this->sessionFor($activity);

                if ($target && $target->isOpen() && $target->type !== 'rest') {
                    $this->reassign($activity, $target);

                    continue;
                }

                // Gelaufen an einem Tag, den der neue Plan als Ruhetag führt.
                if ($target && $target->type === 'rest') {
                    $target->delete();
                }
            }

            foreach ($own as $session) {
                if ($session->training_plan_id !== null && $session->training_plan_id !== $plan->id) {
                    $session->update(['training_plan_id' => $plan->id, 'event_id' => $plan->event_id]);
                }
            }
        }
    }

    /**
     * Match an activity to a planned training session,
     * or create an unplanned completed entry for any activity type.
     */
    public function matchActivityToSession(int $userId, Activity $activity, bool $flagPlan = true): void
    {
        // Schon zugeordnet (Import läuft doppelt, Strava und Garmin): nichts tun.
        if (TrainingSession::where('user_id', $userId)
            ->where(fn ($q) => $q->where('activity_id', $activity->id)->orWhere('brick_run_activity_id', $activity->id))
            ->exists()) {
            return;
        }

        // Der Lauf direkt nach dem Rad einer Koppel gehört zur Koppel, nicht
        // als eigene Einheit daneben.
        if ($brick = $this->brickFor($activity)) {
            $brick->update(['brick_run_activity_id' => $activity->id]);

            return;
        }

        $date      = $activity->start_date->toDateString();
        $isRunLike = in_array($activity->type, TrainingSession::RUN_SPORTS, true);
        $session   = $this->sessionFor($activity);

        $distKm = $activity->distance > 0 ? round($activity->distance / 1000, 2) : null;
        $durMin = $activity->moving_time > 0 ? (int) round($activity->moving_time / 60) : null;
        $pace   = $this->paceFromSpeed($activity->average_speed);

        if ($session && $session->type === 'rest') {
            // Gelaufen an einem Ruhetag — der Ruhetag weicht dem echten Lauf.
            $plan = $session->trainingPlan
                ?? TrainingPlan::where('user_id', $userId)->where('is_active', true)->latest()->first();
            $session->delete();
            TrainingSession::create([
                'user_id'          => $userId,
                'training_plan_id' => $plan?->id,
                'event_id'         => $plan?->event_id,
                'activity_id'      => $activity->id,
                'planned_date'     => $date,
                // Geplant war Ruhe — das ist keine erfuellte Einheit.
                'was_unplanned'    => true,
                'planned_snapshot' => ['type' => 'rest', 'title' => $session->title],
                'type'             => 'easy_run',
                'sport_type'       => $activity->type === 'Run' ? null : $activity->type,
                'title'            => $activity->display_name,
                'distance_km'      => $distKm,
                'duration_min'     => $durMin,
                'pace_target'      => $pace,
                'zone'             => null,
                'intensity'        => 'medium',
                'status'           => 'completed',
                'sort_order'       => 0,
            ]);

            return;
        }

        if ($session) {
            // BEWUSST KEINE Neuberechnung: der Athlet ist gelaufen, was im
            // Plan stand. Die Einheit fliesst ueber den Kontext in die
            // naechste planmaessige Berechnung ein.
            $this->completeSession($session, $activity);

            return;
        }

        // Keine passende Einheit → ein ungeplanter Eintrag im aktiven Plan.
        $activePlan = TrainingPlan::where('user_id', $userId)->where('is_active', true)->latest()->first();
        if (! $activePlan) {
            return;
        }

        if (! $isRunLike) {
            // Die Sportart wird mitgefuehrt; `cross_training` faellt aus jeder
            // Laufauswertung schon am Typ heraus.
            $isStrength = in_array($activity->type, ['WeightTraining', 'Workout'], true);

            TrainingSession::create([
                'user_id'          => $userId,
                'training_plan_id' => $activePlan->id,
                'event_id'         => $activePlan->event_id,
                'activity_id'      => $activity->id,
                'planned_date'     => $date,
                'type'             => $isStrength ? 'strength' : 'cross_training',
                'sport_type'       => $activity->type,
                'title'            => $activity->display_name,
                // Nur Laufkilometer zaehlen in den Wochenumfang.
                'distance_km'      => null,
                'duration_min'     => $durMin,
                'pace_target'      => null,
                'zone'             => null,
                'intensity'        => 'medium',
                'was_unplanned'    => true,
                'status'           => 'completed',
                'sort_order'       => 999,
            ]);

            return;
        }

        TrainingSession::create([
            'user_id'          => $userId,
            'training_plan_id' => $activePlan->id,
            'event_id'         => $activePlan->event_id,
            'activity_id'      => $activity->id,
            'planned_date'     => $date,
            'type'             => 'easy_run',
            'sport_type'       => $activity->type === 'Run' ? null : $activity->type,
            'title'            => $activity->display_name,
            'distance_km'      => $distKm,
            'duration_min'     => $durMin,
            'pace_target'      => $pace,
            'zone'             => null,
            'intensity'        => 'medium',
            // Es gab an dem Tag keine geplante Einheit — dieser Lauf kam dazu.
            'was_unplanned'    => true,
            'status'           => 'completed',
            'sort_order'       => 999,
        ]);

        // Ein ungeplanter Lauf ist echte Zusatzbelastung und bleibt damit ein
        // Anlass (siehe RegeneratePlanJob::FREEZE_DAYS) — außer der Plan ist
        // gerade eben mit diesem Lauf im Kontext geschrieben worden
        // ({@see matchWindow()}).
        if ($flagPlan) {
            $activePlan->needs_plan_update = true;
            $activePlan->save();
        }
    }

    /** Convert Strava average_speed (m/s) to "M:SS" pace string, or null. */
    public function paceFromSpeed(float $mps): ?string
    {
        $pace = PaceFormat::fromSpeed($mps);

        return $pace === PaceFormat::NONE ? null : $pace;
    }

    /**
     * Wie lange eine berechnete Schwellenpace gilt, bevor ein neuer Lauf sie
     * neu berechnen laesst.
     *
     * Bis 28.10.2026 waren es 24 Stunden — bei jedem, der fast taeglich
     * laeuft, also ein bezahlter Aufruf pro Tag fuer eine Zahl, die sich
     * ueber Wochen bewegt und seit dem VDOT-Umbau nur eine von drei Quellen
     * ist. Ein Testlauf ({@see dispatchCalculationForTestRun()}) rechnet
     * weiterhin sofort.
     */
    public const THRESHOLD_RECALC_DAYS = 7;

    /**
     * Dispatch AI calculation job if:
     *  - At least one new Run was added
     *  - Last calculation was more than THRESHOLD_RECALC_DAYS ago (or never)
     *  - No calculation is already running
     */
    public function dispatchCalculationIfDue(int $userId, int $newRunCount): void
    {
        if ($newRunCount === 0) return;

        $profile = RunnerProfile::firstOrCreate(
            ['user_id' => $userId],
            ['has_completed_setup' => false]
        );

        $lastCalc = $profile->threshold_pace_calculated_at;
        $isDue    = $lastCalc === null || $lastCalc->lt(now()->subDays(self::THRESHOLD_RECALC_DAYS));

        if ($isDue && ! $profile->threshold_pace_calculating) {
            $profile->threshold_pace_calculating = true;
            $profile->save();
            CalculateThresholdPaceJob::dispatch($userId);
        }
    }

    /**
     * Dispatch plan regeneration job if the active plan has needs_plan_update = true.
     * Uses a 5-minute delay to batch multiple activity imports.
     */
    public function dispatchPlanRegenerationIfNeeded(int $userId): void
    {
        $needs = TrainingPlan::where('user_id', $userId)
            ->where('is_active', true)
            ->where('needs_plan_update', true)
            ->exists();

        if ($needs) {
            RegeneratePlanJob::dispatch($userId, RegeneratePlanJob::REASON_AUTO)->delay(now()->addMinutes(5));
        }
    }

    /**
     * Flag an activity as the source of a fresh personal record so the dashboard
     * celebrates it (message generated lazily by GeneratePrMessageJob).
     */
    public function flagPendingPr(int $userId, int $activityId): void
    {
        $profile = RunnerProfile::where('user_id', $userId)->first();
        if ($profile) {
            $profile->pending_pr_activity_id = $activityId;
            $profile->pending_pr_message     = null; // generated lazily on dashboard load
            $profile->save();
        }
    }

    /**
     * Dispatch threshold recalculation for a test run, bypassing the 24h cooldown.
     * Called when a planned test_run session is matched to a Strava activity.
     */
    public function dispatchCalculationForTestRun(int $userId): void
    {
        $profile = RunnerProfile::firstOrCreate(
            ['user_id' => $userId],
            ['has_completed_setup' => false]
        );
        if (! $profile->threshold_pace_calculating) {
            $profile->threshold_pace_calculating = true;
            $profile->save();
            CalculateThresholdPaceJob::dispatch($userId);
        }
    }
}
