<?php

namespace App\Services\Widget;

use App\Http\Controllers\AIController;
use App\Models\Activity;
use App\Models\TrainingSession;
use App\Services\Plan\TrainingToday;
use App\Services\Plan\TrainingWeek;
use App\Models\User;
use App\Services\Readiness\ReadinessService;
use App\Services\PaceFormat;
use App\Services\Today\TodayExtras;
use Carbon\CarbonImmutable;

/**
 * Was das iOS-Widget zeigt (Mockup „Zone3 Widget“, Jan am 11.11.2026):
 * die Einheit von heute, „Als Nächstes“ mit Läufen, Kraft und Rad, die
 * Rennleiste und die Wochen-Kilometer.
 *
 * Das Widget rechnet nichts außer „welcher Tag ist heute“: es bekommt
 * vierzehn Tage, damit es nach Mitternacht von selbst auf den neuen Tag
 * springt, auch wenn es eine Weile nichts Neues laden durfte. Kein
 * Modellaufruf — der Tagesvorschlag kommt nur mit, wenn er heute schon
 * gespeichert wurde.
 */
class WidgetPayload
{
    public const DAYS = 14;

    /** Kurz, weil der Chip im kleinen Widget 158 pt breit ist. */
    private const LABELS = [
        'easy_run' => 'Locker', 'tempo_run' => 'Tempo', 'interval' => 'Intervall', 'long_run' => 'Lang',
        'race_prep' => 'Rennen', 'progressive_run' => 'Progressiv', 'test_run' => 'Test',
        'back_to_back_long' => 'Lang', 'time_on_feet' => 'Lang', 'yard_simulation' => 'Backyard',
        'night_run' => 'Nachtlauf', 'strength' => 'Kraft', 'core' => 'Rumpf', 'mobility' => 'Mobilität',
        'rest' => 'Ruhetag', 'cross_training' => 'Alternativ',
    ];

    /** Dieselben Akzente wie `useSessionTypes.js`. */
    private const ACCENTS = [
        'easy_run' => 'success', 'progressive_run' => 'success', 'mobility' => 'success',
        'tempo_run' => 'warn', 'strength' => 'warn', 'core' => 'warn',
        'interval' => 'danger',
        'long_run' => 'info', 'back_to_back_long' => 'info', 'cross_training' => 'info',
        'race_prep' => 'accent', 'test_run' => 'accent', 'time_on_feet' => 'accent',
        'yard_simulation' => 'accent', 'night_run' => 'accent',
        'rest' => 'neutral',
    ];

    /** Dieselben Fotos wie `useMomentPhotos.js`. */
    private const PHOTOS = [
        'tempo_run' => 'street', 'interval' => 'street', 'progressive_run' => 'street', 'test_run' => 'street',
        'long_run' => 'long', 'back_to_back_long' => 'long', 'time_on_feet' => 'long', 'yard_simulation' => 'long',
        'race_prep' => 'race',
        'rest' => 'legs', 'strength' => 'legs', 'core' => 'legs', 'mobility' => 'legs',
    ];

    /**
     * Die Fotos aus `useMomentPhotos.js`, als Namen der Bilder im Widget
     * (`ios/App/Zone3Widget/Assets.xcassets`). Seit 15.11.2026 (Jan): Rad,
     * Schwimmen, Kraft, Intervall und Ruhetag wie auf „Heute“. Ein älterer
     * App-Build kennt diese Bilder nicht und liest weiter `photo`.
     */
    private const SCENES = [
        'tempo_run' => 'street', 'progressive_run' => 'street', 'test_run' => 'street',
        'interval' => 'interval',
        'easy_run' => 'field', 'cross_training' => 'field', 'night_run' => 'field',
        'long_run' => 'long', 'back_to_back_long' => 'long', 'time_on_feet' => 'long', 'yard_simulation' => 'long',
        'race_prep' => 'race',
        'rest' => 'rest',
        'strength' => 'strength', 'core' => 'strength', 'mobility' => 'strength',
    ];

