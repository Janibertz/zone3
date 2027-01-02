<?php

namespace App\Services;

use App\Services\Plan\RaceRecovery;
use App\Models\Activity;
use App\Models\Event;
use App\Models\TrainingPlan;
use App\Models\TrainingSession;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;
use App\Services\PaceFormat;
use App\Services\Run\RunWorkouts;

/**
 * Sammelt den Kontext für die Planerstellung.
 *
 * Beide Jobs — die erste Erstellung und die Neuberechnung — hatten diese
 * ~150 Zeilen jeweils als eigene Kopie. Die Kopien waren bereits
 * auseinandergelaufen: einer lud die Aktivitäten mit allen Spalten inklusive
 * Streckenverlauf, der andere nur die Zusammenfassung. Solche Unterschiede
 * fallen niemandem auf, solange es zwei Stellen gibt.
 */
class PlanContextBuilder
{
    public function __construct(
        private readonly TrainingLoadService $trainingLoad,
        private readonly WeeklyPatternService $pattern,
        private readonly PlanInterviewService $interviews,
        private readonly GarminHealthSummary $garmin,
        private readonly ReturnToRunService $returnToRun,
        private readonly TrainingPaceService $paces,
        private readonly WeeklyVolumeService $volume,
        private readonly LongRunPlanService $longRuns,
        private readonly IntensityDistributionService $intensity,
        private readonly FatigueCheck $fatigue,
        private readonly RaceRecovery $raceRecovery,
    ) {}

    /**
     * Der längste verfügbare Tag der Woche. Er begrenzt, wie lang der lange
     * Lauf überhaupt werden kann — wer sonntags drei Stunden hat, kann eine
     * andere Leiter steigen als wer eine hat.
     */
    private function longestDayBudget(?array $availability): ?int
    {
        if (! $availability) {
            return null;
        }

        $minutes = collect($availability)
            ->filter(fn ($d) => ($d['available'] ?? false))
            ->map(fn ($d) => (int) ($d['duration_min'] ?? 0))
            ->max();

        return $minutes > 0 ? $minutes : null;
    }

    /** Die Leiter der langen Läufe aus den Eingaben, die der Plan benutzt. */
    private function ladder(Event $event, array $volume, ?array $paces, ?array $availability, CarbonImmutable $from): ?array
    {
        return $this->longRuns->forEvent(
            $event,
            $volume,
            $this->planningPace($volume, $paces),
            $this->longestDayBudget($availability),
            $from,
        );
    }

    /**
     * Das Tempo, mit dem Leiter und Gerüst Kilometer in Minuten umrechnen:
     * die Pace des langen Laufs aus dem VDOT. Ohne VDOT gibt es keins — außer
     * für ein neues Konto mit angegebenem Startumfang, sonst ließe sich
     * dessen Deckel nicht anwenden ({@see WeeklyVolumeService::STATED_PACE_SEC}).
     */
    private function planningPace(array $volume, ?array $paces): ?int
    {
        return $paces['long_sec']
            ?? (! empty($volume['stated']) ? WeeklyVolumeService::STATED_PACE_SEC : null);
    }

    /**
     * Dieselbe Leiter für alle, die wissen müssen, wohin der Plan bis zum
     * Rennen kommt, ohne ein Gerüst zu bauen — die Zielprüfung fragt hier.
     *
     * Die Eingaben sind genau die von {@see build()}: Umfang mit der Korrektur
     * aus dem Interview, Pace des langen Laufs aus dem VDOT, längster Tag der
     * Woche, gerechnet ab dem ersten Plantag. Eine zweite Rechnung daneben
     * wäre wieder eine zweite Wahrheit über dasselbe Rennen. Liest nur:
     * eine vorgezogene Entlastung ({@see pullRecoveryForward()}) setzt nur
     * der Planbau.
     *
     * @return array{peak_km: float, ideal_peak_km: float, free_peak_km: float, reachable: bool, day_budget_min: int|null}|null
     */
    public function longRunLadder(User $user, Event $event, ?CarbonImmutable $today = null): ?array
    {
        $today        = $today ?? CarbonImmutable::today();
        $availability = $user->runnerProfile?->weekly_availability;
        $vdot         = $user->runnerProfile?->vdotInfo();
        $paces        = $this->paces->forEvent($event, $vdot['value'] ?? null, $vdot['label'] ?? null);
        $volume       = $this->volumeFor($user, $event, $today);

        $ladder = $this->ladder($event, $volume, $paces, $availability, $event->planStartsOn());

        return $ladder ? $ladder + ['day_budget_min' => $this->longestDayBudget($availability)] : null;
    }

