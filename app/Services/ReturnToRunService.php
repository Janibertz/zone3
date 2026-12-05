<?php

namespace App\Services;

use App\Models\TrainingSession;
use App\Models\User;
use Carbon\Carbon;
use Carbon\CarbonImmutable;

/**
 * Wiedereinstieg nach Krankheit oder Verletzung: eine Regel für die Karte
 * auf Heute und für den Plan.
 *
 * Bis 05.12.2026 hatte die Karte ihre eigene Erkennung (Lauflücke ab sieben
 * Tagen, Tagesform-Häkchen) und der Plan eine zweite (Häkchen der letzten
 * sieben Tage, Absagegründe). Die Krankheitspause aus dem Coach-Chat kannte
 * keine von beiden. Jan kam aus vier Tagen Antibiotikum-Pause zurück: der
 * Plan stand auf Wiedereinstieg, die Karte zeigte nichts. Nach einer bloßen
 * Lauflücke war es umgekehrt: die Karte sagte „max. 30 min, kein Tempo“,
 * der Plan lief normal weiter.
 *
 * Jetzt gilt für beide {@see illness()}: die letzte Krankheit oder
 * Verletzung, egal woher Zone3 sie kennt. Die Stufe zählt die Läufe NACH
 * ihrem letzten Tag. Eine Lauflücke ohne Krankheit ist kein Wiedereinstieg
 * (Jan, 05.12.2026) — die fängt der Plan über den Umfang ab. Nur der
 * Tagesvorschlag ohne Plan bleibt nach einer Lücke vorsichtig
 * ({@see gentleFor()}).
 */
class ReturnToRunService
{
    private const GAP_DAYS            = 7;   // gap that counts as a break
    private const RECENT_WINDOW_DAYS  = 28;  // only surface recent comebacks
    public const TOTAL_STEPS          = 5;

    /** Wie weit voraus eine Absage „krank“ als Krankheitstag zählt. */
    private const SKIP_AHEAD_DAYS = 21;

    /** Klingt der Grund einer Pause nach Verletzung statt Krankheit? */
    private const INJURY = '/verletz|zerrung|schmerz|weh\b|riss\b|bruch\b|prell|stauch|sehne|b[äa]nder/iu';

    /** Build-up steps — single source of truth for the card and the recommendation. */
    public const STEPS = [
        1 => ['label' => 'Lockerer Einstieg',       'type' => 'easy_run',  'zone' => '1–2', 'max_min' => 30, 'rule' => 'Sehr locker, nur Wohlfühltempo. Kein Tempo, keine Intervalle, kein Long Run.'],
        2 => ['label' => 'Vorsichtig aufbauen',     'type' => 'easy_run',  'zone' => '2',   'max_min' => 40, 'rule' => 'Locker, etwas länger. Kein Tempo, keine Intervalle, kein Long Run.'],
        3 => ['label' => 'Umfang steigern',         'type' => 'easy_run',  'zone' => '2',   'max_min' => 50, 'rule' => 'Ruhiger Dauerlauf, optional ein paar kurze Steigerungen. Keine harten Intervalle, kein Long Run.'],
        4 => ['label' => 'Belastung erhöhen',       'type' => 'tempo_run', 'zone' => '2–3', 'max_min' => 55, 'rule' => 'Kurzer Tempoanteil erlaubt. Noch keine harten Intervalle, kein Long Run.'],
        5 => ['label' => 'Zurück im Normalbetrieb', 'type' => null,        'zone' => null,  'max_min' => null, 'rule' => 'Normale Intensität wieder möglich — du bist zurück!'],
    ];

