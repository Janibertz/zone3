<?php

namespace App\Services;

use App\Models\Event;
use App\Models\TrainingSession;
use Carbon\CarbonImmutable;

/**
 * Wo im Trainingsjahr eine Woche liegt — rückwärts vom Renntag gerechnet.
 *
 * Bis hierhin wusste der Plan nur, in welcher Phase der Athlet *heute*
 * steht (`Event::training_phase`), und der Prompt bat darum, „jede dritte
 * bis vierte Woche" zu entlasten. Durchgesetzt hat das niemand. Die Leiter
 * der langen Läufe hatte zwar eine Entlastung, zählte sie aber ab heute:
 * jede dritte Woche ab dem Planungstag. Bei einem rollierenden 14-Tage-Plan,
 * der jeden Sonntag neu ansetzt, kam diese dritte Woche nie an — die
 * Entlastung lag immer knapp hinter dem Fenster.
 *
 * Hier hängt jede Woche fest am Renntag:
 *
 *   Base → Build → Peak → Taper → Race Week
 *
 * Die Entlastung folgt einem 3:1-Rhythmus, vom längsten Lauf aus rückwärts
 * gezählt. Die Woche des längsten Laufs ist immer eine Belastungswoche,
 * drei Wochen davor liegt die nächste Entlastung. Damit steht die
 * Entlastungswoche fest, egal an welchem Sonntag neu geplant wird.
 *
 * Pro Woche beantwortet die Klasse drei Fragen, und alle anderen lesen hier:
 *   · Umfangsfaktor   → {@see WeeklyPatternService::applyVolumeBudget()}
 *   · Entlastung      → {@see LongRunPlanService} (der lange Lauf wird kürzer)
 *   · harte Einheiten → welche Typen und wie viele ({@see WeeklyPatternService::planWeek()})
 */
class PeriodizationService
{
    /** Die letzte Woche vor dem Rennen (Anzeige nach Tagen). */
    public const RACE_WEEK_DAYS = 7;

    /** Spezifische Phase vor dem Taper: sechs Wochen Renntempo-Arbeit. */
    public const PEAK_PHASE_DAYS = 42;

    /** Aufbau davor: sechs Wochen. */
    public const BUILD_PHASE_DAYS = 42;

    /** 3:1 — drei Wochen Belastung, eine Woche Entlastung. */
    public const RECOVERY_EVERY = 4;

    /**
     * Vor der ersten Entlastung stehen mindestens drei Belastungswochen ab
     * Planstart (Entscheidung von Jan, 30.10.2026). Der 3:1-Rhythmus hängt am
     * Renntag und weiß nichts vom Planstart — bei Jans Plan (Start 30.11.)
     * fiel die erste Entlastung zufällig in Woche 2. Eine solche Woche fällt
     * aus; der Rhythmus danach bleibt, wie er ist.
     */
    public const LOAD_WEEKS_BEFORE_FIRST_RECOVERY = 3;

    /**
     * In einer Entlastungswoche wird das Laufen etwa halbiert (vorher ein
     * Viertel weniger). So stand es in Jans Coach-Plan bei Mats, Woche 4, 8,
     * 12, 16 und 20: rund 3:50 h statt 7:30 h — Rad und Kraft bleiben.
     */
    public const RECOVERY_FACTOR = 0.5;

    /**
     * Umfang im Taper, nach Wochen bis zur Rennwoche: in der Rennwoche die
     * Hälfte, eine Woche davor 70 %, zwei davor 85 %. Mujika: 40–60 %
     * weniger über zwei Wochen, Intensität bleibt.
     */
    private const TAPER_FACTORS = [0 => 0.5, 1 => 0.7, 2 => 0.85, 3 => 0.9];

