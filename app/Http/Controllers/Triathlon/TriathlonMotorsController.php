<?php

namespace App\Http\Controllers\Triathlon;

use App\Http\Controllers\Controller;
use App\Models\Event;
use App\Models\TrainingSession;
use App\Models\User;
use App\Services\PaceFormat;
use App\Services\Swim\SwimWorkoutResolver;
use App\Services\Triathlon\TriathlonWorkouts;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/**
 * „Deine drei Motoren“ (Mockup T1, Bildschirm 3, von Jan am 20.12.2026
 * abgenommen): die Schwelle je Sportart mit Herkunft unter Ich → Dein
 * Training. Was fehlt, steht gestrichelt da und sagt, wie es dazukommt.
 *
 * Nur für die Triathlon-Beta (oder wer schon ein Triathlon-Ziel hat).
 * Kein Modellaufruf.
 */
class TriathlonMotorsController extends Controller
{
    public function show(Request $request): Response
    {
        $user = $request->user();
        abort_unless(self::allowed($user), 403);

        $profile = $user->runnerProfile;
        $css     = SwimWorkoutResolver::css($user);
        $run     = $profile?->thresholdDisplay();
        $test    = self::plannedFtpTest($user);

        return Inertia::render('More/Training/Triathlon', [
            'swim' => $css['sec'] ? [
                'value'  => PaceFormat::fromSeconds($css['sec']),
                'source' => $css['source'] === 'profile' ? 'selbst eingetragen' : 'aus deinen Schwimmeinheiten',
            ] : null,
            'run' => $run ? [
                'value'  => $run['pace'],
                'source' => $run['label'],
            ] : null,
            'ftp' => $profile?->ftp ? ['value' => (int) $profile->ftp, 'source' => 'eingetragen'] : null,
            // Ohne FTP: der Pulsbereich für lockeres Fahren (wie an den Radabschnitten).
            'bikeEasyHr' => ($lthr = TriathlonWorkouts::bikeLthr($profile))
                ? TriathlonWorkouts::withHeartRate([['power_low' => 0.60, 'power_high' => 0.75]], $lthr)[0]
                : null,
            'ftpTest' => $test ? [
                'id'   => $test->id,
                'date' => $test->planned_date->format('Y-m-d'),
                'label' => $test->planned_date->locale('de')->isoFormat('dd, D.M.'),
            ] : null,
        ]);
    }

    /**
     * „Test einplanen“: der FTP-Test für morgen, als eingeplante Einheit
     * ohne Plan und gepinnt — wie ein eingeplantes Workout. Eine
     * Neuberechnung des Plans nimmt ihn also nicht weg. Steht schon einer an,
     * passiert nichts.
     */
    public function scheduleFtpTest(Request $request, TriathlonWorkouts $workouts): RedirectResponse
    {
        $user = $request->user();
        abort_unless(self::allowed($user), 403);

        if (self::plannedFtpTest($user)) {
            return back();
        }

        $date = today()->addDay()->toDateString();
        $test = $workouts->ftpTest();

        DB::transaction(function () use ($user, $date, $test) {
            TrainingSession::create([
                'user_id'          => $user->id,
                'training_plan_id' => null,
                'event_id'         => null,
                'planned_date'     => $date,
                'status'           => 'planned',
                'type'             => 'cross_training',
                'sport_type'       => 'VirtualRide',
                'title'            => $test['title'],
                'description'      => $test['description'],
                'intensity'        => $test['intensity'],
                'duration_min'     => $test['duration_min'],
                'steps'            => $test['steps'],
                'workout_variant'  => $test['variant'],
                'pinned_at'        => now(),
                'sort_order'       => (int) TrainingSession::where('user_id', $user->id)
                    ->whereDate('planned_date', $date)->max('sort_order') + 1,
            ]);
        });

        return back()->with('success', 'Der FTP-Test steht morgen im Plan.');
    }

    /** Der nächste offene FTP-Test ab heute. */
    public static function plannedFtpTest(User $user): ?TrainingSession
    {
        return TrainingSession::currentFor($user)
            ->where('workout_variant', TriathlonWorkouts::FTP_TEST)
            ->where('status', 'planned')
            ->whereDate('planned_date', '>=', today())
            ->orderBy('planned_date')
            ->first();
    }

    public static function allowed(User $user): bool
    {
        return $user->hasTriathlon()
            || Event::where('user_id', $user->id)->where('sport', Event::SPORT_TRIATHLON)->exists();
    }
}