    /**
     * Die letzte Krankheit oder Verletzung der vergangenen vier Wochen —
     * die eine Stelle, die das entscheidet.
     *
     * Drei Quellen, es gilt die mit dem spätesten letzten Krankheitstag:
     *  - die Krankheitspause aus dem Coach-Chat
     *    (`runner_profiles.illness_pause_from/_until`, gesetzt von
     *    {@see \App\Models\RunnerProfile::startPause()}),
     *  - „krank“ oder „verletzt“ in der Tagesform,
     *  - eine ausgelassene Einheit mit dem Grund krank oder verletzt.
     *
     * @return array{trigger: string, until: CarbonImmutable, source: string, detail: string}|null
     */
    public function illness(User $user): ?array
    {
        $today = CarbonImmutable::today();
        $since = $today->subDays(self::RECENT_WINDOW_DAYS);
        $found = [];

        $profile = $user->runnerProfile;
        if ($profile?->illness_pause_from && $profile->illness_pause_until) {
            $until = CarbonImmutable::parse($profile->illness_pause_until)->startOfDay();

            // Der Grund steht an der Pause, und die nächste Pause (Urlaub)
            // überschreibt ihn. Er gehört nur zur Krankheit, solange beide
            // am selben Tag enden.
            $reason = $profile->training_paused_until
                && CarbonImmutable::parse($profile->training_paused_until)->isSameDay($until)
                    ? trim((string) $profile->training_pause_reason)
                    : '';

            $found[] = [
                'trigger' => $reason !== '' && preg_match(self::INJURY, $reason) === 1 ? 'injured' : 'sick',
                'until'   => $until,
                'source'  => 'pause',
                'detail'  => 'Pause bis ' . $until->toDateString() . ($reason !== '' ? " ({$reason})" : ''),
            ];
        }

        $entry = $user->wellbeingEntries()
            ->whereDate('date', '>=', $since->toDateString())
            ->whereDate('date', '<=', $today->toDateString())
            ->where(fn ($q) => $q->where('is_injured', true)->orWhere('is_sick', true))
            ->orderByDesc('date')
            ->first();
        if ($entry) {
            $until   = CarbonImmutable::parse($entry->date)->startOfDay();
            $trigger = $entry->is_injured ? 'injured' : 'sick';
            $found[] = [
                'trigger' => $trigger,
                'until'   => $until,
                'source'  => 'tagesform',
                'detail'  => ($trigger === 'injured' ? 'verletzt' : 'krank') . ' am ' . $until->toDateString(),
            ];
        }

        $skipped = TrainingSession::where('user_id', $user->id)
            ->where('status', 'skipped')
            ->whereNotNull('skip_reason')
            ->whereDate('planned_date', '>=', $since->toDateString())
            ->whereDate('planned_date', '<=', $today->addDays(self::SKIP_AHEAD_DAYS)->toDateString())
            ->orderByDesc('planned_date')
            ->get(['planned_date', 'skip_reason']);
        foreach ($skipped as $session) {
            $trigger = $this->illnessIn((string) $session->skip_reason);
            if ($trigger === null) {
                continue;
            }
            $until   = CarbonImmutable::parse($session->planned_date)->startOfDay();
            $found[] = [
                'trigger' => $trigger,
                'until'   => $until,
                'source'  => 'skip',
                'detail'  => 'Absage am ' . $until->toDateString() . " (Grund: {$session->skip_reason})",
            ];
            break;
        }

        // Die späteste gewinnt; bei Gleichstand die zuerst genannte Quelle.
        $latest = null;
        foreach ($found as $candidate) {
            if ($candidate['until']->lt($since)) {
                continue;
            }
            if ($latest === null || $candidate['until']->gt($latest['until'])) {
                $latest = $candidate;
            }
        }

        return $latest;
    }

    /** Nennt ein Absagegrund Krankheit oder Verletzung? Bewusst eng: „Beine tun weh“ ist keine Verletzung. */
    private function illnessIn(string $reason): ?string
    {
        $reason = mb_strtolower($reason);

        return match (true) {
            str_contains($reason, 'krank') || str_contains($reason, 'sick')     => 'sick',
            str_contains($reason, 'verletzt') || str_contains($reason, 'injur') => 'injured',
            default                                                              => null,
        };
    }

    /**
     * Wo der Athlet nach der letzten Krankheit steht. Karte und Plan rechnen
     * beide von hier.
     *
     * @return array{trigger: string, until: CarbonImmutable, source: string, detail: string,
     *               step: int, runs: int, last_run: ?string, ill_today: bool, dismissed: bool}|null
     */
    private function afterIllness(User $user): ?array
    {
        $illness = $this->illness($user);
        if (! $illness) {
            return null;
        }

        // Die Stufe zählt Läufe nach dem letzten Krankheitstag. Ein Lauf am
        // Kranktag selbst ist noch kein Wiedereinstieg.
        $runs = $user->activities()
            ->runs()
            ->where('distance', '>', 0)
            ->whereDate('start_date', '>', $illness['until']->toDateString())
            ->orderByDesc('start_date')
            ->pluck('start_date');

        $dismissedAt = $user->runnerProfile?->return_to_run_dismissed_at;

        return $illness + [
            'step'      => $runs->count() + 1,
            'runs'      => $runs->count(),
            'last_run'  => $runs->isNotEmpty() ? Carbon::parse($runs->first())->toDateString() : null,
            'ill_today' => $illness['until']->gte(CarbonImmutable::today()),
            // „Wiedereinstieg abschließen“ gilt für diese Krankheit, nicht
            // für die nächste.
            'dismissed' => $dismissedAt !== null
                && CarbonImmutable::parse($dismissedAt)->startOfDay()->gte($illness['until']),
        ];
    }

