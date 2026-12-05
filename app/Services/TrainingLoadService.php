<?php

namespace App\Services;

use App\Models\Activity;
use App\Models\RunnerProfile;
use Carbon\Carbon;

/**
 * Calculates Training Stress Score (TSS) per activity and the
 * Chronic Training Load (CTL), Acute Training Load (ATL), and
 * Training Stress Balance (TSB) using exponential moving averages.
 *
 * CTL (42-day EMA) = "Fitness"
 * ATL  (7-day EMA) = "Fatigue"
 * TSB  = CTL - ATL  = "Form"
 *
 * TSS per run:
 *  - Primary:  rTSS  = duration_h × IF² × 100   (IF = threshold_pace / avg_pace)
 *  - Fallback: hrTSS = duration_h × (avg_hr / threshold_hr)² × 100
 *  - Fallback: duration_h × 60  (assume moderate effort)
 */
class TrainingLoadService
{
    /**
     * Compute current CTL/ATL/TSB for a user plus a 60-day history array
     * suitable for rendering a chart.
     *
     * @return array{ctl: float, atl: float, tsb: float, form_label: string, form_color: string, history: array}
     */
    /** Ab so vielen Tagen Verlauf sagt die Form etwas aus. */
    public const MIN_HISTORY_DAYS = 28;

    /**
     * @param  bool  $withoutStrava  nur Aktivitäten, die nicht von Strava kommen —
     *                               für alles, was in einen Prompt gehen kann
     *                               (Strava-Policy §5.3, siehe {@see \App\Services\Readiness\ReadinessService})
     */
    public function calculate(int $userId, bool $withoutStrava = false): array
    {
        $profile          = RunnerProfile::where('user_id', $userId)->first();
        $thresholdPaceSec = $profile?->threshold_speed ? $profile->threshold_speed * 60 : null;
        $thresholdHr      = $profile?->threshold_heart_rate;

        // Fetch 180 days of activities — enough to warm up the 42-day EMA.
        // Only the columns used by activityTSS() — skip large polyline/laps JSON.
        $activities = $this->activities($userId, Carbon::now()->subDays(180), $withoutStrava)
            ->get(['id', 'type', 'start_date', 'moving_time', 'elapsed_time', 'average_speed', 'distance', 'average_heartrate'])
            ->reject(fn (Activity $a) => $a->isEveryday())
            ->values();

        // Aggregate TSS per calendar day
        $dailyTSS = [];
        foreach ($activities as $activity) {
            $date            = Carbon::parse($activity->start_date)->toDateString();
            $dailyTSS[$date] = ($dailyTSS[$date] ?? 0.0)
                + $this->activityTSS($activity, $thresholdPaceSec, $thresholdHr);
        }

        // Walk day-by-day and apply the EMA
        $ctl         = 0.0;
        $atl         = 0.0;
        $history     = [];
        $chartCutoff = Carbon::now()->subDays(60)->toDateString();
        $cursor      = Carbon::now()->subDays(180);
        $today       = Carbon::now()->toDateString();
        $compareDay  = Carbon::now()->subDays(self::TREND_DAYS)->toDateString();
        $ctlBefore   = null;

        while ($cursor->toDateString() <= $today) {
            $dateStr = $cursor->toDateString();
            $tss     = $dailyTSS[$dateStr] ?? 0.0;

            $ctl = $ctl + ($tss - $ctl) / 42;
            $atl = $atl + ($tss - $atl) / 7;

            if ($dateStr === $compareDay) {
                $ctlBefore = $ctl;
            }

            if ($dateStr >= $chartCutoff) {
                $history[] = [
                    'date' => $dateStr,
                    'ctl'  => round($ctl, 1),
                    'atl'  => round($atl, 1),
                    'tsb'  => round($ctl - $atl, 1),
                    'tss'  => round($tss, 1),
                ];
            }

            $cursor->addDay();
        }

        $tsb = $ctl - $atl;

        // Fitness ist ein 42-Tage-Schnitt. Mit weniger als vier Wochen Daten
        // ist jede Bewertung erfunden — ein neuer Athlet stand mit Fitness 0
        // und Ermüdung 0 auf „Optimal“.
        $first      = $activities->first()?->start_date;
        $enoughData = $first !== null && Carbon::parse($first)->lte(Carbon::now()->subDays(self::MIN_HISTORY_DAYS));

        return [
            'ctl'         => round($ctl, 1),
            'atl'         => round($atl, 1),
            'tsb'         => round($tsb, 1),
            'form_label'  => $enoughData ? $this->formLabel($tsb) : 'Noch zu wenig Daten',
            'form_color'  => $enoughData ? $this->formColor($tsb) : 'gray',
            'enough_data' => $enoughData,
            'history'     => $history,
            // Was der Athlet liest (Statistik → Form): ganze Zahlen, die aufgehen, und ein Satz.
            'card'        => $this->card($ctl, $atl, $ctlBefore, $enoughData),
        ];
    }