    /**
     * Was jede Phase an harten Einheiten zulässt.
     *
     * In der Grundlage keine Intervalle: dort entsteht die aerobe Basis,
     * Schwelle und Steigerungsläufe reichen als Reiz. Im Taper bleibt die
     * Intensität (Taper heißt Umfang runter, nicht Tempo runter), in der
     * Rennwoche genau ein kurzer Renntempo-Reiz.
     */
    private const PHASES = [
        'base'      => ['label' => 'Grundlage', 'color' => 'green',  'quality' => ['tempo_run', 'progressive_run'],             'max_hard' => 1],
        'build'     => ['label' => 'Aufbau',    'color' => 'blue',   'quality' => ['tempo_run', 'interval', 'progressive_run'], 'max_hard' => 2],
        'peak'      => ['label' => 'Spitze',    'color' => 'orange', 'quality' => ['tempo_run', 'interval', 'progressive_run'], 'max_hard' => 2],
        'taper'     => ['label' => 'Taper',     'color' => 'yellow', 'quality' => ['tempo_run', 'interval', 'progressive_run'], 'max_hard' => 2],
        'race_week' => ['label' => 'Rennwoche', 'color' => 'red',    'quality' => ['tempo_run', 'interval', 'progressive_run'], 'max_hard' => 1],
        'past'      => ['label' => 'Vergangenheit', 'color' => 'gray', 'quality' => ['tempo_run', 'interval', 'progressive_run'], 'max_hard' => 2],
    ];

    /** Der Name einer Phase, wie ihn der Athlet liest („Grundlage“). */
    public static function label(string $key): string
    {
        return self::PHASES[$key]['label'] ?? $key;
    }

    /**
     * Die Phase an einem Tag — für die Anzeige auf Dashboard und Kalender.
     *
     * Nach Tagen, nicht nach Wochen: „Race Week" heißt für den Athleten die
     * letzten sieben Tage, egal auf welchen Wochentag das Rennen fällt. Der
     * Plan rechnet mit {@see forWeek()}; beide benutzen dieselben Grenzen.
     *
     * @return array{key: string, label: string, color: string}
     */
    public function phaseOn(Event $event, ?CarbonImmutable $day = null): array
    {
        $day   = ($day ?? CarbonImmutable::today())->startOfDay();
        if ($event->isOpen()) {
            $key = $this->openWeek($event, $day)['phase'];

            return ['key' => $key, 'label' => self::PHASES[$key]['label'], 'color' => self::PHASES[$key]['color']];
        }
        $race  = CarbonImmutable::parse($event->event_date)->startOfDay();
        $days  = (int) round($day->diffInDays($race, false));
        $taper = LongRunPlanService::taperDays($event->race_distance);

        $key = match (true) {
            $days < 0                                                   => 'past',
            $days <= self::RACE_WEEK_DAYS                               => 'race_week',
            $days <= $taper                                             => 'taper',
            $days <= $taper + self::PEAK_PHASE_DAYS                     => 'peak',
            $days <= $taper + self::PEAK_PHASE_DAYS + self::BUILD_PHASE_DAYS => 'build',
            default                                                     => 'base',
        };

        return ['key' => $key, 'label' => self::PHASES[$key]['label'], 'color' => self::PHASES[$key]['color']];
    }

    /**
     * Die Phasen von heute bis zum Rennen als Abschnitte in Tagen — für den
     * Phasenbalken oben auf der Planseite. Vergangene Phasen fallen weg, die
     * laufende ist auf den Rest gekürzt. Dieselben Grenzen wie {@see phaseOn()}.
     *
     * @return list<array{key: string, days: int}>
     */
    public function segments(Event $event, ?CarbonImmutable $day = null): array
    {
        $day   = ($day ?? CarbonImmutable::today())->startOfDay();
        $left  = (int) round($day->diffInDays(CarbonImmutable::parse($event->event_date)->startOfDay(), false));
        if ($left < 0) {
            return [];
        }

        if ($event->isOpen()) {
            return $this->openSegments($event, $day, $left);
        }

        $taper = LongRunPlanService::taperDays($event->race_distance);
        // Obergrenze je Phase in Tagen vor dem Rennen, vom Rennen aus gezählt.
        $bounds = [
            'race_week' => self::RACE_WEEK_DAYS,
            'taper'     => $taper,
            'peak'      => $taper + self::PEAK_PHASE_DAYS,
            'build'     => $taper + self::PEAK_PHASE_DAYS + self::BUILD_PHASE_DAYS,
            'base'      => PHP_INT_MAX,
        ];

        $out   = [];
        $start = 0;
        foreach ($bounds as $key => $end) {
            $days = max(0, min($end, $left + 1) - $start);
            if ($days > 0) {
                $out[] = ['key' => $key, 'days' => $days];
            }
            $start = max($start, $end);
        }

        return array_reverse($out);
    }

