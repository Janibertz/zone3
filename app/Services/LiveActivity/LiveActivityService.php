<?php

namespace App\Services\LiveActivity;

use App\Models\LiveActivity;
use App\Models\LiveActivityDevice;
use App\Models\TrainingSession;
use App\Models\User;
use App\Models\WellbeingEntry;
use App\Services\Plan\TrainingToday;
use App\Services\PaceFormat;
use App\Services\Push\ApnsClient;
use App\Services\Widget\WidgetPayload;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use App\Http\Controllers\AIController;

/**
 * Live Activity „Heute steht an“ (Mockup „Zone3 Live Activities“, Jan am
 * 12.11.2026): morgens bzw. vor der üblichen Laufzeit die Einheit des Tages
 * auf Sperrbildschirm und Dynamic Island, nach dem Import „Erledigt“ mit den
 * echten Zahlen. Kein Countdown — Zone3 kennt die Uhrzeit des Trainings nicht.
 *
 * Sie startet, sobald der Athlet die App an dem Tag zum ersten Mal öffnet,
 * und ohne Öffnen um 12:00 (Jan, 28.11.2026; vorher 6 h vor der üblichen
 * Laufzeit und erst nach der Tagesform). An jedem Tag mit einer Einheit
 * außer Ruhetagen — Lauf, Kraft, Rad (Jan). Läuft sie in Apples 8 Stunden
 * ab, startet eine Änderung eine neue (`restartAfterExpiry()`), ebenso ein
 * Lauf, der erst danach ankommt („Erledigt: …“, 29.11.2026).
 *
 * Alles läuft über den Server (`live-activities:tick`, jede Minute): die
 * App meldet nur die Tokens. Gepusht wird nur, wenn sich der Inhalt ändert.
 */
class LiveActivityService
{
    /** Wer die App bis dahin nicht geöffnet hat, bekommt sie jetzt. */
    public const NOON = '12:00';

    /** Nie früher, auch wer nachts die App öffnet (sonst endet sie vor dem Lauf). */
    public const EARLIEST = '05:00';

    /** Danach startet nichts mehr; der Tag ist so gut wie vorbei. */
    public const LATEST = '21:00';

    /** Erledigt bleibt so lange stehen (Apple erlaubt höchstens 4 h). */
    public const DONE_VISIBLE_HOURS = 3;

    /**
     * Höchstens so viele Activities am Tag. Jede neue nach Apples
     * 8-Stunden-Grenze ist ein Neustart mit Mitteilung — mehr als zwei davon
     * wären Lärm.
     */
    public const MAX_PER_DAY = 3;

    public function __construct(private ApnsClient $apns, private WidgetPayload $payload) {}

    /** Ein Durchlauf: starten, aktualisieren, beenden. */
    public function tick(?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();
        $stats = ['started' => 0, 'updated' => 0, 'ended' => 0];

        if (! $this->apns->configured()) {
            return $stats;
        }

        $stats['ended'] += $this->endPastDays($now);
        $stats['started'] += $this->startDue($now);
        [$updated, $ended] = $this->updateRunning($now);
        $stats['updated'] += $updated;
        $stats['ended'] += $ended;

        LiveActivity::whereDate('day', '<', $now->subDays(7)->toDateString())->delete();

        return $stats;
    }

    /** Die App meldet ein Token (`POST /widget/{token}/live-activity`). */
    public function register(User $user, array $data): void
    {
        if ($data['kind'] === 'start') {
            LiveActivityDevice::updateOrCreate(
                ['start_token' => $data['token']],
                ['user_id' => $user->id, 'replaces' => ($data['replaces'] ?? null) === '1'],
            );

            return;
        }

        // updateOrCreate statt firstOrNew + save: die App meldet dasselbe
        // Token mitunter zweimal gleichzeitig (Activity per Push gestartet,
        // während die App aufgeht — sie beobachtet sie dann doppelt). Mit
        // firstOrNew sahen beide Anfragen keine Zeile, und die zweite lief
        // in den Unique-Index (18.11.2026). updateOrCreate fängt den Konflikt
        // über createOrFirst ab und frischt die Zeile dann auf.
        LiveActivity::updateOrCreate(
            ['activity_id' => $data['activity_id']],
            [
                'user_id'    => $user->id,
                'day'        => $data['day'],
                'push_token' => $data['token'],
            ],
        );
    }