    /**
     * Der Wochenumfang, mit dem Gerüst und Leiter rechnen: gemessen, mit der
     * Steigerung der Stufe am Rennen ({@see PeriodizationService::stepPct()},
     * nur mit Vorschau, sonst 8 %) und der Korrektur aus dem Interview.
     * `$step` rechnet eine andere Stufe durch ({@see \App\Services\Plan\VolumeCurve}).
     */
    public function volumeFor(User $user, Event $event, ?CarbonImmutable $today = null, ?string $step = null, ?array $interview = null): array
    {
        $volume = $this->applyInterviewToVolume(
            $this->volume->forUser($user->id, $today ?? CarbonImmutable::today(), PeriodizationService::stepPct($event, $step)),
            $interview ?? $this->interviews->forPlan($user),
        );

        // Den Startumfang hat der Athlet auf „Dein Plan steht“ gewählt (nur
        // mit Vorschau): er gilt statt des gemessenen für die ersten Wochen.
        $start = \App\Services\Plan\StartWeek::baseFor($event, $event->planStartsOn()->max($today ?? CarbonImmutable::today())->startOfWeek(), $step);
        if ($start !== null) {
            $volume['next_week_max'] = $start;
            $volume['start_week']    = true;
        }

        return $volume;
    }

    /** Das Tempo, mit dem der Plan Kilometer in Minuten umrechnet, oder null. */
    public function planningPaceFor(User $user, Event $event, array $volume): ?int
    {
        $vdot  = $user->runnerProfile?->vdotInfo();
        $paces = $this->paces->forEvent($event, $vdot['value'] ?? null, $vdot['label'] ?? null);

        return $this->planningPace($volume, $paces);
    }

    /**
     * Die Wiedereinstiegs-Stufe, mit der dieser Plan gebaut wird, oder null.
     *
     * Ein Wiedereinstieg gehört in einen laufenden Plan, den Krankheit oder
     * Verletzung unterbrochen hat (Entscheidung von Jan, 30.10.2026). Jans
     * Plan startete am 30.11.; das Gerüst sah am 30.10. „verletzt am 26.10."
     * und schrieb Stufe 1 bis 4 in die erste Dezemberwoche. Eine Pause vor
     * dem Start fängt die Grundlage mit ihrem niedrigen Umfang ab, nicht die
     * Leiter. Eine Lauflücke ohne Krankheit ist seit 05.12.2026 gar kein
     * Wiedereinstieg mehr ({@see ReturnToRunService}).
     */
    private function comeback(User $user, Event $event, array $wellbeing, array $finalized): ?array
    {
        if ($event->planStartsOn()->gt(CarbonImmutable::today())) {
            return null;
        }

        return $this->returnToRun->forPlan($user, $wellbeing, $finalized);
    }

    /**
     * Plant der Plan gerade einen Wiedereinstieg (Krankheit, Verletzung,
     * Erschöpfung, anhaltend schlechte Tagesform)? Dieselbe Rechnung wie in
     * {@see build()} — gefragt von der Wochenantwort ({@see \App\Models\WeekFeeling}).
     */
    public function inComeback(User $user, Event $event): bool
    {
        return $this->comeback($user, $event, $this->wellbeing($user), $this->finalizedSessions($user, $event)) !== null;
    }

    /**
     * Auf welche Krankheit dieser Plan gerade eingestellt sein muss
     * (`sick:2026-12-03`), oder null: keine, Leiter durch, abgeschlossen
     * oder der Plan startet erst.
     *
     * `plan:auto-update` vergleicht das jeden Morgen mit dem Stand, auf dem
     * der Plan zuletzt gebaut wurde (`runner_profiles.plan_comeback_key`).
     * Dieselbe Rechnung wie in {@see build()}, damit beide nie
     * auseinanderlaufen.
     */
    public function comebackKey(User $user, Event $event): ?string
    {
        return $this->comeback($user, $event, $this->wellbeing($user), $this->finalizedSessions($user, $event))['key'] ?? null;
    }

