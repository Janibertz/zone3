<?php

namespace App\Services\Training;

use App\Models\Event;
use App\Models\RunnerProfile;
use App\Models\TrainingSession;
use App\Models\User;
use App\Services\PlanContextBuilder;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Was die Einstellungen eines Athleten aus seiner Woche machen — für die
 * Seiten unter „Ich“ (Wochenring, Woche gestalten, Vorschau).
 *
 * Gerechnet wird mit genau dem Gerüst, mit dem der Plan entsteht
 * ({@see PlanContextBuilder::build()}), nie mit einem Modell und nie mit
 * einer zweiten Rechnung daneben. Für eine Vorschau („was wäre, wenn
 * Sonntag nur 2 h hätte?“) werden die Einstellungen nur im Speicher
 * geändert; der Bau läuft in einer Transaktion, die immer zurückgerollt wird
 * — er kann eine vorgezogene Entlastung an das Rennen schreiben, und eine
 * Vorschau darf nichts speichern.
 */
class TrainingSetup
{
    /** Was sich in einer Vorschau ändern lässt — dieselben Felder wie im Profil. */
    public const PREVIEW_FIELDS = [
        'weekly_availability',
        'strength_enabled', 'strength_days_per_week',
        'bike_enabled', 'bike_season', 'bike_purpose', 'bike_max_per_week', 'bike_preferred_days',
    ];

    private const WEEKDAYS = ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'];
    private const SHORT    = ['Mo', 'Di', 'Mi', 'Do', 'Fr', 'Sa', 'So'];
    private const LONG     = ['Montag', 'Dienstag', 'Mittwoch', 'Donnerstag', 'Freitag', 'Samstag', 'Sonntag'];

    public const FIXED_LABELS = [
        'interval'  => 'Intervalle',
        'tempo_run' => 'Tempo',
        'easy_run'  => 'Locker',
        'long_run'  => 'Langer Lauf',
    ];

    public function __construct(private PlanContextBuilder $builder) {}

    /** Das Rennen, auf das gerade geplant wird: das des aktiven Plans, sonst keins. */
    public function event(User $user): ?Event
    {
        $event = $user->activeTrainingPlan?->event;

        return $event && $event->event_date && $event->event_date->gte(today()) ? $event : null;
    }

    /**
     * Die Woche, wie das Raster sie beschreibt, und — mit aktivem Plan — was
     * der Plan daraus macht. `$changes` sind Felder aus PREVIEW_FIELDS, die
     * nur für diese Rechnung gelten.
     */
    public function overview(User $user, array $changes = []): array
    {
        $profile = $user->runnerProfile;
        $grid    = $this->grid($changes['weekly_availability'] ?? $profile?->weekly_availability);
        $event   = $this->event($user);
        $plan    = $event ? $this->simulate($user, $event, $changes) : null;

        $days = [];
        foreach (self::WEEKDAYS as $i => $key) {
            $g     = $grid[$key];
            $slots = $plan['week'][$i + 1] ?? null;
            $days[] = [
                'key'        => $key,
                'short'      => self::SHORT[$i],
                'name'       => self::LONG[$i],
                'available'  => $g['available'],
                'minutes'    => $g['available'] ? $g['duration_min'] : 0,
                'second_min' => $g['available'] ? $g['second_min'] : 0,
                'fixed'      => $g['available'] ? $g['fixed'] : null,
                // Was der Plan an diesem Wochentag setzt, in Teilen mit Minuten.
                // Null ohne Plan: dann gibt es nur die Zeit, keine Farben.
                'parts'      => $slots,
            ];
        }

        $total = array_sum(array_column($days, 'minutes'));

        return [
            'days'        => $days,
            'total_min'   => $total,
            'summary'     => $this->summary($days),
            'has_plan'    => (bool) $plan,
            'event'       => $event ? [
                'name' => $event->name,
                'date' => $event->event_date->toDateString(),
                'open' => $event->goal_type === 'open',
                'target' => $event->goal_type === 'open' ? null : $event->target_time_formatted,
            ] : null,
            'week_label'  => $plan['week_label'] ?? null,
            'impact'      => $plan['impact'] ?? null,
            'counts'      => $plan['counts'] ?? null,
        ];
    }