    /**
     * Was die Activity zeigt, oder null an einem Tag ohne Einheit.
     *
     * @return array<string, mixed>|null
     */
    public function state(User $user, CarbonImmutable $day): ?array
    {
        // Was heute ansteht, entscheidet dieselbe Stelle wie für Heute,
        // Widget und Telegram ({@see TrainingToday::decide()}). Pause und
        // Ruhetag: keine Activity. Ohne Einheit im Kalender der
        // Tagesvorschlag, sofern er heute schon geschrieben ist — ein
        // Ruhetag im Kalender schlägt ihn (Jan, 14.11.2026: „Ruhetag
        // eingeplant, es wird aber weiterhin die lockere Einheit angezeigt“).
        $kind  = app(TrainingToday::class)->decide($user, $day)['kind'];
        $items = match ($kind) {
            TrainingToday::KIND_SESSIONS, TrainingToday::KIND_APPOINTMENT
                => array_values(array_filter($this->payload->itemsOn($user, $day), fn ($i) => $i['type'] !== 'rest')),
            TrainingToday::KIND_SUGGESTION
                => array_values(array_filter([$this->payload->suggestionFor($user, $day)])),
            default => [],
        };
        if (! $items) {
            return null;
        }

        $planned = array_values(array_filter($items, fn ($i) => in_array($i['status'], ['planned', 'suggested'], true)));
        $base    = rtrim(config('app.url'), '/');

        // Vorn steht, was auch auf Heute und im Widget vorn steht
        // (`lead` aus TrainingToday): offen vor erledigt, Lauf vor Rad vor Kraft.
        $lead = collect($items)->firstWhere('lead', true) ?? $items[0];
        if (! $planned) {
            $state = $this->doneState($lead, $base) + $this->bold($lead);
            // Im neuen Look steht Soll/Ist in der Fußzeile, wenn es eins gibt.
            if (isset($state['fill']) && ($score = $this->executionScore($lead['id'] ?? null, $user)) !== null) {
                $state['foot'] = "Soll/Ist {$score} · Tippen für die Auswertung";
            }

            return $state;
        }
        if (! in_array($lead['status'], ['planned', 'suggested'], true)) {
            $lead = $planned[0];
        }
        $rest = array_values(array_filter($planned, fn ($i) => $i['id'] !== $lead['id']));
        $suggested = $lead['status'] === 'suggested';

        $foot = null;
        $url  = $base . $lead['url'];
        if ($suggested) {
            $foot = 'Vorschlag vom Coach';
        } elseif ($rest) {
            $foot = 'Danach: ' . $rest[0]['label'] . ($this->amount($rest[0]) ? ' · ' . $this->amount($rest[0]) : '');
        }

        return [
            'done'    => false,
            'label'   => $lead['label'],
            'name'    => $this->name($lead),
            'accent'  => $lead['accent'],
            'zone'    => $lead['zone'],
            'title'   => $lead['title'],
            'metrics' => $this->plannedMetrics($lead),
            'band'    => $lead['band'],
            'foot'    => $foot,
            'url'     => $url,
        ] + $this->bold($lead) + $this->readiness($user, $day);
    }