    /**
     * @param  CarbonImmutable|null  $through  Das Fenster reicht mindestens bis
     *         hierher (ein Sonntag, höchstens der Renntag): eine Woche, die
     *         schon im Plan steht und neu gerechnet wird ({@see \App\Jobs\RegeneratePlanJob}).
     * @param  bool  $persist  false = nur nachrechnen (Wochenvorschau): nichts
     *         wird gespeichert, auch keine vorgezogene Entlastung.
     */
    public function build(User $user, Event $event, array $availabilityOverrides = [], ?CarbonImmutable $through = null, bool $persist = true): PlanContext
    {
        // Vor dem Planstart steht nichts im Plan. Was gelaufen WURDE (Umfang,
        // Intensität, Wiedereinstieg), misst weiter bis heute — die Wochen
        // bis zum Start sind noch nicht gelaufen und wären sonst null.
        $today      = CarbonImmutable::today();
        $windowFrom = $event->planStartsOn();
        $windowTo   = $windowFrom->addDays($event->planWindowDays() - 1);

        if ($through) {
            $race     = CarbonImmutable::parse($event->event_date->toDateString());
            $through  = $through->startOfDay()->min($race);
            $windowTo = $windowTo->max($through);
        }

        // Eine Trainingspause sperrt ihre Tage wie eine Absage in der
        // Wochenabfrage. Sonst schrieb die nächste Neuberechnung (spätestens
        // sonntags) Einheiten in die Pause hinein, die der Coach gerade
        // übersprungen hatte.
        $pausedUntil = $user->runnerProfile?->training_paused_until;
        if ($pausedUntil && $user->runnerProfile->isPausedOn($windowFrom)) {
            for ($d = $windowFrom; $d->lte($pausedUntil) && $d->lte($windowTo); $d = $d->addDay()) {
                $availabilityOverrides[$d->toDateString()] = ['available' => false, 'duration_min' => 0];
            }
        }

        $finalized = $this->finalizedSessions($user, $event);
        $pinned    = $this->pinnedSessions($user, $event);
        $wellbeing = $this->wellbeing($user);

        // Ob der Athlet gerade wieder einsteigt, entscheidet eine Stelle für
        // alle: das Gerüst legt danach die Einheiten fest, und der Prompt
        // beschreibt dieselbe Stufe. Vorher hatte jede Seite ihre eigene
        // Erkennung — und beide widersprachen sich im selben Prompt.
        $comeback = $this->comeback($user, $event, $wellbeing, $finalized);

        // Sieht die letzte Woche nach Ermüdung aus, wird die kommende zur
        // Entlastung — vor der Leiter und dem Gerüst, die beide über
        // PeriodizationService::forWeek() daran hängen.
        $this->pullRecoveryForward($user, $event, $windowFrom, $today, $persist);

        $availability = $user->runnerProfile?->weekly_availability;
        $vdot         = $user->runnerProfile?->vdotInfo();
        $paces        = $this->paces->forEvent($event, $vdot['value'] ?? null, $vdot['label'] ?? null);
        $interview    = $this->interviews->forPlan($user);
        $volume       = $this->volumeFor($user, $event, $today, interview: $interview);

        // Die langen Läufe stehen vor dem Wochengerüst fest — sie sind der
        // Grund, warum der Plan überhaupt so aussieht, wie er aussieht, und
        // nicht das Ergebnis dessen, was am Sonntag noch übrig ist.
        $longRuns = $this->ladder($event, $volume, $paces, $availability, $windowFrom);

        $context = new PlanContext(
            event:                 $event,
            windowFrom:            $windowFrom,
            windowTo:              $windowTo,
            profile:               $this->profile($user),
            recentActivities:      $this->recentActivities($user),
            wellbeing:             $wellbeing,
            sessionRatings:        $this->sessionRatings($user),
            weeklyAvailability:    $availability,
            availabilityOverrides: $availabilityOverrides,
            trainingLoad:          $this->trainingLoad->calculate($user->id),
            pastPlanResults:       $this->pastPlanResults($user),
            otherEvents:           $this->otherEvents($user, $event, $windowTo),
            // Das Gespraech vor dem Block. Die strukturierten Folgen
            // (Wochenraster, Rennbilanz) hat `PlanInterviewService::apply()`
            // schon geschrieben — hier kommt nur noch, womit das Geruest und
            // der Prompt rechnen: Ausrichtung und Umfangsfaktor.
            interview:             $interview,
            finalizedSessions:     $finalized,
            followUpGoal:          $this->followUpGoal($user, $event),
            coachNotes:            \App\Services\Coach\CoachMemory::forPrompts($user),
            comeback:              $comeback,
            pinnedSessions:        $pinned,
            crossTraining:         $this->crossTraining($user),
            paces:                 $paces,
            volume:                $volume,
            longRuns:              $longRuns,
            intensity:             $this->intensity->forUser($user->id, $vdot['value'] ?? null, $today, $user->runnerProfile?->trainingModelOn($windowFrom) ?? 'polarized'),
        );

        // Gerüst und Garmin-Zusammenfassung bauen auf dem Rest auf.
        $skeleton = $this->pattern->build(
            $event,
            $windowFrom,
            $windowTo,
            $availability,
            $availabilityOverrides,
            $context->blockedDates(),
            $comeback,
            $longRuns,
            // Der Umfangsdeckel gehoert ins Geruest, nicht nur in den
            // Prompt: sonst belegt das Geruest die Tage nach
            // Verfuegbarkeit und der Deckel daneben ist unerfuellbar.
            $volume,
            $this->planningPace($volume, $paces),
            // Rennen im Fenster gehören INS Gerüst, nicht nur in den
            // Prompt. Standen sie nur dort, lieferte das Modell den
            // verlangten Ruhetag — und der Validator ersetzte ihn durch
            // die Einheit, die im Gerüst stand. Am Renntag stand dann ein
            // Tempolauf.
            //
            // `races()` und nicht `otherEvents`: letzteres lässt das
            // Zielrennen dieses Plans aus, und genau dort stand zuletzt
            // ein „Langer Lauf" am Marathon-Renntag.
            $this->races($user, $event, $windowTo),
            $this->trainingModel($user, $windowFrom, $paces),
            // Rad/Zwift: welche lockeren Läufe und welches Intervall
            // aufs Rad wandern, entscheidet das Gerüst — nicht der Prompt.
            \App\Services\Bike\BikeSchedule::settingsFor($user->runnerProfile),
            // Kraft so oft, wie der Athlet sie eingestellt hat.
            [
                'enabled'       => (bool) $user->runnerProfile?->strength_enabled,
                'days_per_week' => $user->runnerProfile?->strength_days_per_week ?? 2,
            ],
            // Erholung nach einem Rennen — auch nach einem, das vor dem
            // Fenster lag (das Zielrennen des letzten Plans).
            $this->raceRecovery->forWindow($user, $windowFrom, $windowTo, $today),
            $this->weekSoFar($user, $windowFrom),
            // Der Kennenlernlauf am ersten Tag des ersten Plans — ob und ab
            // wann, sagt IntroRun; welcher Tag es wird, das Gerüst.
            app(\App\Services\Plan\IntroRun::class)->forPlan($user, $event, $windowFrom, $windowTo, $comeback),
        );

        // Die Paces reisen mit dem Gerüst in den Validator: dort entsteht der
        // Ablauf jeder Einheit aus dem Katalog (RunWorkouts).
        $skeleton['paces'] = $paces;
        $this->rampRacePace($skeleton, $event, $paces);
        // Rotation und Hang: was zuletzt lief, faellt aus der Auswahl, und
        // ohne Hang gibt es keine Bergeinheiten (RunWorkouts::fresh/filter).
        $skeleton['workout_history'] = $this->workoutHistory($user, $windowFrom);
        $skeleton['hills']           = (bool) ($user->runnerProfile?->hills_available ?? true);
        // Kraft: der Validator nimmt nur Übungen, für die das Equipment da ist.
        $skeleton['strength']        = [
            'equipment'  => $user->runnerProfile?->strength_equipment ?? [],
            'experience' => $user->runnerProfile?->strength_experience,
        ];

        return $context->with(
            skeleton:   $skeleton,
            garminText: ! $user->receivesHealthMetrics()
                ? null
                : $this->garmin->toPromptSection($this->garmin->forUser($user->id, $windowFrom)),
        );
    }