    /**
     * Die Karte auf Heute: nach Krankheit oder Verletzung, ab dem ersten
     * Tag danach. Nichts, solange die Krankheit läuft, eine Pause gilt, die
     * Leiter durch ist oder der Athlet sie abgeschlossen hat.
     *
     * @return array|null  ['trigger','trigger_label','step','total_steps','pre_return','break_at','current','steps']
     */
    public function statusFor(User $user): ?array
    {
        // Wer pausiert, steigt nicht wieder ein — auch nicht im Urlaub nach
        // einer Krankheit.
        if ($user->runnerProfile?->isPausedOn()) {
            return null;
        }

        $state = $this->afterIllness($user);
        if (! $state || $state['ill_today'] || $state['dismissed'] || $state['step'] > self::TOTAL_STEPS) {
            return null;
        }

        return $this->card($state['trigger'], $state['step'], $state['runs'] === 0, $state['until']->toDateString());
    }

    /**
     * Für den Tagesvorschlag ohne Planeinheit und die Sperre härterer
     * Vorschläge: der Wiedereinstieg nach Krankheit, sonst die Vorsicht nach
     * einer Lauflücke ab sieben Tagen. Die Lücke zeigt keine Karte und
     * ändert keinen Plan.
     */
    public function gentleFor(User $user): ?array
    {
        return $this->statusFor($user) ?? $this->afterBreak($user);
    }

    private function card(string $trigger, int $step, bool $preReturn, ?string $breakAt): array
    {
        return [
            'trigger'       => $trigger,
            'trigger_label' => $this->triggerLabel($trigger),
            'step'          => $step,
            'total_steps'   => self::TOTAL_STEPS,
            'pre_return'    => $preReturn,
            'break_at'      => $breakAt,
            'current'       => ['n' => $step] + self::STEPS[$step],
            'steps'         => array_map(fn ($n) => ['n' => $n, 'label' => self::STEPS[$n]['label']], range(1, self::TOTAL_STEPS)),
        ];
    }

    /** Die Stufe nach einer Lauflücke ohne Krankheit — nur für {@see gentleFor()}. */
    private function afterBreak(User $user): ?array
    {
        if ($user->runnerProfile?->isPausedOn()) {
            return null;
        }

        // Wer heute krank ist, steigt nicht ein.
        $state = $this->afterIllness($user);
        if ($state && $state['ill_today']) {
            return null;
        }

        $runs = $user->activities()
            ->runs()
            ->where('distance', '>', 0)
            ->orderByDesc('start_date')
            ->get(['id', 'start_date'])
            ->values();

        // Need an established routine before we talk about a "return".
        if ($runs->count() < 3) {
            return null;
        }

        $today   = Carbon::now()->startOfDay();
        $lastRun = Carbon::parse($runs[0]->start_date)->startOfDay();

        $breakAt     = null;
        $returnStart = null; // null = still paused (pre-return); next run is step 1

        if ((int) abs($today->diffInDays($lastRun)) >= self::GAP_DAYS) {
            $breakAt = $lastRun;
        } else {
            for ($i = 0; $i < $runs->count() - 1; $i++) {
                $newer = Carbon::parse($runs[$i]->start_date)->startOfDay();
                $older = Carbon::parse($runs[$i + 1]->start_date)->startOfDay();
                if ((int) abs($older->diffInDays($newer)) >= self::GAP_DAYS) {
                    $breakAt     = $older;
                    $returnStart = $newer;
                    break;
                }
            }

            if ($returnStart === null || $returnStart->lt($today->copy()->subDays(self::RECENT_WINDOW_DAYS))) {
                return null;
            }
        }

        $runsSinceReturn = $returnStart
            ? $runs->filter(fn ($r) => Carbon::parse($r->start_date)->startOfDay()->gte($returnStart))->count()
            : 0;
        $step = $runsSinceReturn + 1;
        if ($step > self::TOTAL_STEPS) {
            return null;
        }

        $dismissedAt = $user->runnerProfile?->return_to_run_dismissed_at;
        if ($dismissedAt && $dismissedAt->copy()->startOfDay()->gte($breakAt)) {
            return null;
        }

        return $this->card('break', $step, $returnStart === null, $breakAt->toDateString());
    }

