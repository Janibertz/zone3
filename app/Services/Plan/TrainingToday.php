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
        $open = in_array($status, ['planned', 'suggested', 'appointment'], true);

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
        $rec = json_decode($profile->today_recommendation, true);

        return is_array($rec) && ($rec['type'] ?? 'rest') !== 'rest' ? $rec : null;
    }
}