    /**
     * Die Phasen vom Planstart bis zum Rennen, jede mit ihrem Stand: `done`
     * (vorbei), `current` (läuft, in voller Länge) oder `next`. Für den
     * Phasenstreifen der Ring-Karte im Plan-Tab (mutiges Design), der auch
     * zeigt, was schon geschafft ist. Dieselben Grenzen wie {@see segments()};
     * im Plan ohne Rennen der laufende Block.
     *
     * @return list<array{key: string, days: int, state: string}>
     */
    public function track(Event $event, ?CarbonImmutable $day = null): array
    {
        $day     = ($day ?? CarbonImmutable::today())->startOfDay();
        $began   = $this->trackStart($event, $day);
        $elapsed = (int) round($began->diffInDays($day, false));

        $out  = [];
        $from = 0;
        foreach ($this->segments($event, $began) as $segment) {
            $to    = $from + $segment['days'];
            $out[] = $segment + ['state' => $to <= $elapsed ? 'done' : ($from <= $elapsed ? 'current' : 'next')];
            $from  = $to;
        }

        return $out;
    }

    /**
     * Der erste Tag von {@see track()}: der Planstart, im Plan ohne Rennen der
     * Beginn des laufenden Blocks. Der Monat im Plan-Tab legt die Phasen damit
     * auf Kalendertage.
     */
    public function trackStart(Event $event, ?CarbonImmutable $day = null): CarbonImmutable
    {
        $day   = ($day ?? CarbonImmutable::today())->startOfDay();
        $began = $this->planBegan($event);
        if ($event->isOpen()) {
            $block = $event->openBlockStart();
            $began = (int) $event->block_number <= 1 ? $block->max($began) : $block;
        }

        // Vor einem späteren Planstart ist noch nichts geschafft.
        return $began->startOfDay()->min($day);
    }

    /**
     * Alle Wochen eines Planungsfensters, nach ISO-Woche (`2026-W44`).
     *
     * @return array<string, array>
     */
    public function forWindow(Event $event, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $weeks = [];
        for ($week = $from->startOfWeek(); $week->lte($to); $week = $week->addWeek()) {
            $weeks[$week->format('o-\WW')] = $this->forWeek($event, $week);
        }

        return $weeks;
    }

    /**
     * Eine Woche, gegeben durch einen beliebigen Tag darin.
     *
     * Die Taper-Grenze ist dieselbe wie in der Leiter der langen Läufe: die
     * Woche, in der der Tag `Renntag − Taperlänge` liegt, trägt den längsten
     * Lauf, alles danach ist Taper. Lägen beide Grenzen auch nur einen Tag
     * auseinander, stünde der längste Lauf in einer Taperwoche.
     *
     * @return array{
     *     phase: string, label: string, recovery: bool, volume_factor: float,
     *     quality: list<string>, max_hard: int, weeks_to_race: int
     * }
     */
    public function forWeek(Event $event, CarbonImmutable $day): array
    {
        $period = $this->baseWeek($event, $day);

        // Die Antwort auf „Wie war deine Woche?“ wirkt auf die Woche danach
        // (WeekFeeling, nur mit Vorschau), wie eine vorgezogene Entlastung.
        $effect = \App\Models\WeekFeeling::effectFor($event, $day, $period);
        if ($effect['kind'] === 'easier') {
            $period['volume_factor'] = min((float) $period['volume_factor'], (float) $effect['factor']);
            $period['max_hard']      = max(0, (int) $period['max_hard'] + (int) $effect['max_hard_delta']);
        } elseif ($effect['kind'] === 'harder') {
            $period['volume_factor'] = (float) $period['volume_factor'] * (float) $effect['factor'];
        }
        $period['feel'] = $effect['kind'];

        return $period;
    }

