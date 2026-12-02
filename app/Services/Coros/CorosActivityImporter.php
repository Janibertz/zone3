<?php

namespace App\Services\Coros;

use App\Jobs\GenerateSessionReviewJob;
use App\Models\Activity;
use App\Models\IgnoredActivity;
use App\Models\TrainingSession;
use App\Models\User;
use App\Services\ActivityDeletionService;
use App\Services\ActivityImportService;
use App\Services\BestEffortService;
use App\Services\Fit\FitActivityAttributes;
use App\Services\Fit\FitDecoder;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Aktivitaeten von COROS (MCP) — die dritte Quelle neben Strava und Garmin.
 *
 * MCP schickt nichts von sich aus: `coros:sync-activities` fragt alle
 * 15 Minuten die letzten Tage ab (`querySportRecords`), und fuer jede neue
 * Aktivitaet holt es die FIT-Datei (Linie, Runden, Bewegungszeit,
 * Bestzeiten). COROS erlaubt 50 FIT-Dateien pro Tag; ein Abruf holt
 * hoechstens `MAX_NEW_PER_RUN`, der naechste macht weiter.
 *
 * Gelesen wird nur mit Einwilligung, und nur wenn COROS die gewaehlte
 * Quelle des Athleten ist — sonst stuende jeder Lauf zweimal im Plan.
 *
 * Beim ersten Abruf nach der Einwilligung kommen `BACKFILL_DAYS` zurueck
 * (Schwelle, Umfang und VDOT brauchen sechs Wochen). Was dabei aelter als
 * `FRESH_HOURS` ist, wird nur gespeichert: kein Push, kein Review, keine
 * Zuordnung zu laengst vergangenen Einheiten.
 *
 * **Eine Aktivitaet, die noch laeuft, steht schon in der Liste** (gemeldet am
 * 22.11.2026: 15,56 km gelaufen, angekommen 3,57 km in 20 min). COROS liefert
 * dann den Zwischenstand und zur FIT-Datei „still in progress“. So ein
 * Eintrag wird uebersprungen, der naechste Abruf holt ihn fertig. Weicht eine
 * schon gespeicherte Aktivitaet ohne FIT-Datei deutlich von der Liste ab, wird sie
 * aufgefrischt — samt Einheit und, wenn sie sich stark geaendert hat, mit
 * einem neuen Review. Kam die FIT-Datei nur nicht (Netz, 5xx), holen die
 * naechsten Abrufe sie nach (`FIT_RETRIES`).
 */
class CorosActivityImporter
{
    public const DAYS = 3;

    public const BACKFILL_DAYS = 42;

    public const MAX_NEW_PER_RUN = 10;

    public const FRESH_HOURS = 48;

    /**
     * So oft wird eine FIT-Datei nachgeholt, die beim Import nicht kam (Netz,
     * 5xx). Ohne Datei fehlen Runden, Messpunkte und Bestzeiten — und damit
     * Soll/Ist. Danach bleibt es bei der Liste.
     */
    public const FIT_RETRIES = 3;

    /** So viele Eintraege fragt ein Abruf hoechstens ab (COROS-Vorgabe waeren 20). */
    public const LIST_LIMIT = 200;

    /** Hoechstens so viele Loeschungen je Abruf — eine Notbremse, falls die Liste spinnt. */
    public const MAX_DELETE_PER_RUN = 3;

    /** Hoechstens so viele Auffrischungen je Abruf (jede kostet eine FIT-Datei). */
    public const MAX_REFRESH_PER_RUN = 5;

    /** Ab dieser Abweichung ist das Review veraltet und wird neu geschrieben. */
    public const REREVIEW_SHARE = 0.2;

    public function __construct(
        private readonly CorosClient $client,
        private readonly CorosActivityParser $parser,
        private readonly FitDecoder $fit,
        private readonly ActivityImportService $activities,
        private readonly BestEffortService $bestEfforts,
        private readonly ActivityDeletionService $deletion,
    ) {}

