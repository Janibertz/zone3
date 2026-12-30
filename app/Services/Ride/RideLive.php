<?php

namespace App\Services\Ride;

use App\Models\Activity;
use App\Models\TrainingSession;
use App\Models\User;
use Illuminate\Support\Facades\Cache;

/**
 * Live-Ansicht am iPhone (Jan, 24.12.2026, Boards 8 bis 11 im Ride-Mockup):
 * die Fahrt läuft am Laptop, das iPhone desselben Kontos zeigt die Werte und
 * steuert (Leichter, Schwerer, Pause). Kein Koppeln: der Laptop meldet einmal
 * pro Sekunde seinen Stand, das iPhone fragt ihn ab und legt Befehle ab, die
 * der Laptop mit der nächsten Meldung abholt.
 *
 * Nichts davon wird gespeichert: der Stand liegt nur im Cache und fällt von
 * selbst weg, sobald der Laptop schweigt.
 */
class RideLive
{
    /** So lange gilt ein Stand ohne neue Meldung. */
    public const TTL = 15;
    /** So lange steht die Auswertung nach der Fahrt am iPhone. */
    public const DONE_TTL = 900;
    public const COMMANDS = ['easier', 'harder', 'pause', 'resume'];
    private const MAX_PENDING = 10;

    private static function key(int $userId): string
    {
        return "ride-live:{$userId}";
    }

    private static function commandKey(int $userId): string
    {
        return "ride-live-cmd:{$userId}";
    }

    /**
     * Der Laptop meldet seinen Stand und bekommt die wartenden Befehle.
     *
     * @return string[]
     */
    public static function beat(User $user, TrainingSession $session, array $values): array
    {
        $state = [
            'session_id' => $session->id,
            'title'      => $session->title,
            'phase'      => $values['phase'],
            'paused_by'  => $values['paused_by'] ?? null,
            'elapsed'    => (int) $values['elapsed'],
            'power'      => (int) $values['power'],
            'target'     => (int) $values['target'],
            'heart_rate' => isset($values['heart_rate']) ? (int) $values['heart_rate'] : null,
            'cadence'    => isset($values['cadence']) ? (int) $values['cadence'] : null,
            'bias'       => round((float) ($values['bias'] ?? 1), 2),
            'grade'      => round((float) ($values['grade'] ?? 0), 1),
            'steering'   => (bool) ($values['steering'] ?? true),
            'at'         => now()->getTimestamp(),
        ];

        // Eine verspätete Meldung überschreibt die Auswertung derselben Fahrt nicht.
        $now = self::state($user);
        if (($now['phase'] ?? null) === 'done' && $now['session_id'] === $session->id && $now['at'] > now()->getTimestamp() - 30) {
            return [];
        }

        if (! in_array($state['phase'], ['riding', 'paused'], true)) {
            Cache::put(self::key($user->id), $state, self::TTL);
            Cache::forget(self::commandKey($user->id));

            return [];
        }

        $commands = Cache::lock(self::commandKey($user->id) . ':lock', 3)
            ->block(2, fn () => (array) Cache::pull(self::commandKey($user->id), []));

        // Die Meldung beschreibt den Stand vor diesen Befehlen. Ohne das sähe
        // das iPhone nach „Weiter“ noch eine Sekunde lang „Pause“, und ein
        // Tipp auf „Schwerer“ in dieser Sekunde ginge ins Leere (30.12.2026).
        Cache::put(self::key($user->id), self::afterCommands($state, $commands), self::TTL);

        return $commands;
    }

    /** Pause und Weiter, wie der Laptop sie gleich ausführt. */
    private static function afterCommands(array $state, array $commands): array
    {
        foreach ($commands as $action) {
            if ($action === 'pause' && $state['phase'] === 'riding') {
                $state['phase']     = 'paused';
                $state['paused_by'] = 'hand';
            } elseif ($action === 'resume' && $state['phase'] === 'paused') {
                $state['phase']     = 'riding';
                $state['paused_by'] = null;
            }
        }

        return $state;
    }

    /** Was das iPhone sieht: die laufende Fahrt, die Auswertung danach, oder nichts. */
    public static function state(User $user): ?array
    {
        $state = Cache::get(self::key($user->id));

        return is_array($state) ? $state : null;
    }

    /** Ein Befehl vom iPhone. Nur, solange am Laptop eine Fahrt läuft. */
    public static function command(User $user, string $action): bool
    {
        $state = self::state($user);
        if (! $state || ! in_array($state['phase'], ['riding', 'paused'], true) || ! in_array($action, self::COMMANDS, true)) {
            return false;
        }

        Cache::lock(self::commandKey($user->id) . ':lock', 3)->block(2, function () use ($user, $action) {
            $pending   = (array) Cache::get(self::commandKey($user->id), []);
            $pending[] = $action;
            Cache::put(self::commandKey($user->id), array_slice($pending, -self::MAX_PENDING), self::TTL);
        });

        return true;
    }

    /** Die Fahrt ist gespeichert: am iPhone steht ab jetzt die Auswertung. */
    public static function finished(User $user, TrainingSession $session, Activity $activity, ?array $execution, ?string $fitUrl): void
    {
        $blocks = array_values(array_filter(array_map(
            fn ($b) => isset($b['actual_watts']) ? ['watts' => (int) $b['actual_watts'], 'score' => (int) ($b['score'] ?? 0)] : null,
            $execution['blocks'] ?? [],
        )));

        Cache::put(self::key($user->id), [
            'session_id' => $session->id,
            'title'      => $session->title,
            'phase'      => 'done',
            'at'         => now()->getTimestamp(),
            'result'     => [
                'seconds'    => (int) $activity->moving_time,
                'score'      => isset($execution['score']) ? (int) $execution['score'] : null,
                'watts'      => $activity->average_watts ? (int) round($activity->average_watts) : null,
                'heart_rate' => $activity->average_heartrate ? (int) round($activity->average_heartrate) : null,
                'cadence'    => self::cadence($activity),
                'blocks'     => array_slice($blocks, 0, 12),
                'url'        => route('activities.show', $activity->id),
                'fit_url'    => $fitUrl,
            ],
        ], self::DONE_TTL);
        Cache::forget(self::commandKey($user->id));
    }

    /** Mittlere Trittfrequenz: steht nur an den Runden, gewichtet nach ihrer Dauer. */
    private static function cadence(Activity $activity): ?int
    {
        $sum = 0;
        $time = 0;
        foreach ((array) $activity->laps as $lap) {
            $seconds = (int) ($lap['moving_time'] ?? $lap['elapsed_time'] ?? 0);
            if (! empty($lap['average_cadence']) && $seconds > 0) {
                $sum  += $lap['average_cadence'] * $seconds;
                $time += $seconds;
            }
        }

        return $time > 0 ? (int) round($sum / $time) : null;
    }

    /** „Fertig“ am iPhone oder am Laptop: die Auswertung verschwindet. */
    public static function clear(User $user): void
    {
        Cache::forget(self::key($user->id));
        Cache::forget(self::commandKey($user->id));
    }
}
