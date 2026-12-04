<?php

namespace App\Jobs;

use App\Models\SessionRecommendation;
use App\Models\TrainingSession;
use App\Models\WellbeingEntry;
use App\Models\User;
use App\Services\AI\SessionContentService;
use App\Services\GarminHealthSummary;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;

class RecommendForWellbeingJob implements ShouldQueue
{
    use Queueable;

    public int $tries   = 2;
    public int $timeout = 60;

    /** Ausgang der Prüfung, den Heute abfragt ({@see self::status()}). */
    public const STATUS_PENDING   = 'pending';
    public const STATUS_CHANGED   = 'changed';
    public const STATUS_UNCHANGED = 'unchanged';
    public const STATUS_FAILED    = 'failed';

    public function __construct(
        public readonly int $userId,
        public readonly int $wellbeingEntryId,
    ) {}

    /**
     * Heute zeigte „passt deine Einheit an …“ und dann nichts mehr — auch
     * wenn sich nichts änderte (Jan, 04.12.2026). Der Ausgang steht eine
     * Stunde im Cache, die Seite fragt ihn ab.
     */
    public static function cacheKey(int $wellbeingEntryId): string
    {
        return "wellbeing-check:{$wellbeingEntryId}";
    }

    public static function status(int $wellbeingEntryId): ?string
    {
        return \Illuminate\Support\Facades\Cache::get(self::cacheKey($wellbeingEntryId));
    }

    public static function mark(int $wellbeingEntryId, string $status): void
    {
        \Illuminate\Support\Facades\Cache::put(self::cacheKey($wellbeingEntryId), $status, 3600);
    }

    /**
     * Startet die Prüfung der heutigen Planeinheit, auch ein zweites Mal
     * (Jan, 04.12.2026: Tagesform ändern auf Heute und Admin-Knopf). Ein
     * offener Tagesform-Vorschlag von heute verfällt vorher, auch wenn die
     * neue Prüfung „passt so“ sagt — sonst stünde ein Vorschlag zu Werten
     * da, die nicht mehr gelten. Liefert, ob es eine Einheit zu prüfen gibt.
     */
    public static function start(User $user, WellbeingEntry $entry): bool
    {
        $day = $entry->date->toDateString();

        SessionRecommendation::where('user_id', $user->id)
            ->where('source', SessionRecommendation::SOURCE_WELLBEING)
            ->where('status', SessionRecommendation::STATUS_PENDING)
            ->whereHas('session', fn ($q) => $q->whereDate('planned_date', $day))
            ->update([
                'status'       => SessionRecommendation::STATUS_EXPIRED,
                'responded_at' => now(),
            ]);

        $hasPlannedSession = TrainingSession::where('user_id', $user->id)
            ->whereDate('planned_date', $day)
            ->where('status', 'planned')
            ->where('type', '!=', 'rest')
            ->whereHas('trainingPlan', fn ($q) => $q->where('is_active', true))
            ->exists();

        if (! $hasPlannedSession) {
            return false;
        }

        // Vor dem Dispatch: unter QUEUE_CONNECTION=sync steht der Ausgang
        // danach schon fest.
        self::mark($entry->id, self::STATUS_PENDING);
        self::dispatch($user->id, $entry->id);

        return true;
    }

