<?php

namespace App\Services\Plan;

use App\Models\TrainingSession;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Die eine Stelle, die sagt, was heute ansteht (02.12.2026, Jan:
 * „Eine zentrale Stelle finde ich generell einen super Ansatz“).
 *
 * Vorher wählten Heute, Widget, Live Activity und Telegram jede für sich:
 * in einer Pause zeigte Heute die nächste Einheit nach der Pause, Telegram
 * „Trainingspause“, Widget und Live Activity nichts; bei Lauf und Rad am
 * selben Tag stellte Heute den Lauf nach vorn, die Live Activity jedes Rad.
 *
 * Jans Regeln vom 02.12.2026:
 * - **Pause:** überall steht oben „Trainingspause bis …“ als Ruhetag. Die
 *   nächste Einheit gehört unter „Als Nächstes“, nicht nach oben.
 * - **Nichts oder alles ausgelassen (ohne Pause):** Heute zeigt die nächste
 *   Einheit mit Datum, Telegram „nichts im Plan“, die Live Activity bleibt aus.
 * - **Mehrere Einheiten:** vorn steht die offene vor der erledigten, darin
 *   Lauf vor Rad vor anderem Ausdauersport vor Kraft, ein Ruhetag zuletzt.
 */
class TrainingToday
{
    public const PLAN         = 'plan';
    public const BEFORE_START = 'before_start';
    public const NO_PLAN      = 'no_plan';

    /** Was heute ansteht ({@see decide()}). */
    public const KIND_PAUSE       = 'pause';
    public const KIND_SESSIONS    = 'sessions';
    public const KIND_REST        = 'rest';
    public const KIND_APPOINTMENT = 'appointment';
    public const KIND_SUGGESTION  = 'suggestion';
    public const KIND_NONE        = 'none';

    public function __construct(private TrainingWeek $week) {}

    /**
     * Die Trainingspause an diesem Tag, oder null.
     *
     * @return array{until: string, reason: ?string, title: string, description: string}|null
     */
    public function pause(User $user, ?CarbonImmutable $day = null): ?array
    {
        $profile = $user->runnerProfile;
        $day   ??= CarbonImmutable::today();
        if (! $profile?->isPausedOn($day)) {
            return null;
        }
        $why = $profile->training_pause_reason ? " ({$profile->training_pause_reason})" : '';

        return [
            'until'       => $profile->training_paused_until->toDateString(),
            'reason'      => $profile->training_pause_reason,
            'title'       => 'Trainingspause bis ' . $profile->training_paused_until->format('d.m.') . $why,
            'description' => 'Erhol dich in Ruhe. Danach steigen wir behutsam wieder ein.',
        ];
    }