    /**
     * Baustein → letztes Datum, aus den drei Wochen vor dem Fenster. Was
     * ausgelassen oder verpasst wurde, zählt nicht: es lief ja nicht.
     *
     * @return array<string,string>
     */
    private function workoutHistory(User $user, CarbonImmutable $windowFrom): array
    {
        return TrainingSession::where('user_id', $user->id)
            ->whereNotNull('workout_variant')
            ->whereNotIn('status', TrainingSession::DROPPED)
            ->whereDate('planned_date', '>=', $windowFrom->subDays(RunWorkouts::ROTATION_DAYS)->toDateString())
            ->whereDate('planned_date', '<', $windowFrom->toDateString())
            ->get(['workout_variant', 'planned_date'])
            ->groupBy('workout_variant')
            ->map(fn ($rows) => $rows->max(fn ($r) => $r->planned_date->toDateString()))
            ->all();
    }

    /** Pulsdeckel der Sub-Schwelle: so viele Schläge unter der Schwellen-HF. */
    private const SUB_THRESHOLD_HR_MARGIN = 5;

    /**
     * Das Trainingsmodell für dieses Fenster — mit den Zahlen, die das
     * norwegische Modell zur Kontrolle braucht. Ohne Laktatmessgerät
     * steuert der Athlet die Sub-Schwelle über die Pace (T + 5–15 s) und
     * einen Pulsdeckel knapp unter der Schwellen-HF.
     *
     * Es zählt das Modell am ersten Tag des Fensters: ein Wechsel wartet bis
     * zum nächsten Montag, und der Sonntagsplan beginnt genau dort.
     */
    private function trainingModel(User $user, CarbonImmutable $windowFrom, ?array $paces): array
    {
        $profile = $user->runnerProfile;
        $name    = $profile?->trainingModelOn($windowFrom) ?? 'polarized';

        if ($name !== 'norwegian') {
            return ['name' => $name];
        }

        $lthr = (int) ($profile?->threshold_heart_rate ?? 0);

        return [
            'name'      => 'norwegian',
            'threshold' => $paces['threshold'] ?? null,
            'sub_pace'  => $paces['sub_threshold'] ?? null,
            'hr_max'    => $lthr > 0 ? $lthr - self::SUB_THRESHOLD_HR_MARGIN : null,
        ];
    }

    /**
     * Die letzten Läufe — und zwar nur Läufe.
     *
     * Vorher stand hier jede Aktivität: Radfahrten mit „Pace 2:28 min/km",
     * Spaziergänge mit 13:20 und GPS-Fehlstarts über 0,01 km. Aus dieser
     * Liste sollte das Modell die Form ablesen. Es sah einen Athleten, der
     * mal 2:28 und mal 13:20 pro Kilometer läuft.
     */
    private function recentActivities(User $user): array
    {
        return $user->activities()
            ->runs()
            ->where('distance', '>=', 1000)
            ->where('start_date', '>=', now()->subWeeks(4))
            ->orderByDesc('start_date')
            ->limit(20)
            ->get(Activity::SUMMARY_COLUMNS)
            ->map(fn ($a) => [
                'date'         => $a->start_date?->format('Y-m-d') ?? '',
                'name'         => $a->name,
                'distance_km'  => round($a->distance / 1000, 2),
                'duration_min' => (int) round($a->moving_time / 60),
                'pace'         => $a->average_speed > 0 ? $this->formatPace($a->average_speed) : null,
                'avg_hr'       => $a->average_heartrate ? (int) $a->average_heartrate : null,
            ])
            ->toArray();
    }

