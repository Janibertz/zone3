<?php

namespace App\Services\Multisport;

use App\Models\Activity;
use Illuminate\Support\Collection;

/**
 * Eine Koppel oder ein Rennen aus mehreren Aktivitäten (Paket T0, Jans
 * Antwort 9 vom 19.12.2026: nicht jede Uhr kann Multisport).
 *
 * Die meisten Uhren schicken Schwimmen, Rad und Laufen als einzelne
 * Aktivitäten. Zone3 fasst sie beim Lesen zusammen: Aktivitäten
 * **verschiedener** Sportarten, die höchstens `MAX_GAP_SECONDS` nach dem
 * Ende der vorigen beginnen, sind eine Gruppe; die Lücke ist die
 * Wechselzeit. Alltag (Gehen, kurze Radwege, {@see Activity::isEveryday()})
 * zählt nie — sonst würde das Auslaufen zu Fuß an jeden Lauf gehängt.
 *
 * Nur Lesen: nichts wird gespeichert, kein Import ändert sich.
 */
final class MultisportGroups
{
    public const MAX_GAP_SECONDS = 15 * 60;

    /** Uhren runden Start und Ende; ein kleiner Überlapp ist kein Fehler. */
    private const OVERLAP_SECONDS = 60;

    /**
     * @param  iterable<Activity>  $activities
     * @return list<array{activity_ids: list<int>, sports: list<string>, transitions: list<int>, elapsed: int}>
     */
    public static function find(iterable $activities): array
    {
        $list = Collection::make($activities)
            ->filter(fn (Activity $a) => $a->start_date !== null && ! $a->isEveryday())
            ->sortBy(fn (Activity $a) => $a->start_date->getTimestamp())
            ->values();

        $groups = [];
        $current = [];

        foreach ($list as $activity) {
            $prev = end($current) ?: null;

            if ($prev && self::follows($prev, $activity)) {
                $current[] = $activity;
                continue;
            }

            self::close($current, $groups);
            $current = [$activity];
        }

        self::close($current, $groups);

        return $groups;
    }

    private static function follows(Activity $prev, Activity $next): bool
    {
        if (Activity::sportFamily($prev->type) === Activity::sportFamily($next->type)) {
            return false;
        }

        $gap = self::gap($prev, $next);

        return $gap >= -self::OVERLAP_SECONDS && $gap <= self::MAX_GAP_SECONDS;
    }

    private static function gap(Activity $prev, Activity $next): int
    {
        $end = $prev->start_date->getTimestamp() + (int) ($prev->elapsed_time ?: $prev->moving_time);

        return $next->start_date->getTimestamp() - $end;
    }

    /** @param list<Activity> $current */
    private static function close(array $current, array &$groups): void
    {
        if (count($current) < 2) {
            return;
        }

        $transitions = [];
        for ($i = 1; $i < count($current); $i++) {
            $transitions[] = max(0, self::gap($current[$i - 1], $current[$i]));
        }

        $first = $current[0];
        $last  = $current[count($current) - 1];

        $groups[] = [
            'activity_ids' => array_map(fn (Activity $a) => (int) $a->id, $current),
            'sports'       => array_map(fn (Activity $a) => Activity::sportFamily($a->type), $current),
            'transitions'  => $transitions,
            'elapsed'      => $last->start_date->getTimestamp() + (int) ($last->elapsed_time ?: $last->moving_time)
                - $first->start_date->getTimestamp(),
        ];
    }
}