    /** Die Fitness wird mit der von vor so vielen Tagen verglichen (Jan, 05.12.2026: vier Wochen). */
    public const TREND_DAYS = 28;

    /** Ab so vielen Punkten und so viel Anteil gilt die Fitness als gestiegen oder gesunken. */
    private const TREND_MIN_POINTS = 2;
    private const TREND_MIN_SHARE  = 0.05;

    /**
     * Die Form-Karte in Worten (seit 05.12.2026, Mockup „Form-Karte in
     * Worten“, von Jan abgenommen). Vorher standen drei Zahlen da, jede
     * einzeln gerundet (24 − 19 = „+6“), darüber ein Etikett, das niemand
     * erklärte.
     *
     * - Die drei Zahlen gehen auf: Form = Fitness − Ermüdung, gerechnet aus
     *   den gerundeten Werten, die dastehen.
     * - Das Wort (Zustand) folgt der angezeigten Form.
     * - Der Pfeil vergleicht die Fitness mit der von vor vier Wochen. Vier
     *   Wochen, nicht eine: eine Entlastungswoche soll ihn nicht drehen.
     * - Der Satz beschreibt nur. Am Plan ändert er nichts.
     *
     * @return array{fitness: int, fatigue: int, form: int, fitness_before: ?int, trend: ?string, state: ?string, word: string, form_word: ?string, tone: string, sentence: string}
     */
    private function card(float $ctl, float $atl, ?float $ctlBefore, bool $enoughData): array
    {
        $fitness = (int) round($ctl);
        $fatigue = (int) round($atl);
        $form    = $fitness - $fatigue;

        if (! $enoughData || $ctlBefore === null) {
            return [
                'fitness' => $fitness, 'fatigue' => $fatigue, 'form' => $form,
                'fitness_before' => null, 'trend' => null, 'state' => null,
                'word'      => 'Noch zu wenig Daten',
                'form_word' => null,
                'tone'      => 'gray',
                'sentence'  => 'Noch zu wenig Daten. Nach etwa vier Wochen Training sagt die Form etwas aus.',
            ];
        }

        $before = (int) round($ctlBefore);
        $delta  = $fitness - $before;
        $counts = abs($delta) >= self::TREND_MIN_POINTS && abs($delta) >= self::TREND_MIN_SHARE * $before;
        $trend  = ! $counts ? 'flat' : ($delta > 0 ? 'up' : 'down');

        $state = match (true) {
            $form < -30 => 'exhausted',
            $form < -10 => 'loaded',
            $form <= 5  => 'balanced',
            $form <= 25 => 'fresh',
            default     => 'rested',
        };

        return [
            'fitness'        => $fitness,
            'fatigue'        => $fatigue,
            'form'           => $form,
            'fitness_before' => $before,
            'trend'          => $trend,
            'state'          => $state,
            'word'           => self::STATE_WORDS[$state][0],
            'form_word'      => self::STATE_WORDS[$state][1],
            'tone'           => self::STATE_WORDS[$state][2],
            'sentence'       => self::SENTENCES[$state][$trend],
        ];
    }