    /**
     * Alles andere als Laufen, zusammengefasst. Es ersetzt keine Laufeinheit,
     * kostet aber Zeit und Erholung — der Coach soll es sehen, ohne es für
     * Lauftempo zu halten.
     *
     * @return array<string, array{count: int, minutes: int}>
     */
    private function crossTraining(User $user): array
    {
        return $user->activities()
            ->where('type', '!=', 'Run')
            ->where('start_date', '>=', now()->subWeeks(4))
            ->where('moving_time', '>=', 600)
            ->get(['id', 'type', 'moving_time'])
            ->groupBy('type')
            ->map(fn ($rows) => [
                'count'   => $rows->count(),
                'minutes' => (int) round($rows->sum('moving_time') / 60),
            ])
            ->toArray();
    }

    /**
     * Die nächste Woche zur Entlastung machen, wenn FatigueCheck es verlangt
     * (Entscheidung von Jan, 30.10.2026). Nur in einem laufenden Plan, nicht
     * in Taper, Rennwoche oder der Woche des längsten Laufs, nicht wenn die
     * Woche ohnehin Entlastung ist, und höchstens einmal in vier Wochen.
     * Gespeichert, damit eine Neuberechnung mitten in der Woche sie nicht
     * wieder zurücknimmt, sobald die Werte sich erholen.
     */
    private function pullRecoveryForward(User $user, Event $event, CarbonImmutable $windowFrom, CarbonImmutable $today, bool $persist = true): void
    {
        if ($windowFrom->gt($today->addDays(7))) {
            return;
        }

        $week = $windowFrom->isMonday() ? $windowFrom : $windowFrom->next(CarbonImmutable::MONDAY);

        $last = $event->early_recovery_week
            ? CarbonImmutable::parse($event->early_recovery_week->toDateString())
            : null;
        if ($last && $last->gt($week->subWeeks(PeriodizationService::RECOVERY_EVERY))) {
            return;
        }

        $periods = app(PeriodizationService::class);
        $period  = $periods->forWeek($event, $week);
        $peak    = PeriodizationService::peakWeek(
            CarbonImmutable::parse($event->event_date->toDateString()),
            LongRunPlanService::taperDays($event->race_distance),
        );

        if ($period['recovery'] || ! in_array($period['phase'], ['base', 'build', 'peak'], true) || $week->eq($peak)) {
            return;
        }

        $signals = $this->fatigue->signals($user, $today);
        if (count($signals) < FatigueCheck::SIGNALS_NEEDED) {
            return;
        }

        // Die Wochenvorschau (WeekPreview) rechnet nur nach: sie setzt die
        // Entlastung an ihrer Kopie des Ziels und speichert nichts.
        if (! $persist) {
            $event->setAttribute('early_recovery_week', $week->toDateString());

            return;
        }

        $event->update(['early_recovery_week' => $week->toDateString()]);
        Log::info('Entlastung vorgezogen', ['event_id' => $event->id, 'week' => $week->toDateString(), 'signals' => $signals]);
    }

    private function wellbeing(User $user): array
    {
        return $user->wellbeingEntries()
            ->where('date', '>=', now()->subDays(14)->toDateString())
            ->orderByDesc('date')
            ->limit(14)
            ->get()
            ->map(fn ($w) => [
                'date'       => $w->date->format('Y-m-d'),
                'energy'     => $w->energy_level,
                'sleep'      => $w->sleep_quality,
                'soreness'   => $w->muscle_soreness,
                'stress'     => $w->stress_level,
                'is_sick'    => $w->is_sick,
                'is_injured' => $w->is_injured,
            ])
            ->toArray();
    }

    private function profile(User $user): ?array
    {
        $rp = $user->runnerProfile;
        if (! $rp) {
            return null;
        }

        return [
            'threshold_pace' => PaceFormat::fromMinutes($rp->threshold_speed),
            'threshold_hr'   => $rp->threshold_heart_rate,
            'max_hr'         => $rp->max_heart_rate,
            'strength'       => [
                'enabled'       => (bool) $rp->strength_enabled,
                'days_per_week' => $rp->strength_days_per_week,
                'equipment'     => $rp->strength_equipment ?? [],
                'experience'    => $rp->strength_experience,
            ],
        ];
    }

    /**
     * Bewertete Einheiten. Solche über wenige Meter sind derselbe GPS-Müll
     * wie oben — als „easy_run 0.01 km ⭐⭐⭐⭐⭐" lehrte das Modell bisher,
     * dass Mini-Einheiten hervorragend ankommen.
     */
    private function sessionRatings(User $user): array
    {
        return TrainingSession::where('user_id', $user->id)
            ->whereNotNull('rating')
            ->where('status', 'completed')
            ->where(fn ($q) => $q->where('distance_km', '>=', 1)->orWhereNull('distance_km'))
            ->orderByDesc('planned_date')
            ->limit(30)
            ->get()
            ->map(fn ($s) => [
                'date'             => $s->planned_date->format('Y-m-d'),
                'type'             => $s->type,
                'distance_km'      => $s->distance_km,
                'rating'           => $s->rating,
                'effort_perceived' => $s->effort_perceived,
                'feeling_notes'    => $s->feeling_notes,
            ])
            ->toArray();
    }