    /**
     * @return array<string, int>|null je Ergebnis die Zahl; null = nicht abgefragt
     */
    public function sync(User $user): ?array
    {
        $connection = $user->corosConnection;

        if (! $connection?->readsData() || $user->activitySource() !== Activity::SOURCE_COROS) {
            return null;
        }

        $backfill = $connection->activities_synced_at === null;
        $days     = $backfill ? self::BACKFILL_DAYS : self::DAYS;

        $text = $this->client->callTool($connection, 'querySportRecords', [
            'startDate' => now()->subDays($days - 1)->format('Ymd'),
            'endDate'   => now()->format('Ymd'),
            // Ohne Angabe liefert COROS hoechstens 20 Eintraege — der
            // Rueckblick ueber sechs Wochen verlor so stillschweigend die aelteren.
            'limit'     => self::LIST_LIMIT,
        ]);

        $records = $this->parser->records($text);
        $outcomesDeleted = $this->removeDeleted($user, $text, $records, $days);

        $stored = Activity::where('user_id', $user->id)
            ->whereIn('coros_label_id', array_column($records, 'label_id'))
            ->get()
            ->keyBy(fn (Activity $a) => (int) $a->coros_label_id);
        $known = $stored->keys()->all();

        $new = array_values(array_filter($records, fn ($r) => ! in_array($r['label_id'], $known, true)
            && ! IgnoredActivity::blocks($user->id, Activity::SOURCE_COROS, $r['label_id'])));

        // Neueste zuerst: ist das Kontingent erschoepft, fehlt eher Altes.
        usort($new, fn ($a, $b) => ($b['start'] ?? 0) <=> ($a['start'] ?? 0));
        $batch = array_slice($new, 0, self::MAX_NEW_PER_RUN);

        $outcomes = ['imported' => 0, 'attached' => 0, 'without_fit' => 0, 'in_progress' => 0, 'refreshed' => 0, 'deleted' => $outcomesDeleted, 'pending' => count($new) - count($batch)];

        if ($batch !== [] && ! $connection->device_name) {
            try {
                $connection->update(['device_name' => $this->parser->deviceName($this->client->callTool($connection, 'queryDevices'))]);
            } catch (Throwable) {
                // Die Uhr ist Beiwerk; ohne Namen geht es auch.
            }
        }

        $freshNew = false;
        foreach ($batch as $record) {
            $outcome = $this->importOne($user, $record, $connection->device_name);
            $outcomes[$outcome['result']]++;
            if (! $outcome['fit'] && $outcome['result'] !== 'in_progress') {
                $outcomes['without_fit']++;
            }
            $freshNew = $freshNew || $outcome['fresh'];
        }

        $changed = array_values(array_filter($records, fn ($r) => isset($stored[$r['label_id']])
            && $stored[$r['label_id']]->source === Activity::SOURCE_COROS
            // Nur was ohne FIT-Datei ankam: mit Datei gelten deren Zahlen, und
            // eine dauerhafte Abweichung zur Liste kostete sonst jeden Abruf
            // eine der 50 Dateien am Tag.
            && empty($stored[$r['label_id']]->laps)
            && ($this->differs($stored[$r['label_id']], $r) || $this->retryFit($r))));

        foreach (array_slice($changed, 0, self::MAX_REFRESH_PER_RUN) as $record) {
            if ($this->refreshOne($user, $stored[$record['label_id']], $record, $connection->device_name)) {
                $outcomes['refreshed']++;
            }
        }

        if ($freshNew) {
            $this->activities->dispatchPlanRegenerationIfNeeded($user->id);
        }

        // Erst wenn alles da ist, gilt der Rueckblick als erledigt.
        if ($outcomes['pending'] === 0) {
            $connection->update(['activities_synced_at' => now()]);
        }

        return $outcomes;
    }

