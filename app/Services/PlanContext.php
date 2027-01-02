<?php

namespace App\Services;

use App\Models\Event;
use Carbon\CarbonImmutable;

/**
 * Alles, was die Planerstellung braucht — in einem benannten Objekt.
 *
 * Vorher wurde das als vierzehn positionale Argumente durchgereicht, sieben
 * davon vom Typ `array`. Zwei benachbarte zu vertauschen war ein stiller
 * Fehler: PHP nimmt es an, der Plan wird falsch, und auf diesem Pfad gibt es
 * nichts, was es merkt. Benannte Eigenschaften machen das unmöglich.
 */
readonly class PlanContext
{
    public function __construct(
        public Event $event,
        public CarbonImmutable $windowFrom,
        public CarbonImmutable $windowTo,
        public ?array $profile = null,
        public array $recentActivities = [],
        public array $wellbeing = [],
        public array $sessionRatings = [],
        public ?array $weeklyAvailability = null,
        public array $availabilityOverrides = [],
        public ?array $trainingLoad = null,
        public array $pastPlanResults = [],
        public array $otherEvents = [],
        public array $finalizedSessions = [],
        public ?array $followUpGoal = null,
        public ?string $coachNotes = null,
        public ?array $comeback = null,
        public array $pinnedSessions = [],
        /** Tage, die unveraendert stehen bleiben — siehe PlanDeltaService. */
        public array $keptSessions = [],
        public array $crossTraining = [],
        public ?array $paces = null,
        public ?array $volume = null,
        public ?array $longRuns = null,
        /** Was der Athlet tatsächlich locker und hart lief — {@see IntensityDistributionService}. */
        public ?array $intensity = null,
        public ?array $skeleton = null,
        public ?array $interview = null,
        public ?string $garminText = null,
    ) {}

    /**
     * Auf welchen Wiedereinstieg dieser Plan gebaut wird, oder null.
     *
     * Krankheit und Verletzung haben einen Schlüssel (`sick:2026-12-13`),
     * die Signale ohne Karte (Erschöpfung, schlechte Tagesform) nur ihren
     * Auslöser. Jede Einheit merkt sich den Wert (`comeback_key`): Texte wie
     * „Nur symptomfrei starten“ schreibt das Modell nur mit diesem Kontext,
     * und {@see PlanDeltaService} schreibt die Einheit neu, sobald er nicht
     * mehr gilt.
     */
    public function comebackMark(): ?string
    {
        if (! $this->comeback) {
            return null;
        }

        return substr((string) ($this->comeback['key'] ?? $this->comeback['trigger'] ?? 'comeback'), 0, 40);
    }

    /** Die Stufe der Wochenkurve, auf die dieser Plan gebaut wird (null = normal). */
    public function volumeMark(): ?string
    {
        return PeriodizationService::volumeMark($this->event);
    }

    /**
     * Die Wirkung der Wochenantwort, auf die ein Tag gebaut wird
     * (`training_sessions.week_feel`: easier, harder oder null).
     */
    public function weekFeelMark(string $date): ?string
    {
        $kind = \App\Models\WeekFeeling::effectFor($this->event, CarbonImmutable::parse($date))['kind'];

        return $kind === 'none' ? null : $kind;
    }

    /**
     * Der Startumfang, auf den ein Tag gebaut wird (`training_sessions.start_km`,
     * {@see \App\Services\Plan\StartWeek::mark()}), oder null.
     */
    public function startMark(string $date): ?string
    {
        return \App\Services\Plan\StartWeek::mark($this->event, $date);
    }

    /** Tage, an denen der Athlet bereits etwas abgeschlossen oder abgesagt hat. */
    public function finalizedDates(): array
    {
        return collect($this->finalizedSessions)->pluck('date')->filter()->unique()->values()->all();
    }

    /**
     * Tage, die der Planer nicht mehr belegen darf: abgeschlossene, abgesagte
     * — und solche, die der Athlet selbst gesetzt hat. Fuer das Geruest ist
     * der Unterschied keiner: der Tag ist vergeben.
     */
    public function blockedDates(): array
    {
        return collect($this->finalizedSessions)
            ->concat($this->pinnedSessions)
            ->pluck('date')->filter()->unique()->values()->all();
    }

    /**
     * Kopie mit Gerüst und Garmin-Text. Beide entstehen erst, nachdem der
     * restliche Kontext steht — das Gerüst braucht die Verfügbarkeit.
     */
    public function with(?array $skeleton = null, ?string $garminText = null, ?array $keptSessions = null): self
    {
        return new self(
            event:                 $this->event,
            windowFrom:            $this->windowFrom,
            windowTo:              $this->windowTo,
            profile:               $this->profile,
            recentActivities:      $this->recentActivities,
            wellbeing:             $this->wellbeing,
            sessionRatings:        $this->sessionRatings,
            weeklyAvailability:    $this->weeklyAvailability,
            availabilityOverrides: $this->availabilityOverrides,
            trainingLoad:          $this->trainingLoad,
            pastPlanResults:       $this->pastPlanResults,
            otherEvents:           $this->otherEvents,
            interview:             $this->interview,
            finalizedSessions:     $this->finalizedSessions,
            followUpGoal:          $this->followUpGoal,
            coachNotes:            $this->coachNotes,
            comeback:              $this->comeback,
            pinnedSessions:        $this->pinnedSessions,
            keptSessions:          $keptSessions ?? $this->keptSessions,
            crossTraining:         $this->crossTraining,
            paces:                 $this->paces,
            volume:                $this->volume,
            longRuns:              $this->longRuns,
            intensity:             $this->intensity,
            skeleton:              $skeleton    ?? $this->skeleton,
            garminText:            $garminText  ?? $this->garminText,
        );
    }
}
