<?php

namespace App\Http\Controllers;

use App\Models\TrainingPlan;
use App\Services\Plan\WeekAvailability;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Die Wochenabfrage: passt die kommende Woche zum hinterlegten Raster?
 *
 * Das Wochenraster im Profil ist der Normalfall. Urlaub, Schichtdienst oder
 * ein voller Terminkalender sind Ausnahmen — die gehoerten bisher nirgends
 * hin. Es gab zwar `availability_overrides` je Datum, aber keine Oberflaeche
 * dafuer: die Funktion lag ungenutzt im Frontend und wurde nie aufgerufen.
 */
class WeekAvailabilityController extends Controller
{
    /** Bestaetigen, dass die kommende Woche dem Raster entspricht. */
    public function confirm(): JsonResponse
    {
        $profile = Auth::user()->runnerProfile;
        $profile?->update(['week_check_week' => self::upcomingWeekKey()]);

        return response()->json(['success' => true]);
    }

    /**
     * Die Tage einer Woche zum Eintragen: was gilt (Ausnahme oder Raster).
     * Ohne `week` die nächste Woche ({@see WeekAvailability::firstWeek()}).
     */
    public function show(Request $request): JsonResponse
    {
        $request->validate(['week' => 'nullable|date_format:Y-m-d']);

        $user   = Auth::user();
        $plan   = TrainingPlan::where('user_id', $user->id)->where('is_active', true)->first();
        $monday = self::weekFrom($request->input('week'))
            ?? WeekAvailability::firstWeek();

        return response()->json([
            'week_start' => $monday->toDateString(),
            'label'      => self::weekLabel($monday),
            'first'      => WeekAvailability::firstWeek()->toDateString(),
            'last'       => WeekAvailability::lastWeek()->toDateString(),
            'days'       => WeekAvailability::days($user, $monday, $plan),
            'adjusted'   => WeekAvailability::adjustedWeeks($plan),
            'has_plan'   => $plan !== null,
        ]);
    }