    /**
     * @return array{result: string, fit: bool, fresh: bool}
     */
    private function importOne(User $user, array $record, ?string $device): array
    {
        $attributes = $this->attributes($record, $device);
        $decoded    = $this->fitFor($user, $record, $inProgress);

        if ($inProgress) {
            // Der Zwischenstand eines laufenden Trainings. Nichts speichern —
            // sonst stuende er als erledigte Einheit im Plan, mit Review dazu.
            Log::info('COROS-Aktivitaet laeuft noch, spaeter', ['user_id' => $user->id, 'coros_label_id' => $record['label_id']]);

            return ['result' => 'in_progress', 'fit' => false, 'fresh' => false];
        }

        if ($decoded) {
            $attributes = array_merge($attributes, $this->fromFit($decoded));
        }

        $activity = $this->activities->store($user->id, Activity::SOURCE_COROS, $record['label_id'], $attributes);

        if (! $activity->wasRecentlyCreated) {
            return ['result' => 'attached', 'fit' => (bool) $decoded, 'fresh' => false];
        }

        $efforts = $decoded ? BestEffortService::effortsFromStream($this->stream($decoded['records'])) : [];
        $fresh   = $record['start'] !== null && $record['start'] >= now()->subHours(self::FRESH_HOURS)->timestamp;

        if ($fresh) {
            $this->activities->processNew(
                $activity,
                $decoded ? fn (Activity $a) => $this->bestEfforts->syncFromActivityData($a, ['best_efforts' => $efforts]) : null,
            );
        } elseif ($decoded && Activity::countsForPace($activity->type)) {
            // Rueckblick: Bestzeiten ja, aber kein „neue Bestzeit“-Jubel.
            $this->bestEfforts->syncFromActivityData($activity, ['best_efforts' => $efforts]);
        }

        Log::info('COROS-Aktivitaet importiert', [
            'user_id'        => $user->id,
            'coros_label_id' => $record['label_id'],
            'type'           => $activity->type,
            'fresh'          => $fresh,
            'fit'            => (bool) $decoded,
        ]);

        return ['result' => 'imported', 'fit' => (bool) $decoded, 'fresh' => $fresh];
    }

    /**
     * Weicht die gespeicherte Aktivitaet deutlich von der Liste ab? Die Liste
     * rundet (Strecke auf 10 m, Dauer auf die Sekunde, aus der FIT-Datei kommen
     * die genauen Werte), darum mit Luft — sonst frischte jeder Abruf auf.
     */
    public function differs(Activity $activity, array $record): bool
    {
        $distance = (float) ($record['distance'] ?? 0);
        $duration = (int) ($record['duration'] ?? 0);

        $distanceOff = $distance > 0 && abs($distance - (float) $activity->distance) > max(100, 0.02 * $distance);
        $durationOff = $duration > 0 && abs($duration - (int) $activity->moving_time) > max(120, 0.05 * $duration);

        return $distanceOff || $durationOff;
    }

