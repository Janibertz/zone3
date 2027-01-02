<?php

namespace App\Http\Controllers;

use App\Jobs\RegeneratePlanJob;
use App\Models\Event;
use App\Models\TrainingPlan;
use App\Models\TrainingSession;
use App\Models\User;
use App\Models\WeekFeeling;
use App\Services\Plan\ManualReplan;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;

/**
 * „Wie war deine Woche?“ in der Sonntagsfrage (Jan, 02.01.2027, nur mit
 * Vorschau). Die Antwort gilt für die Woche danach ({@see WeekFeeling}).
 * Steht diese schon im Plan (Sonntag nach 19 Uhr, Montag), rechnet sie
 * sofort neu, nur sie, und zählt zu den drei Neuberechnungen am Tag.
 */
class WeekFeelController extends Controller
{
    /** Das aktive Laufziel, für das die Frage gilt, sonst null. */
    public static function eventFor(User $user): ?Event
    {
        $event = TrainingPlan::where('user_id', $user->id)->where('is_active', true)->first()?->event;

        return $event && WeekFeeling::applies($event) ? $event : null;
    }

    /** Die Zeile in der Sonntagsfrage, oder null. */
    public static function card(User $user): ?array
    {
        if (! $user->seesPreview() || ! ($event = self::eventFor($user))) {
            return null;
        }

        $rated  = WeekFeeling::ratedWeek();
        $answer = WeekFeeling::answerFor($user->id, $rated);
        $done   = TrainingSession::currentFor($user)
            ->where('type', '!=', 'rest')
            ->where('status', '!=', 'skipped')
            ->whereDate('planned_date', '>=', $rated->toDateString())
            ->whereDate('planned_date', '<=', $rated->addDays(6)->toDateString())
            ->get(['status']);
        $week = app(\App\Services\Plan\TrainingWeek::class)->week($user, $rated);

        return [
            'week_start' => $rated->toDateString(),
            'done'       => $done->where('status', 'completed')->count(),
            'total'      => $done->count(),
            'run_km'     => (float) ($week['run_km'] ?? 0),
            'answer'     => $answer,
            'sentence'   => $answer ? WeekFeeling::effectFor($event, $rated->addWeek())['sentence'] : null,
        ];
    }

    public function store(Request $request): JsonResponse
    {
        $user = Auth::user();
        abort_unless($user->seesPreview(), 403);

        $data  = $request->validate(['answer' => ['required', Rule::in(WeekFeeling::ANSWERS)]]);
        $today = CarbonImmutable::today();
        if (! $today->isSunday() && ! $today->isMonday()) {
            return response()->json(['error' => 'Die Frage gibt es sonntags und montags.'], 422);
        }
        $event = self::eventFor($user);
        if (! $event) {
            return response()->json(['error' => 'Die Frage gibt es nur mit einem laufenden Laufplan.'], 422);
        }

        $rated = WeekFeeling::ratedWeek();
        $row = WeekFeeling::where('user_id', $user->id)->whereDate('week_start', $rated->toDateString())->first()
            ?? new WeekFeeling(['user_id' => $user->id, 'week_start' => $rated->toDateString()]);
        $row->fill(['event_id' => $event->id, 'answer' => $data['answer']])->save();
        WeekFeeling::forget();

        $next   = $rated->addWeek();
        $effect = WeekFeeling::effectFor($event->fresh(), $next);

        $written    = TrainingSession::where('user_id', $user->id)
            ->whereHas('trainingPlan', fn ($q) => $q->where('is_active', true))
            ->where('status', 'planned')
            ->whereDate('planned_date', '>=', $next->max(CarbonImmutable::today())->toDateString())
            ->whereDate('planned_date', '<=', $next->addDays(6)->toDateString())
            ->exists();
        // Vor Sonntag 19 Uhr schreibt der Sonntagslauf die Woche ohnehin mit der Antwort.
        $late       = $today->isMonday() || now()->hour >= 19;
        $allowed    = ManualReplan::allowed($user);
        $replanning = $written && $late && $allowed
            && RegeneratePlanJob::request($user->id, RegeneratePlanJob::REASON_WEEK_FEEL, 20, $next->toDateString());

        return response()->json([
            'answer'     => $data['answer'],
            'sentence'   => $effect['sentence'],
            'replanning' => $replanning,
            'limit'      => $written && $late && ! $allowed ? ManualReplan::LIMIT_MESSAGE : null,
        ]);
    }
}