    /** Die Woche ohne die Wochenantwort ({@see forWeek()}). */
    public function baseWeek(Event $event, CarbonImmutable $day): array
    {
        if ($event->isOpen()) {
            return $this->openWeek($event, $day);
        }

        $week     = $day->startOfWeek();
        $race     = CarbonImmutable::parse($event->event_date)->startOfDay();
        $raceWeek = $race->startOfWeek();
        $taper    = LongRunPlanService::taperDays($event->race_distance);
        $peakWeek = self::peakWeek($race, $taper);

        $weeksToRace = (int) round($week->diffInDays($raceWeek, false) / 7);
        $recovery    = false;
        $factor      = 1.0;

        if ($week->gt($raceWeek)) {
            $phase = 'past';
        } elseif ($week->eq($raceWeek)) {
            $phase  = 'race_week';
            $factor = self::TAPER_FACTORS[0];
        } elseif ($week->gt($peakWeek)) {
            $phase  = 'taper';
            $factor = self::TAPER_FACTORS[min($weeksToRace, 3)];
        } else {
            $days  = (int) round($week->diffInDays($race));
            $phase = match (true) {
                $days <= $taper + self::PEAK_PHASE_DAYS                          => 'peak',
                $days <= $taper + self::PEAK_PHASE_DAYS + self::BUILD_PHASE_DAYS => 'build',
                default                                                          => 'base',
            };

            // Vom längsten Lauf aus rückwärts: 0 = Peak-Woche (Belastung),
            // 1 und 2 Belastung, 3 Entlastung, dann wieder von vorn.
            $fromPeak = (int) round($week->diffInDays($peakWeek) / 7);
            //
            // Eine vorgezogene Entlastung (FatigueCheck) gilt in ihrer Woche;
            // die nächste aus dem Rhythmus fällt aus, wenn sie weniger als
            // drei Belastungswochen danach käme.
            $early    = $event->early_recovery_week
                ? CarbonImmutable::parse($event->early_recovery_week->toDateString())->startOfWeek()
                : null;
            $recovery = $fromPeak % self::RECOVERY_EVERY === self::RECOVERY_EVERY - 1
                && $week->gte($this->planBegan($event)->startOfWeek()->addWeeks(self::LOAD_WEEKS_BEFORE_FIRST_RECOVERY))
                && ! ($early && $week->gt($early) && $week->lte($early->addWeeks(self::LOAD_WEEKS_BEFORE_FIRST_RECOVERY)));
            $recovery = $recovery || ($early && $week->eq($early));
            $factor   = $recovery ? self::RECOVERY_FACTOR : 1.0;
        }

        $spec = self::PHASES[$phase];

        return [
            'phase'         => $phase,
            'label'         => $spec['label'],
            'recovery'      => $recovery,
            'volume_factor' => $factor,
            'quality'       => $spec['quality'],
            // Eine Entlastungswoche verträgt eine harte Einheit, nicht zwei.
            'max_hard'      => $recovery ? 1 : $spec['max_hard'],
            'weeks_to_race' => max(0, $weeksToRace),
        ];
    }

    /**
     * Wie weit der Weg zum Rennen ist: Woche X von Y und die Phase. Für die
     * Fortschrittsleiste auf den Fotokarten der Rennen- und der Planseite. Der Planstart
     * kommt aus {@see planBegan()} — dieselbe Stelle, an der auch der
     * Entlastungsrhythmus beginnt.
     *
     * @return array{week: int, weeks: int, percent: int, phase: string, starts_in: int}|null
     */
    public function progress(Event $e): ?array
    {
        return $this->progressOn($e, CarbonImmutable::today());
    }

    /**
     * {@see progress()} an einem beliebigen Tag — dieselbe Formel, damit
     * „Woche X von Y“ nur hier steht (auch „Warum heute?“ an einem späteren
     * Tag liest sie so).
     */
    public function progressOn(Event $e, CarbonImmutable $today): ?array
    {
        $today = $today->startOfDay();
        if ($e->isOpen()) {
            return $this->openProgress($e, $today);
        }

        $began   = $this->planBegan($e);
        $race    = CarbonImmutable::parse($e->event_date->toDateString());
        $total   = (int) $began->diffInDays($race, false);
        if ($total <= 0) {
            return null;
        }

        $done  = max(0, min($total, (int) $began->diffInDays($today, false)));
        $weeks = max(1, (int) ceil($total / 7));

        return [
            'week'    => min($weeks, intdiv($done, 7) + 1),
            'weeks'   => $weeks,
            'percent' => (int) round($done / $total * 100),
            'phase'   => $this->phaseOn($e, $today)['label'],
            // Ein Plan, der erst später beginnt, ist noch in keiner Woche.
            'starts_in' => max(0, (int) $today->diffInDays($began, false)),
        ];
    }