    /**
     * Eine schon gespeicherte Aktivitaet nachziehen: Zahlen, Linie, Runden,
     * die Einheit dazu und die Bestzeiten. Hat sie sich stark geaendert (ein
     * Zwischenstand, der zum ganzen Lauf wurde), beschreibt das Review etwas
     * anderes und wird neu geschrieben.
     */
    private function refreshOne(User $user, Activity $activity, array $record, ?string $device): bool
    {
        $decoded = $this->fitFor($user, $record, $inProgress);

        if ($inProgress) {
            return false;
        }

        $before = ['distance' => (float) $activity->distance, 'moving_time' => (int) $activity->moving_time];

        $attributes = $this->attributes($record, $device);
        if ($decoded) {
            $attributes = array_merge($attributes, $this->fromFit($decoded));
        }

        $activity = $this->activities->store($user->id, Activity::SOURCE_COROS, $record['label_id'], $attributes);
        $this->activities->syncSessionsWithActivity($activity);

        $fresh = $record['start'] !== null && $record['start'] >= now()->subHours(self::FRESH_HOURS)->timestamp;

        if ($decoded && Activity::countsForPace($activity->type)) {
            $efforts    = BestEffortService::effortsFromStream($this->stream($decoded['records']));
            $newRecords = $this->bestEfforts->syncFromActivityData($activity, ['best_efforts' => $efforts]);

            // Den ganzen Lauf hat noch niemand gefeiert.
            if ($fresh && ! empty($newRecords)) {
                $this->activities->flagPendingPr($user->id, $activity->id);
            }
        }

        $rereview = $fresh && ($this->share($before['distance'], (float) $activity->distance) > self::REREVIEW_SHARE
            || $this->share($before['moving_time'], (int) $activity->moving_time) > self::REREVIEW_SHARE);

        if ($rereview) {
            TrainingSession::where('user_id', $user->id)
                ->where('activity_id', $activity->id)
                ->where('status', 'completed')
                ->whereNotNull('reviewed_at')
                ->get()
                ->each(function (TrainingSession $session) {
                    $session->update(['coach_review' => null, 'reviewed_at' => null]);
                    GenerateSessionReviewJob::dispatch($session->id)->delay(now()->addSeconds(20));
                });
        }

        Log::info('COROS-Aktivitaet aufgefrischt', [
            'user_id'        => $user->id,
            'coros_label_id' => $record['label_id'],
            'distance'       => [$before['distance'], (float) $activity->distance],
            'moving_time'    => [$before['moving_time'], (int) $activity->moving_time],
            'fit'            => (bool) $decoded,
            'rereview'       => $rereview,
        ]);

        return true;
    }

    /**
     * In COROS geloescht, also hier auch (Jan, 01.12.2026). Geloescht wird nur,
     * was COROS angelegt hat, im abgefragten Zeitraum liegt und in einer
     * Liste fehlt, der man trauen kann: Kopfzeile da, nicht am Limit
     * abgeschnitten, und eine leere Liste nur mit COROS' eigenem „No sport
     * records found“. Ein Parserfehler darf nie Laeufe loeschen. Hat eine
     * andere Quelle die Zeile angelegt, geht nur COROS' Kennung.
     */
    private function removeDeleted(User $user, string $text, array $records, int $days): int
    {
        $empty   = (bool) preg_match('/No sport records found/i', $text);
        $trusted = ($records !== [] && count($records) < self::LIST_LIMIT
                && preg_match('/Sport Records/i', $text)
                && (! preg_match('/\((\d+)\s+records?\)/i', $text, $m) || (int) $m[1] === count($records)))
            || ($records === [] && $empty);
        if (! $trusted) {
            return 0;
        }

        // Der erste Tag des Zeitraums bleibt aussen vor: ob COROS ihn nach
        // Berliner Zeit oder UTC abgrenzt, ist nicht dokumentiert, und ein Lauf
        // um 0:30 fehlte sonst womoeglich nur scheinbar.
        $from   = now()->subDays($days - 2)->startOfDay();
        $listed = array_column($records, 'label_id');
        $gone   = Activity::where('user_id', $user->id)
            ->whereNotNull('coros_label_id')
            ->where('start_date', '>=', $from)
            ->get()
            ->reject(fn (Activity $a) => in_array((int) $a->coros_label_id, $listed, true));

        if ($gone->count() > self::MAX_DELETE_PER_RUN) {
            Log::warning('COROS: zu viele Aktivitaeten fehlen in der Liste, nichts geloescht', ['user_id' => $user->id, 'missing' => $gone->count()]);

            return 0;
        }

        foreach ($gone as $activity) {
            if ($activity->source !== Activity::SOURCE_COROS) {
                $activity->update(['coros_label_id' => null]);
                continue;
            }

            $this->deletion->delete($activity);
            Log::info('COROS-Aktivitaet in COROS geloescht, hier auch', ['user_id' => $user->id, 'coros_label_id' => $activity->coros_label_id, 'activity_id' => $activity->id]);
        }

        return $gone->count();
    }