    /**
     * „Zone3 mutig“ im Widget und in der Live Activity (24.12.2026): eine
     * Farbe je Laufart und Sportart, dieselbe Zuordnung wie `sessionType()`
     * in `useSessionTypes.js`.
     */
    private const BOLD_FAMILY = [
        'easy_run' => 'easy', 'progressive_run' => 'easy', 'night_run' => 'easy',
        'long_run' => 'long', 'back_to_back_long' => 'long', 'time_on_feet' => 'long',
        'tempo_run' => 'tempo', 'interval' => 'interval',
        'race_prep' => 'race', 'test_run' => 'race', 'yard_simulation' => 'race',
        'strength' => 'strength', 'core' => 'strength', 'mobility' => 'strength',
        'cross_training' => 'bike', 'rest' => 'rest',
    ];

    /** Fläche und Schrift darauf, wie im Mockup „Widgets (Vorschlag)“: dunkle Schrift, auf Rad, Rennen und Ruhetag weiße. */
    private const BOLD_FILL = [
        'easy' => ['#2BD67B', '#0B0B12'], 'long' => ['#C6F432', '#0B0B12'], 'tempo' => ['#FFC21A', '#0B0B12'],
        'interval' => ['#FF4D6D', '#0B0B12'], 'race' => ['#0A84FF', '#FFFFFF'], 'bike' => ['#7B5CFF', '#FFFFFF'],
        'swim' => ['#00B4D8', '#0B0B12'], 'strength' => ['#FF7FBF', '#0B0B12'], 'rest' => ['#3A3A46', '#FFFFFF'],
    ];

    /** Erledigt: gelbgrün mit dunkler Schrift. */
    private const BOLD_DONE = ['#C6F432', '#0B0B12'];

    public function __construct(private TodayExtras $extras, private TrainingWeek $week, private TrainingToday $today) {}

    /**
     * Farbe der Fläche und der Schrift darauf für eine Einheit.
     *
     * @return array{fill: string, ink: string}
     */
    public static function tone(string $type, ?string $sportType = null, bool $done = false): array
    {
        $family = $sportType === 'Swim' ? 'swim'
            : (in_array($sportType, [...TrainingSession::BIKE_SPORTS, TrainingSession::SPORT_BRICK], true) ? 'bike'
                : (self::BOLD_FAMILY[$type] ?? 'easy'));
        [$fill, $ink] = $done ? self::BOLD_DONE : self::BOLD_FILL[$family];

        return ['fill' => $fill, 'ink' => $ink];
    }

    /**
     * Die Farben nur für Konten, die das mutige Design sehen
     * ({@see User::seesBold()}: Vorschau, ab dem großen Update alle): der
     * neue Look in Widget und Live Activity hängt an diesen Feldern, ohne
     * sie zeichnet die App den alten Stand (Jan, 24.12.2026: erst mit dem
     * großen Update für alle).
     *
     * @param  array<string, mixed>|null  $item
     * @return array<string, mixed>|null
     */
    private function bold(User $user, ?array $item, ?string $sportType = null): ?array
    {
        if (! $item || ! $user->seesBold()) {
            return $item;
        }

        return $item + self::tone($item['type'], $sportType, ($item['status'] ?? null) === 'completed');
    }

    /** Foto im Widget, dieselbe Regel wie `key()` in `useMomentPhotos.js`. */
    public static function scene(string $type, ?string $sportType = null): string
    {
        if (in_array($sportType, TrainingSession::BIKE_SPORTS, true)) {
            return 'ride';
        }
        if ($sportType === 'Swim') {
            return 'swim';
        }
        if ($sportType === TrainingSession::SPORT_BRICK) {
            return 'ride';
        }

        return self::SCENES[$type] ?? 'field';
    }

