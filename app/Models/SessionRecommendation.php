<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Log;

/**
 * Ein Vorschlag des Coaches zur heutigen Einheit.
 *
 * Der Unterschied zur bisherigen Automatik ist keine Feinheit: vorher
 * ÄNDERTE der Coach, jetzt SCHLÄGT er VOR. Was in `after` steht, ist noch
 * nirgends geschrieben — es landet erst im Plan, wenn der Athlet zustimmt.
 */
class SessionRecommendation extends Model
{
    protected $fillable = [
        'user_id', 'training_session_id', 'planned_date', 'wellbeing_entry_id',
        'source', 'reason', 'before', 'after', 'status', 'responded_at',
    ];

    /**
     * Der Datenbank-Standard allein reicht nicht: nach `create()` kennt das
     * Modell ihn nicht, `isOpen()` war false — und der Observer schickte den
     * Vorschlag nie nach Telegram.
     */
    protected $attributes = [
        'status' => self::STATUS_PENDING,
    ];

    protected $casts = [
        'before'       => 'array',
        'after'        => 'array',
        'planned_date' => 'date',
        'responded_at' => 'datetime',
    ];

    public const STATUS_PENDING  = 'pending';
    public const STATUS_ACCEPTED = 'accepted';
    public const STATUS_REJECTED = 'rejected';
    public const STATUS_EXPIRED  = 'expired';

    public const SOURCE_WELLBEING = 'wellbeing';

    /** Eine eigene Idee des Coaches aus dem Chat (seit 29.10.2026). */
    public const SOURCE_COACH = 'coach';

    /** Niedrige Readiness am Morgen (seit 18.11.2026). */
    public const SOURCE_READINESS = 'readiness';

    /** Die Felder, die eine Empfehlung an der Einheit ueberhaupt anfassen darf. */
    public const FIELDS = [
        'type', 'title', 'description', 'distance_km',
        'duration_min', 'pace_target', 'zone', 'intensity', 'workout_variant',
    ];