    /** Die Woche mit dem längsten Lauf — die einzige Definition dafür. */
    /**
     * Der erste Tag des Plans: das Startdatum aus dem Interview, sonst die
     * früheste Einheit des Rennens, sonst heute. Nicht
     * {@see Event::planStartsOn()} — das rückt bei einem laufenden Plan jeden
     * Tag auf heute vor, und die erste Entlastung käme nie.
     */
    public function planBegan(Event $event): CarbonImmutable
    {
        if (! $event->exists) {
            return CarbonImmutable::today();
        }

        if ($event->plan_start_date) {
            return CarbonImmutable::parse($event->plan_start_date->toDateString());
        }

        $first = TrainingSession::where('event_id', $event->id)->min('planned_date');

        return $first ? CarbonImmutable::parse($first)->startOfDay() : CarbonImmutable::today();
    }

    /**
     * Phasen eines Blocks ohne Rennen, je Woche des Blocks (0 bis 11).
     *
     * Grundlage aufbauen: zwölf Wochen Grundlage. Schneller werden: vier
     * Wochen Grundlage, vier Aufbau, drei Spitze, dann die Testwoche. Form
     * halten: Aufbau ohne Steigerung (siehe {@see progressionPct()}).
     * Entlastet wird 3:1 ab Blockbeginn (Woche 4 und 8); die zwölfte Woche
     * ist mit Testlauf eine leichte Testwoche, ohne Testlauf Entlastung.
     */
    private function openPhaseAt(string $focus, int $idx): string
    {
        return match ($focus) {
            'speed'    => match (true) {
                $idx < 4  => 'base',
                $idx < 8  => 'build',
                default   => 'peak',
            },
            'maintain' => 'build',
            default    => 'base',
        };
    }

    /** Umfang der Testwoche: leichter, damit der Test etwas über die Form sagt. */
    private const OPEN_TEST_WEEK_FACTOR = 0.7;

    private function openWeek(Event $event, CarbonImmutable $day): array
    {
        $week  = $day->startOfWeek();
        $last  = Event::BLOCK_WEEKS - 1;
        $idx   = (int) round($event->openBlockStart()->diffInDays($week, false) / 7);
        // Vor dem Block (nur theoretisch) und nach ihm (der nächste Block,
        // bevor die Nacht ihn umgestellt hat) zählt im Zwölferrhythmus weiter.
        $idx   = (($idx % Event::BLOCK_WEEKS) + Event::BLOCK_WEEKS) % Event::BLOCK_WEEKS;
        $phase = $this->openPhaseAt((string) $event->open_focus, $idx);

        $testWeek = $idx === $last && $event->hasOpenTest();
        $recovery = ! $testWeek && $idx % self::RECOVERY_EVERY === self::RECOVERY_EVERY - 1;
        $factor   = $testWeek ? self::OPEN_TEST_WEEK_FACTOR : ($recovery ? self::RECOVERY_FACTOR : 1.0);
        $spec     = self::PHASES[$testWeek ? 'race_week' : $phase];

        return [
            'phase'         => $testWeek ? 'race_week' : $phase,
            'label'         => $testWeek ? 'Testwoche' : $spec['label'],
            'recovery'      => $recovery,
            'volume_factor' => $factor,
            'quality'       => $spec['quality'],
            'max_hard'      => $recovery ? 1 : $spec['max_hard'],
            'weeks_to_race' => $last - $idx,
        ];
    }

    /** Phasenbalken für einen Block ohne Rennen, Woche für Woche. */
    private function openSegments(Event $event, CarbonImmutable $day, int $left): array
    {
        $out = [];
        for ($d = $day; $d->lte($day->addDays($left)); $d = $d->addDay()) {
            $key = $this->openWeek($event, $d)['phase'];
            if ($out && $out[array_key_last($out)]['key'] === $key) {
                $out[array_key_last($out)]['days']++;
            } else {
                $out[] = ['key' => $key, 'days' => 1];
            }
        }

        return $out;
    }