    /**
     * Was heute ansteht, als eine Entscheidung für alle Ansichten
     * (04.12.2026, Paket 2 der Plattform-Analyse). Die Reihenfolge stand
     * vorher je einmal in der Live Activity, im Telegram-Briefing, im
     * Coach-Kontext und im Widget:
     *
     * 1. `pause` — Trainingspause, überall ein Ruhetag.
     * 2. `sessions` — Einheiten im Kalender (ohne ausgelassene), `lead` steht vorn.
     * 3. `rest` — im Kalender steht nur ein Ruhetag. Er schlägt den
     *    Tagesvorschlag: den hat der Athlet oder der Coach bewusst gesetzt.
     * 4. `appointment` — der feste Termin, den noch kein Plan trägt.
     * 5. `suggestion` — der heute schon gespeicherte Tagesvorschlag (ohne
     *    Plan oder vor dem Planstart). Nie ein Modellaufruf.
     * 6. `none` — nichts. Heute zeigt dann in einem laufenden Plan die
     *    nächste Einheit mit Datum, Telegram „nichts im Plan“, Widget und
     *    Live Activity nichts (Jan, 02.12.2026). Ist bis Sonntag nichts mehr
     *    geplant, sagen Heute, Widget und Telegram das ({@see weekEmpty()}).
     *
     * `appointment` steht auch neben `sessions` im Ergebnis (Laufclub-Tag
     * mit einer eingeplanten Krafteinheit): **jede** Ansicht zeigt ihn dann
     * als Eintrag des Tages (Jan, 04.12.2026 — vorher nur Widget und Live
     * Activity; Heute, Telegram und Coach nannten nur die Kraft).
     * `appointment_leads` sagt, ob er vor der Einheit steht: dieselbe
     * Rangfolge wie überall ({@see rank()}), bei Gleichstand die Einheit.
     *
     * @return array{
     *   kind: string, pause: ?array, sessions: Collection<int, TrainingSession>,
     *   lead: ?TrainingSession, appointment: ?array, appointment_leads: bool, suggestion: ?array
     * }
     */
    public function decide(User $user, ?CarbonImmutable $day = null): array
    {
        $day       ??= CarbonImmutable::today();
        $pause       = $this->pause($user, $day);
        $sessions    = $this->week->sessions($user, $day, $day);
        $appointment = $this->week->appointments($user, $day, $day)[0] ?? null;
        $training    = $sessions->contains(fn (TrainingSession $s) => $s->type !== 'rest');
        $suggestion  = ! $pause && $sessions->isEmpty() && ! $appointment
            ? $this->storedSuggestion($user, $day)
            : null;
        $lead        = self::leadOf($sessions);

        return [
            'kind' => match (true) {
                (bool) $pause           => self::KIND_PAUSE,
                $training               => self::KIND_SESSIONS,
                $sessions->isNotEmpty() => self::KIND_REST,
                (bool) $appointment     => self::KIND_APPOINTMENT,
                (bool) $suggestion      => self::KIND_SUGGESTION,
                default                 => self::KIND_NONE,
            },
            'pause'       => $pause,
            'sessions'    => $sessions,
            'lead'        => $lead,
            'appointment' => $appointment,
            'appointment_leads' => $appointment && (! $lead || self::appointmentRank($appointment) < self::rankOf($lead)),
            'suggestion'  => $suggestion,
        ];
    }

    /** Rang eines festen Termins ohne Planeinheit: offen, Lauf nach seinem Typ. */
    public static function appointmentRank(array $appointment): int
    {
        return self::rank((string) $appointment['type'], null, 'appointment', in_array($appointment['type'], TrainingSession::RUN_TYPES, true));
    }

    /**
     * Rang einer Einheit für „was steht vorn“: kleiner = weiter vorn.
     * Offen vor erledigt; darin Lauf, Rad, anderer Ausdauersport, Kraft;
     * ein Ruhetag ganz hinten.
     */
    public static function rank(string $type, ?string $sportType, string $status, bool $run): int
    {
        if ($type === 'rest') {
            return 99;
        }
        $sport = match (true) {
            $run                                                         => 0,
            in_array($sportType, TrainingSession::BIKE_SPORTS, true)     => 1,
            $type === 'cross_training'                                   => 2,
            in_array($type, ['strength', 'core', 'mobility'], true)      => 3,
            default                                                      => 2,
        };
        // „Verpasst“ zählt hier wie offen: an einem verstrichenen Tag vertritt
        // der verpasste Lauf den Tag, nicht die Kraft, die daneben erledigt wurde.
        $open = in_array($status, ['planned', TrainingSession::STATUS_MISSED, 'suggested', 'appointment'], true);

        return ($open ? 0 : 10) + $sport;
    }

    /** Rang einer Einheit aus der Datenbank. */
    public static function rankOf(TrainingSession $s): int
    {
        return self::rank($s->type, $s->sport_type, $s->status, $s->isRun());
    }