    private function pastPlanResults(User $user): array
    {
        return TrainingPlan::where('user_id', $user->id)
            ->whereNotNull('overall_rating')
            ->whereHas('event', fn ($q) => $q->where('event_date', '<', now()->toDateString()))
            ->with('event:id,name,race_distance,target_time_hours,target_time_minutes')
            ->latest()
            ->limit(3)
            ->get()
            ->map(fn ($p) => [
                'event_name'     => $p->event->name,
                'race_distance'  => $p->event->race_distance,
                'target_time'    => sprintf('%d:%02d', $p->event->target_time_hours, $p->event->target_time_minutes),
                'actual_time'    => $p->actual_time_hours !== null
                    ? sprintf('%d:%02d', $p->actual_time_hours, $p->actual_time_minutes)
                    : null,
                'overall_rating' => $p->overall_rating,
                'result_notes'   => $p->result_notes,
            ])
            ->toArray();
    }

    /**
     * Andere Rennen im Planungsfenster — an diesen Tagen wird nicht trainiert.
     *
     * Das Fenster reichte hier fest über zehn Tage, obwohl geplant wird über
     * {@see Event::PLAN_HORIZON_DAYS} (14). Rennen am elften bis vierzehnten
     * Tag tauchten damit nicht auf, und der Athlet bekam dort Training.
     */
    private function otherEvents(User $user, Event $event, CarbonImmutable $windowTo): array
    {
        return Event::where('user_id', $user->id)
            ->where('id', '!=', $event->id)
            ->where('goal_type', '!=', 'open')
            ->where('event_date', '>=', now()->toDateString())
            ->whereDate('event_date', '<=', $windowTo->toDateString())
            ->get()
            ->map(fn ($e) => [
                'date'     => $e->event_date->format('Y-m-d'),
                'name'     => $e->name,
                'distance' => $e->distance_label,
                // Die Zahl, nicht das Etikett: das Gerüst zieht die Kilometer
                // des Rennens vom Wochenumfang ab.
                'km'       => $e->race_km,
                'priority' => $e->priority,
            ])
            ->toArray();
    }

    /**
     * Wochen, über die das Renntempo von der heutigen Form zum Ziel wandert:
     * Aufbau und Spitze zusammen. Davor gibt es keine Renntempo-Abschnitte.
     */
    public const RACE_PACE_RAMP_WEEKS = (PeriodizationService::BUILD_PHASE_DAYS + PeriodizationService::PEAK_PHASE_DAYS) / 7;

    /**
     * Das Renntempo jedes Slots: von der Form zum Ziel, nicht ab Tag 1 das Ziel.
     *
     * Bis zum 30.10.2026 lief jeder Renntempo-Abschnitt im Zieltempo. Jan
     * (Ziel 1:25, Form 1:33) bekam in Woche 1 sechs Kilometer in 4:01 — für
     * ihn das Tempo einer 5-km-Bestzeit. Jetzt startet das Tempo bei der
     * Prognose aus dem VDOT und erreicht das Ziel in der Woche des längsten
     * Laufs. Ist die Form schon schneller als das Ziel, gilt das Ziel.
     */
    private function rampRacePace(array &$skeleton, Event $event, ?array $paces): void
    {
        foreach ($skeleton['days'] as $date => $day) {
            $pace = self::racePaceOn($event, $date, $paces);
            if ($pace === null) {
                return;
            }

            foreach ($day['slots'] as $i => $slot) {
                $skeleton['days'][$date]['slots'][$i]['race_pace'] = $pace;
            }
        }
    }

    /**
     * Das Renntempo an einem Tag auf dem Weg von der Form zum Ziel, oder
     * null, wenn es keine Rampe gibt (keine Zielzeit, kein VDOT, oder die
     * Form ist schon schneller als das Ziel — dann gilt das Ziel selbst).
     *
     * Die eine Formel für den Planbau ({@see rampRacePace()}) und für
     * {@see \App\Services\Run\RacePaceRefresh}, das die geplanten Läufe
     * nach einer neuen Zielzeit nachzieht.
     *
     * @param  array|null  $paces  Tabelle aus TrainingPaceService::forEvent()
     */
    public static function racePaceOn(Event $event, string $date, ?array $paces): ?string
    {
        $target    = $paces['target_sec'] ?? null;
        $predicted = $paces['predicted_sec'] ?? null;
        if (! $target || ! $predicted || $predicted <= $target || ! $event->event_date) {
            return null;
        }

        $peak = PeriodizationService::peakWeek(
            CarbonImmutable::parse($event->event_date->toDateString()),
            LongRunPlanService::taperDays($event->race_distance),
        );

        $weeksToPeak = max(0, (int) round(CarbonImmutable::parse($date)->startOfWeek()->diffInDays($peak, false) / 7));
        $progress    = max(0.0, min(1.0, 1 - $weeksToPeak / self::RACE_PACE_RAMP_WEEKS));

        return PaceFormat::target($predicted - ($predicted - $target) * $progress);
    }