    /**
     * Soll die fehlende FIT-Datei dieser Aktivitaet noch einmal geholt werden?
     * Zaehlt jeden Versuch mit; nach FIT_RETRIES ist Schluss.
     */
    private function retryFit(array $record): bool
    {
        $key = 'coros-fit-retry:' . $record['label_id'];
        Cache::add($key, 0, now()->addDays(self::DAYS + 1));

        return (int) Cache::increment($key) <= self::FIT_RETRIES;
    }

    /** Relative Aenderung von a nach b (0 bei a = 0). */
    private function share(float $a, float $b): float
    {
        return $a > 0 ? abs($b - $a) / $a : ($b > 0 ? 1.0 : 0.0);
    }

    /** Was die Liste hergibt, in Zone3s Namen. */
    public function attributes(array $record, ?string $device): array
    {
        $duration = (int) ($record['duration'] ?? 0);
        $distance = (float) ($record['distance'] ?? 0);
        $elapsed  = $record['start'] && $record['end'] ? max($duration, $record['end'] - $record['start']) : $duration;

        return array_filter([
            'name'              => $record['name'] ?: $record['title'] ?: 'Aktivität',
            'type'              => CorosActivityType::toInternal($record['sport_type']),
            'distance'          => $distance,
            'moving_time'       => $duration,
            'elapsed_time'      => $elapsed,
            'average_speed'     => $duration > 0 ? round($distance / $duration, 3) : 0,
            'average_heartrate' => $record['avg_hr'],
            // Wie bei Strava die UTC-Uhrzeit, sonst findet der Abgleich die Einheit nicht.
            'start_date'        => $record['start'] ? Carbon::createFromTimestampUTC($record['start']) : null,
            'start_lat'         => $record['lat'] ?: null,
            'start_lng'         => $record['lng'] ?: null,
            'device_name'       => $device,
        ], fn ($v) => $v !== null);
    }

    /** Die FIT-Datei einer Aktivitaet, entschluesselt; null, wenn sie nicht kommt. */
    private function fitFor(User $user, array $record, ?bool &$inProgress = null): ?array
    {
        $inProgress = false;

        try {
            $text = $this->client->callTool($user->corosConnection, 'queryActivityFitFileDownloadUrls', [
                'labelId'   => (string) $record['label_id'],
                'sportType' => $record['sport_type'],
            ]);

            if (! preg_match('#https://\S+\.fit#i', $text, $url)) {
                return null;
            }

            return $this->fit->decode(Http::timeout(60)->get($url[0])->throw()->body());
        } catch (CorosException $e) {
            if (str_contains(strtolower($e->getMessage()), 'in progress')) {
                $inProgress = true;

                return null;
            }

            Log::warning('COROS: FIT-Datei nicht geladen', ['user_id' => $user->id, 'coros_label_id' => $record['label_id'], 'error' => $e->getMessage()]);

            return null;
        } catch (Throwable $e) {
            Log::warning('COROS: FIT-Datei nicht geladen', ['user_id' => $user->id, 'coros_label_id' => $record['label_id'], 'error' => $e->getMessage()]);

            return null;
        }
    }

    /** Linie, Runden und die genauen Summen aus der FIT-Datei. */
    public function fromFit(array $decoded): array
    {
        return FitActivityAttributes::fromDecoded($decoded, Activity::SOURCE_COROS);
    }

    /** [Sekunden, Meter gesamt] fuer die Bestzeiten. */
    private function stream(array $records): array
    {
        return FitActivityAttributes::stream($records);
    }

    /** Beim Trennen: was COROS angelegt hat, geht (Entscheidung von Jan, 06.11.2026). */
    public function forget(User $user): int
    {
        $count = 0;

        foreach (Activity::where('user_id', $user->id)->whereNotNull('coros_label_id')->get() as $activity) {
            if ($activity->source !== Activity::SOURCE_COROS) {
                // Aus einer anderen Quelle angelegt, COROS nur angehaengt: nur die ID geht.
                $activity->update(['coros_label_id' => null]);
                continue;
            }

            $this->deletion->unlink($activity);
            $activity->delete();
            $count++;
        }

        return $count;
    }
}