    /**
     * Die Einheit, die vorn steht, aus Einträgen mit `type`, `sport_type`
     * (oder `scene`), `status` und `run`. Bei gleichem Rang die erste.
     *
     * @template T of array
     * @param  list<T>  $items
     * @return T|null
     */
    public static function lead(array $items): ?array
    {
        $best = null;
        $bestRank = PHP_INT_MAX;
        foreach ($items as $i) {
            // Eine Trainingspause steht immer vorn.
            if (! empty($i['pause'])) {
                return $i;
            }
            $r = self::rank((string) $i['type'], $i['sport_type'] ?? null, (string) ($i['status'] ?? 'planned'), (bool) ($i['run'] ?? false));
            if ($r < $bestRank) {
                $best = $i;
                $bestRank = $r;
            }
        }

        return $best;
    }

    /**
     * Die Einheit aus der Datenbank, die heute vorn steht (ohne
     * ausgelassene), oder null.
     */
    public function leadSession(User $user, ?CarbonImmutable $day = null): ?TrainingSession
    {
        $day ??= CarbonImmutable::today();

        return self::leadOf($this->week->sessions($user, $day, $day));
    }

    /**
     * Die Einheit, die unter den Einheiten eines Tages vorn steht.
     *
     * @param  Collection<int, TrainingSession>  $sessions
     */
    public static function leadOf(Collection $sessions): ?TrainingSession
    {
        return $sessions
            ->sortBy(fn (TrainingSession $s) => self::rankOf($s), SORT_NUMERIC)
            ->first();
    }

    /**
     * Ein Plan läuft, aber von heute bis Sonntag steht nichts mehr an (Jan,
     * 02.01.2027: das Widget sagte „Noch kein Plan“). Der Plan schreibt seit
     * 08.12.2026 nur die gefragten Wochen; die nächste entsteht am Sonntag
     * um 19:00 ({@see \App\Console\Commands\WriteWeeklyPlans}). Ein Ruhetag
     * zählt nicht als Training, eine Pause ist keine leere Woche.
     *
     * `line` verspricht den Sonntag nur, wenn er noch kommt und das Ziel
     * danach liegt; sonst ist sie null.
     *
     * `summary` und `next` sind fürs Widget (Vorschlag B) und kommen nur
     * mit Vorschau ({@see User::seesPreview()}), bis Jan den neuen Look am
     * iPhone abgenommen hat; ohne sie zeichnet das Widget den alten Stand.
     *
     * @return array{title: string, date: string, line: ?string, styled: bool, summary: ?string, next: ?string}|null
     */
    public function weekEmpty(User $user, ?CarbonImmutable $day = null): ?array
    {
        $day ??= CarbonImmutable::today();
        $plan  = $user->activeTrainingPlan;
        if (! $plan || $this->state($user, $day) !== self::PLAN || $this->pause($user, $day)) {
            return null;
        }

        $sunday   = $day->endOfWeek(\Carbon\CarbonInterface::SUNDAY)->startOfDay();
        $upcoming = $this->week->sessions($user, $day, $sunday)
            ->contains(fn (TrainingSession $s) => $s->type !== 'rest' && $s->status === 'planned');
        if ($upcoming || $this->week->appointments($user, $day, $sunday)) {
            return null;
        }

        // Der Sonntag kommt nur, wenn die nächste Woche noch nicht im Plan
        // steht (erste Planwoche: sie steht schon), er noch vor 19 Uhr liegt
        // und das Ziel danach kommt. Ein Ziel ohne Rennen rückt am Blockende
        // weiter (plan:roll-blocks vor plan:write-week), zählt also immer.
        $event     = $plan->event;
        $goalAfter = $event && ($event->goal_type === 'open'
            || CarbonImmutable::parse($event->event_date->toDateString())->gt($sunday));
        $nextDone  = $this->week->sessions($user, $sunday->addDay(), $sunday->addWeek())
            ->contains(fn (TrainingSession $s) => $s->type !== 'rest');
        $comes     = $goalAfter && ! $nextDone && CarbonImmutable::now()->lt($sunday->setTime(19, 0));

        $when = match (true) {
            $day->isSunday()                   => 'heute Abend',
            $day->addDay()->isSameDay($sunday) => 'morgen Abend',
            default                            => 'am Sonntag',
        };

        return [
            'title'   => 'Diese Woche nichts mehr geplant',
            // Das Widget zeichnet auch die Tage danach aus demselben Abruf:
            // die leere Woche gilt nur für den Tag, an dem sie gerechnet wurde.
            'date'    => $day->toDateString(),
            'line'    => $comes ? "Zone3 plant die nächste Woche {$when}." : null,
            // Fürs Widget (Jan, 02.01.2027, Vorschlag B): Bilanz und kurze
            // Zeile, erst nur mit Vorschau.
            'styled'  => $user->seesPreview(),
            'summary' => $user->seesPreview() ? $this->weekSummary($user, $day) : null,
            'next'    => $user->seesPreview() && $comes ? "Neue Woche: {$when}" : null,
        ];
    }