    public function handle(SessionContentService $sessions, GarminHealthSummary $garmin): void
    {
        $user = User::find($this->userId);
        if (! $user) return;

        $wellbeing = WellbeingEntry::find($this->wellbeingEntryId);
        if (! $wellbeing) return;

        $today = $wellbeing->date->format('Y-m-d');

        // Find today's planned (non-rest) session in the active plan
        $session = TrainingSession::where('user_id', $this->userId)
            ->whereDate('planned_date', $today)
            ->where('status', 'planned')
            ->where('type', '!=', 'rest')
            ->whereHas('trainingPlan', fn ($q) => $q->where('is_active', true))
            ->first();

        if (! $session) {
            Log::info('RecommendForWellbeingJob: no planned session for today', [
                'user_id' => $this->userId,
                'date'    => $today,
            ]);
            self::mark($this->wellbeingEntryId, self::STATUS_UNCHANGED);
            return;
        }

        // Die gemessenen Werte des Tages — nicht der Wochenschnitt. Fuer die
        // Frage "was mache ich heute" ist der zu traege: wer nach vier
        // Stunden Schlaf aufsteht, soll heute etwas anderes laufen und nicht
        // erst, wenn der Schnitt nachgezogen hat.
        $metrics = $garmin->forDay($this->userId, \Carbon\CarbonImmutable::parse($today));

        // Die Readiness gehört dazu (seit 18.11.2026): derselbe Wert, den der
        // Athlet auf Heute sieht.
        if ($readiness = app(\App\Services\Readiness\ReadinessService::class)->morning($user, \Carbon\CarbonImmutable::parse($today))) {
            $metrics['has_data'] = true;
            $metrics['lines'][]  = \App\Services\Readiness\ReadinessService::promptLine($readiness);
        }

        // Sehr gut erholt: der Coach schlägt eine harte Einheit vor (Jan,
        // 04.12.2026). Das entscheidet der Code, ohne Modellaufruf.
        $harder   = app(\App\Services\Wellbeing\HarderProposal::class)->for($session, $wellbeing, $readiness ?: null, $metrics['flags'] ?? []);
        $adjusted = null;

        if ($harder) {
            $adjusted = $harder + ['workout' => $harder['workout_variant']];
        } else {
            // Mit Konto: der Aufruf steht in den KI-Logs des Athleten und zählt
            // in sein Tagesbudget (Jan, 04.12.2026).
            $sessions->forUser($user->id);
            $adjusted = $sessions->adjustSessionForWellbeing($session->toArray(), $wellbeing, $metrics);
        }

        if (! $adjusted) {
            Log::warning('RecommendForWellbeingJob: AI returned no result', [
                'user_id'    => $this->userId,
                'session_id' => $session->id,
            ]);
            self::mark($this->wellbeingEntryId, self::STATUS_FAILED);
            return;
        }

        $after = array_intersect_key($adjusted, array_flip(SessionRecommendation::FIELDS));

        // Schlaegt der Coach gar nichts anderes vor, gibt es nichts zu
        // entscheiden — eine Karte mit „alles bleibt" waere nur Laerm.
        $before = collect(SessionRecommendation::FIELDS)
            ->mapWithKeys(fn ($f) => [$f => $session->{$f}])
            ->all();

        // Härter macht nur {@see \App\Services\Wellbeing\HarderProposal} —
        // sagt das Modell trotzdem „mehr“, gilt die Einheit, wie sie ist.
        if (! $harder && $this->isHarder($before, $after)) {
            Log::info('Wellbeing: Modell wollte härter, verworfen', [
                'user_id'    => $this->userId,
                'session_id' => $session->id,
                'after'      => $after,
            ]);
            self::mark($this->wellbeingEntryId, self::STATUS_UNCHANGED);

            return;
        }

        if ($this->sameInSubstance($before, $after)) {
            Log::info('Wellbeing: keine Anpassung noetig', [
                'user_id'    => $this->userId,
                'session_id' => $session->id,
            ]);
            self::mark($this->wellbeingEntryId, self::STATUS_UNCHANGED);

            return;
        }

        // Der Ablauf kommt aus dem Katalog, nicht vom Modell — der Vorschlag
        // zeigt dieselben Zahlen, die nach dem Annehmen gelten.
        $draft = $session->replicate();
        $draft->fill($after);
        $draft->steps = null;
        if (app(\App\Services\Run\SessionStructure::class)->apply($draft, $adjusted['workout'] ?? null)) {
            foreach (['duration_min', 'distance_km', 'pace_target', 'zone', 'workout_variant'] as $f) {
                $after[$f] = $draft->{$f};
            }
        }

        // Eine aeltere offene Empfehlung fuer dieselbe Einheit ist ueberholt.
        SessionRecommendation::where('training_session_id', $session->id)
            ->where('status', SessionRecommendation::STATUS_PENDING)
            ->update([
                'status'       => SessionRecommendation::STATUS_EXPIRED,
                'responded_at' => now(),
            ]);

        SessionRecommendation::create([
            'user_id'             => $this->userId,
            'training_session_id' => $session->id,
            'wellbeing_entry_id'  => $wellbeing->id,
            'source'              => SessionRecommendation::SOURCE_WELLBEING,
            'reason'              => mb_substr((string) ($adjusted['reason'] ?? ''), 0, 300) ?: null,
            'before'              => $before,
            'after'               => $after,
        ]);

        self::mark($this->wellbeingEntryId, self::STATUS_CHANGED);

        Log::info($harder ? 'Wellbeing: härtere Einheit vorgeschlagen' : 'Wellbeing: Empfehlung angelegt', [
            'user_id'      => $this->userId,
            'session_id'   => $session->id,
            'new_type'     => $adjusted['type'] ?? null,
            'garmin_flags' => $metrics['flags'] ?? [],
        ]);
    }

