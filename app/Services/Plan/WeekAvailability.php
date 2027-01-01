<?php

namespace App\Services\Plan;

use App\Models\TrainingPlan;
use App\Models\User;
use Carbon\CarbonImmutable;

/**
 * Die Verfügbarkeit einer bestimmten Woche: Tagesausnahmen am aktiven Plan
 * (`training_plans.availability_overrides`), sonst das Wochenraster.
 *
 * Zwei Wege schreiben hier hinein: die Sonntagsfrage „Deine Woche“ (die
 * kommende Woche) und seit 08.12.2026 „Spätere Wochen“ auf der Planseite
 * (Jan: Weihnachten schon vorher eintragen). Eingetragen wird nur; den Plan
 * schreibt erst der Sonntagslauf (`plan:write-week`) für die Woche, die er
 * gerade baut — eine Eingabe für eine spätere Woche löst keinen Neubau aus.
 *
 * Die Ausnahmen hängen am Plan, und jeder Neubau legt einen neuen an:
 * {@see carryOver()} nimmt sie mit. Bis 08.12.2026 gingen sie beim ersten
 * Neubau verloren, also auch die Sonntagsantwort beim nächsten Neubau in
 * derselben Woche.
 */
class WeekAvailability
{
    /** So weit voraus lässt sich eine Woche eintragen. */
    public const MAX_WEEKS_AHEAD = 26;

    private const ISO_KEYS = [1 => 'monday', 2 => 'tuesday', 3 => 'wednesday', 4 => 'thursday',
                              5 => 'friday', 6 => 'saturday', 7 => 'sunday'];

    /**
     * Die erste Woche, die „Spätere Wochen“ anbietet: die nächste. Die
     * laufende schreibt kein Sonntagslauf mehr — für sie ist der Coach da
     * („Donnerstag habe ich keine Zeit“). Am Sonntag ist das die Woche, nach
     * der die Sonntagsfrage gerade fragt.
     */
    public static function firstWeek(): CarbonImmutable
    {
        return CarbonImmutable::today()->startOfWeek()->addWeek();
    }

    public static function lastWeek(): CarbonImmutable
    {
        return self::firstWeek()->addWeeks(self::MAX_WEEKS_AHEAD - 1);
    }

    /**
     * Die sieben Tage einer Woche, wie sie gelten: eine eingetragene
     * Ausnahme, sonst das Raster. `changed` = weicht vom Raster ab.
     *
     * `fixed` ist der Name des festen Termins (nur mit Namen), `fixed_kind`
     * seine Art (`interval`, `tempo_run` …), auch ohne Namen — damit die
     * Regler je Tag (seit 01.01.2027) jeden Termin benennen können.
     *
     * @return list<array{date: string, label: string, available: bool, duration_min: int, fixed: ?string, fixed_kind: ?string, changed: bool, grid: array{available: bool, duration_min: int}}>
     */
    public static function days(User $user, CarbonImmutable $monday, ?TrainingPlan $plan = null): array
    {
        $weekly    = $user->runnerProfile?->weekly_availability ?? [];
        $overrides = ($plan ?? $user->activeTrainingPlan)?->availability_overrides ?? [];

        $days = [];
        for ($i = 0; $i < 7; $i++) {
            $date     = $monday->addDays($i);
            $key      = $date->toDateString();
            $slot     = $weekly[self::ISO_KEYS[$date->isoWeekday()]] ?? null;
            $override = is_array($overrides[$key] ?? null) ? $overrides[$key] : null;

            $available = $override
                ? (bool) ($override['available'] ?? true)
                : (bool) ($slot['available'] ?? false);
            $duration = $override
                ? (int) ($override['duration_min'] ?? ($slot['duration_min'] ?? 0))
                : (int) ($slot['duration_min'] ?? 0);

            // Ob der Termin gilt, sagt nur FixedAppointment::on(). Hier zählt
            // das Raster samt Absage des Coaches (`fixed_off`), nicht ob der
            // Tag diese Woche frei ist: dann „fällt der Termin aus“.
            $appointment = FixedAppointment::on(
                $weekly,
                ! empty($override['fixed_off']) ? [$key => $override] : [],
                $date,
            );

            $days[] = [
                'date'         => $key,
                'label'        => $date->locale('de')->isoFormat('dd, D. MMM'),
                'available'    => $available,
                'duration_min' => $available ? $duration : 0,
                'fixed'        => $appointment ? ($slot['fixed']['label'] ?? null) : null,
                'fixed_kind'   => $appointment['type'] ?? null,
                'changed'      => $override !== null,
                // Das Raster des Tages, damit das Blatt zurücksetzen kann.
                'grid'         => [
                    'available'    => (bool) ($slot['available'] ?? false),
                    'duration_min' => ($slot['available'] ?? false) ? (int) ($slot['duration_min'] ?? 0) : 0,
                ],
            ];
        }

        return $days;
    }