    /**
     * Woche X von 12 im laufenden Block. Der erste Block beginnt beim
     * Planstart, alle weiteren am Montag nach dem vorigen Blockende.
     */
    private function openProgress(Event $e, CarbonImmutable $today): ?array
    {
        $end   = CarbonImmutable::parse($e->event_date->toDateString());
        $began = $e->openBlockStart();
        if ((int) $e->block_number <= 1) {
            $began = $began->max($this->planBegan($e));
        }
        $total = (int) $began->diffInDays($end, false) + 1;
        if ($total <= 0) {
            return null;
        }

        $done  = max(0, min($total, (int) $began->diffInDays($today, false)));
        $weeks = max(1, (int) ceil($total / 7));

        return [
            'week'      => min($weeks, intdiv($done, 7) + 1),
            'weeks'     => $weeks,
            'percent'   => (int) round($done / $total * 100),
            'phase'     => $this->openWeek($e, $today->max($began))['label'],
            'starts_in' => max(0, (int) $today->diffInDays($began, false)),
            'block'     => (int) $e->block_number,
        ];
    }

    /**
     * Wie stark der Umfang je Belastungswoche wachsen darf. „Form halten"
     * steigert nicht — sonst wäre es nur ein langsamerer Aufbau.
     *
     * Die Stufe am Rennen (`events.volume_step`, Jan 02.01.2027: Vorsichtig
     * 5 %, Normal 8 %, Mutig 10 %) gilt nur für ein Laufrennen und nur, wenn
     * das Konto die Vorschau hat. Ziele ohne Rennen und Triathlon bleiben,
     * wie sie sind. `$step` rechnet eine andere Stufe durch, ohne sie zu
     * speichern ({@see \App\Services\Plan\VolumeCurve}). Gerüst, Leiter und
     * Umfangsblock des Prompts lesen alle hier.
     */
    public static function progressionPct(Event $event, ?string $step = null): float
    {
        if ($event->isOpen()) {
            return $event->open_focus === 'maintain'
                ? 0.0
                : (float) WeeklyVolumeService::MAX_PROGRESSION_PCT;
        }

        $step ??= $event->volume_step;
        if (! isset(Event::VOLUME_STEPS[$step]) || ! self::stepApplies($event)) {
            return (float) WeeklyVolumeService::MAX_PROGRESSION_PCT;
        }

        return (float) Event::VOLUME_STEPS[$step];
    }

    /**
     * Die Steigerung der Stufe, wenn eine Stufe für das Ziel gilt, sonst
     * null (dann bleibt alles wie vor der Stufe, auch „Fit bleiben“ im
     * Wochendeckel von {@see WeeklyVolumeService::forUser()}).
     */
    public static function stepPct(Event $event, ?string $step = null): ?float
    {
        return self::stepApplies($event) ? self::progressionPct($event, $step) : null;
    }

    /**
     * Die Stufe, die eine neu geschriebene Einheit trägt
     * (`training_sessions.volume_step`): null für Normal und überall, wo die
     * Stufe nicht gilt — so tragen alle bisherigen Einheiten schon den
     * richtigen Wert.
     */
    public static function volumeMark(Event $event): ?string
    {
        return self::stepApplies($event) && $event->volumeStep() !== 'normal' ? $event->volumeStep() : null;
    }

    /** @var \WeakMap<Event, bool>|null */
    private static ?\WeakMap $previewOf = null;

    /**
     * Gilt eine Stufe für dieses Ziel? Ein Laufrennen eines Kontos mit
     * Vorschau. Das Konto wird geladen, nicht über `$event->user` — die
     * Relation bliebe sonst am Event hängen und ginge mit ihm ans Frontend.
     */
    public static function stepApplies(Event $event): bool
    {
        if ($event->isOpen() || ($event->sport ?? Event::SPORT_RUN) !== Event::SPORT_RUN) {
            return false;
        }

        return self::previewFor($event);
    }

