<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\PhoneHealth\PhoneHealthImporter;
use App\Services\PhoneHealth\PhoneWorkoutImporter;
use App\Services\PhoneHealth\Platform;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Apple Health aus der iOS-App (08.11.2026) und Health Connect aus der
 * Android-App (08.12.2026). Welche der beiden, sagt die Route (`platform`).
 *
 * Der Server kann keins von beiden abfragen; die App liest auf dem Telefon
 * und schickt. Ohne Einwilligung (`users.apple_health_consent_at` bzw.
 * `health_connect_consent_at`) nimmt der Server nichts an — die Werte gehen
 * in die Prompts, und das verlangt einen eigenen Haken (Apple-Richtlinie
 * 5.1.3, Googles Health-Connect-Richtlinie, Jans Entscheidung).
 */
class PhoneHealthController extends Controller
{
    /** Höchstens so viele Tage bzw. Trainings je Anfrage (Rückblick 30 bzw. 90 Tage; die App schickt Trainings in Paketen zu 25). */
    public const MAX_DAYS = 60;

    public const MAX_WORKOUTS = 120;

    /** Einwilligung geben oder widerrufen (Profil → Verbindungen → Apple Health bzw. Health Connect). */
    public function consent(Request $request, PhoneHealthImporter $health, string $platform): RedirectResponse
    {
        $platform = Platform::from($platform);
        $request->validate(['enabled' => 'required|boolean']);
        $user = $request->user();

        if ($request->boolean('enabled')) {
            $request->validate(['ai_consent' => 'accepted']);
            $user->forceFill([$platform->consentColumn => $user->{$platform->consentColumn} ?? now()])->save();
        } else {
            // Widerruf löscht die Erholungswerte. Aktivitäten bleiben wie bei
            // Garmin — sie sind Trainingshistorie, kein Gesundheitswert.
            $user->forceFill([
                $platform->consentColumn          => null,
                $platform->syncedColumn           => null,
                $platform->activitiesSyncedColumn => null,
            ])->save();
            $health->forget($platform, $user);
        }

        return back();
    }

    public function metrics(Request $request, PhoneHealthImporter $health, string $platform): JsonResponse
    {
        $platform = Platform::from($platform);
        $data = $request->validate([
            'days'               => 'present|array|max:' . self::MAX_DAYS,
            'days.*.date'        => 'required|date_format:Y-m-d',
            'days.*.sleep_min'   => 'nullable|numeric|min:0|max:1440',
            'days.*.hrv_ms'      => 'nullable|numeric|min:1|max:400',
            'days.*.resting_hr'  => 'nullable|numeric|min:20|max:200',
            'days.*.vo2max'      => 'nullable|numeric|min:10|max:100',
            'days.*.spo2'        => 'nullable|numeric|min:50|max:100',
            'days.*.respiration' => 'nullable|numeric|min:3|max:60',
        ]);

        $user    = $request->user();
        $written = self::oneAtATime($platform, $user->id, 'metrics', fn () => $health->store($platform, $user, $data['days']));

        return response()->json(['accepted' => $written !== null, 'written' => $written ?? []]);
    }

    public function workouts(Request $request, PhoneWorkoutImporter $workouts, string $platform): JsonResponse
    {
        $platform = Platform::from($platform);
        $data = $request->validate([
            'workouts'                   => 'present|array|max:' . self::MAX_WORKOUTS,
            'workouts.*.start'           => 'required|date',
            'workouts.*.end'             => 'required|date',
            'workouts.*.type'            => 'required|string|max:60',
            'workouts.*.duration_s'      => 'required|numeric|min:0|max:172800',
            'workouts.*.distance_m'      => 'nullable|numeric|min:0|max:1000000',
            'workouts.*.avg_hr'          => 'nullable|numeric|min:20|max:250',
            'workouts.*.max_hr'          => 'nullable|numeric|min:20|max:250',
            'workouts.*.source_name'     => 'nullable|string|max:120',
            'workouts.*.laps'            => 'nullable|array|max:300',
            'workouts.*.laps.*.duration_s' => 'required|numeric|min:0',
            'workouts.*.laps.*.distance_m' => 'nullable|numeric|min:0',
            'workouts.*.laps.*.avg_hr'   => 'nullable|numeric|min:20|max:250',
            'workouts.*.laps.*.max_hr'   => 'nullable|numeric|min:20|max:250',
            // Die Messpunkte prüft eine Schleife, keine Platzhalter-Regel
            // (`stream.*.*`): Laravel faltet jeden Platzhalter für jeden Punkt
            // einzeln aus, und das wächst quadratisch. 6 Läufe mit je 2.000
            // Punkten brauchten 20 s, 25 im Rückblick über 90 Tage liefen in
            // die 30 s des Webservers (11.12.2026, Athlet 30).
            'workouts.*.stream'          => ['nullable', 'array', 'max:4000', self::streamRule()],
        ]);

        $user     = $request->user();
        $outcomes = self::oneAtATime($platform, $user->id, 'workouts', fn () => $workouts->store($platform, $user, $data['workouts']));

        return response()->json(['accepted' => $outcomes !== null, 'outcomes' => $outcomes ?? []]);
    }

    /** Jeder Messpunkt ist [Sekunde, Meter], beides eine Zahl ab 0. */
    private static function streamRule(): \Closure
    {
        return function (string $attribute, mixed $value, \Closure $fail): void {
            foreach ((array) $value as $i => $point) {
                if (! is_array($point) || count($point) !== 2 || ! array_is_list($point)) {
                    $fail("{$attribute}.{$i} muss zwei Werte haben.");

                    return;
                }
                foreach ($point as $number) {
                    if (! is_numeric($number) || $number < 0) {
                        $fail("{$attribute}.{$i} muss aus Zahlen ab 0 bestehen.");

                        return;
                    }
                }
            }
        };
    }

    /**
     * Ein Abgleich je Athlet und Art zur Zeit. Die App schickt beim Öffnen
     * und die Karte im Profil mit „force“ — beide zugleich legten denselben
     * Tag doppelt an (29.11.2026, Duplicate entry auf user_id+date).
     */
    private static function oneAtATime(Platform $platform, int $userId, string $kind, \Closure $work): mixed
    {
        return Cache::lock("{$platform->key}-health:{$kind}:{$userId}", 120)->block(60, $work);
    }

    /**
     * Was die App wissen muss, um zu lesen und zu schicken. Geteilt als
     * `auth.appleHealth` bzw. `auth.healthConnect`; null = keine Einwilligung.
     */
    public static function state(?User $user, ?Platform $platform = null): ?array
    {
        $platform ??= Platform::apple();

        if (! $user || ! $platform->consented($user)) {
            return null;
        }

        return [
            // Nur die führende Quelle schreibt (HealthSources): jede Uhr mit
            // eigener Anbindung geht vor, und hat jemand beide Telefone
            // freigegeben, Apple Health vor Health Connect.
            'metrics'          => \App\Services\Health\HealthSources::reads($user, $platform->healthSource),
            'workouts'         => $user->activitySource() === $platform->activitySource,
            'metrics_synced'   => $user->{$platform->syncedColumn} !== null,
            'workouts_synced'  => $user->{$platform->activitiesSyncedColumn} !== null,
        ];
    }
}