    /**
     * Ausnahmen einer Woche eintragen. Ein Tag, der dem Raster gleicht, ist
     * keine Ausnahme (sonst fiele der feste Termin aus, gemeldet 15.11.2026).
     * Hat der Coach an dem Tag nur den festen Termin abgesagt (`fixed_off`)
     * und der Tag bleibt verfügbar, bleibt die Absage stehen.
     *
     * @param  list<array{date: string, available: bool, duration_min?: ?int}>  $days
     * @return array<string, mixed>  die neuen Ausnahmen des Plans
     */
    public static function save(TrainingPlan $plan, array $weekly, CarbonImmutable $monday, array $days): array
    {
        $end       = $monday->addDays(6);
        $overrides = $plan->availability_overrides ?? [];

        foreach ($days as $day) {
            $date = CarbonImmutable::parse($day['date']);

            // Nur diese Woche — sonst liessen sich beliebige Tage über
            // diesen Weg umschreiben.
            if ($date->lt($monday) || $date->gt($end)) {
                continue;
            }

            $override = [
                'available'    => (bool) $day['available'],
                'duration_min' => $day['available'] ? (int) ($day['duration_min'] ?? 60) : 0,
            ];

            $before = $overrides[$day['date']] ?? null;
            if ($override['available'] && is_array($before) && ! empty($before['fixed_off'])) {
                $override['fixed_off'] = true;
            }

            if (empty($override['fixed_off']) && self::matchesGrid($weekly, $date, $override)) {
                unset($overrides[$day['date']]);
            } else {
                $overrides[$day['date']] = $override;
            }
        }

        return $overrides;
    }

    /**
     * Die Wochen ab {@see firstWeek()}, für die schon etwas eingetragen ist
     * (Montage, Y-m-d), damit das Blatt sie kennzeichnen kann.
     *
     * @return list<string>
     */
    public static function adjustedWeeks(?TrainingPlan $plan): array
    {
        $first = self::firstWeek();

        return collect(array_keys($plan?->availability_overrides ?? []))
            ->map(fn ($d) => CarbonImmutable::parse($d)->startOfWeek())
            ->filter(fn ($m) => $m->gte($first))
            ->map(fn ($m) => $m->toDateString())
            ->unique()->sort()->values()->all();
    }

    /**
     * Die Ausnahmen der alten Pläne für den neuen: ab dem Montag der
     * laufenden Woche, der zuletzt angelegte Plan gewinnt. Gelesen wird im
     * Moment des Umschreibens, damit eine Eingabe während des Modellaufrufs
     * nicht verloren geht.
     *
     * @param  iterable<int>  $planIds
     * @return array<string, mixed>|null
     */
    public static function carryOver(iterable $planIds): ?array
    {
        $from   = CarbonImmutable::today()->startOfWeek()->toDateString();
        $merged = [];

        TrainingPlan::whereIn('id', collect($planIds)->all())
            ->orderBy('id')
            ->get(['id', 'availability_overrides'])
            ->each(function (TrainingPlan $plan) use (&$merged, $from) {
                foreach ($plan->availability_overrides ?? [] as $date => $override) {
                    if ($date >= $from) {
                        $merged[$date] = $override;
                    }
                }
            });

        ksort($merged);

        return $merged ?: null;
    }

    /**
     * Gleicht der Tag dem Wochenraster? Ohne Raster gibt es nichts zu
     * vergleichen, dann gilt jede Angabe als Ausnahme.
     *
     * @param  array<string, mixed>  $weekly
     * @param  array{available: bool, duration_min: int}  $override
     */
    public static function matchesGrid(array $weekly, CarbonImmutable $date, array $override): bool
    {
        $slot = $weekly[strtolower($date->englishDayOfWeek)] ?? null;
        if (! is_array($slot)) {
            return false;
        }

        $available = (bool) ($slot['available'] ?? false);
        if ($available !== $override['available']) {
            return false;
        }

        return ! $available || (int) ($slot['duration_min'] ?? 0) === $override['duration_min'];
    }
}