    /**
     * Soll/Ist der erledigten Einheit wie auf der Aktivitätsseite, null ohne
     * Vergleich. Der Abgleich läuft jede Minute, darum gemerkt je Einheit
     * und Aktivität.
     */
    private function executionScore(?int $sessionId, User $user): ?int
    {
        $session = $sessionId ? TrainingSession::with('activity.stream')->find($sessionId) : null;
        $act     = $session?->activity;
        if (! $act || $session->was_unplanned || $session->sport_type === TrainingSession::SPORT_BRICK) {
            return null;
        }

        $score = \Illuminate\Support\Facades\Cache::remember("live-activity:score:{$session->id}:{$act->id}", now()->addHours(6), function () use ($session, $act, $user) {
            $result = app(\App\Services\Ride\RideExecution::class)->compare($act)
                ?? (empty($session->steps) ? null : app(\App\Services\Run\WorkoutExecution::class)
                    ->compare($session->steps, $act, $user->runnerProfile?->pace_zones, $act->stream?->data));

            // -1 = kein Vergleich; null ließe sich nicht merken.
            return isset($result['score']) ? (int) round($result['score']) : -1;
        });

        return $score >= 0 ? $score : null;
    }

    /**
     * „Zone3 mutig“ (24.12.2026): Farbe der Karte am Sperrbildschirm und der
     * Schrift darauf. Die Felder trägt der Eintrag nur für Konten mit
     * Vorschau ({@see \App\Services\Widget\WidgetPayload::tone()}); ohne
     * sie zeichnet die App die dunkle Karte wie bisher.
     *
     * @param  array<string, mixed>  $item
     * @return array{fill?: string, ink?: string}
     */
    private function bold(array $item): array
    {
        return isset($item['fill'], $item['ink']) ? ['fill' => $item['fill'], 'ink' => $item['ink']] : [];
    }

    /**
     * Zone3s Readiness für die Activity (seit 18.11.2026). Ältere App-Builds
     * ignorieren die Felder, neuere zeigen sie neben dem Typ.
     *
     * @return array{readiness?: int, readinessTone?: string}
     */
    private function readiness(User $user, CarbonImmutable $day): array
    {
        $r = app(\App\Services\Readiness\ReadinessService::class)->forDay($user, $day);

        return $r ? [
            'readiness'     => $r['score'],
            'readinessTone' => $r['tone'] === 'sky' ? 'info' : $r['tone'],
        ] : [];
    }

    /**
     * Wann die Activity an diesem Tag startet: hat der Athlet die iOS-App
     * heute schon geöffnet (`seen_app_on`, gemeldet von `useUsageBeacon.js`),
     * sofort, frühestens `EARLIEST`; sonst `NOON`.
     */
    public function startAt(User $user, CarbonImmutable $day): CarbonImmutable
    {
        return $user->seen_app_on?->toDateString() === $day->toDateString()
            ? $day->setTimeFromTimeString(self::EARLIEST)
            : $day->setTimeFromTimeString(self::NOON);
    }

    private function startDue(CarbonImmutable $now): int
    {
        $today  = $now->startOfDay();
        $latest = $today->setTimeFromTimeString(self::LATEST);
        if ($now->greaterThanOrEqualTo($latest)) {
            return 0;
        }

        $count = 0;
        $devices = LiveActivityDevice::with('user')
            ->where(fn ($q) => $q->whereNull('started_on')->orWhereDate('started_on', '<', $today->toDateString()))
            ->get();

        foreach ($devices->groupBy('user_id') as $userDevices) {
            $user = $userDevices->first()->user;
            if (! $user || $user->is_active === false || $user->waitlisted_at) {
                continue;
            }
            if ($now->lessThan($this->startAt($user, $today))) {
                continue;
            }
            $this->ensureSuggestion($user, $today);
            $state   = $this->state($user, $today);
            $restart = Cache::has($this->restartKey($user, $today));
            // Erledigt startet nur als Neustart: der Lauf kam nach Apples
            // 8 Stunden an, und die alte Karte hätte ihn nie gezeigt.
            if (! $state || ($state['done'] && ! $restart)) {
                continue;
            }
            if ($restart) {
                // Nur iPhones, deren Build die abgelaufene Activity wegräumt.
                $userDevices = $userDevices->where('replaces', true);
            }
            // Jedes iPhone des Athleten bekommt seine eigene.
            foreach ($userDevices as $device) {
                $result = $this->apns->liveActivity($device->start_token, [
                    'event'           => 'start',
                    'content-state'   => $state,
                    'attributes-type' => 'TrainingActivityAttributes',
                    'attributes'      => ['day' => $today->toDateString()],
                    'stale-date'      => $now->addHours($state['done'] ? self::DONE_VISIBLE_HOURS : 8)->timestamp,
                    'alert'           => [
                        'title' => ($state['done'] ? 'Erledigt: ' : ($restart ? 'Geändert: ' : 'Heute: ')) . $state['name'],
                        'body'  => collect($state['metrics'])->map(fn ($m) => "{$m['v']} {$m['u']}")->implode(' · ') ?: $state['title'],
                    ],
                ]);

                $device->forceFill(['last_result' => 'start: ' . $this->apns->lastReason, 'last_push_at' => $now]);
                if ($result === ApnsClient::GONE) {
                    $device->delete();
                } elseif ($result === ApnsClient::SENT) {
                    $device->forceFill(['started_on' => $today->toDateString()])->save();
                    Cache::forget($this->restartKey($user, $today));
                    $count++;
                } else {
                    $device->save();
                }
            }
        }

        return $count;
    }