    /** Das Raster mit allen sieben Tagen und denselben Vorgaben wie das Gerüst. */
    public function grid(?array $availability): array
    {
        $grid = [];
        foreach (self::WEEKDAYS as $key) {
            $day   = $availability[$key] ?? null;
            $fixed = $day['fixed'] ?? null;
            $grid[$key] = [
                'available'    => $day === null ? true : (bool) ($day['available'] ?? false),
                'duration_min' => (int) ($day['duration_min'] ?? 60),
                'second_min'   => (int) ($day['second_min'] ?? 0),
                'fixed'        => is_array($fixed) && ! empty($fixed['type']) ? [
                    'type'  => $fixed['type'],
                    'label' => $fixed['label'] ?? null,
                ] : null,
            ];
        }

        return $grid;
    }

    /** „6 Tage · Laufclub Di · lang So · Do frei“ — ohne Plan ohne den langen Lauf. */
    public function summary(array $days): string
    {
        $on    = array_values(array_filter($days, fn ($d) => $d['available']));
        $parts = [count($on) === 1 ? '1 Tag' : count($on) . ' Tage'];

        foreach ($on as $d) {
            if ($d['fixed']) {
                $parts[] = ($d['fixed']['label'] ?: 'Termin') . ' ' . $d['short'];
            }
        }
        foreach ($on as $d) {
            if (collect($d['parts'] ?? [])->contains('kind', 'long')) {
                $parts[] = 'lang ' . $d['short'];
                break;
            }
        }
        $off = array_values(array_filter($days, fn ($d) => ! $d['available']));
        if ($off && count($off) <= 3) {
            $parts[] = implode(', ', array_column($off, 'short')) . ' frei';
        }

        return implode(' · ', $parts);
    }

    /**
     * Das Gerüst bis zum Rennen mit den geänderten Einstellungen. Null, wenn
     * es sich nicht bauen lässt (dann zeigt die Seite nur die Zeiten).
     */
    private function simulate(User $user, Event $event, array $changes): ?array
    {
        $profile = $user->runnerProfile;
        if (! $profile) {
            return null;
        }

        $original = $profile->getAttributes();
        foreach (array_intersect_key($changes, array_flip(self::PREVIEW_FIELDS)) as $field => $value) {
            $profile->{$field} = $value;
        }

        DB::beginTransaction();
        try {
            $context  = $this->builder->build($user, $event->fresh(), [], CarbonImmutable::parse($event->event_date->toDateString()));
            $skeleton = $context->skeleton;
            $ladder   = $context->longRuns;
        } catch (\Throwable $e) {
            Log::warning('Wochenübersicht: Gerüst ließ sich nicht bauen', ['user_id' => $user->id, 'error' => $e->getMessage()]);

            return null;
        } finally {
            DB::rollBack();
            $profile->setRawAttributes($original, true);
        }

        if (! $skeleton || empty($skeleton['days'])) {
            return null;
        }

        return $this->read($skeleton, $ladder, $event);
    }

