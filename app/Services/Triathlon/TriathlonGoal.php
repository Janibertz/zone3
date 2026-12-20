<?php

namespace App\Services\Triathlon;

use App\Models\Event;
use App\Models\User;
use Illuminate\Http\Request;

/**
 * Ein Triathlon-Ziel anlegen oder ändern — die eine Stelle für Rennen-Seite
 * und Onboarding (Paket T1, geschlossene Beta, Jan 20.12.2026).
 *
 * Nur wer im Admin freigeschaltet ist, darf eins anlegen ({@see User::hasTriathlon()}).
 * Ein bestehendes Triathlon-Ziel bleibt änderbar, auch wenn die Beta danach
 * ausgeblendet wird. Mittel- und Langdistanz kommen später (Jan: im Ziel
 * ausgegraut), darum nimmt T1 nur Volks, Sprint und Olympisch an.
 */
final class TriathlonGoal
{
    public const OFFERED = ['tri_volks', 'tri_sprint', 'tri_olympic'];

    public static function requested(Request $request): bool
    {
        return $request->input('sport') === Event::SPORT_TRIATHLON;
    }

    public static function allowed(User $user, ?Event $event = null): bool
    {
        return $user->hasTriathlon() || ($event?->isTriathlon() ?? false);
    }

    /**
     * Prüft die Eingabe und gibt die Spalten des Ziels zurück.
     *
     * @return array<string, mixed>
     */
    public static function validate(Request $request, bool $nameRequired, bool $future = true): array
    {
        $data = $request->validate([
            'name'                => ($nameRequired ? 'required' : 'nullable') . '|string|max:150',
            'event_date'          => 'required_without:race_date|nullable|date' . ($future ? '|after:today' : ''),
            'race_date'           => 'required_without:event_date|nullable|date' . ($future ? '|after:today' : ''),
            'race_distance'       => 'required|string|in:' . implode(',', self::OFFERED),
            'swim_m'              => 'nullable|integer|min:100|max:10000',
            'bike_km'             => 'nullable|numeric|min:2|max:250',
            'run_km'              => 'nullable|numeric|min:1|max:50',
            'priority'            => 'nullable|in:A,B,C',
            'target_time_hours'   => 'nullable|integer|min:0|max:23',
            'target_time_minutes' => 'nullable|integer|min:0|max:59',
            'notes'               => 'nullable|string|max:1000',
        ], [
            'race_date.required_without'  => 'Wann ist dein Rennen? Bitte wähle das Datum.',
            'event_date.required_without' => 'Wann ist dein Rennen? Bitte wähle das Datum.',
            'race_date.after'  => 'Das Rennen muss in der Zukunft liegen.',
            'event_date.after' => 'Das Rennen muss in der Zukunft liegen.',
        ]);

        $free = (bool) (TriathlonDistance::get($data['race_distance'])['free_legs'] ?? false);

        return array_filter([
            'name'                => $data['name'] ?? null,
            'goal_type'           => 'race',
            'open_focus'          => null,
            'sport'               => Event::SPORT_TRIATHLON,
            'event_date'          => $data['event_date'] ?? $data['race_date'],
            'race_distance'       => $data['race_distance'],
            'distance_km'         => null,
            'swim_m'              => $free ? ($data['swim_m'] ?? null) : null,
            'bike_km'             => $free ? ($data['bike_km'] ?? null) : null,
            'run_km'              => $free ? ($data['run_km'] ?? null) : null,
            'priority'            => $data['priority'] ?? 'A',
            'target_time_hours'   => $data['target_time_hours'] ?? 0,
            'target_time_minutes' => $data['target_time_minutes'] ?? 0,
            'target_yards'        => null,
            'notes'               => $data['notes'] ?? null,
        ], fn ($v, $k) => $v !== null || in_array($k, ['open_focus', 'distance_km', 'swim_m', 'bike_km', 'run_km', 'target_yards'], true), ARRAY_FILTER_USE_BOTH);
    }
}