    /**
     * Den Umfangsdeckel um das korrigieren, was der Athlet erzaehlt hat.
     *
     * `WeeklyVolumeService` schreibt die letzten Wochen fort: Durchschnitt
     * plus 8 %. Das ist richtig, solange die vergangenen Wochen gelaufen
     * WURDEN. Wer sagt „ich hatte keine Zeit" oder „die Beine machten nicht
     * mit", bekommt sonst denselben Umfang noch einmal vorgelegt, der schon
     * beim letzten Mal nicht in die Woche passte — und die Ausfallquote
     * bleibt, wo sie war.
     *
     * Korrigiert wird HIER und nicht im Geruest, weil derselbe `$volume`
     * danach an zwei Stellen geht: ins Geruest (bindend) und in den
     * Prompt-Abschnitt (erklaerend). Zwei getrennte Korrekturen waeren die
     * doppelte Wahrheit, die dieses Projekt schon mehrfach bezahlt hat.
     *
     * @param  array<string, mixed>       $volume
     * @param  array<string, mixed>|null  $interview
     * @return array<string, mixed>
     */
    private function applyInterviewToVolume(array $volume, ?array $interview): array
    {
        $factor = (float) ($interview['volume_factor'] ?? 1.0);

        if ($factor >= 1.0 || empty($volume['next_week_max'])) {
            return $volume;
        }

        $volume['next_week_max']    = round($volume['next_week_max'] * $factor, 1);
        $volume['reduced_by']       = $interview['skip_label'] ?? null;
        $volume['reduced_factor']   = $factor;

        return $volume;
    }

    /**
     * ALLE Rennen im Planungsfenster — auch das Zielrennen dieses Plans.
     *
     * `otherEvents()` daneben liefert bewusst nur die anderen: es fuettert
     * einen Prompt-Abschnitt, der die Nebenrennen benennt. Das Geruest
     * braucht dagegen jeden Renntag, und genau hier fehlte einer.
     *
     * `otherEvents()` schliesst das Zielevent per `id != $event->id` aus.
     * Als die Nebenrennen ins Geruest wanderten, erbte es diesen Ausschluss —
     * und am Renntag des Berlin Marathons stand weiterhin „Langer Lauf,
     * 9 km, Tempo bewusst zurueckhalten". Der ganze Taper davor lief auf ein
     * Rennen zu, das im Plan nicht vorkam.
     *
     * @return array<string, array<string, mixed>>  Datum => Renndaten
     */
    private function races(User $user, Event $event, CarbonImmutable $windowTo): array
    {
        // Ohne Zielzeit gilt die Prognose aus der heutigen Form (31.12.2026:
        // am Silvesterlauf ohne Zielzeit standen sonst 60 min, weil das
        // Modell das Tagesfenster als Dauer nahm).
        $vdot     = $user->runnerProfile?->vdot();
        $forecast = app(\App\Services\RacePredictionService::class);

        return Event::where('user_id', $user->id)
            ->whereDate('event_date', '>=', now()->toDateString())
            ->whereDate('event_date', '<=', $windowTo->toDateString())
            ->orderBy('event_date')
            ->get()
            // Ein Ziel ohne Rennen hat nur einen „Renntag", wenn am Blockende
            // ein Testlauf steht — und nur im eigenen Plan.
            ->filter(fn (Event $e) => ! $e->isOpen() || ($e->id === $event->id && $e->hasOpenTest()))
            ->mapWithKeys(fn (Event $e) => [$e->event_date->format('Y-m-d') => [
                'date'       => $e->event_date->format('Y-m-d'),
                'name'       => $e->isOpen() ? '5-km-Test' : $e->name,
                'km'         => $e->race_km,
                'priority'   => $e->priority,
                // Die eingetragene Zielzeit schlaegt jede Schaetzung aus der
                // Zonentabelle. Ist keine gesetzt (z. B. beim Wattlauf),
                // bleibt es bei der Schaetzung.
                'target_min' => $e->target_minutes,
                'target_pace' => $e->target_pace_seconds
                    ? PaceFormat::target($e->target_pace_seconds)
                    : null,
                'is_goal'    => $e->id === $event->id,
                // Ohne Zielzeit die Prognose aus der Form, nur fuer Laufrennen:
                // beim Triathlon ist race_km nur die Laufstrecke.
                ...$this->racePrognosis($e, $vdot, $forecast),
            ]])
            ->all();
    }

    /**
     * Prognose aus der heutigen Form fuer ein Laufrennen ohne eigene Dauer.
     * Triathlon und Hyrox bekommen keine (deren Dauer rechnet ihr Gerüst).
     */
    private function racePrognosis(Event $e, ?float $vdot, \App\Services\RacePredictionService $forecast): array
    {
        $none = ['prognosis_min' => null, 'prognosis_pace' => null];

        // Backyard laeuft im Rundentakt, ein Tempo aus dem VDOT passt nicht.
        if (($e->sport ?? Event::SPORT_RUN) !== Event::SPORT_RUN || $e->isBackyard()) {
            return $none;
        }

        // Beim Ziel ohne Rennen ist race_distance die Distanz der Leiter
        // (10 km), gelaufen wird der 5-km-Test (race_km).
        $p = $e->isOpen()
            ? $forecast->forVdot($vdot, null, $e->race_km)
            : $forecast->forVdot($vdot, $e->race_distance, $e->race_km);

        if (! $p) {
            return $none;
        }

        return [
            'prognosis_min'  => max(1, (int) round($p['total_sec'] / 60)),
            'prognosis_pace' => $p['pace'] ?? null,
        ];
    }