    /**
     * „4 von 4 erledigt · 24,6 km“: Planeinheiten der Woche (ohne Ruhetage,
     * feste Termine und ungeplante) und die gelaufenen Kilometer aus
     * {@see TrainingWeek::week()}. Null, wenn es nichts zu sagen gibt.
     */
    private function weekSummary(User $user, CarbonImmutable $day): ?string
    {
        $week  = $this->week->week($user, $day);
        $parts = [];
        if ($week['sessions'] > 0) {
            $parts[] = "{$week['done_sessions']} von {$week['sessions']} erledigt";
        }
        if ($week['run_km'] > 0) {
            // Wie überall in der App: 24 km, 24,6 km (nie „24,0“).
            $parts[] = rtrim(rtrim(number_format($week['run_km'], 1, ',', '.'), '0'), ',') . ' km';
        }

        return $parts ? implode(' · ', $parts) : null;
    }

    /**
     * Wo der Athlet heute steht: `plan` (ein Plan läuft), `before_start`
     * (der Plan beginnt später und trägt heute nichts — bis dahin
     * überbrückt der Tagesvorschlag) oder `no_plan`.
     */
    public function state(User $user, ?CarbonImmutable $day = null): string
    {
        $day ??= CarbonImmutable::today();
        $plan  = $user->activeTrainingPlan;
        if (! $plan) {
            return self::NO_PLAN;
        }
        if (! $user->planStartsLater()) {
            return self::PLAN;
        }
        // Eine Planeinheit heute (etwa vom Coach) geht vor, auch ausgelassen.
        $carries = TrainingSession::where('training_plan_id', $plan->id)
            ->whereDate('planned_date', $day->toDateString())
            ->exists();

        return $carries ? self::PLAN : self::BEFORE_START;
    }

    /**
     * Der heute schon gespeicherte Tagesvorschlag (ohne Ruhetag), roh wie
     * gespeichert. Löst nie einen Modellaufruf aus.
     *
     * @return array<string, mixed>|null
     */
    public function storedSuggestion(User $user, ?CarbonImmutable $day = null): ?array
    {
        $profile = $user->runnerProfile;
        $day   ??= CarbonImmutable::today();
        if (! $profile || substr((string) $profile->recommendation_date, 0, 10) !== $day->toDateString() || empty($profile->today_recommendation)) {
            return null;
        }
        // „Heute steht nichts an“ (letzte Einheit ohne Plan gelöscht,
        // ausgelassen oder weggeschoben): Heute zeigt dann keinen Vorschlag,
        // bis der Athlet einen holt — also auch Widget, Live Activity,
        // Telegram und Coach nicht. Der gespeicherte blieb vorher dort stehen.
        if ($day->isToday() && $profile->clearedToday()) {
            return null;
        }
        $rec = json_decode($profile->today_recommendation, true);

        return is_array($rec) && ($rec['type'] ?? 'rest') !== 'rest' ? $rec : null;
    }
}