    public function failed(\Throwable $e): void
    {
        self::mark($this->wellbeingEntryId, self::STATUS_FAILED);

        Log::error('RecommendForWellbeingJob failed', [
            'user_id' => $this->userId,
            'error'   => $e->getMessage(),
        ]);
    }

    /** Intensität höher, ein harter Typ statt eines lockeren oder deutlich länger. */
    private function isHarder(array $before, array $after): bool
    {
        $rank = ['rest' => 0, 'low' => 1, 'medium' => 2, 'high' => 3];
        $old  = $rank[$before['intensity'] ?? ''] ?? null;
        $new  = $rank[$after['intensity'] ?? ''] ?? null;
        if ($old !== null && $new !== null && $new > $old) {
            return true;
        }

        $hard = [...\App\Services\WeeklyPatternService::HARD_TYPES, 'race_prep'];
        if (in_array($after['type'] ?? null, $hard, true) && ! in_array($before['type'] ?? null, $hard, true)) {
            return true;
        }

        foreach (['duration_min', 'distance_km'] as $f) {
            $o = (float) ($before[$f] ?? 0);
            $n = (float) ($after[$f] ?? 0);
            if ($o > 0 && $n > $o * 1.05) {
                return true;
            }
        }

        return false;
    }

    /**
     * Unterscheiden sich Vorschlag und Plan ueberhaupt?
     *
     * Das Modell schreibt die Beschreibung fast immer um, auch wenn es
     * inhaltlich nichts aendert. Danach zu fragen hiesse, dem Athleten
     * taeglich eine Karte hinzustellen, auf der nichts steht. Verglichen
     * werden deshalb die Groessen, die das Training ausmachen.
     *
     * @param array<string, mixed> $before
     * @param array<string, mixed> $after
     */
    private function sameInSubstance(array $before, array $after): bool
    {
        // Was das Modell nicht nennt, ändert es nicht. Und eine Zone hat nur
        // ein Lauf: „Zone 1“ an einer Krafteinheit war eine Karte ohne Inhalt.
        $fields = ['type', 'intensity'];
        if (in_array($after['type'] ?? $before['type'] ?? null, TrainingSession::RUN_TYPES, true)) {
            $fields[] = 'zone';
        }

        foreach ($fields as $field) {
            if (($after[$field] ?? null) === null) {
                continue;
            }
            if ($after[$field] != ($before[$field] ?? null)) {
                return false;
            }
        }

        // Zahlen mit etwas Spiel: fuenf Prozent sind Rundung, keine Ansage.
        foreach (['distance_km', 'duration_min'] as $field) {
            $old = (float) ($before[$field] ?? 0);
            $new = (float) ($after[$field] ?? 0);

            if ($old <= 0) {
                if ($new > 0) {
                    return false;
                }
                continue;
            }

            if (abs($new - $old) / $old > 0.05) {
                return false;
            }
        }

        return true;
    }
}