    /** @return array<string, mixed> */
    public function build(User $user): array
    {
        $today = CarbonImmutable::today();
        $plan  = $user->activeTrainingPlan;
        $race  = $this->extras->raceCard($user);

        return [
            'v'            => 1,
            ...($user->seesBold() ? ['bold' => true] : []),
            'generated_at' => now()->toIso8601String(),
            'base'         => rtrim(config('app.url'), '/'),
            'days'         => $this->days($user, $plan, $today),
            'suggestion'   => $this->suggestion($user, $today),
            // Aktiver Plan, aber diese Woche nichts mehr (Jan, 02.01.2027).
            // Ältere App-Builds lesen das Feld nicht.
            'week_empty'   => $this->today->weekEmpty($user, $today),
            'plan_start'   => ($s = $plan?->event?->plan_start_date) && $s->isAfter($today) ? $s->toDateString() : null,
            'race'         => $race ? [
                'name'   => $race['name'],
                'date'   => $race['date'],
                'target' => $race['target'],
                'open'   => $race['open'],
                'week'   => $race['progress']['week'] ?? null,
                'weeks'  => $race['progress']['weeks'] ?? null,
            ] + ($user->seesBold() ? [
                // Phasenstreifen wie auf der Planseite: Tage und Zustand je Phase.
                'track' => array_map(fn ($p) => ['d' => (int) $p['days'], 's' => $p['state']], $race['phase_track'] ?? []),
            ] : []) : null,
            'week'         => $this->week($user, $plan, $today),
            // Zone3s Readiness (seit 18.11.2026); ältere Widgets lesen das Feld nicht.
            'readiness'    => ($r = app(ReadinessService::class)->forDay($user, $today)) ? [
                'score'  => $r['score'],
                'label'  => $r['label'],
                // Das Widget kennt „sky" nicht.
                'tone'   => $r['tone'] === 'sky' ? 'info' : $r['tone'],
                'advice' => $r['advice'],
                'date'   => $r['date'],
            ] : null,
        ];
    }

    /**
     * Vierzehn Tage aus `TrainingWeek`: Einheiten ohne ausgelassene, dazu
     * feste Termine, die noch kein Plan trägt.
     *
     * @return list<array{date: string, items: list<array<string, mixed>>}>
     */
    private function days(User $user, $plan, CarbonImmutable $today): array
    {
        $until = $today->addDays(self::DAYS - 1);
        $days  = $this->week->sessions($user, $today, $until)
            ->groupBy(fn ($s) => $s->planned_date->toDateString())
            ->map(fn ($group) => $group->map(fn ($s) => $this->bold($user, $this->item($s, $this->href($plan, $s), self::twoRuns($group)), $s->sport_type))->values()->all())
            ->all();

        foreach ($this->week->appointments($user, $today, $until) as $f) {
            $days[$f['planned_date']][] = $this->bold($user, $this->appointmentItem($f));
        }
        foreach (\Carbon\CarbonPeriodImmutable::create($today, $until) as $day) {
            if ($pause = $this->bold($user, $this->pauseItem($user, $day))) {
                $days[$day->toDateString()][] = $pause;
            }
        }
        $date = $today->toDateString();
        if (isset($days[$date])) {
            $days[$date] = $this->markLead($days[$date]);
        } elseif ($plan && $days === []) {
            // Ein laufender Plan mit leeren Tagen ist kein „Noch kein Plan“:
            // ohne einen Tag zeigt das Widget genau das (Jan, 02.01.2027).
            // Der leere Tag heißt dort „Heute frei“, auch in älteren Builds.
            $days[$date] = [];
        }
        ksort($days);

        return collect($days)
            ->map(fn ($items, $date) => ['date' => $date, 'items' => array_values($items)])
            ->values()
            ->all();
    }

