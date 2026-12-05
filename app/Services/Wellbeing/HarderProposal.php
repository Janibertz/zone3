<?php

namespace App\Services\Wellbeing;

use App\Models\Event;
use App\Models\TrainingSession;
use App\Models\User;
use App\Models\WellbeingEntry;
use App\Services\Coach\SessionWriter;
use App\Services\PeriodizationService;
use App\Services\Plan\RaceRecovery;
use App\Services\ReturnToRunService;
use App\Services\Run\RunWorkouts;
use App\Services\WeeklyPatternService;
use Carbon\CarbonImmutable;

/**
 * Bei sehr guter Erholung eine härtere Einheit vorschlagen (Jan, 04.12.2026:
 * „Wenn die Erholung super ist, warum kommt keine stärkere Einheit?“).
 *
 * Die Tagesform-Prüfung kannte bis dahin nur Abschwächen. Ob es härter geht,
 * entscheidet dieser Code, nicht das Modell — Baustein, Titel und Begründung
 * kommen aus dem Katalog. Es bleibt ein Vorschlag: der Athlet nimmt ihn an
 * oder behält den lockeren Lauf. Eine zweite harte Einheit in der Woche (etwa
 * neben dem Laufclub) ist deshalb in Ordnung (Jan).
 *
 * Nach einer Krankheit kommt einige Tage nichts Härteres: so viele Tage, wie
 * die Krankheit dauerte, mindestens 3, höchstens 7 (Jan, 04.12.2026).
 * Abschwächen bleibt in der Zeit erlaubt.
 */
class HarderProposal
{
    public const MIN_ENERGY    = 8;
    public const MIN_SLEEP     = 7;
    public const MAX_SORENESS  = 3;
    public const MAX_STRESS    = 4;
    public const MIN_READINESS = 75;

    /** Kürzer lohnt kein harter Hauptteil (10 min Ein-/Auslaufen bleiben). */
    public const MIN_MINUTES = 30;

    public const BLOCK_MIN_DAYS = 3;
    public const BLOCK_MAX_DAYS = 7;

    /** Ein Pausengrund oder eine Notiz, die nach Krankheit oder Verletzung klingt. */
    private const ILLNESS = '/krank|infekt|erk[äa]lt|fieber|grippe|antibio|corona|covid|\bop\b|operation|virus|husten|schnupfen|hals|bronch|entz[üu]nd|magen|darm|verletz|zerrung|schmerz|weh\b|riss\b|bruch\b|prell|stauch|sehne|b[äa]nder/iu';

    public function __construct(
        private readonly PeriodizationService $periods,
        private readonly RaceRecovery $recovery,
        private readonly ReturnToRunService $returnToRun,
        private readonly SessionWriter $writer,
    ) {}

    public static function looksIll(?string $text): bool
    {
        return $text !== null && trim($text) !== '' && preg_match(self::ILLNESS, $text) === 1;
    }

    /**
     * Bis einschließlich wann nach einer Krankheit nichts Härteres kommt,
     * oder null. Zählt die letzte Krankheitspause und die Tage, an denen die
     * Tagesform „krank“ oder „verletzt“ sagte.
     */
    public function blockedUntil(User $user, CarbonImmutable $day): ?CarbonImmutable
    {
        $day   = $day->startOfDay();
        $until = null;

        $profile = $user->runnerProfile;
        if ($profile?->illness_pause_from && $profile->illness_pause_until) {
            $from = CarbonImmutable::parse($profile->illness_pause_from)->startOfDay();
            $end  = CarbonImmutable::parse($profile->illness_pause_until)->startOfDay();
            $until = $end->addDays($this->blockDays((int) $from->diffInDays($end) + 1));
        }

        // Die Kranktage aus der Tagesform: die letzte zusammenhängende Strecke.
        $sick = WellbeingEntry::where('user_id', $user->id)
            ->whereDate('date', '<=', $day->toDateString())
            ->whereDate('date', '>=', $day->subDays(30)->toDateString())
            ->where(fn ($q) => $q->where('is_sick', true)->orWhere('is_injured', true))
            ->orderByDesc('date')
            ->pluck('date')
            ->map(fn ($d) => CarbonImmutable::parse($d)->startOfDay())
            ->unique(fn ($d) => $d->toDateString())
            ->values();

        if ($sick->isNotEmpty()) {
            $last   = $sick->first();
            $length = 1;
            foreach ($sick->slice(1) as $d) {
                if ((int) $d->diffInDays($last->subDays($length - 1)) !== 1) {
                    break;
                }
                $length++;
            }
            $fromSick = $last->addDays($this->blockDays($length));
            $until    = $until === null || $fromSick->gt($until) ? $fromSick : $until;
        }

        return $until !== null && $day->lte($until) ? $until : null;
    }

    private function blockDays(int $length): int
    {
        return max(self::BLOCK_MIN_DAYS, min(self::BLOCK_MAX_DAYS, $length));
    }

