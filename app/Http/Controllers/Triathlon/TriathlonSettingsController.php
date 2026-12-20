<?php

namespace App\Http\Controllers\Triathlon;

use App\Http\Controllers\Controller;
use App\Jobs\RegeneratePlanJob;
use App\Models\Event;
use App\Models\RunnerProfile;
use App\Models\TrainingPlan;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;

/**
 * Was ein Triathlonplan über die Woche wissen muss und das Wochenraster
 * nicht hergibt (Mockup T1, Bildschirm „Zeit“): Beckentage, Tage fürs Rad
 * draußen, „Zwei am Tag“ (Vorgabe aus, Jan), Bahnlänge und womit drinnen
 * gefahren wird.
 *
 * Läuft schon ein Triathlonplan und ändert sich etwas, das das Gerüst liest,
 * rechnet der Plan ab morgen neu — dieselbe Regel wie beim Wochenraster.
 */
class TriathlonSettingsController extends Controller
{
    public const DAYS  = ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'];
    public const TOOLS = ['zwift', 'rouvy', 'mywhoosh', 'other', 'none'];

    public function update(Request $request): JsonResponse
    {
        $user = Auth::user();
        abort_unless($user->hasTriathlon() || self::hasTriathlonGoal($user->id), 403);

        $data = $request->validate([
            'pool_days'          => 'array',
            'pool_days.*'        => Rule::in(self::DAYS),
            'bike_outdoor_days'  => 'array',
            'bike_outdoor_days.*'=> Rule::in(self::DAYS),
            'doubles'            => 'boolean',
            'pool_length'        => 'nullable|in:25,50',
            'indoor_tool'        => ['nullable', Rule::in(self::TOOLS)],
        ]);

        $profile = RunnerProfile::firstOrCreate(['user_id' => $user->id]);
        $before  = self::inPlan($profile);

        $profile->fill(array_filter([
            'tri_pool_days'         => array_key_exists('pool_days', $data) ? array_values(array_unique($data['pool_days'])) : null,
            'tri_bike_outdoor_days' => array_key_exists('bike_outdoor_days', $data) ? array_values(array_unique($data['bike_outdoor_days'])) : null,
            'tri_doubles'           => array_key_exists('doubles', $data) ? (bool) $data['doubles'] : null,
            'tri_pool_length'       => isset($data['pool_length']) ? (int) $data['pool_length'] : null,
            'tri_indoor_tool'       => $data['indoor_tool'] ?? null,
        ], fn ($v) => $v !== null))->save();

        $updating = false;
        if ($before !== self::inPlan($profile->fresh()) && $user->onboarding_completed_at) {
            $plan = TrainingPlan::where('user_id', $user->id)->where('is_active', true)
                ->whereHas('event', fn ($q) => $q->where('sport', Event::SPORT_TRIATHLON))->first();
            if ($plan) {
                RegeneratePlanJob::request($user->id, RegeneratePlanJob::REASON_SETTINGS, 20);
                $updating = true;
            }
        }

        return response()->json(['success' => true, 'plan_updating' => $updating]);
    }

    /** Was das Gerüst davon liest (Bahnlänge und Rolle ändern keinen Tag). */
    public static function inPlan(RunnerProfile $profile): array
    {
        $pool    = $profile->tri_pool_days ?? [];
        $outdoor = $profile->tri_bike_outdoor_days ?? [];
        sort($pool);
        sort($outdoor);

        return [$pool, $outdoor, (bool) $profile->tri_doubles];
    }

    private static function hasTriathlonGoal(int $userId): bool
    {
        return Event::where('user_id', $userId)->where('sport', Event::SPORT_TRIATHLON)->exists();
    }
}