    /**
     * Ohne Plan oder vor dem Planstart steht heute nichts im Kalender. Dann
     * schreibt der Server den Tagesvorschlag selbst (kleines Modell), damit
     * die Activity etwas zeigen kann (Jan, 12.11.2026). Erst nach der
     * Tagesform: an einem Tag ohne Planeinheit kommt die Activity also erst
     * mit dem Check-in, an einem Tag mit Planeinheit beim Öffnen bzw. um 12. Höchstens ein Versuch am Tag, auch wenn er nichts
     * liefert (Ruhetag, Budget, Fehler).
     */
    private function ensureSuggestion(User $user, CarbonImmutable $today): void
    {
        if (! $user->runnerProfile || ($user->activeTrainingPlan && ! $user->planStartsLater())) {
            return;
        }
        if ($this->payload->itemsOn($user, $today) || $this->payload->suggestionFor($user, $today)) {
            return;
        }
        // Der Tagesvorschlag braucht die Tagesform (todayFor()); vorher kein
        // Versuch, sonst wäre der eine des Tages verbraucht.
        if (! WellbeingEntry::where('user_id', $user->id)->whereDate('date', $today->toDateString())->exists()) {
            return;
        }
        if (! Cache::add("live-activity:suggestion:{$user->id}:{$today->toDateString()}", true, 86400)) {
            return;
        }

        try {
            app(AIController::class)->todayFor($user);
            $user->unsetRelation('runnerProfile');
        } catch (\Throwable $e) {
            Log::warning('Live Activity: Tagesvorschlag fehlgeschlagen', ['user_id' => $user->id, 'error' => $e->getMessage()]);
        }
    }

    /** @return array{0: int, 1: int} */
    private function updateRunning(CarbonImmutable $now): array
    {
        $updated = $ended = 0;
        $today   = $now->startOfDay();

        $running = LiveActivity::with('user')
            ->whereNull('ended_at')
            ->whereDate('day', $today->toDateString())
            ->get();

        foreach ($running as $activity) {
            $user  = $activity->user;
            $state = $user ? $this->state($user, $today) : null;

            if (! $state) {
                $ended += (int) $this->end($activity, null, $now);
                continue;
            }

            $hash = hash('sha256', json_encode($state));
            if ($hash === $activity->state_hash) {
                continue;
            }

            if ($state['done']) {
                $ended += (int) $this->end($activity, $state, $now->addHours(self::DONE_VISIBLE_HOURS));
                continue;
            }

            $result = $this->apns->liveActivity($activity->push_token, [
                'event'         => 'update',
                'content-state' => $state,
                'stale-date'    => $now->addHours(8)->timestamp,
            ]);
            $this->remember($activity, 'update', $now);
            if ($result === ApnsClient::GONE) {
                $activity->forceFill(['ended_at' => $now])->save();
                $this->restartAfterExpiry($user, $today, $now);
            } elseif ($result === ApnsClient::SENT) {
                $activity->forceFill(['state_hash' => $hash])->save();
                $updated++;
            } else {
                $activity->save();
            }
        }

        return [$updated, $ended];
    }