    /** Zustand → Wort oben rechts, Wort unter der Form-Zahl, Farbe. */
    private const STATE_WORDS = [
        'exhausted' => ['Sehr müde',        'sehr müde',    'red'],
        'loaded'    => ['Im Training',      'im Training',  'orange'],
        'balanced'  => ['Im Gleichgewicht', 'ausgeglichen', 'green'],
        'fresh'     => ['Erholt',           'erholt',       'blue'],
        'rested'    => ['Sehr ausgeruht',   'ausgeruht',    'gray'],
    ];

    /** Zustand × Verlauf der Fitness → der Satz der Karte. */
    private const SENTENCES = [
        'exhausted' => [
            'up'   => 'Sehr müde: du hast in den letzten Tagen deutlich mehr trainiert als gewohnt.',
            'flat' => 'Sehr müde: du hast in den letzten Tagen deutlich mehr trainiert als gewohnt.',
            'down' => 'Sehr müde: du hast in den letzten Tagen deutlich mehr trainiert als gewohnt.',
        ],
        'loaded' => [
            'up'   => 'Du steckst mitten im Training, und deine Fitness ist in vier Wochen gestiegen.',
            'flat' => 'Du steckst mitten im Training, deine Fitness hält sich.',
            'down' => 'Müde von den letzten Tagen. Deine Fitness liegt noch unter der von vor vier Wochen.',
        ],
        'balanced' => [
            'up'   => 'Im Gleichgewicht, und deine Fitness ist in vier Wochen gestiegen.',
            'flat' => 'Im Gleichgewicht, deine Fitness hält sich.',
            'down' => 'Im Gleichgewicht, aber deine Fitness ist in vier Wochen gesunken.',
        ],
        'fresh' => [
            'up'   => 'Erholt, und deine Fitness ist in vier Wochen gestiegen.',
            'flat' => 'Erholt, deine Fitness hält sich.',
            'down' => 'Erholt, aber deine Fitness ist in vier Wochen gesunken.',
        ],
        'rested' => [
            'up'   => 'Sehr ausgeruht, und deine Fitness ist in vier Wochen gestiegen.',
            'flat' => 'Sehr ausgeruht, deine Fitness hält sich.',
            'down' => 'Sehr ausgeruht. Du hast zuletzt wenig trainiert, deine Fitness sinkt.',
        ],
    ];

    /**
     * Die Einheiten eines Tages mit Ende und TSS — für die Readiness über
     * den Tag (seit 26.11.2026): eine Einheit zieht den Wert ab ihrem Ende
     * herunter, nicht ab Mitternacht.
     *
     * @return list<array{end: \Carbon\CarbonImmutable, tss: float}>
     */
    public function sessionsOn(int $userId, \Carbon\CarbonInterface $day, bool $withoutStrava = false): array
    {
        $profile          = RunnerProfile::where('user_id', $userId)->first();
        $thresholdPaceSec = $profile?->threshold_speed ? $profile->threshold_speed * 60 : null;
        $thresholdHr      = $profile?->threshold_heart_rate;

        return $this->activities($userId, Carbon::parse($day)->startOfDay(), $withoutStrava)
            ->where('start_date', '<', Carbon::parse($day)->startOfDay()->addDay())
            ->get(['id', 'type', 'start_date', 'moving_time', 'elapsed_time', 'average_speed', 'distance', 'average_heartrate'])
            ->reject(fn (Activity $a) => $a->isEveryday())
            ->map(fn (Activity $a) => [
                'end' => \Carbon\CarbonImmutable::parse($a->start_date)->addSeconds((int) ($a->elapsed_time ?: $a->moving_time)),
                'tss' => $this->activityTSS($a, $thresholdPaceSec, $thresholdHr),
            ])
            ->filter(fn ($s) => $s['tss'] > 0)
            ->values()
            ->all();
    }

    // ── Private helpers ───────────────────────────────────────────────────────