    /**
     * Sieht das Konto dieses Ziels die Vorschau? Je Rennen-Objekt einmal
     * gefragt (das Gerüst fragt je Woche). Nicht als Relation ans Modell: die
     * ginge mit dem Rennen ans Frontend.
     */
    public static function previewFor(Event $event): bool
    {
        self::$previewOf ??= new \WeakMap();
        if (! isset(self::$previewOf[$event])) {
            $user = $event->relationLoaded('user') ? $event->user : \App\Models\User::find($event->user_id);
            self::$previewOf[$event] = (bool) $user?->seesPreview();
        }

        return self::$previewOf[$event];
    }

    public static function peakWeek(CarbonImmutable $raceDate, int $taperDays): CarbonImmutable
    {
        return $raceDate->startOfDay()->subDays($taperDays)->startOfWeek();
    }

    /** Was jede Phase verlangt — für den Prompt. */
    private const RULES = [
        'base'      => 'Grundlage: lockeres Volumen aufbauen. Die eine harte Einheit wechselt wochenweise zwischen Schwelle und Fahrtspiel oder Bergintervallen — keine Bahnintervalle, kein Renntempo.',
        'build'     => 'Aufbau: Umfang steigt, dazu Schwellen- und Intervallarbeit; der lange Lauf wächst schrittweise und bekommt erste kurze Abschnitte im Renntempo.',
        'peak'      => 'Spezifische Phase: die Schlüsseleinheiten laufen jetzt im Renntempo. Höchster Umfang, längster Lauf, danach beginnt die Reduktion.',
        'taper'     => 'Tapering: Umfang zurück, Intensität und Renntempo aber halten. Weniger, nicht langsamer.',
        'race_week' => 'Rennwoche: Umfang stark zurück, Beine frisch machen. Drei bis vier Tage vor dem Rennen eine kurze Einheit mit wenigen Minuten im Zielrenntempo (z. B. 3×1 km), sonst kurze lockere Läufe mit ein paar Steigerungen. Keine langen oder ermüdenden Einheiten mehr — die Form ist gemacht.',
        'past'      => 'Trainingsblock fortsetzen.',
    ];

    /**
     * Der Abschnitt für den Prompt: jede Woche des Fensters mit Phase und
     * Entlastung, darunter die Regeln der vorkommenden Phasen.
     *
     * @param  array<string, array>  $weeks  Ergebnis von {@see forWindow()}
     */
    public function toPromptSection(array $weeks, int $weeksLeft, bool $open = false): string
    {
        if (! $weeks) {
            return '';
        }

        $lines  = [];
        $phases = [];

        foreach ($weeks as $key => $w) {
            $extra = match (true) {
                $w['recovery']              => ' — ENTLASTUNGSWOCHE: Umfang rund ' . (int) round((1 - $w['volume_factor']) * 100) . ' % niedriger, höchstens eine harte Einheit',
                $w['volume_factor'] < 1.0   => ' — Umfang ' . (int) round($w['volume_factor'] * 100) . ' % einer normalen Woche',
                default                     => '',
            };

            $lines[]              = "- {$key}: {$w['label']}{$extra}";
            $phases[$w['phase']] = true;
        }

        $rules = array_map(fn ($p) => '- ' . ($open && $p === 'race_week'
            ? 'Testwoche: Umfang zurück, zwei, drei Tage vor dem Test nur locker mit ein paar Steigerungen. Der 5-km-Test am Blockende zeigt, wo die Form steht.'
            : self::RULES[$p]), array_keys($phases));

        if ($open) {
            return "\n\n**Periodisierung (Block zu 12 Wochen, BINDEND)** — noch {$weeksLeft} Wochen bis zum Blockende:\n"
                . implode("\n", $lines)
                . "\n\n" . implode("\n", $rules)
                . "\n- Entlastung ist im Wochengerüst bereits eingerechnet: die Zielumfänge dort sind schon reduziert. Reduziere nicht noch einmal und fülle die Woche nicht auf.";
        }

        return "\n\n**Periodisierung (vom Renntag rückwärts gerechnet, BINDEND)** — noch {$weeksLeft} Wochen bis zum Rennen:\n"
            . implode("\n", $lines)
            . "\n\n" . implode("\n", $rules)
            . "\n- Entlastung und Taper sind im Wochengerüst bereits eingerechnet: die Zielumfänge dort sind schon reduziert. Reduziere nicht noch einmal und fülle die Woche nicht auf.";
    }
}