    /**
     * Wiedereinstiegs-Stufe für die Planung — oder null, wenn normal
     * trainiert werden darf.
     *
     * Dieselbe Krankheit wie auf der Karte ({@see illness()}), dieselbe
     * Stufe. Dazu zwei Signale, die nur der Plan kennt und für die es keine
     * Karte gibt: eine Absage wegen Erschöpfung und anhaltend schlechte
     * Tagesform-Werte.
     *
     * `key` nennt die Krankheit, auf die der Plan eingestellt ist
     * ({@see \App\Services\PlanContextBuilder::comebackKey()}); `last_run`
     * den letzten Lauf seit der Krankheit, damit der Ruhetag zwischen den
     * ersten Stufen auch über zwei Neuberechnungen hält.
     *
     * @param  array  $wellbeing          Einträge der letzten 14 Tage, neueste zuerst
     * @param  array  $finalizedSessions  Abgeschlossene/abgesagte Einheiten
     */
    public function forPlan(User $user, array $wellbeing = [], array $finalizedSessions = []): ?array
    {
        $state  = $this->afterIllness($user);
        $signal = $this->planSignal($wellbeing, $finalizedSessions);

        $ill = $state && ! $state['dismissed'] && $state['step'] < self::TOTAL_STEPS;

        // Das jüngere Signal gewinnt: wer nach der Krankheit eine Einheit
        // wegen Erschöpfung absagt, fängt wieder vorne an.
        if ($signal && $ill && $state['until']->toDateString() >= $signal['date']) {
            $signal = null;
        }

        if ($signal) {
            $trigger = $signal['trigger'];
            $step    = $this->runsSince($user, $signal['date']) + 1;
            $details = $signal['details'];
            $extra   = [];
        } elseif ($ill) {
            $trigger = $state['trigger'];
            $step    = $state['step'];
            $details = [$state['detail']];
            $extra   = [
                'last_run' => $state['last_run'],
                'key'      => $state['trigger'] . ':' . $state['until']->toDateString(),
            ];
        } else {
            return null;
        }

        // Ab Stufe 5 gilt wieder der Normalbetrieb — dann braucht die Planung
        // keine Sonderbehandlung.
        if ($step >= self::TOTAL_STEPS) {
            return null;
        }

        $current = self::STEPS[$step];

        return [
            'trigger'       => $trigger,
            'trigger_label' => $this->triggerLabel($trigger),
            'step'          => $step,
            'total_steps'   => self::TOTAL_STEPS,
            'type'          => $current['type'],
            'zone'          => $current['zone'],
            'max_min'       => $current['max_min'],
            'rule'          => $current['rule'],
            'details'       => $details,
        ] + $extra;
    }

    /**
     * Erschöpfung oder anhaltend schlechte Tagesform in den letzten sieben
     * Tagen — die beiden Signale, die nur der Plan kennt. Krankheit und
     * Verletzung kommen aus {@see illness()}.
     *
     * @return array{trigger: string, date: string, details: list<string>}|null
     */
    private function planSignal(array $wellbeing, array $finalizedSessions): ?array
    {
        $since = Carbon::now()->startOfDay()->subDays(7)->toDateString();

        // Abgesagte Einheiten wegen Erschöpfung.
        foreach ($finalizedSessions as $s) {
            if (($s['status'] ?? '') !== 'skipped') continue;
            if (($s['date'] ?? '') < $since) continue;

            $reason = mb_strtolower((string) ($s['skip_reason'] ?? ''));
            foreach (['erschöpft', 'erschopft', 'exhausted'] as $needle) {
                if (str_contains($reason, $needle)) {
                    return [
                        'trigger' => 'exhausted',
                        'date'    => $s['date'],
                        'details' => ["Absage am {$s['date']} (Grund: {$s['skip_reason']})"],
                    ];
                }
            }
        }

        // Anhaltend schlechte Werte — auch ohne gesetztes Krank-Flag.
        $last7 = array_slice($wellbeing, 0, 7);
        if (count($last7) < 3) {
            return null;
        }

        $avg     = fn (string $key) => array_sum(array_column($last7, $key)) / count($last7);
        $details = [];

        if ($avg('energy') < 4)   $details[] = sprintf('Ø Energie %.1f/10 (letzte 7 Tage)', $avg('energy'));
        if ($avg('soreness') > 7) $details[] = sprintf('Ø Muskelkater %.1f/10 (letzte 7 Tage)', $avg('soreness'));
        if ($avg('sleep') < 4)    $details[] = sprintf('Ø Schlaf %.1f/10 (letzte 7 Tage)', $avg('sleep'));
        if ($avg('stress') > 7)   $details[] = sprintf('Ø Stress %.1f/10 (letzte 7 Tage)', $avg('stress'));

        return $details
            ? ['trigger' => 'poor_wellbeing', 'date' => $last7[0]['date'], 'details' => $details]
            : null;
    }

    /** Läufe seit einem Datum — daraus ergibt sich die Stufe. */
    private function runsSince(User $user, string $date): int
    {
        return $user->activities()
            ->runs()
            ->where('distance', '>', 0)
            ->whereDate('start_date', '>=', $date)
            ->count();
    }

    private function triggerLabel(string $trigger): string
    {
        return match ($trigger) {
            'injured'        => 'Verletzung',
            'sick'           => 'Krankheit',
            'exhausted'      => 'starker Erschöpfung',
            'poor_wellbeing' => 'anhaltend schlechter Tagesform',
            default          => 'Trainingspause',
        };
    }
}
