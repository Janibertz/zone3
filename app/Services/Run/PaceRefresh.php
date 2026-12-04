<?php

namespace App\Services\Run;

use App\Models\RunnerProfile;
use App\Models\TrainingSession;
use App\Models\User;
use App\Models\Event;
use App\Services\AI\SessionContentService;
use App\Services\PaceFormat;
use App\Services\TrainingPaceService;
use App\Services\Vdot;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Geplante Läufe folgen einer neuen Schwelle (Jan, 04.12.2026).
 *
 * Eine Neuberechnung des Plans lässt jeden Tag stehen, der zum Gerüst passt —
 * samt den Tempi, mit denen er gebaut wurde. Hob eine Bestzeit den VDOT oder
 * senkte eine neue Schwelle ihn, liefen die schon geplanten Einheiten bis zu
 * drei Wochen in den alten Tempi weiter, während Profil, Zonen und jede neu
 * gebaute Einheit die neuen zeigten.
 *
 * Diese Klasse ist die eine Stelle, die das nachzieht, ohne Modell und ohne
 * den Ablauf anzufassen: jeder Abschnitt aus dem Katalog kennt den Namen
 * seines Tempos ({@see PaceKeys}) und wird damit neu ausgerechnet. Ein
 * Abschnitt nach Zeit behält seine Dauer (die Strecke folgt), einer nach
 * Strecke seine Meter. Was keinen Schlüssel trägt, bleibt: ein Wunsch-Tempo
 * aus dem Coach-Chat, ein Builder-Workout, das Renntempo der Woche.
 *
 * Nachgezogen wird erst, wenn sich die geltende Schwelle um mindestens
 * {@see MIN_SHIFT} bewegt hat — gemessen an dem VDOT, auf dem die geplanten
 * Einheiten zuletzt standen (`runner_profiles.paces_vdot`). Sonst wechselte
 * jede Einheit nach jedem Lauf um eine Sekunde, und jede Uhr bekäme sie neu.
 */
class PaceRefresh
{
    /** Ab dieser Änderung der Schwellenpace folgen die geplanten Einheiten. */
    public const MIN_SHIFT = 0.015;

    public function __construct(
        private readonly SessionStructure $structure,
        private readonly RunWorkouts $catalog,
        private readonly TrainingPaceService $paces,
    ) {}

    /**
     * @param  bool  $force  ohne die 1,5-%-Schwelle (Kommando `--force`, Migration)
     * @return array{from: ?string, to: ?string, sessions: int}  alte und neue
     *   Schwellenpace und die Zahl der geänderten Einheiten; `from` ist null,
     *   wenn nichts nachzuziehen war
     */
    public function forUser(User|int $user, bool $force = false): array
    {
        $none = ['from' => null, 'to' => null, 'sessions' => 0];

        $user = $user instanceof User ? $user : User::find($user);
        // Frisch gelesen: der VDOT ist je Instanz gemerkt, und in einem Job
        // kann die Instanz älter sein als die Schwelle, die er gerade schrieb.
        $profile = $user ? RunnerProfile::where('user_id', $user->id)->first() : null;
        $vdot    = $profile?->vdot();

        if (! $profile || ! $vdot) {
            return $none;
        }

        $base = $profile->paces_vdot;

        // Der erste Lauf merkt sich nur den Stand: die Einheiten wurden mit
        // dem VDOT gebaut, der gerade gilt.
        if (! $base && ! $force) {
            $profile->forceFill(['paces_vdot' => $vdot])->saveQuietly();

            return $none;
        }
        $base = $base ?: $vdot;

        $before = Vdot::paceAt($base, Vdot::THRESHOLD);
        $after  = Vdot::paceAt($vdot, Vdot::THRESHOLD);

        if (! $force && abs($after - $before) / $before < self::MIN_SHIFT) {
            return $none;
        }

        // Ein Profil für alle Einheiten — sonst rechnete jede den VDOT neu.
        $user->setRelation('runnerProfile', $profile);

        $sessions = TrainingSession::where('user_id', $user->id)
            ->where('status', 'planned')
            ->whereDate('planned_date', '>=', now()->toDateString())
            ->whereNull('sport_type')
            ->whereNotNull('steps')
            ->orderBy('planned_date')
            ->get();

        $changed = DB::transaction(function () use ($sessions, $user, $profile, $vdot) {
            $changed = 0;

            foreach ($sessions as $session) {
                $session->setRelation('user', $user);
                if ($this->repace($session)) {
                    $session->save();
                    $changed++;
                }
            }

            $profile->forceFill(['paces_vdot' => $vdot])->saveQuietly();

            return $changed;
        });

        if ($changed > 0) {
            Log::info('Tempi geplanter Läufe an die neue Schwelle angepasst', [
                'user_id'  => $user->id,
                'von'      => PaceFormat::fromSeconds($before),
                'nach'     => PaceFormat::fromSeconds($after),
                'sessions' => $changed,
            ]);
        }

        return [
            'from'     => PaceFormat::fromSeconds($before),
            'to'       => PaceFormat::fromSeconds($after),
            'sessions' => $changed,
        ];
    }

