<?php

namespace App\Services\Friends;

use App\Models\FriendSetting;
use App\Models\TrainingSession;
use App\Models\User;
use Carbon\CarbonImmutable;

/**
 * Die eine Regel, was Freunde sehen (Paket A, Jan 09.12.2026).
 *
 * - Erledigte Einheiten: geteilt, wenn der Athlet teilt (`share_sessions`,
 *   Vorgabe an) und die Einheit nicht einzeln abgewählt ist
 *   (`training_sessions.friends_shared`). Nie Ruhetage, nie Alltag
 *   (Gehen, kurze Radwege).
 * - Zahlen (Strecke, Zeit, Tempo): nur mit `show_numbers` (Vorgabe an),
 *   aus jeder Quelle, auch Strava (Jan, 09.12.2026).
 * - Der Plan: je Freund `none` (Vorgabe), `week` (laufende Woche bis heute
 *   in sieben Tagen) oder `full`. Geplante Einheiten nie mit Tempo.
 * - Nie: Tagesform, Readiness, Werte der Uhr, Coach-Chat, Gedächtnis, der
 *   Grund einer Pause oder einer ausgelassenen Einheit. Keine Methode hier
 *   gibt sie heraus, und keine Ansicht für Freunde liest sie.
 */
class FriendVisibility
{
    public function __construct(private Friends $friends) {}

    /** Zeigt der Athlet diese Einheit seinen Freunden? */
    public function shares(TrainingSession $s, FriendSetting $owner): bool
    {
        if (! $this->shareable($s)) {
            return false;
        }

        return $s->friends_shared ?? $owner->share_sessions;
    }

    /** Lässt sich die Einheit überhaupt teilen? Erledigt, kein Ruhetag, kein Alltag. */
    public function shareable(TrainingSession $s): bool
    {
        return $s->status === 'completed'
            && $s->type !== 'rest'
            && ! ($s->activity && $s->activity->isEveryday());
    }

    /** Darf `$viewer` die erledigte Einheit sehen? Der Athlet selbst immer. */
    public function canSee(User $viewer, TrainingSession $s): bool
    {
        if ($s->user_id === $viewer->id) {
            return $this->shareable($s);
        }

        return $this->friends->areFriends($viewer, $s->user_id)
            && $this->shares($s, $this->friends->settings($s->user_id));
    }

    /**
     * Der Zeitraum des Plans, den `$owner` dem `$viewer` zeigt, oder null.
     *
     * @return array{from: CarbonImmutable, until: ?CarbonImmutable}|null  until null = ohne Ende
     */
    public function planWindow(User|int $owner, User|int $viewer, ?CarbonImmutable $today = null): ?array
    {
        $today ??= CarbonImmutable::today();
        $monday = $today->startOfWeek();

        return match ($this->friends->planLevel($owner, $viewer)) {
            'week'  => ['from' => $monday, 'until' => $today->addDays(7)],
            'full'  => ['from' => $monday, 'until' => null],
            default => null,
        };
    }

    public function showsPlanOn(User|int $owner, User|int $viewer, CarbonImmutable $day): bool
    {
        $window = $this->planWindow($owner, $viewer);

        return $window !== null
            && $day->gte($window['from'])
            && ($window['until'] === null || $day->lte($window['until']));
    }
}
