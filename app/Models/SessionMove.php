<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Eine verschobene Einheit (Stufe 4, seit 01.12.2026). Geschrieben vom
 * {@see \App\Observers\TrainingSessionObserver}, gelesen erst, wenn genug
 * Wochen da sind (Jan: „Verschieben jetzt aufzeichnen, Muster später“).
 */
class SessionMove extends Model
{
    public const UPDATED_AT = null;

    /** Wer verschoben hat. `system` = Neuberechnung o. ä., zählt für kein Muster. */
    public const SOURCES = ['athlet', 'coach', 'system'];

    /** 12 Wochen, wie die Wochenrückblicke. */
    public const KEEP_DAYS = 84;

    protected $fillable = ['user_id', 'training_session_id', 'type', 'from_date', 'to_date', 'source'];

    protected $casts = [
        'from_date' => 'date',
        'to_date'   => 'date',
    ];

    /** Wer gerade verschiebt; der Beobachter liest es. */
    private static string $source = 'system';

    /** Eine Verschiebung im Namen von $source ausführen. */
    public static function as(string $source, callable $fn): mixed
    {
        $before       = self::$source;
        self::$source = in_array($source, self::SOURCES, true) ? $source : 'system';
        try {
            return $fn();
        } finally {
            self::$source = $before;
        }
    }

    /** Vom Beobachter: eine geplante Einheit hat ihren Tag gewechselt. */
    public static function record(TrainingSession $session): void
    {
        $from = $session->getOriginal('planned_date');
        if (! $from || ! $session->planned_date || ! in_array($session->getOriginal('status'), TrainingSession::OPEN, true)) {
            return;
        }
        $from = \Carbon\CarbonImmutable::parse($from)->toDateString();
        $to   = $session->planned_date->toDateString();
        if ($from === $to) {
            return;
        }

        self::create([
            'user_id'             => $session->user_id,
            'training_session_id' => $session->id,
            'type'                => $session->type,
            'from_date'           => $from,
            'to_date'             => $to,
            'source'              => self::$source,
        ]);
    }

    public static function prune(): int
    {
        return self::where('created_at', '<', now()->subDays(self::KEEP_DAYS))->delete();
    }
}
