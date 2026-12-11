<?php

namespace App\Services\Plan;

use App\Models\Event;
use App\Models\TrainingPlan;
use App\Models\TrainingSession;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

/**
 * Was mit den künftigen Einheiten eines abgeschalteten Plans geschieht.
 *
 * Bis 11.12.2026 schaltete der Plan für ein neues Ziel alle anderen Pläne ab
 * und ließ ihre künftigen Einheiten stehen. Unsichtbar überall
 * (`TrainingSession::currentFor()`), aber der Coach fand sie und änderte sie
 * statt der echten (Lea, Konto 25: „ist umgestellt“, im Plan stand das Alte).
 *
 * Jans Regel (11.12.2026): ein abgeschalteter Plan verliert seine künftigen
 * offenen Einheiten. Was der Athlet selbst gesetzt hat (gepinnt), zieht in
 * den neuen Plan um — außer am Tag steht dort schon dieselbe Sorte, dann
 * gilt der Tag, den der Athlet sieht. Wird ein Plan beendet, ohne dass ein
 * neuer kommt („Plan beenden“), fallen auch die gepinnten weg (Jan,
 * 11.12.2026: „sie werden mit gelöscht“) — `clear()`.
 *
 * Erledigtes, Ausgelassenes, Verpasstes und Vergangenes bleiben: das ist
 * Verlauf.
 */
class RetiredPlanSessions
{
    private const EXTRAS = ['strength', 'core', 'mobility'];

    /**
     * Die Pläne, die der Plan für $event abschaltet und deren gepinnte
     * Einheiten in ihn umziehen. Ein laufendes Ziel ohne Rennen übergibt
     * selbst (`OpenGoalHandover`: die laufende Woche bleibt ohne Plan, ab
     * Montag fällt alles weg) und zählt hier nicht.
     */
    public static function plansReplacedBy(int $userId, Event $event): Collection
    {
        return TrainingPlan::where('user_id', $userId)
            ->where('is_active', true)
            ->where('event_id', '!=', $event->id)
            ->when(! $event->isOpen(), fn ($q) => $q->whereDoesntHave('event', fn ($e) => $e->where('goal_type', 'open')))
            ->pluck('id');
    }

    /** Künftige gepinnte, offene Einheiten dieser Pläne. */
    public static function pinned(Collection $planIds): Collection
    {
        if ($planIds->isEmpty()) {
            return collect();
        }

        return self::future($planIds)->whereNotNull('pinned_at')->orderBy('planned_date')->get();
    }

    /**
     * Räumt die künftigen offenen Einheiten der Pläne auf.
     *
     * @return array{deleted: int, moved: int, kept: int, moved_sessions: Collection}
     */
    public static function settle(Collection $planIds, ?TrainingPlan $into): array
    {
        $result = ['deleted' => 0, 'moved' => 0, 'kept' => 0, 'moved_sessions' => collect()];
        if ($planIds->isEmpty()) {
            return $result;
        }

        $planIds = $planIds->reject(fn ($id) => $into && (int) $id === (int) $into->id)->values();

        foreach (self::future($planIds)->orderBy('planned_date')->orderBy('sort_order')->get() as $session) {
            if ($session->pinned_at === null) {
                $session->delete();
                $result['deleted']++;
                continue;
            }

            if (! $into) {
                $result['kept']++;
                continue;
            }

            if (self::dayTaken($session, $into)) {
                $session->delete();
                $result['deleted']++;
                continue;
            }

            $session->forceFill([
                'training_plan_id' => $into->id,
                'event_id'         => $into->event_id,
            ])->save();
            $result['moved']++;
            $result['moved_sessions']->push($session);
        }

        if ($result['deleted'] || $result['moved']) {
            Log::info('Einheiten abgeschalteter Pläne aufgeräumt', [
                'plans'   => $planIds->all(),
                'into'    => $into?->id,
                'deleted' => $result['deleted'],
                'moved'   => $result['moved'],
                'kept'    => $result['kept'],
            ]);
        }

        return $result;
    }

    /**
     * „Plan beenden“: alle künftigen offenen Einheiten der Pläne fallen weg,
     * auch gepinnte.
     */
    public static function clear(Collection $planIds): int
    {
        if ($planIds->isEmpty()) {
            return 0;
        }

        $sessions = self::future($planIds)->get();
        $sessions->each->delete();

        if ($sessions->isNotEmpty()) {
            Log::info('Einheiten beendeter Pläne gelöscht', ['plans' => $planIds->all(), 'deleted' => $sessions->count()]);
        }

        return $sessions->count();
    }

    private static function future(Collection $planIds)
    {
        return TrainingSession::whereIn('training_plan_id', $planIds)
            ->where('status', 'planned')
            ->whereDate('planned_date', '>=', now()->toDateString());
    }

    /**
     * Steht am Tag im Plan, den der Athlet sieht, schon dieselbe Sorte?
     * Lauf gegen Lauf (ein Lauf pro Tag), Kraft/Rumpf/Mobilität gegen
     * dieselbe Art, Alternativtraining gegen Alternativtraining; ein Ruhetag
     * nur auf einen leeren Tag.
     */
    private static function dayTaken(TrainingSession $session, TrainingPlan $into): bool
    {
        $there = TrainingSession::currentFor($into->user_id)
            ->whereDate('planned_date', $session->planned_date->toDateString())
            ->where('status', '!=', 'skipped')
            ->where('id', '!=', $session->id)
            ->get();

        if ($session->type === 'rest') {
            return $there->isNotEmpty();
        }

        $there = $there->reject(fn ($s) => $s->type === 'rest');

        if (in_array($session->type, self::EXTRAS, true)) {
            return $there->contains(fn ($s) => $s->type === $session->type);
        }

        if ($session->type === 'cross_training' && ! $session->isRun()) {
            return $there->contains(fn ($s) => $s->type === 'cross_training' && ! $s->isRun());
        }

        return $there->contains(fn ($s) => $s->isRun());
    }
}