    public function session()
    {
        return $this->belongsTo(TrainingSession::class, 'training_session_id');
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function isOpen(): bool
    {
        return $this->status === self::STATUS_PENDING;
    }

    /**
     * Den Vorschlag annehmen. Die einzige Stelle, die das tut — das Dashboard
     * und der Telegram-Knopf rufen beide hierher, sonst gaebe es zwei
     * Schreibwege auf dieselbe Einheit.
     *
     * Die Einheit bekommt `pinned_at` — genau wie alles, was der Athlet über
     * den Coach-Chat setzt. Ohne das würde die nächste Neuberechnung seine
     * Entscheidung still wieder wegwerfen.
     *
     * @return bool false, wenn die Einheit inzwischen fehlt
     */
    public function accept(): bool
    {
        if (! $this->isOpen()) {
            return true;
        }

        if ($this->isOpenProposal()) {
            return $this->acceptSteps();
        }

        $session = $this->session;

        // Ein alter Telegram-Knopf schrieb sonst eine vergangene oder schon
        // gelaufene Einheit um.
        if (! $session || ! self::stillApplies($session)) {
            $this->update(['status' => self::STATUS_EXPIRED, 'responded_at' => now()]);

            return false;
        }

        $this->fillSession($session);
        $session->save();

        $this->update(['status' => self::STATUS_ACCEPTED, 'responded_at' => now()]);

        Log::info('Empfehlung angenommen', [
            'user_id'        => $this->user_id,
            'session_id'     => $session->id,
            'recommendation' => $this->id,
        ]);

        return true;
    }

    /**
     * Ein Vorschlag ohne vorhandene Einheit (seit 25.12.2026, Vorschau): eine
     * neue Einheit am Ruhetag oder leeren Tag, zusätzlich zum Lauf, oder ein
     * Sportwechsel. Er trägt den Schritt des Coaches und hängt am Datum.
     */
    public function isOpenProposal(): bool
    {
        return ! empty($this->after['plan_steps']);
    }

    /** Der Tag, für den der Vorschlag gilt. */
    public function day(): ?\Carbon\CarbonInterface
    {
        return $this->planned_date ?? $this->session?->planned_date;
    }

    /**
     * Annehmen = den gemerkten Schritt jetzt anwenden, mit denselben Regeln
     * und demselben Rückgängig wie jede Änderung des Coaches
     * ({@see \App\Services\Coach\PlanChange}). Passt er nicht mehr (Tag
     * vorbei, inzwischen ein Lauf am Tag), verfällt der Vorschlag.
     */
    private function acceptSteps(): bool
    {
        $user   = $this->user;
        $result = $user && $this->planned_date && $this->planned_date->toDateString() >= now()->toDateString()
            ? app(\App\Services\Coach\PlanChange::class)->run($user, (array) $this->after['plan_steps'], 'apply')
            : ['ok' => false];

        if (empty($result['ok'])) {
            $this->update(['status' => self::STATUS_EXPIRED, 'responded_at' => now()]);
            Log::info('Empfehlung überholt', ['user_id' => $this->user_id, 'recommendation' => $this->id, 'rejected' => $result['rejected'] ?? null]);

            return false;
        }

        $this->update([
            'status'       => self::STATUS_ACCEPTED,
            'responded_at' => now(),
            'after'        => $this->after + ['change_id' => $result['change_id'] ?? null],
        ]);

        Log::info('Empfehlung angenommen', ['user_id' => $this->user_id, 'recommendation' => $this->id, 'change_id' => $result['change_id'] ?? null]);

        return true;
    }

    /**
     * Den Vorschlag auf die Einheit legen, ohne zu speichern. `accept()`
     * speichert danach; `previewSteps()` arbeitet auf einer Kopie, damit der
     * Vorschlag schon vorher den Ablauf zeigt, der nach dem Annehmen gilt.
     */
    private function fillSession(TrainingSession $session): void
    {
        // Offenes Ein-/Auslaufen überlebt einen Vorschlag, der nichts dazu sagt.
        $had = \App\Services\Run\SessionStructure::openEnds($session->steps);
        $session->fill(array_intersect_key($this->after, array_flip(self::FIELDS)) + [
            'pinned_at' => now(),
            // Die Schritte beschrieben die alte Einheit.
            'steps'     => null,
        ]);
        // Aus einer Radeinheit wird ein Ruhetag — kein Rad mehr daran.
        if (($this->after['type'] ?? null) === 'rest') {
            $session->sport_type = null;
        }
        // Eigener Ablauf aus Coach-Blöcken (seit 15.12.2026): neu gebaut mit
        // den Tempi von heute, wie beim Vorschlag.
        if (! empty($this->after['blocks'])) {
            $built = app(\App\Services\Coach\CoachBlocks::class)->build($this->after['blocks'], $session->user?->runnerProfile);
            if (is_array($built)) {
                \App\Services\Coach\CoachBlocks::applyTo($session, $built, $this->after['title'] ?? null, $this->after['description'] ?? null, $this->after['type'] ?? null);

                return;
            }
        }
        if (! empty($this->after['own_steps']) && is_array($this->after['own_steps'])) {
            $session->steps = $this->after['own_steps'];

            return;
        }
        // Der neue Ablauf aus dem Katalog — der Vorschlag hat ihn schon mit
        // denselben Zahlen gerechnet.
        app(\App\Services\Run\SessionStructure::class)->apply(
            $session,
            $this->after['workout_variant'] ?? null,
            $this->after['easy_pace'] ?? null,
            $this->after['hard_pace'] ?? null,
            isset($this->after['open_warmup']) ? (bool) $this->after['open_warmup'] : $had['warmup'],
            isset($this->after['open_cooldown']) ? (bool) $this->after['open_cooldown'] : $had['cooldown'],
        );
        app(\App\Services\Strength\StrengthCatalog::class)->applyTo($session, $this->after['exercises'] ?? null);
    }

    /**
     * Der Ablauf nach dem Annehmen, gerechnet auf einer Kopie der Einheit
     * (Mockup „Einheiten mit Profil“, 25.11.2026: vorher/neu als Profil).
     * Nichts wird gespeichert. Null bei einem Ruhetag oder ohne Ablauf.
     */
    public function previewSteps(): ?array
    {
        $session = $this->session;
        if (! $session || ($this->after['type'] ?? null) === 'rest') {
            return null;
        }

        $copy = $session->replicate();
        $copy->planned_date = $session->planned_date;
        $this->fillSession($copy);

        return is_array($copy->steps) && $copy->steps ? array_values($copy->steps) : null;
    }

    /** Gilt ein Vorschlag zu dieser Einheit noch? Nur für geplante Einheiten ab heute. */
    public static function stillApplies(TrainingSession $session): bool
    {
        return $session->status === 'planned'
            && $session->planned_date->toDateString() >= now()->toDateString();
    }

    /**
     * Offene Vorschläge zu Einheiten, die vorbei, erledigt oder ausgelassen
     * sind, verfallen. Sonst bleiben sie für immer offen (gesehen am
     * 14.11.2026: ein Vorschlag vom 11.11. stand drei Tage später noch da).
     */
    public static function expireStale(): int
    {
        return self::query()
            ->where('status', self::STATUS_PENDING)
            ->where(fn ($q) => $q
                // Ein Vorschlag ohne Einheit hängt an seinem Datum.
                ->where(fn ($open) => $open->whereNull('training_session_id')
                    ->where(fn ($d) => $d->whereNull('planned_date')->orWhereDate('planned_date', '<', now()->toDateString())))
                ->orWhere(fn ($gone) => $gone->whereNotNull('training_session_id')->whereDoesntHave('session'))
                ->orWhereHas('session', fn ($s) => $s
                    ->whereDate('planned_date', '<', now()->toDateString())
                    ->orWhere('status', '!=', 'planned')))
            ->update(['status' => self::STATUS_EXPIRED, 'responded_at' => now()]);
    }

    /** Den Vorschlag ablehnen — der Plan bleibt, wie er ist. */
    public function reject(): void
    {
        if (! $this->isOpen()) {
            return;
        }

        $this->update(['status' => self::STATUS_REJECTED, 'responded_at' => now()]);

        Log::info('Empfehlung abgelehnt', [
            'user_id'        => $this->user_id,
            'recommendation' => $this->id,
        ]);
    }
}
