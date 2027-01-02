<?php

namespace App\Models;

use App\Services\FatigueCheck;
use App\Services\Moments\MomentService;
use App\Services\PeriodizationService;
use App\Services\Plan\RaceRecovery;
use App\Services\PlanContextBuilder;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * „Wie war deine Woche?“ (Jan, 02.01.2027, nur in der Vorschau): die Antwort
 * auf eine Woche (easy · ok · hard) wirkt auf die Woche danach.
 *
 * {@see effectFor()} ist die eine Stelle für Gerüst
 * ({@see PeriodizationService::forWeek()}) und den Satz nach der Antwort.
 * Jans Regeln:
 *   · zu hart: Umfang × 0,85 (in einer ohnehin leichteren Woche der kleinere
 *     Faktor) und eine harte Einheit weniger, außer in der Rennwoche und im
 *     norwegischen Modell (dort nur der Umfang);
 *   · zu leicht: die Woche wächst mit der nächsthöheren Stufe (0 → 5, 5 → 8,
 *     8 → 10, 10 bleibt 10), nur diese eine Woche, die Stufe am Rennen bleibt.
 *     Gesperrt in Taper, Rennwoche, Renn-Erholung, Wiedereinstieg, bei
 *     Ermüdung und nach einem „zu leicht“ in der Woche davor, wenn die
 *     bewertete Woche nicht geschafft wurde;
 *   · passt: nur gespeichert.
 */
class WeekFeeling extends Model
{
    public const ANSWERS = ['easy', 'ok', 'hard'];

    /** „Zu hart“: so viel bleibt vom Umfang der nächsten Woche. */
    public const HARD_FACTOR = 0.85;

    protected $fillable = ['user_id', 'event_id', 'week_start', 'answer'];

    protected $casts = ['week_start' => 'date'];

    /** @var \WeakMap<Event, array<string, array>>|null */
    private static ?\WeakMap $effects = null;

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    /** Gilt die Wochenantwort für dieses Ziel? Laufziel (auch ohne Rennen), Konto mit Vorschau. */
    public static function applies(Event $event): bool
    {
        return ($event->sport ?? Event::SPORT_RUN) === Event::SPORT_RUN
            && PeriodizationService::previewFor($event);
    }

    /** Die bewertete Woche zur Sonntagsfrage: sonntags diese, montags die vorige. */
    public static function ratedWeek(?CarbonImmutable $today = null): CarbonImmutable
    {
        $today = ($today ?? CarbonImmutable::today())->startOfDay();

        return $today->isSunday() ? $today->startOfWeek() : $today->startOfWeek()->subWeek();
    }

    public static function answerFor(int $userId, CarbonImmutable $ratedMonday): ?string
    {
        return self::where('user_id', $userId)
            ->whereDate('week_start', $ratedMonday->toDateString())
            ->value('answer');
    }

    /**
     * Was die Antwort auf die Woche vor `$monday` für die Woche ab `$monday`
     * bedeutet. `kind`: `easier` (nach „zu hart“), `harder` (nach „zu leicht“)
     * oder `none`; `blocked` nennt, warum „zu leicht“ nicht wirkt.
     *
     * @param  array|null  $period  die Woche ohne Antwort ({@see PeriodizationService::baseWeek()})
     * @return array{kind: string, factor: ?float, max_hard_delta: int, pct: ?float, blocked: ?string,
     *               answer: ?string, sentence: ?string}
     */
    public static function effectFor(Event $event, CarbonImmutable $monday, ?array $period = null): array
    {
        $monday = $monday->startOfWeek()->startOfDay();
        $key    = $monday->toDateString();

        self::$effects ??= new \WeakMap();
        if (isset(self::$effects[$event][$key])) {
            return self::$effects[$event][$key];
        }

        $effect = self::compute($event, $monday, $period);
        $cached = self::$effects[$event] ?? [];
        $cached[$key] = $effect;
        self::$effects[$event] = $cached;

        return $effect;
    }

    /** Nach dem Speichern einer Antwort: gemerkte Wirkungen vergessen. */
    public static function forget(): void
    {
        self::$effects = null;
    }