    /**
     * Die Aktivitäten, aus denen die Belastung gerechnet wird. Die Aufrufer
     * nehmen danach den Alltag heraus ({@see Activity::isEveryday()}: Gehen,
     * kurze Wanderungen, kurze Wege mit dem Rad) — seit 05.12.2026 (Jan).
     * Vorher zählte jeder Spaziergang mit: bei Jan kamen 17 % der Belastung
     * aus sechs Wochen vom Gehen, und die „Fitness“ sank langsamer, als das
     * Training es hergab. Die Regel ist dieselbe wie in der Aktivitätenliste.
     */
    private function activities(int $userId, Carbon $from, bool $withoutStrava): \Illuminate\Database\Eloquent\Builder
    {
        return Activity::where('user_id', $userId)
            ->where('start_date', '>=', $from)
            // Eine Zeile, die nur Strava kennt, bleibt draußen; hat eine Uhr
            // dieselbe Einheit angehängt, zählt sie.
            ->when($withoutStrava, fn ($q) => $q->where(function ($q) {
                foreach (Activity::ID_COLUMNS as $source => $column) {
                    if ($source !== Activity::SOURCE_STRAVA) {
                        $q->orWhereNotNull($column);
                    }
                }
            }))
            ->orderBy('start_date');
    }


    /**
     * Belastung einer Aktivität in TSS.
     *
     * Die Pace-Rechnung gilt AUSSCHLIESSLICH fürs Laufen. Vorher lief jede
     * Aktivität durch dieselbe Formel, und weil ein Rad schneller fährt als
     * ein Mensch läuft, schlug der Intensitätsfaktor am oberen Anschlag an:
     * eine Radfahrt von 25 Minuten kam auf 94 TSS, ein Zehn-Kilometer-Lauf
     * auf 64. Eine Stunde auf dem Rad zählte dreimal so viel wie derselbe
     * Lauf. In der Gegenrichtung dasselbe Bild — 40 Minuten Schwimmen
     * ergaben 6 TSS, praktisch nichts.
     *
     * Damit war CTL/ATL/TSB für jeden verfälscht, der auch etwas anderes
     * macht als laufen. Diese Werte stehen als "Form" im Plan-Prompt.
     *
     * Für Fremdsportarten trägt die Herzfrequenz: sie ist über Sportarten
     * hinweg vergleichbar, die Geschwindigkeit ist es nicht.
     */
    private function activityTSS(Activity $activity, ?float $thresholdPaceSec, ?int $thresholdHr): float
    {
        $durationHours = $activity->moving_time / 3600;
        if ($durationHours <= 0) return 0.0;

        $isRun = in_array($activity->type, \App\Models\TrainingSession::RUN_SPORTS, true);

        // 1. Pace-based rTSS — nur beim Laufen aussagekräftig
        if ($isRun && $thresholdPaceSec && $activity->average_speed > 0 && $activity->distance > 100) {
            $avgPaceSec = 1000 / $activity->average_speed; // sec per km
            // IF > 1 means faster than threshold (more stress)
            $if = $thresholdPaceSec / $avgPaceSec;
            $if = min(max($if, 0.3), 1.5); // clamp to sane range
            return round($durationHours * $if * $if * 100, 1);
        }

        // 2. HR-based hrTSS
        if ($thresholdHr && $activity->average_heartrate > 0) {
            $if = $activity->average_heartrate / $thresholdHr;
            $if = min(max($if, 0.3), 1.3);
            return round($durationHours * $if * $if * 100, 1);
        }

        // 3. Duration-based fallback (moderate effort assumed).
        //    Ohne Pulsdaten laesst sich die Intensitaet einer Fremdsportart
        //    nicht bestimmen — eine mittlere Belastung anzunehmen ist die
        //    ehrlichste Schaetzung.
        return round($durationHours * 60, 1);
    }

    private function formLabel(float $tsb): string
    {
        if ($tsb < -30) return 'Übermüdet';
        if ($tsb < -10) return 'Belastet';
        if ($tsb <=  5) return 'Optimal';
        if ($tsb <= 25) return 'Frisch';
        return 'Ausgeruht';
    }

    private function formColor(float $tsb): string
    {
        if ($tsb < -30) return 'red';
        if ($tsb < -10) return 'orange';
        if ($tsb <=  5) return 'green';
        if ($tsb <= 25) return 'blue';
        return 'gray';
    }
}