    /**
     * Ein fester Termin als Widget-Eintrag. Ohne Zahlen — den Ablauf gibt
     * der Termin vor. Status `planned`, damit alte App-Builds ihn wie eine
     * offene Einheit zeigen.
     *
     * @param  array<string, mixed>  $f
     * @return array<string, mixed>
     */
    private function appointmentItem(array $f): array
    {
        $type = $f['type'];

        return [
            'id'          => null,
            'activity_id' => null,
            'type'        => $type,
            'label'       => self::LABELS[$type] ?? 'Training',
            'accent'      => self::ACCENTS[$type] ?? 'success',
            'photo'       => self::PHOTOS[$type] ?? 'field',
            'scene'       => self::scene($type),
            'run'         => in_array($type, TrainingSession::RUN_TYPES, true),
            'title'       => $f['title'],
            'km'          => null,
            'min'         => null,
            'pace'        => null,
            'zone'        => null,
            'band'        => [],
            'status'      => 'planned',
            'actual'      => null,
            'url'         => '/calendar',
        ];
    }

    /**
     * Die Einheiten eines Tages in derselben Form wie im Widget, auch ohne
     * aktiven Plan (eingeplante Builder-Workouts). Für die Live Activity.
     *
     * @return list<array<string, mixed>>
     */
    public function itemsOn(User $user, CarbonImmutable $day): array
    {
        $plan = $user->activeTrainingPlan;

        // Wie im Widget: auch der feste Termin vor dem Planstart (Jan,
        // 02.12.2026) und die Trainingspause als Ruhetag.
        $sessions = $this->week->sessions($user, $day, $day);

        return $this->markLead([
            ...$sessions
                ->map(fn ($s) => $this->bold($user, $this->item($s, $this->href($plan, $s), self::twoRuns($sessions)), $s->sport_type))
                ->values()
                ->all(),
            ...array_map(fn ($f) => $this->bold($user, $this->appointmentItem($f)), $this->week->appointments($user, $day, $day)),
            ...array_filter([$this->bold($user, $this->pauseItem($user, $day))]),
        ]);
    }

    /**
     * Die Einheit, die vorn steht, bekommt `lead` — dieselbe Wahl wie oben
     * auf Heute ({@see TrainingToday::lead()}). Ältere App-Builds ignorieren
     * das Feld und wählen selbst.
     *
     * @param  list<array<string, mixed>>  $items
     * @return list<array<string, mixed>>
     */
    private function markLead(array $items): array
    {
        $keyed = array_map(fn ($i, $k) => $i + ['sport_type' => self::sportOf($i), '_k' => $k], $items, array_keys($items));
        $lead  = TrainingToday::lead($keyed)['_k'] ?? null;

        return array_map(fn ($i, $k) => $i + ['lead' => $k === $lead], $items, array_keys($items));
    }

    /** Rad und Schwimmen erkennt die Wahl am Sport; das Widget trägt dafür `scene`. */
    private static function sportOf(array $i): ?string
    {
        return match ($i['label'] ?? null) {
            'Rad'       => 'Ride',
            'Schwimmen' => 'Swim',
            default     => null,
        };
    }

    /**
     * Die Trainingspause als Ruhetag-Eintrag (`pause`), damit Widget und
     * Live Activity dasselbe zeigen wie Heute und Telegram (02.12.2026).
     *
     * @return array<string, mixed>|null
     */
    private function pauseItem(User $user, CarbonImmutable $day): ?array
    {
        $pause = $this->today->pause($user, $day);

        return $pause ? [
            'id'          => null,
            'activity_id' => null,
            'type'        => 'rest',
            // „Pause“, nicht „Ruhetag“ (Jan, 04.12.2026) — der Chip im Widget
            // zeigt dieses Wort, auch in älteren App-Builds.
            'label'       => 'Pause',
            'accent'      => self::ACCENTS['rest'] ?? 'neutral',
            'photo'       => self::PHOTOS['rest'] ?? 'rest',
            'scene'       => self::scene('rest'),
            'run'         => false,
            'title'       => $pause['title'],
            'km'          => null,
            'min'         => null,
            'pace'        => null,
            'zone'        => null,
            'band'        => [],
            'status'      => 'planned',
            'actual'      => null,
            'url'         => '/dashboard',
            'pause'       => true,
        ] : null;
    }

