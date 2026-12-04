<?php

namespace App\Services\Coach;

use App\Models\Activity;
use App\Models\TrainingSession;
use App\Models\User;
use App\Models\WellbeingEntry;
use App\Services\PaceFormat;
use App\Services\Vdot;
use Carbon\CarbonImmutable;

/**
 * Muster aus den Daten (Stufe 4 „Lernen“, Jans Go 01.12.2026) — reines PHP,
 * kein Modell, keine Strava-only-Zeilen (Policy §5.3).
 *
 *  a) Ausfälle häufen sich an einem Wochentag
 *  b) lockere Läufe zu schnell
 *  c) lange Läufe regelmäßig gekürzt
 *
 * Verschiebungen (d) werden seit 01.12.2026 in `session_moves` aufgezeichnet;
 * ein Muster daraus kommt erst mit sechs Wochen Daten.
 *
 * Ein Muster ist ein Befund, keine Anweisung: der Coach bekommt es als
 * Fakt in den Kontext, und nur a) kann zu einem Einstellungsvorschlag
 * werden ({@see SettingProposals}).
 */
class CoachPatterns
{
    public const SKIP_WEEKS      = 8;
    public const SKIP_MIN        = 3;
    public const SKIP_SHARE      = 0.5;

    public const EASY_WEEKS      = 6;
    public const EASY_MIN_RUNS   = 5;
    public const EASY_MIN_FAST   = 4;
    public const EASY_SHARE      = 0.6;
    /** So viele Sekunden schneller als das schnelle Ende von E zählt als „zu schnell“. */
    public const EASY_MARGIN_SEC = 5;

    public const LONG_WEEKS      = 8;
    public const LONG_MIN        = 3;
    public const LONG_SHARE      = 0.6;
    /** Unter diesem Anteil der geplanten Strecke gilt ein langer Lauf als gekürzt. */
    public const LONG_CUT        = 0.85;

    public const DAY_NAMES = [
        1 => 'Montag', 2 => 'Dienstag', 3 => 'Mittwoch', 4 => 'Donnerstag',
        5 => 'Freitag', 6 => 'Samstag', 7 => 'Sonntag',
    ];

    public const DAY_KEYS = [
        1 => 'monday', 2 => 'tuesday', 3 => 'wednesday', 4 => 'thursday',
        5 => 'friday', 6 => 'saturday', 7 => 'sunday',
    ];

    /** Krank, verletzt, OP: ein solcher Ausfall sagt nichts über den Wochentag. */
    private const ILLNESS = '/krank|verletz|erk(ä|ae)lt|grippe|fieber|\bop\b|operation|corona|covid|infekt/iu';

    /**
     * a) Wochentage, an denen das Training auffällig oft ausfällt:
     * mindestens drei Ausfälle in drei verschiedenen Wochen, mindestens die
     * Hälfte der Einheiten an dem Tag. Eine zweiwöchige Pause bringt so
     * höchstens zwei Ausfälle je Wochentag und kein Muster.
     *
     * @return list<array{iso: int, day: string, key: string, missed: int, total: int}>
     */
    public function skipDays(User $user, ?CarbonImmutable $today = null): array
    {
        $today = $today ?? CarbonImmutable::today();
        $from  = $today->subWeeks(self::SKIP_WEEKS);

        $sick = WellbeingEntry::where('user_id', $user->id)
            ->whereBetween('date', [$from->toDateString(), $today->subDay()->toDateString()])
            ->where(fn ($q) => $q->where('is_sick', true)->orWhere('is_injured', true))
            ->get()->map(fn ($w) => CarbonImmutable::parse($w->date)->toDateString())->flip();

        $sessions = TrainingSession::where('user_id', $user->id)
            ->whereDate('planned_date', '>=', $from->toDateString())
            ->whereDate('planned_date', '<', $today->toDateString())
            ->whereNotIn('type', ['rest', 'race_prep'])
            ->whereIn('status', ['completed', 'skipped', 'planned', TrainingSession::STATUS_MISSED])
            ->get(['id', 'planned_date', 'status', 'skip_reason']);

        // Eine Woche ganz ohne Training ist Pause, Urlaub oder Krankheit —
        // kein Hinweis auf einen Wochentag. Gezählt werden nur Wochen, in
        // denen etwas erledigt wurde.
        $activeWeeks = $sessions->where('status', 'completed')
            ->map(fn ($s) => $s->planned_date->format('o-W'))->flip();

        $byDay = [];
        foreach ($sessions as $s) {
            $date = $s->planned_date->toDateString();
            if (! isset($activeWeeks[$s->planned_date->format('o-W')])
                || isset($sick[$date])
                || ($s->skip_reason && preg_match(self::ILLNESS, $s->skip_reason))) {
                continue;
            }
            $iso = $s->planned_date->isoWeekday();
            $byDay[$iso]['total'] = ($byDay[$iso]['total'] ?? 0) + 1;
            if ($s->status !== 'completed') {
                $byDay[$iso]['missed']            = ($byDay[$iso]['missed'] ?? 0) + 1;
                $byDay[$iso]['weeks'][$s->planned_date->format('o-W')] = true;
            }
        }

        $found = [];
        foreach ($byDay as $iso => $d) {
            $missed = $d['missed'] ?? 0;
            if ($missed >= self::SKIP_MIN
                && count($d['weeks'] ?? []) >= self::SKIP_MIN
                && $missed / $d['total'] >= self::SKIP_SHARE) {
                $found[] = ['iso' => $iso, 'day' => self::DAY_NAMES[$iso], 'key' => self::DAY_KEYS[$iso], 'missed' => $missed, 'total' => $d['total']];
            }
        }
        // Fällt an mehr als zwei Tagen viel aus, liegt es nicht am Wochentag.
        if (count($found) > 2) {
            return [];
        }
        usort($found, fn ($a, $b) => [$b['missed'] / $b['total'], $b['missed']] <=> [$a['missed'] / $a['total'], $a['missed']]);

        return $found;
    }