    /**
     * Apple lässt eine Activity nur 8 Stunden laufen; danach beendet iOS sie,
     * lässt die Karte aber bis zu 4 Stunden mit dem alten Stand stehen, und
     * APNs beantwortet jedes Update mit `410 ExpiredToken`. Ändert sich die
     * Einheit erst dann (28.11.2026: Start 09:04, Coach kürzt um 17:25 auf
     * 5,5 km, die Karte zeigte weiter 8,7 km), startet der Server eine neue
     * — über das Start-Token, wie morgens. Die App räumt die alte dabei weg;
     * ältere Builds können das nicht und bekommen keinen Neustart.
     */
    private function restartAfterExpiry(User $user, CarbonImmutable $today, CarbonImmutable $now): void
    {
        if ($now->greaterThanOrEqualTo($today->setTimeFromTimeString(self::LATEST))) {
            return;
        }
        if (LiveActivity::where('user_id', $user->id)->whereDate('day', $today->toDateString())->count() >= self::MAX_PER_DAY) {
            return;
        }

        $devices = LiveActivityDevice::where('user_id', $user->id)->where('replaces', true);
        if (! $devices->exists()) {
            return;
        }

        Cache::put($this->restartKey($user, $today), true, 86400);
        $devices->update(['started_on' => null]);
    }

    private function restartKey(User $user, CarbonImmutable $day): string
    {
        return "live-activity:restart:{$user->id}:{$day->toDateString()}";
    }

    /** Was von gestern noch läuft, sofort wegnehmen. */
    private function endPastDays(CarbonImmutable $now): int
    {
        $count = 0;
        LiveActivity::whereNull('ended_at')
            ->whereDate('day', '<', $now->toDateString())
            ->get()
            ->each(function (LiveActivity $a) use ($now, &$count) {
                $count += (int) $this->end($a, null, $now);
            });

        return $count;
    }

    private function end(LiveActivity $activity, ?array $state, CarbonImmutable $dismissAt): bool
    {
        // Immer mit `content-state`: iOS dekodiert ihn auch beim Ende, und
        // ohne ihn verwirft das Gerät den Push still, während Apple 200
        // antwortet (14.11.2026: Ruhetag vom Coach, Ende um 07:40 „zugestellt“,
        // die Activity blieb auf Sperrbildschirm und Insel stehen).
        $aps = [
            'event'          => 'end',
            'dismissal-date' => $dismissAt->timestamp,
            'content-state'  => $state ?? $this->closingState(),
        ];

        $result = $this->apns->liveActivity($activity->push_token, $aps);
        $this->remember($activity, 'end', now()->toImmutable());

        if ($result === ApnsClient::ERROR) {
            $activity->save();
            Log::info('Live Activity: Ende nicht zugestellt, nächster Versuch', ['activity' => $activity->id]);
            return false;
        }

        $activity->forceFill([
            'ended_at'   => now(),
            'state_hash' => $state ? hash('sha256', json_encode($state)) : $activity->state_hash,
        ])->save();

        // Kam der Lauf erst nach Apples 8 Stunden an, erreicht „Erledigt“ die
        // alte Karte nicht mehr (29.11.2026: Start 08:16, Lauf 16:33, Ende um
        // 17:09 mit 410 ExpiredToken — die Karte zeigte den Lauf weiter als
        // offen). Dann eine neue Karte mit dem erledigten Stand (Jan).
        $today = now()->toImmutable()->startOfDay();
        if ($result === ApnsClient::GONE && ($state['done'] ?? false) && $activity->user
            && $activity->day && $activity->day->isSameDay($today)) {
            $this->restartAfterExpiry($activity->user, $today, now()->toImmutable());
        }

        return true;
    }

