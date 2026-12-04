<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Der Wochenrückblick. Seit Stufe 4 (01.12.2026) Sonntagnacht geschrieben,
 * bis Montagabend auf Heute ({@see freshFor()}), die letzten vier im
 * Coach-Chat, auf der Gedächtnis-Seite zu löschen, nach zwölf Wochen weg.
 */
class WeeklyReview extends Model
{
    public const KEEP_WEEKS    = 12;
    public const COACH_READS   = 4;

    protected $fillable = ['user_id', 'week_start', 'content'];

    protected $casts = [
        'week_start' => 'date',
    ];

    /** Der Block für den Coach-Chat: die letzten vier, neueste zuerst. */
    public static function contextBlock(User $user): string
    {
        $reviews = self::where('user_id', $user->id)->orderByDesc('week_start')->limit(self::COACH_READS)->get();
        if ($reviews->isEmpty()) {
            return '';
        }

        return "DEINE WOCHENRÜCKBLICKE (von dir geschrieben, neueste zuerst — greif sie auf, wenn es passt, statt dieselbe Frage neu zu stellen):\n"
            . $reviews->map(fn ($r) => '- Woche ab ' . $r->week_start->format('d.m.') . ': ' . preg_replace('/\s+/u', ' ', trim($r->content)))->implode("\n");
    }

    /**
     * Der Rückblick, solange er frisch ist: geschrieben am Sonntagabend der
     * Woche, auf „Heute“ bis zum Ende des Montags danach (Jan, 04.12.2026).
     * Danach steht er nur noch unter „Was der Coach sich merkt“.
     *
     * @return array{content: string, week_start: string}|null
     */
    public static function freshFor(User $user): ?array
    {
        $review = self::where('user_id', $user->id)->orderByDesc('week_start')->first();

        // week_start ist der Montag der beschriebenen Woche; acht Tage später
        // beginnt der Dienstag danach.
        if (! $review || now()->gte($review->week_start->copy()->addDays(8)->startOfDay())) {
            return null;
        }

        return ['content' => $review->content, 'week_start' => $review->week_start->toDateString()];
    }

    public static function prune(): int
    {
        return self::whereDate('week_start', '<', now()->subWeeks(self::KEEP_WEEKS)->toDateString())->delete();
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