    /** Aus dem Gerüst: die Musterwoche, die Zahlen je Woche und die Wirkung bis zum Rennen. */
    private function read(array $skeleton, ?array $ladder, Event $event): array
    {
        $days   = $skeleton['days'];
        $weeks  = [];
        foreach ($days as $date => $day) {
            $weeks[$day['week']][$date] = $day;
        }

        // Musterwoche: die erste volle Woche ab morgen, sonst die erste überhaupt.
        $tomorrow = CarbonImmutable::tomorrow()->toDateString();
        $pick     = null;
        foreach ($weeks as $key => $list) {
            if (count($list) === 7 && array_key_first($list) >= $tomorrow) {
                $pick = $key;
                break;
            }
        }
        $pick ??= array_key_first($weeks);

        $week = [];
        foreach ($weeks[$pick] as $day) {
            $week[$day['weekday']] = $this->parts($day);
        }

        $series = [];
        foreach ($weeks as $key => $list) {
            $period   = $skeleton['periods'][$key] ?? null;
            $series[] = [
                'week'     => $key,
                'monday'   => CarbonImmutable::parse(array_key_first($list))->startOfWeek()->toDateString(),
                'km'       => round(array_sum(array_map(fn ($d) => $this->runKm($d), $list)), 1),
                'phase'    => $period['label'] ?? null,
                'recovery' => ! empty($period['recovery']),
            ];
        }

        $longest = 0.0;
        foreach ($days as $day) {
            foreach ($day['slots'] as $slot) {
                if (($slot['type'] ?? null) === 'long_run') {
                    $longest = max($longest, (float) ($slot['target_km'] ?? 0));
                }
            }
        }

        $sample = $weeks[$pick];
        $counts = [
            'runs'     => $this->count($sample, fn ($s) => in_array($s['type'], TrainingSession::RUN_TYPES, true)),
            'hard'     => $this->count($sample, fn ($s) => ! empty($s['hard']) && in_array($s['type'], TrainingSession::RUN_TYPES, true)),
            'strength' => $this->count($sample, fn ($s) => in_array($s['type'], ['strength', 'core'], true) && empty($s['optional'])),
            'bike'     => $this->count($sample, fn ($s) => $s['type'] === 'cross_training'),
        ];

        $peak = $ladder['peak_km'] ?? null;

        return [
            'week'       => $week,
            'week_label' => 'Woche ab ' . CarbonImmutable::parse(array_key_first($sample))->locale('de')->isoFormat('D. MMMM'),
            'counts'     => $counts,
            'impact'     => [
                'longest_km'     => round($longest ?: (float) ($peak ?? 0), 1),
                'ideal_peak_km'  => isset($ladder['ideal_peak_km']) ? round((float) $ladder['ideal_peak_km'], 1) : null,
                'reachable'      => $ladder['reachable'] ?? null,
                'hard_per_week'  => $counts['hard'],
                'runs_per_week'  => $counts['runs'],
                'series'         => $series,
                'race'           => $event->goal_type === 'open' ? null : $event->name,
            ],
        ];
    }

    /** Teile eines Tages für Säule und Ring: Art und Minuten. */
    private function parts(array $day): array
    {
        $parts = [];
        foreach ($day['slots'] as $slot) {
            $type = $slot['type'] ?? null;
            if (! $type || $type === 'rest' || ! empty($slot['optional'])) {
                continue;
            }
            $kind = match (true) {
                $type === 'race_prep'                    => 'race',
                $type === 'long_run'                     => 'long',
                $type === 'cross_training'               => 'bike',
                in_array($type, ['strength', 'core', 'mobility'], true) => 'strength',
                ! empty($slot['hard'])                   => 'hard',
                default                                  => 'easy',
            };
            $parts[] = [
                'kind'    => $kind,
                'minutes' => (int) round($slot['target_min'] ?? $slot['max_min'] ?? 0),
                'double'  => $slot['double'] ?? null,
            ];
        }

        return $parts;
    }

    private function runKm(array $day): float
    {
        $km = 0.0;
        foreach ($day['slots'] as $slot) {
            if (in_array($slot['type'] ?? null, TrainingSession::RUN_TYPES, true)) {
                $km += (float) ($slot['target_km'] ?? 0);
            }
        }

        return $km;
    }

    private function count(array $days, callable $fn): int
    {
        $n = 0;
        foreach ($days as $day) {
            foreach ($day['slots'] as $slot) {
                if (isset($slot['type']) && $fn($slot)) {
                    $n++;
                }
            }
        }

        return $n;
    }

