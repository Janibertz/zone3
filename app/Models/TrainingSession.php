<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use App\Models\Activity;

class TrainingSession extends Model
{
    use HasFactory;

    /**
     * Die deutschen Bezeichnungen der Einheitentypen.
     *
     * Lag bisher als private Methode im Review-Job und in zwei Varianten im
     * Chat-Service — mit unterschiedlichem Umfang, weil neue Typen nur an
     * einer der Stellen nachgetragen wurden.
     */
    public const TYPE_LABELS = [
        'easy_run'          => 'Lockerer Lauf',
        'tempo_run'         => 'Tempolauf',
        'interval'          => 'Intervalltraining',
        'long_run'          => 'Langer Lauf',
        'progressive_run'   => 'Progressiver Lauf',
        'test_run'          => 'Testlauf',
        'race_prep'         => 'Rennen',
        'back_to_back_long' => 'Back-to-Back Longrun',
        'time_on_feet'      => 'Time on Feet',
        'night_run'         => 'Nachtlauf',
        'yard_simulation'   => 'Yard-Simulation',
        'strength'          => 'Krafttraining',
        'core'              => 'Core-Training',
        'mobility'          => 'Mobility',
        'cross_training'    => 'Alternativtraining',
        'rest'              => 'Ruhetag',
    ];

    /**
     * Sportarten, wie Strava sie liefert.
     *
     * NULL heisst Laufen — der Normalfall und alles, was aus dem Plan stammt.
     * Nur importierte Fremdsportarten tragen hier einen Wert.
     */
    public const SPORT_LABELS = [
        'Run'            => 'Lauf',
        'TrailRun'       => 'Trailrun',
        'VirtualRun'     => 'Laufband',
        'Swim'           => 'Schwimmen',
        'Brick'          => 'Koppel',
        'Triathlon'      => 'Triathlon',
        'Ride'           => 'Radfahren',
        'VirtualRide'    => 'Indoor-Radfahren',
        'GravelRide'     => 'Gravelbike',
        'MountainBikeRide' => 'Mountainbike',
        'EBikeRide'      => 'E-Bike',
        'Walk'           => 'Spaziergang',
        'Hike'           => 'Wanderung',
        'WeightTraining' => 'Krafttraining',
        'Workout'        => 'Workout',
        'Yoga'           => 'Yoga',
        'Rowing'         => 'Rudern',
        'Elliptical'     => 'Crosstrainer',
        'StairStepper'   => 'Stepper',
        'Crossfit'       => 'CrossFit',
        'AlpineSki'      => 'Ski',
        'NordicSki'      => 'Langlauf',
        'Snowboard'      => 'Snowboard',
        'Skating'        => 'Inline-Skating',
        'Golf'           => 'Golf',
        'Soccer'         => 'Fussball',
        'Tennis'         => 'Tennis',
        'Badminton'      => 'Badminton',
    ];

    /** Sportarten, die als Lauf zählen — dieselbe Liste wie `Activity::RUN_TYPES`. */
    public const RUN_SPORTS = Activity::RUN_TYPES;

    /** Was eine geplante Radeinheit erfüllt — Zwift oder draußen. */
    public const BIKE_SPORTS = ['VirtualRide', 'Ride'];

    /** Schwimmen — erfüllt eine geplante Schwimmeinheit (cross_training + Swim). */
    public const SWIM_SPORTS = ['Swim'];

    /** Koppel (Rad + Lauf direkt danach) und Triathlon-Rennen, T1. */
    public const SPORT_BRICK = 'Brick';

    public const SPORT_TRIATHLON = 'Triathlon';

    /**
     * Der feste Wochentermin (Laufclub)? Den Inhalt gibt der Trainer vor
     * Ort vor, jede Woche einen anderen — Zone3 baut dafür keinen Ablauf
     * und schickt nichts auf die Uhr (Jan, 28. und 30.10.2026).
     */
    public function isFixedAppointment(): bool
    {
        if (! $this->planned_date) {
            return false;
        }

        return \App\Services\Garmin\GarminWorkoutSync::isFixedAppointment(
            $this,
            $this->user?->runnerProfile?->weekly_availability ?? [],
            $this->trainingPlan?->availability_overrides ?? [],
        );
    }

