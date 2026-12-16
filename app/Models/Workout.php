<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Workout extends Model
{
    use HasFactory;

    protected $fillable = [
        'user_id',
        'name',
        'type',
        'pool_length_m',
        'description',
        'blocks',
        'tags',
        'estimated_distance_km',
        'estimated_duration_min',
        'times_used',
        'last_used_at',
        'is_public',
        'published_at',
        'unpublished_reason',
        'coach_approved_at',
    ];

    protected $casts = [
        'blocks'       => 'array',
        'tags'         => 'array',
        'last_used_at' => 'datetime',
        'published_at' => 'datetime',
        'coach_approved_at' => 'datetime',
        'is_public'    => 'boolean',
    ];

    /**
     * Die Workouts, die allen offenstehen.
     *
     * Freigegeben hat sie ihr Ersteller; ein Admin kann die Freigabe
     * zuruecknehmen, aber niemand kann ein fremdes Workout aendern.
     */
    public function scopeShared($query)
    {
        return $query->where('is_public', true);
    }

    /**
     * Die Freigabe für den Coach gilt dem Inhalt, den ein Admin gesehen hat:
     * ändert der Ersteller Ablauf, Art, Name oder Text, oder teilt er das
     * Workout nicht mehr, ist sie weg.
     */
    protected static function booted(): void
    {
        static::saving(function (Workout $workout) {
            if (! $workout->exists || ! $workout->coach_approved_at || $workout->isDirty('coach_approved_at')) {
                return;
            }
            if ($workout->isDirty(['blocks', 'type', 'name', 'description', 'pool_length_m']) || ! $workout->is_public) {
                $workout->coach_approved_at = null;
            }
        });
    }

    /**
     * Geteilt und von einem Admin geprüft (Jan, 16.12.2026): nur so sehen
     * andere Athleten ein Workout unter „Geteilt“, und nur so plant der
     * Coach es ein. Die Spalte heißt `coach_approved_at`, weil die Freigabe
     * zuerst nur für den Coach galt.
     */
    public function scopeApproved($query)
    {
        return $query->where('is_public', true)->whereNotNull('coach_approved_at');
    }

    /** Geteilt und von einem Admin geprüft: andere dürfen es nutzen. */
    public function isApproved(): bool
    {
        return $this->is_public && $this->coach_approved_at !== null;
    }

    /** Darf dieser Athlet das Workout nutzen? Eigene immer, fremde nur geprüft. */
    public function usableBy(int $userId): bool
    {
        return $this->user_id === $userId || $this->isApproved();
    }

    /**
     * Was der Coach für diesen Athleten einplanen darf (Jan, 16.12.2026):
     * die eigenen Workouts immer, geteilte anderer nur, wenn ein Admin sie
     * freigegeben hat — dieselbe Regel wie unter „Geteilt“ beim Tauschen.
     */
    public function scopeForCoach($query, int $userId)
    {
        return $query->where(fn ($q) => $q->where('user_id', $userId)
            ->orWhere(fn ($s) => $s->approved()));
    }

    /** Rad-Workout (Paket 2): Blöcke in % FTP, die Einheit wird eine Radeinheit. */
    public const TYPE_BIKE = 'bike';

    /** Kraft-Workouts (Paket 3): die Art ist die der Einheit, Blöcke sind Übungen. */
    public const STRENGTH_TYPES = ['strength', 'core', 'mobility'];

    /** Schwimm-Workout (Paket 4): Meter, Tempo je 100 m, die Einheit wird Schwimmen. */
    public const TYPE_SWIM = 'swim';

    /** Was der Builder anlegen kann. */
    public const TYPES = ['easy_run', 'tempo_run', 'interval', 'long_run', self::TYPE_BIKE, ...self::STRENGTH_TYPES, self::TYPE_SWIM];

    public function isSwim(): bool
    {
        return $this->type === self::TYPE_SWIM;
    }

    public function isBike(): bool
    {
        return $this->type === self::TYPE_BIKE;
    }

    public function isStrength(): bool
    {
        return in_array($this->type, self::STRENGTH_TYPES, true);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function reports()
    {
        return $this->hasMany(WorkoutReport::class);
    }

    /**
     * Compute total distance in metres from blocks.
     */
    public static function computeDistanceM(array $blocks): float
    {
        $total = 0;
        foreach ($blocks as $block) {
            // Endet per Lap-Taste: keine feste Länge, zählt nicht mit.
            if (! empty($block['lap_button'])) {
                continue;
            }
            $mode = $block['duration_mode'] ?? 'time';
            if ($mode === 'distance' && isset($block['distance_m'])) {
                $total += (float) $block['distance_m'];
            }
            if (isset($block['steps'])) {
                $reps = (int) ($block['repetitions'] ?? 1);
                foreach ($block['steps'] as $step) {
                    $sMode = $step['duration_mode'] ?? 'time';
                    if ($sMode === 'distance' && isset($step['distance_m'])) {
                        $total += (float) $step['distance_m'] * $reps;
                    }
                }
            }
        }
        return $total;
    }

    /**
     * Compute total duration in seconds from blocks.
     */
    public static function computeDurationSec(array $blocks): int
    {
        $total = 0;
        foreach ($blocks as $block) {
            // Endet per Lap-Taste: keine feste Länge, zählt nicht mit.
            if (! empty($block['lap_button'])) {
                continue;
            }
            $mode = $block['duration_mode'] ?? 'time';
            if ($mode === 'time' && isset($block['duration_sec'])) {
                $total += (int) $block['duration_sec'];
            }
            if (isset($block['steps'])) {
                $reps = (int) ($block['repetitions'] ?? 1);
                foreach ($block['steps'] as $step) {
                    $sMode = $step['duration_mode'] ?? 'time';
                    if ($sMode === 'time' && isset($step['duration_sec'])) {
                        $total += (int) $step['duration_sec'] * $reps;
                    }
                }
            }
        }
        return $total;
    }
}