    /** Was die Sportarten-Karten zeigen — ohne Gerüst, aus dem Profil. */
    public static function sports(?RunnerProfile $profile, ?array $counts, bool $triathlon = false): array
    {
        $vdot      = $profile?->vdotInfo();
        $threshold = $profile?->thresholdDisplay();
        $model     = $profile?->trainingModelOn(CarbonImmutable::today()) ?? 'polarized';
        $equipment = [
            'kettlebell' => 'Kettlebell', 'dumbbells' => 'Hanteln', 'gym' => 'Studio',
            'bodyweight' => 'Körpergewicht', 'band' => 'Band',
        ];
        $level = ['beginner' => 'Anfänger', 'intermediate' => 'Mittel', 'advanced' => 'Fortgeschritten'];

        $gear = collect($profile?->strength_equipment ?? [])
            ->reject(fn ($e) => $e === 'bodyweight')
            ->map(fn ($e) => $equipment[$e] ?? null)->filter()->take(2)->implode(', ');

        $css = $profile?->swim_css_sec;

        $sports = [
            'run' => [
                'on'    => true,
                'title' => $counts ? ($counts['runs'] . '× pro Woche') : 'Tempo und Zonen',
                'line'  => collect([
                    ! empty($threshold['pace']) ? 'Schwelle ' . $threshold['pace'] : null,
                    $model === 'norwegian' ? 'Norwegisch' : '80/20',
                ])->filter()->implode(' · '),
                'vdot'  => $vdot['value'] ?? null,
                'pace'  => $threshold['pace'] ?? null,
                'short' => $counts ? $counts['runs'] . '×' : '',
            ],
            'strength' => [
                'on'    => (bool) $profile?->strength_enabled,
                'title' => $profile?->strength_enabled
                    ? (($profile->strength_days_per_week ?? 2) . '× pro Woche')
                    : 'Aus',
                'line'  => $profile?->strength_enabled
                    ? collect([$level[$profile->strength_experience] ?? null, $gear ?: 'Körpergewicht'])->filter()->implode(' · ')
                    : 'Antippen zum Einschalten',
                'short' => $profile?->strength_enabled ? ($profile->strength_days_per_week ?? 2) . '×' : 'aus',
            ],
            'bike' => [
                'on'    => (bool) $profile?->bike_enabled,
                'title' => $profile?->bike_enabled
                    ? ('bis ' . ($profile->bike_max_per_week ?? 1) . '× zusätzlich')
                    : 'Aus',
                'line'  => $profile?->bike_enabled
                    ? collect([
                        $profile->ftp ? 'FTP ' . $profile->ftp . ' W' : 'ohne FTP',
                        ($profile->bike_season ?? 'winter') === 'winter' ? 'Nov bis März' : 'ganzes Jahr',
                    ])->implode(' · ')
                    : 'Antippen zum Einschalten',
                'short' => $profile?->bike_enabled ? '≤ ' . ($profile->bike_max_per_week ?? 1) . '×' : 'aus',
            ],
            'swim' => [
                'on'    => (bool) $css,
                'title' => $css ? (sprintf('%d:%02d', intdiv($css, 60), $css % 60) . ' /100 m') : 'Tempo fehlt',
                'line'  => 'Für Schwimm-Workouts, nicht im Plan',
                'short' => $css ? sprintf('%d:%02d', intdiv($css, 60), $css % 60) : '–',
            ],
        ];

        // Im Triathlonplan plant der Plan Rad und Schwimmen selbst, egal was
        // die Schalter für den Laufplan sagen (Triathlon T1, 20.12.2026).
        if ($triathlon) {
            $sports['bike'] = array_merge($sports['bike'], [
                'on'    => true,
                'title' => 'im Triathlonplan',
                'line'  => $profile?->ftp ? 'FTP ' . $profile->ftp . ' W' : 'FTP fehlt noch',
                'short' => 'Tri',
            ]);
            $sports['swim']['line'] = 'im Triathlonplan';
        }

        return $sports;
    }