    private function href($plan, TrainingSession $s): string
    {
        if (! $s->training_plan_id || ! $plan) {
            return '/dashboard';
        }

        return ($plan->event_id ? "/events/{$plan->event_id}/plan" : '/calendar') . "?open={$s->id}";
    }

    /**
     * Zwei Läufe an einem Tag (Doppel-Schwelle)? Beide heißen dort gleich
     * und tragen dasselbe Label — dann, und nur dann, bleibt die Tageszeit
     * im Titel („Morgens: Sub-Schwelle“). Sonst steht der Titel sauber da;
     * das Label des Widgets lässt sich ohne App-Build nicht erweitern.
     */
    private static function twoRuns($sessions): bool
    {
        return collect($sessions)->filter(fn (TrainingSession $s) => $s->isRun())->count() >= 2;
    }

    /** @return array<string, mixed> */
    private function item(TrainingSession $s, string $url, bool $withDayPart = false): array
    {
        $ride  = in_array($s->sport_type, TrainingSession::BIKE_SPORTS, true);
        $swim  = $s->sport_type === 'Swim';
        $steps = is_array($s->steps) ? $s->steps : [];
        $act   = $s->status === 'completed' ? $s->activity : null;

        return [
            'id'     => $s->id,
            'activity_id' => $s->status === 'completed' ? $s->activity_id : null,
            'type'   => $s->type,
            'label'  => $ride ? 'Rad' : ($swim ? 'Schwimmen'
                : ($s->sport_type === TrainingSession::SPORT_BRICK ? 'Koppel' : (self::LABELS[$s->type] ?? 'Training'))),
            'accent' => self::ACCENTS[$s->type] ?? 'success',
            'photo'  => $ride ? 'field' : (self::PHOTOS[$s->type] ?? 'field'),
            'scene'  => self::scene($s->type, $s->sport_type),
            'run'    => $s->isRun(),
            'title'  => $withDayPart ? $s->titleWithDayPart() : $s->title,
            'km'     => $s->distance_km && ! $ride && $s->sport_type !== TrainingSession::SPORT_BRICK ? round((float) $s->distance_km, 1) : null,
            'min'    => $s->duration_min ? (int) $s->duration_min : null,
            // Schwimmen hat kein Tempo je km; das Widget kennt nur /km.
            'pace'   => $ride || $swim || in_array($s->sport_type, [TrainingSession::SPORT_BRICK, TrainingSession::SPORT_TRIATHLON], true)
                ? null : self::paceValue($s->pace_target, $steps),
            'zone'   => $s->type === 'rest' ? null : self::zoneSpan($steps, $s->zone),
            'band'   => self::band($steps),
            'status' => $s->status,
            'actual' => $act ? [
                'km'   => $act->distance ? round($act->distance / 1000, 1) : null,
                'pace' => $act->average_speed > 0 && ! $ride && ! $swim ? PaceFormat::fromSpeed((float) $act->average_speed) : null,
                'min'  => $act->moving_time ? (int) round($act->moving_time / 60) : null,
            ] : null,
            'url'    => $url,
        ];
    }

    /**
     * Der Tagesvorschlag des Coaches, wenn heute keine Planeinheit ansteht
     * (ohne Plan oder vor dem Planstart). Nur der gespeicherte — das Widget
     * löst nie einen Modellaufruf aus.
     *
     * @return array<string, mixed>|null
     */
    /** Der gespeicherte Tagesvorschlag von heute (Live Activity), ohne Modellaufruf. */
    public function suggestionFor(User $user, CarbonImmutable $day): ?array
    {
        return $this->suggestion($user, $day);
    }