    /**
     * Hat der Athlet (oder der Coach auf seinen Wunsch) der Einheit selbst
     * einen Ablauf gegeben? Gepinnt und mit Abschnitten. Am festen Termin
     * heißt das: nicht der Trainer, sondern dieses Workout gilt — es bleibt
     * in den Details und geht auf die Uhr (Jan, 08.12.2026).
     */
    public function carriesOwnWorkout(): bool
    {
        return $this->pinned_at !== null && ! empty($this->steps);
    }

    /**
     * Der Kennenlernlauf — der erste Lauf im ersten Plan
     * ({@see \App\Services\Plan\IntroRun}). Ein lockerer Lauf mit eigenem
     * Baustein; wird er getauscht oder zu etwas anderem gemacht, ist er keiner mehr.
     */
    public function isIntroRun(): bool
    {
        return $this->type === 'easy_run'
            && $this->workout_variant === \App\Services\Run\RunWorkouts::INTRO;
    }

    /** Eine Radeinheit mit Schritten in % FTP — nur die lässt sich als .zwo schreiben. */
    public function hasBikeSteps(): bool
    {
        $steps = collect($this->steps ?? []);

        return $steps->isNotEmpty() && $steps->every(fn ($s) => isset($s['power_low']));
    }

    /**
     * Geht die Radeinheit an Zwift, ROUVY und intervals.icu? Nur eine
     * Fahrt drinnen: eine Fahrt draußen (`sport_type = Ride`, kommt nur aus
     * dem Triathlonplan) steht auf der Uhr, nicht in der Rollen-App (T2).
     */
    public function goesToIndoorApp(): bool
    {
        return $this->hasBikeSteps() && $this->sport_type !== 'Ride';
    }

    /**
     * Trainingstypen, die tatsaechlich Laufen bedeuten.
     *
     * Die Trennung haengt an ZWEI Feldern, und das ist Absicht: `type` sagt,
     * welche Art von Training gemeint war, `sport_type`, womit es absolviert
     * wurde. Eine Auswertung, die nur eines von beiden prueft, laesst sonst
     * eine Schwimmeinheit als lockeren Lauf durchgehen.
     */
    public const RUN_TYPES = [
        'easy_run', 'tempo_run', 'interval', 'long_run',
        'progressive_run', 'test_run', 'race_prep',
        'back_to_back_long', 'time_on_feet', 'night_run', 'yard_simulation',
    ];

    /**
     * Die Tageszeit einer Einheit (`day_part`): am = morgens, pm = abends.
     *
     * Stehen zwei Einheiten an einem Tag, schreibt das Modell die Tageszeit
     * in den Titel („Morgens: Locker mit Lauf-ABC“) — so verlangt es der
     * Plan-Prompt, und so kam sie bis 04.12.2026 in die Datenbank. In der
     * App kürzte das jeden Titel („Morgens: Locker mit L…“). Jetzt trennt
     * der Titel-Setter beides an der einen Stelle, durch die jeder Titel
     * muss: der Titel bleibt sauber, die Tageszeit steht daneben und wird
     * als Label gezeigt („Morgens · Locker“).
     *
     * Was kein Label hat (Uhr, Kalender-Abo, Telegram, Coach-Kontext),
     * nimmt {@see titleWithDayPart()} und sieht aus wie vorher.
     */
    public const DAY_PARTS = ['am' => 'Morgens', 'pm' => 'Abends'];

    /**
     * Trennt „Morgens: Titel“ in Tageszeit und Titel. Ohne Tageszeit vorn
     * kommt der Titel unverändert zurück.
     *
     * @return array{0: ?string, 1: ?string}  [day_part, title]
     */
    public static function splitDayPart(?string $title): array
    {
        if ($title !== null && preg_match('/^\s*(morgens|abends)\s*:\s*(\S.*)$/isu', $title, $m)) {
            return [mb_strtolower($m[1]) === 'morgens' ? 'am' : 'pm', trim($m[2])];
        }

        return [null, $title];
    }

    /** Jeder Titel geht hier durch: eine Tageszeit vorn wandert nach `day_part`. */
    protected function title(): Attribute
    {
        return Attribute::make(
            set: function ($value) {
                [$part, $title] = self::splitDayPart($value);

                return $part ? ['title' => $title, 'day_part' => $part] : ['title' => $value];
            },
        );
    }