    private static function compute(Event $event, CarbonImmutable $monday, ?array $period): array
    {
        $none = ['kind' => 'none', 'factor' => null, 'max_hard_delta' => 0, 'pct' => null, 'blocked' => null, 'answer' => null, 'sentence' => null];
        if (! self::applies($event)) {
            return $none;
        }

        $answer = self::answerFor($event->user_id, $monday->subWeek());
        if ($answer === null) {
            return $none;
        }

        $period ??= app(PeriodizationService::class)->baseWeek($event, $monday);
        $phase    = $period['phase'] ?? null;

        if ($answer === 'ok') {
            return ['answer' => 'ok', 'sentence' => 'Dann bleibt es so.'] + $none;
        }

        if ($answer === 'hard') {
            $lighter  = (float) ($period['volume_factor'] ?? 1.0) <= self::HARD_FACTOR;
            // Im norwegischen Modell liest das Gerüst `max_hard` nicht; dort
            // kürzt der kleinere Umfang die Anteile (applyNorwegianShares),
            // und der Satz verspricht keine harte Einheit weniger.
            $delta    = $phase === 'race_week' || self::norwegian($event, $monday) ? 0 : -1;
            $hasHard  = (int) ($period['max_hard'] ?? 0) > 0 && $delta < 0;

            return [
                'kind'           => 'easier',
                'factor'         => self::HARD_FACTOR,
                'max_hard_delta' => $delta,
                'pct'            => null,
                'blocked'        => null,
                'answer'         => 'hard',
                'sentence'       => $lighter
                    ? 'Die nächste Woche ist ohnehin leichter.'
                    : ($hasHard ? 'Nächste Woche etwas weniger, eine harte Einheit wird locker.' : 'Nächste Woche etwas weniger.'),
            ];
        }

        $blocked = self::blockedBecause($event, $monday, $phase);
        if ($blocked !== null) {
            return ['blocked' => $blocked, 'answer' => 'easy', 'sentence' => "Diesmal nicht mehr: {$blocked}."] + $none;
        }

        $current = PeriodizationService::progressionPct($event);
        $next    = self::nextPct($current);

        return [
            'kind'           => 'harder',
            'factor'         => (1 + $next / 100) / (1 + $current / 100),
            'max_hard_delta' => 0,
            'pct'            => $next,
            'blocked'        => null,
            'answer'         => 'easy',
            'sentence'       => 'Nächste Woche darf etwas mehr kommen.',
        ];
    }

    private static function norwegian(Event $event, CarbonImmutable $monday): bool
    {
        $profile = RunnerProfile::where('user_id', $event->user_id)->first();

        return $profile?->trainingModelOn($monday->toDateString()) === 'norwegian';
    }

    /** Die nächsthöhere Stufe: 0 → 5, 5 → 8, 8 → 10, 10 bleibt 10 (höchstens +10 %). */
    public static function nextPct(float $current): float
    {
        foreach ([5.0, 8.0, 10.0] as $step) {
            if ($current < $step) {
                return $step;
            }
        }

        return 10.0;
    }

    /** Warum „zu leicht“ diese Woche nichts ändert, sonst null. */
    private static function blockedBecause(Event $event, CarbonImmutable $monday, ?string $phase): ?string
    {
        if ($phase === 'taper') {
            return 'du bist im Taper';
        }
        if ($phase === 'race_week') {
            return 'die Woche vor dem Rennen bleibt leicht';
        }

        $user = User::find($event->user_id);
        if (! $user) {
            return 'kein Konto';
        }

        if (app(RaceRecovery::class)->forWindow($user, $monday, $monday->addDays(6)) !== []) {
            return 'du erholst dich noch vom Rennen';
        }
        // Dieselbe Frage wie der Plan (Tagesform und Absagen eingeschlossen).
        if (app(PlanContextBuilder::class)->inComeback($user, $event)) {
            return 'du steigst gerade wieder ein';
        }
        if (app(FatigueCheck::class)->isFatigued($user)) {
            return 'Uhr und Tagesform zeigen Ermüdung';
        }

        // Nie zweimal hintereinander mehr ohne geschaffte Woche dazwischen.
        $rated = $monday->subWeek();
        if (self::answerFor($user->id, $rated->subWeek()) === 'easy'
            && ! app(MomentService::class)->weekCompleted($user, $rated)) {
            return 'die Woche davor war schon mehr dran, und diese ist nicht geschafft';
        }

        return null;
    }
}