    /** Der letzte Stand, wenn heute nichts mehr ansteht (Ruhetag, alles gestrichen). */
    private function closingState(): array
    {
        return [
            'done'    => false,
            'label'   => 'Ruhe',
            'name'    => 'Ruhetag',
            'accent'  => 'neutral',
            'zone'    => null,
            'title'   => 'Heute steht nichts mehr an',
            'metrics' => [],
            'band'    => [],
            'foot'    => null,
            'url'     => rtrim(config('app.url'), '/') . '/dashboard',
        ];
    }

    private function remember(LiveActivity $activity, string $event, CarbonImmutable $at): void
    {
        $activity->forceFill([
            'last_event'   => $event,
            'last_result'  => $this->apns->lastReason,
            'last_push_at' => $at,
        ]);
    }

    /** @param  array<string, mixed>  $item */
    private function doneState(array $item, string $base): array
    {
        $session = TrainingSession::with('activity')->find($item['id']);
        $act     = $session?->activity;
        $ride    = $item['label'] === 'Rad';

        $metrics = [];
        if ($act) {
            if ($act->distance > 0 && ! in_array($item['type'], ['strength', 'core', 'mobility'], true)) {
                $metrics[] = ['v' => self::num($act->distance / 1000), 'u' => 'km'];
            }
            if ($act->moving_time > 0) {
                $metrics[] = ['v' => self::clock((int) $act->moving_time), 'u' => 'Zeit'];
            }
            if ($item['run'] && ! $ride && $act->average_speed > 0) {
                $metrics[] = ['v' => PaceFormat::fromSpeed((float) $act->average_speed), 'u' => '/km'];
            }
        }
        if (! $metrics) {
            $metrics = $this->plannedMetrics($item);
        }

        $reviewed = filled($session?->coach_review);
        $what     = $item['run'] ? 'deinen Lauf' : 'deine Einheit';

        return [
            'done'    => true,
            'label'   => $item['label'],
            'name'    => $this->name($item),
            'accent'  => $item['accent'],
            'zone'    => $item['zone'],
            'title'   => $item['title'],
            'metrics' => $metrics,
            'band'    => $item['band'],
            'foot'    => $reviewed
                ? "Der Coach hat sich {$what} angesehen · Antippen"
                : "Der Coach sieht sich {$what} gerade an",
            'url'     => $base . ($act ? "/activities/{$act->id}" : $item['url']),
        ];
    }

    /** @param  array<string, mixed>  $item */
    private function plannedMetrics(array $item): array
    {
        $out = [];
        if ($item['km'] !== null) {
            $out[] = ['v' => self::num($item['km']), 'u' => 'km'];
        }
        if ($item['min'] !== null) {
            $out[] = $item['min'] < 90
                ? ['v' => (string) $item['min'], 'u' => 'min']
                : ['v' => intdiv($item['min'], 60) . ':' . str_pad((string) ($item['min'] % 60), 2, '0', STR_PAD_LEFT), 'u' => 'h'];
        }
        if ($item['pace'] !== null && $item['run']) {
            $out[] = ['v' => $item['pace'], 'u' => '/km'];
        }

        return array_slice($out, 0, 3);
    }

    /** @param  array<string, mixed>  $item */
    private function amount(array $item): ?string
    {
        if ($item['km'] !== null && $item['run']) {
            return self::num($item['km']) . ' km';
        }

        return $item['min'] !== null ? $item['min'] . ' min' : null;
    }

    /** @param  array<string, mixed>  $item */
    private function name(array $item): string
    {
        if ($item['label'] === 'Rad') {
            return 'Radeinheit';
        }

        return TrainingSession::TYPE_LABELS[$item['type']] ?? $item['label'];
    }

    /** 10,5 · 8 */
    public static function num(float $value): string
    {
        $r = round($value, 1);

        return $r == floor($r) ? (string) (int) $r : str_replace('.', ',', (string) $r);
    }

    /** 46:22 · 1:05:10 */
    public static function clock(int $seconds): string
    {
        $h = intdiv($seconds, 3600);
        $m = intdiv($seconds % 3600, 60);
        $s = $seconds % 60;

        return $h > 0 ? sprintf('%d:%02d:%02d', $h, $m, $s) : sprintf('%d:%02d', $m, $s);
    }
}