    /**
     * Ein Ruhetag hat keine Tageszeit. Wird aus „Morgens: Locker“ ein
     * Ruhetag (Coach, Vorschlag angenommen), fällt sie mit weg — vorher
     * verschwand sie mit dem alten Titel. Sonst bleibt sie an der Einheit,
     * auch wenn Titel oder Typ wechseln: es ist weiter der Lauf vor der
     * Kraft am Abend.
     */
    protected static function booted(): void
    {
        static::saving(function (TrainingSession $session) {
            if ($session->type === 'rest' && $session->day_part !== null) {
                $session->day_part = null;
            }

            // Macht jemand anderes (Coach, Plan, Tagesform) aus der Einheit
            // etwas anderes, stammt sie nicht mehr aus dem Workout — eine
            // spätere Änderung am Workout darf sie dann nicht überschreiben.
            // Neue Tempi (PaceRefresh) oder ein anderer Tag ändern nichts.
            if ($session->workout_id && $session->exists && ! $session->fromWorkout && ! $session->isDirty('workout_id')
                && ($session->isDirty('type') || $session->isDirty('title') || $session->isDirty('sport_type')
                    || ($session->isDirty('steps') && self::stepShape($session->getOriginal('steps')) !== self::stepShape($session->steps))
                    // Kraft: andere Übungen (Leichter/Schwerer getauscht) = nicht mehr das Workout.
                    || ($session->isDirty('exercises') && self::exerciseKeys($session->getOriginal('exercises')) !== self::exerciseKeys($session->exercises)))) {
                $session->workout_id = null;
            }
        });
    }

    /**
     * Der Ablauf ohne Tempi: was gelaufen wird, nicht wie schnell. Bei
     * einem Abschnitt nach Strecke zählt die Strecke, nicht die geschätzte
     * Dauer.
     */
    public static function stepShape(mixed $steps): array
    {
        if (is_string($steps)) {
            $steps = json_decode($steps, true);
        }

        return array_map(fn ($st) => is_array($st) ? [
            $st['type'] ?? null,
            empty($st['distance_m']) ? (float) ($st['duration_min'] ?? 0) : null,
            $st['distance_m'] ?? null,
            $st['repetitions'] ?? null,
            ! empty($st['open']),
        ] : $st, is_array($steps) ? array_values($steps) : []);
    }

    /** Die Schlüssel der Übungen einer Krafteinheit, in ihrer Reihenfolge. */
    public static function exerciseKeys(mixed $exercises): array
    {
        if (is_string($exercises)) {
            $exercises = json_decode($exercises, true);
        }

        return array_map(fn ($e) => is_array($e) ? ($e['key'] ?? $e['name'] ?? null) : $e, is_array($exercises) ? array_values($exercises) : []);
    }

    /** Das eigene Workout, aus dem die Einheit stammt. */
    public function workout()
    {
        return $this->belongsTo(Workout::class);
    }

    /** „Morgens“ / „Abends“, oder null. */
    public function dayPartLabel(): ?string
    {
        return self::DAY_PARTS[$this->day_part] ?? null;
    }

    /** Der Titel für alles ohne eigenes Label: „Morgens: Locker mit Lauf-ABC“. */
    public function titleWithDayPart(): string
    {
        $label = $this->dayPartLabel();

        return $label && $this->title ? "{$label}: {$this->title}" : (string) $this->title;
    }

    /** Die Sportart im Klartext. Ohne Angabe: Laufen. */
    public function sportLabel(): string
    {
        if ($this->sport_type === null) {
            return 'Lauf';
        }

        return self::SPORT_LABELS[$this->sport_type] ?? $this->sport_type;
    }

    /**
     * Zaehlt diese Einheit in Wochenkilometer und Pace-Vergleiche?
     *
     * Beide Felder muessen stimmen. Ein `cross_training` faellt schon am Typ
     * heraus, eine importierte Radfahrt mit altem Lauf-Platzhalter an der
     * Sportart.
     */
    public function isRun(): bool
    {
        if (! in_array($this->type, self::RUN_TYPES, true)) {
            return false;
        }

        return $this->sport_type === null
            || in_array($this->sport_type, self::RUN_SPORTS, true);
    }

