<?php

namespace App\Services\Plan;

use App\Models\Event;
use App\Services\PeriodizationService;
use Carbon\CarbonImmutable;

/**
 * Der Startumfang, den der Athlet auf „Dein Plan steht“ gewählt hat
 * (`events.start_week_km`, nur mit Vorschau, enduco Schritt 6, Jan
 * 02.01.2027): die Kilometer der ersten vollen Planwoche.
 *
 * Er ersetzt den gemessenen Ausgangsumfang (`next_week_max`) an der einen
 * Stelle, an der Gerüst, Leiter und Wochenkurve ihn lesen
 * ({@see \App\Services\PlanContextBuilder::volumeFor()}), für
 * {@see WEEKS} Wochen ab der ersten vollen Planwoche; ab der Woche davor
 * steigert die Stufe wie immer ({@see VolumeCurve::ceilings()}). Danach gilt
 * wieder, was gelaufen wurde — wie bei der Startangabe ohne Läufe.
 */
class StartWeek
{
    /** So lange gilt die Angabe (wie die Startangabe ohne Läufe). */
    public const WEEKS = 4;

    /** Nach unten frei bis 60 % der gezeigten Woche, nach oben höchstens +10 % (Jan). */
    public const MIN_SHARE = 0.60;
    public const MAX_SHARE = 1.10;

    /** Schritte des Feldes in Minuten. */
    public const STEP_MIN = 15;

    /**
     * Die erste volle Planwoche: die Woche des Planstarts, wenn er ein Montag
     * ist, sonst die Woche danach.
     */
    public static function firstFullWeek(Event $event): CarbonImmutable
    {
        $began = app(PeriodizationService::class)->planBegan($event);

        return $began->isMonday() ? $began->startOfDay() : $began->startOfWeek()->addWeek();
    }

    /** Gilt eine gewählte Angabe für dieses Ziel (Vorschau, Lauf, kein Triathlon)? */
    public static function active(Event $event): bool
    {
        return $event->start_week_km !== null
            && (float) $event->start_week_km > 0
            && ($event->sport ?? Event::SPORT_RUN) === Event::SPORT_RUN
            && PeriodizationService::previewFor($event);
    }

    /**
     * Der Ausgangsumfang für ein Fenster, das in der Woche `$monday` beginnt,
     * oder null (keine Angabe, oder ihre Wochen sind vorbei). Die erste volle
     * Planwoche bekommt genau die Angabe, jede Belastungswoche davor bzw.
     * danach um die Steigerung der Stufe weniger bzw. mehr — so kommt
     * {@see VolumeCurve::ceilings()} in der ersten vollen Woche genau auf die
     * gewählte Zahl.
     */
    public static function baseFor(Event $event, CarbonImmutable $monday, ?string $step = null): ?float
    {
        if (! self::active($event)) {
            return null;
        }

        $first  = self::firstFullWeek($event);
        $monday = $monday->startOfWeek();
        if ($monday->gte($first->addWeeks(self::WEEKS))) {
            return null;
        }

        $pct     = PeriodizationService::progressionPct($event, $step);
        $periods = app(PeriodizationService::class);
        $n       = 0;
        if ($monday->gt($first)) {
            for ($w = $first; $w->lt($monday); $w = $w->addWeek()) {
                $n += empty($periods->forWeek($event, $w)['recovery']) ? 1 : 0;
            }
        } else {
            for ($w = $monday; $w->lt($first); $w = $w->addWeek()) {
                $n -= empty($periods->forWeek($event, $w)['recovery']) ? 1 : 0;
            }
        }

        return round(VolumeCurve::weekBudget((float) $event->start_week_km, $pct, $n), 1);
    }

    /**
     * Die Marke, die eine Einheit an einem Tag trägt
     * (`training_sessions.start_km`), oder null: die gewählte Zahl in den
     * Wochen, in denen sie gilt. {@see \App\Services\PlanDeltaService}
     * schreibt eine ungepinnte Einheit neu, wenn ihre Marke nicht mehr passt.
     */
    public static function mark(Event $event, string $date): ?string
    {
        if (! self::active($event)) {
            return null;
        }

        $day = CarbonImmutable::parse($date);

        return $day->lt(self::firstFullWeek($event)->addWeeks(self::WEEKS))
            ? number_format((float) $event->start_week_km, 1, '.', '')
            : null;
    }
}