    /**
     * Der härtere Vorschlag für diese Einheit, oder null.
     *
     * @param  array|null  $readiness  {@see \App\Services\Readiness\ReadinessService::morning()}
     * @param  list<string>  $flags     Auffälligkeiten der Uhr ({@see \App\Services\GarminHealthSummary::forDay()})
     * @return array{type: string, workout_variant: string, title: string, description: string, intensity: string, duration_min: int, reason: string}|null
     */
    public function for(TrainingSession $session, WellbeingEntry $wellbeing, ?array $readiness, array $flags = []): ?array
    {
        $user = $session->user;
        $day  = CarbonImmutable::parse($session->planned_date)->startOfDay();

        if (! $user
            || $session->type !== 'easy_run'
            || ! empty($session->sport_type)
            || $session->pinned_at
            // Der Kennenlernlauf bleibt locker, so gut die Tagesform auch ist.
            || $session->isIntroRun()
            || (int) $session->duration_min < self::MIN_MINUTES
            || $session->isFixedAppointment()) {
            return null;
        }

        if (! $this->feelsGreat($wellbeing) || $flags !== []) {
            return null;
        }
        if ($readiness !== null && (int) ($readiness['score'] ?? 0) < self::MIN_READINESS) {
            return null;
        }

        if ($this->blockedUntil($user, $day)
            || $this->returnToRun->gentleFor($user)
            || $this->recovery->on($user, $day)
            || $this->hardAround($user, $day)
            || $this->raceSoon($user, $day)) {
            return null;
        }

        $event = $session->trainingPlan?->event;
        $phase = $event ? ($this->periods->phaseOn($event, $day)['key'] ?? null) : null;
        if (in_array($phase, ['taper', 'race_week', 'past'], true)) {
            return null;
        }

        [$type, $variant] = $this->pick($user, $day, $phase);
        if ($variant === null) {
            return null;
        }

        return [
            'type'            => $type,
            'workout_variant' => $variant,
            'title'           => $this->writer->sessionTitleFor($type),
            'description'     => RunWorkouts::PURPOSE[$variant] ?? '',
            'intensity'       => $this->writer->intensityFor($type),
            'duration_min'    => (int) $session->duration_min,
            'reason'          => $this->reason($wellbeing, $readiness),
        ];
    }

    private function feelsGreat(WellbeingEntry $w): bool
    {
        return ! $w->is_sick
            && ! $w->is_injured
            && (int) $w->energy_level >= self::MIN_ENERGY
            && (int) $w->sleep_quality >= self::MIN_SLEEP
            && (int) $w->muscle_soreness <= self::MAX_SORENESS
            && (int) $w->stress_level <= self::MAX_STRESS
            && ! self::looksIll($w->notes);
    }

    /** Zwei harte Tage hintereinander schlägt der Coach nicht vor. */
    private function hardAround(User $user, CarbonImmutable $day): bool
    {
        return TrainingSession::where('user_id', $user->id)
            ->whereIn('type', [...WeeklyPatternService::HARD_TYPES, 'race_prep'])
            ->whereNotIn('status', TrainingSession::DROPPED)
            ->whereDate('planned_date', '>=', $day->subDay()->toDateString())
            ->whereDate('planned_date', '<=', $day->addDay()->toDateString())
            ->exists();
    }

    /** In den drei Tagen vor einem Rennen nichts Zusätzliches. */
    private function raceSoon(User $user, CarbonImmutable $day): bool
    {
        return Event::races()
            ->where('user_id', $user->id)
            ->whereDate('event_date', '>=', $day->toDateString())
            ->whereDate('event_date', '<=', $day->addDays(3)->toDateString())
            ->exists();
    }

    /**
     * Schwelle, außer in der Woche lief schon eine — dann Intervalle. Der
     * Baustein nach Phase, Hang und Rotation wie im Plan.
     *
     * @return array{0: string, 1: ?string}
     */
    private function pick(User $user, CarbonImmutable $day, ?string $phase): array
    {
        $profile = $user->runnerProfile;

        // Im norwegischen Modell ist die Woche um die Doppel-Schwelle gebaut;
        // eine zusätzliche Schwelle läge außerhalb der 25/5-Anteile. Dort
        // vorerst kein härterer Vorschlag.
        if ($profile && $profile->trainingModelOn($day) === 'norwegian') {
            return ['tempo_run', null];
        }

        $weekTempo = TrainingSession::where('user_id', $user->id)
            ->where('type', 'tempo_run')
            ->whereNotIn('status', TrainingSession::DROPPED)
            ->whereDate('planned_date', '>=', $day->startOfWeek()->toDateString())
            ->whereDate('planned_date', '<=', $day->endOfWeek()->toDateString())
            ->exists();
        $type = $weekTempo ? 'interval' : 'tempo_run';

        $slot    = ['type' => $type, 'phase' => $phase, 'hills' => (bool) ($profile?->hills_available ?? true)];
        $allowed = RunWorkouts::variantsFor($slot);

        $history = TrainingSession::where('user_id', $user->id)
            ->whereNotNull('workout_variant')
            ->whereNotIn('status', TrainingSession::DROPPED)
            ->whereDate('planned_date', '>=', $day->subDays(RunWorkouts::ROTATION_DAYS)->toDateString())
            ->whereDate('planned_date', '<', $day->toDateString())
            ->get(['workout_variant', 'planned_date'])
            ->mapWithKeys(fn ($s) => [$s->workout_variant => $s->planned_date->format('Y-m-d')])
            ->all();

        $fresh = RunWorkouts::fresh($allowed, $history, $day->toDateString());

        return [$type, $fresh[0] ?? $allowed[0] ?? null];
    }

    private function reason(WellbeingEntry $w, ?array $readiness): string
    {
        $parts = [];
        if ($readiness !== null) {
            $parts[] = 'Readiness ' . (int) $readiness['score'];
        }
        $parts[] = 'Energie ' . (int) $w->energy_level . '/10';
        $parts[] = 'Schlaf ' . (int) $w->sleep_quality . '/10';

        $last = array_pop($parts);

        return implode(', ', $parts) . ' und ' . $last . ': heute ist Luft für mehr. Oder du bleibst beim lockeren Lauf.';
    }
}