    /**
     * b) Lockere Läufe zu schnell: schneller als das schnelle Ende von E
     * (74 % VO2max) minus 5 s, bei mindestens vier von fünf und 60 %.
     *
     * @return array{fast: int, total: int, limit: string, median: string}|null
     */
    public function easyTooFast(User $user, ?CarbonImmutable $today = null): ?array
    {
        $today = $today ?? CarbonImmutable::today();
        $vdot  = $user->runnerProfile?->vdot();
        if (! $vdot) {
            return null;
        }
        $limit = Vdot::paceAt($vdot, Vdot::EASY[0]);

        $paces = $this->completed($user, ['easy_run'], $today->subWeeks(self::EASY_WEEKS), $today)
            ->filter(fn ($s) => ($s->activity->distance ?? 0) >= 3000 && ($s->activity->average_speed ?? 0) > 0)
            ->map(fn ($s) => 1000 / (float) $s->activity->average_speed)
            ->values();

        $fast = $paces->filter(fn ($p) => $p < $limit - self::EASY_MARGIN_SEC);
        if ($paces->count() < self::EASY_MIN_RUNS || $fast->count() < self::EASY_MIN_FAST || $fast->count() / $paces->count() < self::EASY_SHARE) {
            return null;
        }

        return [
            'fast'   => $fast->count(),
            'total'  => $paces->count(),
            'limit'  => PaceFormat::fromSeconds($limit),
            'median' => PaceFormat::fromSeconds($paces->median()),
        ];
    }

    /**
     * c) Lange Läufe gekürzt: unter 85 % der geplanten Strecke, bei
     * mindestens drei und 60 % der langen Läufe.
     *
     * @return array{short: int, total: int, pct: int}|null
     */
    public function longRunsShort(User $user, ?CarbonImmutable $today = null): ?array
    {
        $today = $today ?? CarbonImmutable::today();

        $ratios = $this->completed($user, ['long_run'], $today->subWeeks(self::LONG_WEEKS), $today)
            ->filter(fn ($s) => (float) ($s->planned_snapshot['distance_km'] ?? 0) > 0 && ($s->activity->distance ?? 0) > 0)
            ->map(fn ($s) => ($s->activity->distance / 1000) / (float) $s->planned_snapshot['distance_km'])
            ->values();

        $short = $ratios->filter(fn ($r) => $r < self::LONG_CUT);
        if ($short->count() < self::LONG_MIN || $short->count() / max(1, $ratios->count()) < self::LONG_SHARE) {
            return null;
        }

        return [
            'short' => $short->count(),
            'total' => $ratios->count(),
            'pct'   => (int) round($short->avg() * 100),
        ];
    }

    /**
     * Die Muster als Sätze, für den Coach-Kontext und den Wochenrückblick.
     *
     * @return list<string>
     */
    public function facts(User $user, ?CarbonImmutable $today = null): array
    {
        $lines = [];
        foreach ($this->skipDays($user, $today) as $d) {
            $lines[] = "{$d['day']}s fällt das Training oft aus: {$d['missed']} von {$d['total']} Einheiten in den letzten " . self::SKIP_WEEKS . ' Wochen (ohne Krankheit).';
        }
        if ($e = $this->easyTooFast($user, $today)) {
            $lines[] = "Lockere Läufe sind meist zu schnell: {$e['fast']} von {$e['total']} schneller als {$e['limit']}/km (Median {$e['median']}/km), letzte " . self::EASY_WEEKS . ' Wochen.';
        }
        if ($l = $this->longRunsShort($user, $today)) {
            $lines[] = "Lange Läufe werden oft gekürzt: {$l['short']} von {$l['total']} unter " . (int) (self::LONG_CUT * 100) . " % der geplanten Strecke (im Schnitt {$l['pct']} %), letzte " . self::LONG_WEEKS . ' Wochen.';
        }

        return $lines;
    }

    /** Der Block MUSTER für den Coach-Chat; leer ohne Befund. */
    public function contextBlock(User $user): string
    {
        $facts = $this->facts($user);
        if ($facts === []) {
            return '';
        }

        return "MUSTER (von Zone3 aus den Daten erkannt, ohne KI — Fakten, keine Anweisung. Sprich eins an, wenn es zur Frage passt, nicht in jeder Antwort; den Plan änderst du deswegen nur, wenn der Athlet es will):\n- "
            . implode("\n- ", $facts);
    }

    /** Erledigte Einheiten mit Aktivität aus einer anderen Quelle als nur Strava. */
    private function completed(User $user, array $types, CarbonImmutable $from, CarbonImmutable $today)
    {
        return TrainingSession::with('activity')
            ->where('user_id', $user->id)
            ->runsOnly()
            ->whereIn('type', $types)
            ->where('status', 'completed')
            ->whereNotNull('activity_id')
            ->whereDate('planned_date', '>=', $from->toDateString())
            ->whereDate('planned_date', '<', $today->toDateString())
            ->get()
            ->filter(fn ($s) => $s->activity instanceof Activity && ! $s->activity->isStravaOnly())
            ->values();
    }
}