    /**
     * Das nächste A-/B-Rennen nach diesem Event. Damit weiß der Coach, welche
     * Fähigkeit er über diesen Block hinweg erhalten muss.
     */
    private function followUpGoal(User $user, Event $event): ?array
    {
        $next = Event::where('user_id', $user->id)
            ->where('id', '!=', $event->id)
            ->where('goal_type', '!=', 'open')
            ->whereDate('event_date', '>', $event->event_date->toDateString())
            ->whereIn('priority', ['A', 'B'])
            ->orderBy('event_date')
            ->first();

        return $next ? [
            'date'     => $next->event_date->format('Y-m-d'),
            'name'     => $next->name,
            'distance' => $next->distance_label,
            'priority' => $next->priority,
        ] : null;
    }

    /**
     * Abgeschlossene und abgesagte Einheiten: die künftigen als Sperre für
     * den Planer, die vergangenen sieben Tage als Begründungskontext
     * (Krankheit, Verletzung, Erschöpfung).
     */
    /**
     * Einheiten, die der Athlet selbst gesetzt hat und die deshalb stehen
     * bleiben. Fuer den Planer sind sie belegte Tage: er soll darum herum
     * planen, nicht daneben.
     */
    private function pinnedSessions(User $user, Event $event): array
    {
        // Dazu die gepinnten Einheiten des Plans, den dieser Plan ablöst:
        // sie ziehen beim Speichern hierher um (RetiredPlanSessions), und
        // der Planer soll um sie herum planen statt daneben.
        $replaced = \App\Services\Plan\RetiredPlanSessions::plansReplacedBy($user->id, $event);

        return TrainingSession::where('user_id', $user->id)
            ->where(fn ($q) => $q->where('event_id', $event->id)
                ->when($replaced->isNotEmpty(), fn ($q) => $q->orWhereIn('training_plan_id', $replaced)))
            ->whereNotNull('pinned_at')
            ->where('status', 'planned')
            ->where('planned_date', '>=', now()->toDateString())
            ->orderBy('planned_date')
            ->get()
            ->map(fn ($s) => [
                'date'         => $s->planned_date->format('Y-m-d'),
                'type'         => $s->type,
                'title'        => $s->titleWithDayPart(),
                'distance_km'  => $s->distance_km,
                'duration_min' => $s->duration_min,
            ])
            ->toArray();
    }

    /**
     * Was in der Woche des Fensterbeginns vor dem ersten Plantag schon
     * gelaufen ist: ein langer Lauf und wie viele harte Einheiten.
     *
     * Ohne das sah das Gerüst nur die Tage ab heute und plante in eine
     * angefangene Woche einen zweiten langen Lauf (14.11.2026: Do lang
     * erledigt, Sa wieder lang). Gezählt wird nur Erledigtes — eine
     * ausgelassene Einheit hat keine Belastung gesetzt.
     *
     * @return array<string, array{long: bool, hard: int}>  ISO-Woche → Stand
     */
    private function weekSoFar(User $user, CarbonImmutable $windowFrom): array
    {
        $monday = $windowFrom->startOfWeek(\Carbon\CarbonInterface::MONDAY);
        if ($monday->gte($windowFrom)) {
            return [];
        }

        $done = TrainingSession::where('user_id', $user->id)
            ->where('status', 'completed')
            ->whereDate('planned_date', '>=', $monday->toDateString())
            ->whereDate('planned_date', '<', $windowFrom->toDateString())
            ->where(fn ($q) => $q->whereNull('sport_type')->orWhereIn('sport_type', TrainingSession::RUN_SPORTS))
            ->pluck('type');

        if ($done->isEmpty()) {
            return [];
        }

        return [$windowFrom->format('o-\\WW') => [
            'long' => $done->contains('long_run'),
            'hard' => $done->filter(fn ($t) => in_array($t, \App\Services\WeeklyPatternService::HARD_TYPES, true))->count(),
        ]];
    }

    private function finalizedSessions(User $user, Event $event): array
    {
        $planIds = TrainingPlan::where('event_id', $event->id)->where('user_id', $user->id)->pluck('id');

        $future = TrainingSession::whereIn('training_plan_id', $planIds)
            ->whereIn('status', ['skipped', 'completed'])
            ->where('planned_date', '>=', now()->toDateString())
            ->get()
            ->map(fn ($s) => [
                'date'        => $s->planned_date->format('Y-m-d'),
                'type'        => $s->type,
                'status'      => $s->status,
                'skip_reason' => $s->skip_reason,
            ]);

        $pastSkipped = TrainingSession::where('user_id', $user->id)
            ->where('status', 'skipped')
            ->where('planned_date', '>=', now()->subDays(7)->toDateString())
            ->where('planned_date', '<', now()->toDateString())
            ->get()
            ->map(fn ($s) => [
                'date'        => $s->planned_date->format('Y-m-d'),
                'type'        => $s->type,
                'status'      => 'skipped',
                'skip_reason' => $s->skip_reason,
            ]);

        return $pastSkipped->concat($future)->values()->toArray();
    }

    private function formatPace(float $metersPerSecond): string
    {
        $secondsPerKm = 1000 / $metersPerSecond;

        return PaceFormat::fromSeconds($secondsPerKm);
    }
}