    /** Fremdsport: zaehlt als Belastung, aber nicht als Lauftraining. */
    public function isCrossTraining(): bool
    {
        return $this->type === 'cross_training';
    }

    /**
     * Die Einheiten, die für diesen Athleten gelten: die des aktiven Plans und
     * die eingeplanten ohne Plan (Builder, Coach, angenommener Vorschlag).
     * Einheiten alter, abgeschalteter Pläne nie — das sind Überbleibsel.
     *
     * Bis 04.12.2026 (Paket 2 der Plattform-Analyse) stand diese Bedingung
     * in zwölf Abfragen einzeln, und drei Ansichten hatten sie nicht:
     * Kalender-Abo (nur aktiver Plan), Coach-Kontext und `get_plan` (alles,
     * auch alte Pläne). **Wer Einheiten für eine Ansicht, einen Abgleich
     * oder die Uhr abfragt, beginnt mit `TrainingSession::currentFor($user)`.**
     * Der Verlauf (Statistik, Rückblick, Muster) fragt weiter alles ab.
     *
     * Mit einer ID statt eines Kontos wird der aktive Plan so bestimmt wie
     * in `User::activeTrainingPlan()`.
     */
    public function scopeCurrentFor($query, User|int $user)
    {
        $userId = $user instanceof User ? $user->id : $user;
        $planId = $user instanceof User
            ? $user->activeTrainingPlan?->id
            : TrainingPlan::where('user_id', $userId)->where('is_active', true)->latest()->value('id');

        return $query
            ->where($query->qualifyColumn('user_id'), $userId)
            ->where(fn ($q) => $q
                ->whereNull($query->qualifyColumn('training_plan_id'))
                ->when($planId, fn ($q) => $q->orWhere($query->qualifyColumn('training_plan_id'), $planId)));
    }

    /**
     * „Verpasst“ (seit 04.12.2026, Befund B10 der Plattform-Analyse).
     *
     * Bis dahin blieb eine Einheit, deren Tag ohne Lauf verstrich, für immer
     * `planned` — und jede Stelle, die „geplant“ abfragte, musste selbst
     * wissen, ob sie die Vergangenheit meint. `sessions:mark-missed` setzt
     * sie in der Nacht auf `missed` (Ruhetage nicht).
     *
     * Jans Regeln: **„Ausgelassen“ ist die Entscheidung des Athleten,
     * „verpasst“ nicht.** Eine verpasste Einheit zählt in „gelaufen von
     * geplant“ weiter als geplant (das Wochenziel schrumpft nicht, weil ein
     * Tag verstrichen ist), lässt sich auf einen späteren Tag legen (dann
     * ist sie wieder geplant) und wird erledigt, wenn der Lauf doch noch
     * ankommt oder von Hand verbunden wird.
     */
    public const STATUS_MISSED = 'missed';

    /** Noch erfüllbar: eine Aktivität darf sie erledigen, der Athlet darf sie verlegen. */
    public const OPEN = ['planned', self::STATUS_MISSED];

    /** Ausgefallen: lief nicht — für Rotation, Muster, Rückblick. */
    public const DROPPED = ['skipped', self::STATUS_MISSED];

    /**
     * Abgeschlossen: der Tag ist entschieden. Eine Neuberechnung des Plans
     * schreibt solche Einheiten nicht neu, sie ziehen in den neuen Plan um.
     */
    public const SETTLED = ['skipped', 'completed', self::STATUS_MISSED];

    /** Geplant oder verpasst, also noch nicht erledigt und nicht abgesagt. */
    public function scopeOpen($query)
    {
        return $query->whereIn($query->qualifyColumn('status'), self::OPEN);
    }

    public function isOpen(): bool
    {
        return in_array($this->status, self::OPEN, true);
    }

    /**
     * Der Status, mit dem eine Einheit an diesem Tag wieder offen ist:
     * `planned` ab heute, `missed` für einen verstrichenen Tag (Ruhetage
     * bleiben `planned`).
     */
    public static function openStatusOn(\DateTimeInterface|string $date, ?string $type = null): string
    {
        $day = $date instanceof \DateTimeInterface ? $date->format('Y-m-d') : substr($date, 0, 10);

        return $day < now()->toDateString() && $type !== 'rest' ? self::STATUS_MISSED : 'planned';
    }

