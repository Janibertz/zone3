<?php

namespace App\Services\Plan;

use App\Models\User;
use Illuminate\Support\Facades\Cache;

/**
 * „Plan aktualisieren“ von Hand: höchstens LIMIT Neuberechnungen mit
 * Modellaufruf am Tag je Athlet (Jan, 08.12.2026).
 *
 * Gezählt wird nur, was das Modell wirklich fragt
 * ({@see \App\Jobs\RegeneratePlanJob}): passt der Plan schon, kostet der
 * Knopf nichts und verbraucht keinen der drei. Admins zählen nicht.
 */
class ManualReplan
{
    public const LIMIT = 3;

    public const LIMIT_MESSAGE = 'Du hast deinen Plan heute schon dreimal neu berechnen lassen. Morgen wieder möglich.';

    private static function key(int $userId): string
    {
        return 'plan-manual-replan:'.$userId.':'.now()->toDateString();
    }

    public static function used(int $userId): int
    {
        return (int) Cache::get(self::key($userId), 0);
    }

    /** Wie viele heute noch gehen; null = unbegrenzt (Admin). */
    public static function left(User $user): ?int
    {
        if ($user->is_admin) {
            return null;
        }

        return max(0, self::LIMIT - self::used($user->id));
    }

    public static function allowed(User $user): bool
    {
        return $user->is_admin || self::used($user->id) < self::LIMIT;
    }

    /** Ein Modellaufruf für „Plan aktualisieren“ ist passiert. */
    public static function count(int $userId): void
    {
        $key = self::key($userId);
        Cache::add($key, 0, now()->endOfDay()->addHour());
        Cache::increment($key);
    }
}