    /** Läuft gerade ein Triathlonplan? Dann gehören Rad und Schwimmen dazu. */
    public static function triathlonPlan(int $userId): bool
    {
        return \App\Models\TrainingPlan::where('user_id', $userId)->where('is_active', true)
            ->whereHas('event', fn ($q) => $q->where('sport', \App\Models\Event::SPORT_TRIATHLON))
            ->exists();
    }

    /**
     * Der Stand rechts in jeder Zeile der Suche auf „Ich“ (Mockup „Suche“):
     * kurz, ohne Modell, nur aus Profil und Konto. Die Zeilen selbst stehen
     * in `useSettingsSearch.js`.
     *
     * @return array<string, string|null>
     */
    public static function searchValues(User $user, ?array $overview): array
    {
        $profile = $user->runnerProfile;
        $short   = fn (array $keys) => collect($keys)
            ->map(fn ($k) => self::SHORT[array_search($k, self::WEEKDAYS, true)] ?? null)
            ->filter()->implode(', ');

        $fixed = collect($overview['days'] ?? [])->firstWhere('fixed');
        $long  = collect($overview['days'] ?? [])
            ->first(fn ($d) => collect($d['parts'] ?? [])->contains(fn ($p) => ($p['kind'] ?? null) === 'long'));
        $css   = $profile?->swim_css_sec;
        $level = ['beginner' => 'Anfänger', 'intermediate' => 'Mittel', 'advanced' => 'Fortgeschritten'];
        $pulse = collect([
            $profile?->threshold_heart_rate ? 'Schwelle ' . $profile->threshold_heart_rate : null,
            $profile?->max_heart_rate ? 'max ' . $profile->max_heart_rate : null,
        ])->filter()->implode(' · ');

        return [
            'week'      => $overview ? self::clock((int) $overview['total_min']) . ' h' : null,
            'fixed'     => $fixed ? $fixed['short'] . ' · ' . ($fixed['fixed']['label'] ?: 'Termin') : 'keiner',
            'long'      => $long['name'] ?? null,
            'threshold' => $profile?->thresholdDisplay()['pace'] ?? null,
            'pulse'     => $pulse ?: 'fehlt',
            'model'     => ($profile?->trainingModelOn(CarbonImmutable::today()) ?? 'polarized') === 'norwegian' ? 'Norwegisch' : '80/20',
            'strength'  => $profile?->strength_enabled ? ($profile->strength_days_per_week ?? 2) . '× pro Woche' : 'aus',
            'strength_level' => $profile?->strength_enabled ? ($level[$profile->strength_experience] ?? null) : null,
            'strength_gear'  => $profile?->strength_enabled ? (string) count($profile->strength_equipment ?? []) : null,
            'bike'      => $profile?->bike_enabled ? 'Ein · bis ' . ($profile->bike_max_per_week ?? 1) . '× pro Woche' : 'aus',
            'ftp'       => $profile?->ftp ? $profile->ftp . ' W' : 'fehlt',
            'bike_season' => ($profile?->bike_season ?? 'winter') === 'winter' ? 'Nov bis März' : 'Ganzes Jahr',
            'bike_days' => $short($profile?->bike_preferred_days ?? []) ?: 'egal',
            'swim'      => $css ? sprintf('%d:%02d /100 m', intdiv($css, 60), $css % 60) : 'fehlt',
            'indoor'    => ($user->intervalsConnection || $user->rouvyConnection) ? 'verbunden' : 'aus',
            'telegram'  => $user->telegram_chat_id !== null ? 'verbunden' : 'aus',
            'calendar'  => $user->calendar_token !== null ? 'an' : 'aus',
            'coach'     => $user->coach?->name,
        ];
    }

    private static function clock(int $minutes): string
    {
        return intdiv($minutes, 60) . ':' . str_pad((string) ($minutes % 60), 2, '0', STR_PAD_LEFT);
    }
}