    /**
     * Verstrichene offene Einheiten auf „verpasst“ setzen. Ohne Beobachter:
     * an der Einheit ändert sich nichts, was eine Uhr wissen müsste.
     *
     * @return int  Zahl der Einheiten
     */
    public static function markMissed(?int $userId = null): int
    {
        return static::query()
            ->when($userId, fn ($q) => $q->where('user_id', $userId))
            ->where('status', 'planned')
            ->where('type', '!=', 'rest')
            ->whereNull('activity_id')
            ->whereDate('planned_date', '<', now()->toDateString())
            ->update(['status' => self::STATUS_MISSED]);
    }

    /** Nur Laufeinheiten. */
    public function scopeRunsOnly($query)
    {
        return $query->whereIn('type', self::RUN_TYPES)
            ->where(fn ($q) => $q->whereNull('sport_type')->orWhereIn('sport_type', self::RUN_SPORTS));
    }

    /** Gesetzt von {@see \App\Services\Workouts\WorkoutSessions::fill()}: diese Änderung kommt aus dem Workout. */
    public bool $fromWorkout = false;

    protected $fillable = [
        'user_id',
        'training_plan_id',
        'event_id',
        'activity_id',
        'brick_run_activity_id',
        'planned_date',
        'type',
        'sport_type',
        'title',
        'day_part',
        'description',
        'distance_km',
        'workout_variant',
        'comeback_key',
        'volume_step',
        'week_feel',
        'start_km',
        'workout_id',
        'duration_min',
        'pace_target',
        'zone',
        'planned_snapshot',
        'was_unplanned',
        'pinned_at',
        'intensity',
        'status',
        'skip_reason',
        'sort_order',
        'rating',
        'effort_perceived',
        'feeling_notes',
        'rating_skipped_at',
        'coach_review',
        'review_question',
        'review_options',
        'review_feedback',
        'reviewed_at',
        'steps',
        'exercises',
        'strength_log',
        'friends_shared',
        'friends_note',
    ];

    protected $casts = [
        'planned_date'     => 'date',
        'distance_km'      => 'float',
        'zone'             => 'integer',
        'planned_snapshot' => 'array',
        'was_unplanned'    => 'boolean',
        'pinned_at'        => 'datetime',
        'sort_order'       => 'integer',
        'rating'           => 'integer',
        'effort_perceived' => 'integer',
        'review_options'   => 'array',
        'reviewed_at'      => 'datetime',
        'steps'            => 'array',
        'exercises'        => 'array',
        'strength_log'     => 'array',
        'friends_shared'   => 'boolean',
    ];

    public function user()        { return $this->belongsTo(User::class); }
    public function trainingPlan(){ return $this->belongsTo(TrainingPlan::class); }
    public function event()       { return $this->belongsTo(Event::class); }
    public function activity()    { return $this->belongsTo(Activity::class); }

    /** Der Laufteil einer Koppel (Triathlon): die Laufaktivität direkt nach der Fahrt. */
    public function brickRunActivity() { return $this->belongsTo(Activity::class, 'brick_run_activity_id'); }

    /** Freunde: Reaktionen und Kommentare unter der erledigten Einheit. */
    public function friendReactions() { return $this->hasMany(SessionReaction::class); }
    public function friendComments()  { return $this->hasMany(SessionComment::class); }

    /**
     * Die Antwort des Athleten auf die Rückfrage im Review: an der Einheit
     * und als Notiz im Profil, damit Coach und Plan sie kennen. Ein Weg für
     * die App und für die Telegram-Knöpfe.
     */
    public function answerReview(string $answer): void
    {
        $answer = mb_substr(trim($answer), 0, 300);
        $this->update(['review_feedback' => $answer]);

        $date = $this->planned_date->format('d.m.Y');
        // Gedächtnis (Stufe 3): eine Rückmeldung gilt zwei Wochen, dann
        // beschreibt sie einen anderen Trainingsstand.
        \App\Services\Coach\CoachMemory::note(
            $this->user_id,
            "Rückmeldung zu \"{$this->review_question}\" ({$this->title}, {$date}): {$answer}",
            'voruebergehend',
            'review',
            now()->addDays(\App\Services\Coach\CoachMemory::COMPLAINT_DAYS)->toDateString(),
        );
    }
}