    /**
     * Die Abschnitte einer Einheit mit den heutigen Tempi neu ausrechnen.
     * Speichert nicht.
     *
     * @return bool  ob sich etwas geändert hat
     */
    public function repace(TrainingSession $session): bool
    {
        if (! $this->structure->supports($session) || ! is_array($session->steps)) {
            return false;
        }

        $paces = $this->structure->paces($session);
        if ($paces === []) {
            return false;
        }

        [$steps, $changed] = PaceKeys::repace($session->steps, $paces);
        if (! $changed) {
            return false;
        }

        $session->steps        = $steps;
        $session->duration_min = (int) round($this->catalog->totalMinutes($steps));
        $session->distance_km  = SessionContentService::stepsTotalKm($steps) ?? $session->distance_km;
        $session->pace_target  = $this->catalog->headline($session->workout_variant, $steps)['pace_target'] ?? $session->pace_target;

        return true;
    }

    /**
     * Einheiten von vor dem 04.12.2026 tragen keine Schlüssel. Wo ihre
     * Tempi genau die der heutigen Tabelle sind, bekommen sie einen
     * ({@see PaceKeys::backfill()}).
     *
     * Eine ungepinnte Einheit, die mit einem älteren VDOT gebaut wurde,
     * passt zu keiner heutigen Zahl. Dort wird der VDOT gesucht, mit dem
     * **alle** ihre Tempi aufgehen ({@see builtWith()}); dann bekommt sie
     * die Schlüssel und folgt beim nächsten {@see forUser()} dem heutigen
     * Stand. Gepinnte Einheiten bleiben davon ausgenommen: hinter einem Pin
     * kann ein Wunsch-Tempo stehen, und das soll keine Suche wegerklären.
     *
     * Ohne Beobachter gespeichert — am Inhalt der Einheit ändert sich
     * nichts, keine Uhr braucht sie neu.
     *
     * @return int  Zahl der Einheiten, die Schlüssel bekommen haben
     */
    public function backfill(User $user): int
    {
        $profile = RunnerProfile::where('user_id', $user->id)->first();
        $vdot    = $profile?->vdot();
        if (! $vdot) {
            return 0;
        }
        $user->setRelation('runnerProfile', $profile);

        $sessions = TrainingSession::where('user_id', $user->id)
            ->where('status', 'planned')
            ->whereDate('planned_date', '>=', now()->toDateString())
            ->whereNull('sport_type')
            ->whereNotNull('steps')
            ->whereNotNull('workout_variant')
            ->get();

        $done = 0;

        foreach ($sessions as $session) {
            $session->setRelation('user', $user);
            if (! $this->structure->supports($session) || ! is_array($session->steps)) {
                continue;
            }

            $event = $this->structure->event($session);
            $steps = $this->keyed($session, $event, $vdot);

            if ($session->pinned_at === null && self::bare($steps) > 0 && ($built = $this->builtWith($session, $event, $vdot))) {
                $steps = $built;
            }

            if ($steps !== $session->steps) {
                $session->steps = $steps;
                $session->saveQuietly();
                $done++;
            }
        }

        return $done;
    }

    /** Die Abschnitte der Einheit mit den Schlüsseln, die zur Tabelle dieses VDOT passen. */
    private function keyed(TrainingSession $session, Event $event, float $vdot): array
    {
        $paces = $this->paces->forEvent($event, $vdot) ?? [];
        $fresh = $this->catalog->build($session->type, $session->workout_variant, [
            'minutes' => (int) $session->duration_min,
            'km'      => (float) $session->distance_km,
            // Welche Abschnitte ein langer Lauf mit Renntempo hat, zeigt
            // sich nur mit Renntempo-Kilometern.
            'race_km' => 3.0,
            'paces'   => $paces,
        ]);

        return $fresh === null ? $session->steps : PaceKeys::backfill($session->steps, $fresh['steps'], $paces);
    }

    /** Abschnitte mit Tempo, aber ohne Schlüssel. */
    private static function bare(array $steps): int
    {
        return count(array_filter($steps, fn ($s) => is_array($s) && ! empty($s['pace_target']) && ! isset($s['pace_key'])));
    }

    /** So weit um den heutigen VDOT wird gesucht, und in welchen Schritten. */
    private const SEARCH_SPAN = 0.15;
    private const SEARCH_STEP = 0.01;

    /**
     * Der Stand, mit dem eine Einheit gebaut wurde: der VDOT in der Nähe
     * des heutigen, mit dessen Tabelle jeder ihrer Abschnitte aufgeht.
     * Null, wenn es keinen gibt — dann bleibt die Einheit, wie sie ist.
     *
     * @return array|null  die Abschnitte mit Schlüsseln
     */
    private function builtWith(TrainingSession $session, Event $event, float $vdot): ?array
    {
        $first = null;
        foreach ($session->steps as $step) {
            if (is_array($step) && ! empty($step['pace_target'])) {
                $first = $step['pace_target'];
                break;
            }
        }
        if ($first === null) {
            return null;
        }

        $from = $vdot * (1 - self::SEARCH_SPAN);
        $to   = $vdot * (1 + self::SEARCH_SPAN);

        for ($v = $from; $v <= $to; $v += self::SEARCH_STEP) {
            // Die Tabelle allein ist billig — gebaut wird nur, wo das erste
            // Tempo der Einheit überhaupt vorkommt.
            $table = $this->paces->forEvent($event, $v) ?? [];
            if (! in_array($first, $table, true)) {
                continue;
            }

            $steps = $this->keyed($session, $event, $v);
            if (self::bare($steps) === 0) {
                return $steps;
            }
        }

        return null;
    }
}
