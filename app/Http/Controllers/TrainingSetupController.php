<?php

namespace App\Http\Controllers;

use App\Models\RunnerProfile;
use App\Services\Training\TrainingSetup;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Die Unterseiten unter „Ich“, auf denen der Athlet sein Training einstellt:
 * Woche, Laufen, Kraft, Rad, Schwimmen (Konzept 3, Jan 19.12.2026).
 *
 * Gespeichert wird über dieselben Endpunkte wie im Onboarding
 * (`onboarding.availability`, `.strength`, `.bike`, `.training-model`,
 * `profile.swim`, `runner.profile.store`); hier entstehen nur die Seiten und
 * die Vorschau, was eine Änderung aus dem Plan macht.
 */
class TrainingSetupController extends Controller
{
    public function __construct(private TrainingSetup $setup) {}

    public function week(Request $request): Response
    {
        $user    = $request->user();
        $profile = $user->runnerProfile;

        $overview = $this->setup->overview($user);

        return Inertia::render('More/Training/Week', [
            'overview'  => $overview,
            'grid'      => $this->setup->grid($profile?->weekly_availability),
            'sports'    => TrainingSetup::sports($profile, $overview['counts'], TrainingSetup::triathlonPlan($user->id)),
            'bike'      => $this->bikeSettings($profile),
            'norwegian' => ($profile?->trainingModelOn(now()->toImmutable()) ?? 'polarized') === 'norwegian'
                || $profile?->training_model_next === 'norwegian',
        ]);
    }

    public function run(Request $request): Response
    {
        $user    = $request->user();
        $profile = $user->runnerProfile;
        $profile?->settlePendingTrainingModel();

        return Inertia::render('More/Training/Run', [
            'runnerProfile'      => $profile?->only([
                'threshold_heart_rate', 'max_heart_rate', 'threshold_speed', 'pace_zones',
                'training_model', 'training_model_next', 'training_model_next_from',
                'running_experience_years', 'has_lactate_meter', 'hills_available',
            ]),
            'vdot'               => $profile?->vdotInfo(),
            'thresholdDisplay'   => $profile?->thresholdDisplay(),
            'norwegianReadiness' => app(\App\Services\TrainingModelService::class)->norwegianReadiness($profile, $user->id),
        ]);
    }

    public function strength(Request $request): Response
    {
        $profile = $request->user()->runnerProfile;

        return Inertia::render('More/Training/Strength', [
            'strength' => [
                'strength_enabled'       => (bool) ($profile?->strength_enabled ?? false),
                'strength_days_per_week' => $profile?->strength_days_per_week ?? 2,
                'strength_equipment'     => $profile?->strength_equipment ?? [],
                'strength_experience'    => $profile?->strength_experience ?? 'intermediate',
            ],
        ]);
    }

    public function bike(Request $request): Response
    {
        $user    = $request->user();
        $profile = $user->runnerProfile;

        return Inertia::render('More/Training/Bike', [
            'bike'          => $this->bikeSettings($profile),
            'ftpSuggestion' => app(\App\Services\Bike\FtpCheck::class)->suggestionFor($user),
            'indoor'        => collect([
                $user->intervalsConnection ? 'Zwift' : null,
                $user->rouvyConnection ? 'ROUVY' : null,
            ])->filter()->values(),
        ]);
    }

    /** Die Rad-Einstellungen in der Form, die `onboarding.bike` nimmt. */
    private function bikeSettings(?RunnerProfile $profile): array
    {
        return [
            'bike_enabled'        => (bool) ($profile?->bike_enabled ?? false),
            'bike_season'         => $profile?->bike_season ?? 'winter',
            'bike_purpose'        => $profile?->bike_purpose ?? 'both',
            'bike_max_per_week'   => $profile?->bike_max_per_week ?? 2,
            'bike_preferred_days' => $profile?->bike_preferred_days ?? [],
            'ftp'                 => $profile?->ftp,
        ];
    }

    public function swim(Request $request): Response
    {
        return Inertia::render('More/Training/Swim', [
            'swimTempo' => \App\Services\Swim\SwimWorkoutResolver::choices($request->user()),
        ]);
    }

    /**
     * Was eine Änderung aus dem Plan machen würde — vorher und nachher, ohne
     * etwas zu speichern und ohne Modell (POST, weil die Rechnung das Gerüst
     * bis zum Rennen baut).
     */
    public function preview(Request $request): JsonResponse
    {
        $data = $request->validate([
            'availability'                => ['sometimes', 'array'],
            'availability.*.available'    => ['required_with:availability', 'boolean'],
            'availability.*.duration_min' => ['nullable', 'integer', 'min:0', 'max:300'],
            'availability.*.second_min'   => ['nullable', 'integer', 'min:0', 'max:120'],
            'availability.*.fixed'        => ['nullable', 'array'],
            'availability.*.fixed.type'   => ['nullable', Rule::in(array_keys(TrainingSetup::FIXED_LABELS))],
            'availability.*.fixed.label'  => ['nullable', 'string', 'max:40'],
            'bike'                        => ['sometimes', 'array'],
            'bike.bike_enabled'           => ['sometimes', 'boolean'],
            'bike.bike_season'            => ['sometimes', Rule::in(RunnerProfile::BIKE_SEASONS)],
            'bike.bike_purpose'           => ['sometimes', Rule::in(['easy', 'intervals', 'both'])],
            'bike.bike_max_per_week'      => ['sometimes', 'integer', 'min:1', 'max:4'],
            'bike.bike_preferred_days'    => ['sometimes', 'array'],
            'strength'                    => ['sometimes', 'array'],
            'strength.strength_enabled'   => ['sometimes', 'boolean'],
            'strength.strength_days_per_week' => ['sometimes', 'integer', 'min:1', 'max:4'],
        ]);

        $changes = array_merge(
            isset($data['availability']) ? ['weekly_availability' => $data['availability']] : [],
            $data['bike'] ?? [],
            $data['strength'] ?? [],
        );

        $user = $request->user();

        return response()->json([
            'before' => $this->setup->overview($user),
            'after'  => $this->setup->overview($user, $changes),
        ]);
    }
}