    /**
     * Abweichungen fuer einzelne Tage einer Woche hinterlegen. Sie landen
     * als Ausnahmen am aktiven Plan. Ohne `week` die Woche der
     * Sonntagsfrage; mit `week` eine spaetere Woche (Planseite, „Spätere
     * Wochen“). Steht die Woche schon im Plan, rechnet sie sofort neu;
     * sonst schreibt `plan:write-week` sie am Sonntag davor.
     */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'week'                 => 'nullable|date_format:Y-m-d',
            'days'                 => 'required|array|min:1|max:7',
            'days.*.date'          => 'required|date_format:Y-m-d',
            'days.*.available'     => 'required|boolean',
            'days.*.duration_min'  => 'nullable|integer|min:0|max:300',
        ]);

        $user     = Auth::user();
        $upcoming = self::upcomingWeekStart();
        $start    = $upcoming;

        if (! empty($data['week'])) {
            $start = self::weekFrom($data['week']);
            if (! $start) {
                return response()->json(['error' => 'Diese Woche lässt sich hier nicht eintragen.'], 422);
            }
        }

        $plan = TrainingPlan::where('user_id', $user->id)->where('is_active', true)->first();
        if (! $plan) {
            return response()->json(['error' => 'Kein aktiver Plan vorhanden.'], 422);
        }

        $overrides = WeekAvailability::save(
            $plan, $user->runnerProfile?->weekly_availability ?? [], $start, $data['days'],
        );

        // Die Woche der Sonntagsfrage: beantwortet. Eine spaetere Woche
        // merkt nur vor — der Sonntagslauf liest die Ausnahmen ohnehin.
        $asked = $start->equalTo($upcoming);
        $plan->update($asked
            ? ['availability_overrides' => $overrides ?: null, 'needs_plan_update' => true]
            : ['availability_overrides' => $overrides ?: null]);
        if ($asked) {
            $user->runnerProfile?->update(['week_check_week' => self::upcomingWeekKey()]);
        }

        // Steht die Woche schon im Plan, rechnet sie sofort neu, nur sie
        // (Jan, 14.12.2026: „Das versteht der User sonst nicht“). Sonst
        // stünden bis zum Sonntag Einheiten an Tagen, die gerade gesperrt
        // wurden. Passt die Woche schon, fragt der Job kein Modell. Zählt
        // nicht zu den drei von „Plan aktualisieren“. Die Verzögerung fasst
        // schnelles Nachbessern zu einem Lauf zusammen.
        $replanning = self::weekIsPlanned($plan, $start)
            && \App\Jobs\RegeneratePlanJob::request(
                $user->id, \App\Jobs\RegeneratePlanJob::REASON_AVAILABILITY, 20, $start->toDateString(),
            );

        return response()->json([
            'success'    => true,
            'overrides'  => $overrides,
            'adjusted'   => WeekAvailability::adjustedWeeks($plan->fresh()),
            'replanning' => $replanning,
            // Eine noch nicht geplante Woche schreibt der Sonntagslauf davor.
            'planned_on' => $replanning ? null : $start->subDay()->toDateString(),
        ]);
    }

    /** Stehen in dieser Woche schon geplante Einheiten des aktiven Plans? */
    private static function weekIsPlanned(TrainingPlan $plan, CarbonImmutable $monday): bool
    {
        return \App\Models\TrainingSession::where('training_plan_id', $plan->id)
            ->where('status', 'planned')
            ->whereDate('planned_date', '>=', $monday->max(CarbonImmutable::today())->toDateString())
            ->whereDate('planned_date', '<=', $monday->addDays(6)->toDateString())
            ->exists();
    }

    /**
     * Der Montag zu einem Datum, wenn die Woche eintragbar ist: die Woche der
     * Sonntagsfrage oder eine von „Spätere Wochen“.
     */
    private static function weekFrom(?string $date): ?CarbonImmutable
    {
        if (! $date) {
            return null;
        }

        $monday = CarbonImmutable::parse($date)->startOfWeek();
        if ($monday->equalTo(self::upcomingWeekStart())) {
            return $monday;
        }

        return $monday->betweenIncluded(WeekAvailability::firstWeek(), WeekAvailability::lastWeek())
            ? $monday
            : null;
    }

    /** „21.–27. Dez.“, über den Monat „28. Dez. – 3. Jan.“ */
    public static function weekLabel(CarbonImmutable $monday): string
    {
        $sunday = $monday->addDays(6);
        if ($monday->month === $sunday->month) {
            return $monday->format('j.') . '–' . $sunday->locale('de')->isoFormat('D. MMM');
        }

        return $monday->locale('de')->isoFormat('D. MMM') . ' – ' . $sunday->locale('de')->isoFormat('D. MMM');
    }

    /** @see WeekAvailability::matchesGrid() */
    public static function matchesGrid(array $weekly, CarbonImmutable $date, array $override): bool
    {
        return WeekAvailability::matchesGrid($weekly, $date, $override);
    }

    /**
     * Ab Sonntag geht es um die naechste Woche, davor um die laufende.
     * Am Sonntag plant man den Montag, nicht den Tag selbst.
     */
    public static function upcomingWeekStart(): CarbonImmutable
    {
        $today = CarbonImmutable::today();

        return $today->isSunday()
            ? $today->addDay()->startOfWeek()
            : $today->startOfWeek();
    }

    public static function upcomingWeekKey(): string
    {
        return self::upcomingWeekStart()->format('o-\WW');
    }

    /** Ab dieser Stunde steht die Sonntagsfrage mit Vorschau da (Jan, 02.01.2027). */
    public const PREVIEW_SUNDAY_HOUR = 15;

    /**
     * Steht die Abfrage an? Sonntag und Montag, einmal je Woche. Mit
     * Vorschau am Sonntag erst ab 15 Uhr, wenn auch die Push kommt.
     */
    public static function isDue(?\App\Models\RunnerProfile $profile, bool $preview = false): bool
    {
        $today = CarbonImmutable::today();
        if (! $today->isSunday() && ! $today->isMonday()) {
            return false;
        }
        if ($preview && $today->isSunday() && now()->hour < self::PREVIEW_SUNDAY_HOUR) {
            return false;
        }

        return ($profile?->week_check_week) !== self::upcomingWeekKey();
    }
}