    private function suggestion(User $user, CarbonImmutable $today): ?array
    {
        $rec = $this->today->storedSuggestion($user, $today);
        if (! $rec) {
            return null;
        }

        $rec   = app(AIController::class)->withStructure($rec, $user);
        $steps = is_array($rec['steps'] ?? null) ? $rec['steps'] : [];
        $type  = $rec['type'];

        return $this->bold($user, [
            'date'   => $today->toDateString(),
            'id'     => null,
            'type'   => $type,
            'label'  => self::LABELS[$type] ?? 'Training',
            'accent' => self::ACCENTS[$type] ?? 'success',
            'photo'  => self::PHOTOS[$type] ?? 'field',
            'scene'  => self::scene($type, $rec['sport_type'] ?? null),
            'run'    => in_array($type, TrainingSession::RUN_TYPES, true),
            'title'  => $rec['title'] ?? 'Vorschlag',
            'km'     => ! empty($rec['distance_km']) ? round((float) $rec['distance_km'], 1) : null,
            'min'    => ! empty($rec['duration_min']) ? (int) $rec['duration_min'] : null,
            'pace'   => self::paceValue($rec['pace_target'] ?? null, $steps),
            'zone'   => self::zoneSpan($steps, $rec['zone'] ?? null),
            'band'   => self::band($steps),
            'status' => 'suggested',
            'actual' => null,
            'url'    => '/dashboard',
        ], $rec['sport_type'] ?? null);
    }

    /** Gelaufene gegen geplante Lauf-Kilometer, Montag bis Sonntag — aus `TrainingWeek`. */
    private function week(User $user, $plan, CarbonImmutable $today): array
    {
        $week = $this->week->week($user, $today);

        return [
            'monday'     => $week['monday'],
            'run_km'     => $week['run_km'],
            'planned_km' => $week['planned_km'] > 0 ? $week['planned_km'] : null,
        ];
    }

    /** Der nackte Pace-Wert ohne „/km“, sonst die Pace des härtesten Abschnitts. */
    public static function paceValue(?string $paceTarget, array $steps = []): ?string
    {
        $work = collect($steps)->filter(fn ($s) => ($s['type'] ?? null) === 'work' && ! empty($s['pace_target']))
            ->sortByDesc(fn ($s) => (int) ($s['zone'] ?? 0))
            ->first();
        $raw = $work['pace_target'] ?? $paceTarget;
        if (! $raw || $raw === 'null') {
            return null;
        }

        $first = trim(explode(';', (string) $raw)[0]);
        $value = trim(preg_replace('/\s*(min)?\s*\/\s*km\.?\s*$/i', '', $first));

        return $value !== '' ? $value : null;
    }

    /** „4“ oder „2–4“ aus den Belastungsabschnitten, wie `zoneSpan()` in `useSessionTypes.js`. */
    public static function zoneSpan(array $steps, $fallback = null): ?string
    {
        $zones = collect($steps)
            ->filter(fn ($s) => ($s['type'] ?? null) === 'work' && (int) ($s['zone'] ?? 0) > 0)
            ->map(fn ($s) => (int) $s['zone']);

        if ($zones->isEmpty()) {
            return $fallback ? (string) $fallback : null;
        }

        return $zones->min() === $zones->max() ? (string) $zones->min() : $zones->min() . '–' . $zones->max();
    }

    /**
     * Der Ablauf als Band, wie `stepBand()` in `useSessionTypes.js`: jeder
     * Abschnitt so breit, wie er dauert, Wiederholungen ausgeschrieben,
     * Strecken mit 5:00/km als Zeit.
     *
     * @return list<array{f: float, z: int, w: bool}>
     */
    public static function band(array $steps): array
    {
        $minutes = fn ($s) => (float) ($s['duration_min'] ?? 0)
            ?: ((float) ($s['distance_m'] ?? 0) ? (float) $s['distance_m'] / 1000 * 5 : 1.0);

        $out = array_map(fn ($s) => [
            'f' => round($minutes($s), 2),
            'z' => ($s['type'] ?? null) === 'rest' ? 0 : (int) ($s['zone'] ?? 0),
            'w' => ($s['type'] ?? null) === 'work',
        ], \App\Services\Run\WorkoutExecution::unfold($steps));

        // Ein Band mit hundert Streifen ist im Widget nur Rauschen.
        return count($out) > 40 ? [] : $out;
    }
}
