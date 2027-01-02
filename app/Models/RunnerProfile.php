<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use App\Services\PaceFormat;
use App\Services\Vdot;
use App\Services\VdotService;

class RunnerProfile extends Model
{
    use HasFactory;

    /**
     * Was der Athlet dem Coach erzählt hat, geht nie ans Frontend — auch
     * nicht über `user.runner_profile` auf der Admin-Seite (Stufe 3: Admin
     * und Diagnose sehen nur die Anzahl).
     */
    protected $hidden = ['paces_vdot', 'plan_comeback_key'];

    protected $fillable = [
        'user_id',
        'threshold_heart_rate',
        'max_heart_rate',
        'threshold_speed',
        'heart_rate_zones',
        'pace_zones',
        'has_completed_setup',
        'today_recommendation',
        'recommendation_date',
        'today_cleared_on',
        'plan_comeback_key',
        'recommendation_wellbeing_id',
        'threshold_pace_calculated_at',
        'threshold_entered_on',
        'threshold_pace_history',
        'threshold_pace_calculating',
        'weekly_availability',
        'week_check_week',
        'strength_enabled',
        'strength_days_per_week',
        'strength_equipment',
        'strength_experience',
        'pending_pr_activity_id',
        'pending_pr_message',
        'memory_reviewed_at',
        'return_to_run_dismissed_at',
        'training_paused_from',
        'training_paused_until',
        'training_pause_reason',
        'illness_pause_from',
        'illness_pause_until',
        'ftp',
        'swim_css_sec',
        'training_model',
        'training_model_next',
        'training_model_next_from',
        'running_experience_years',
        'has_lactate_meter',
        'hills_available',
        'bike_enabled',
        'bike_season',
        'bike_purpose',
        'bike_max_per_week',
        'bike_preferred_days',
        'tri_pool_days',
        'tri_bike_outdoor_days',
        'tri_doubles',
        'tri_pool_length',
        'tri_indoor_tool',
        'tri_ftp_reminded_on',
    ];

    /** Polarisiert nach Seiler/Daniels oder norwegisch mit Sub-Schwelle. */
    /**
     * „Wie viel läufst du zurzeit pro Woche?“ im Onboarding: Antwort →
     * Kilometer, mit denen der erste Plan rechnet (`starting_weekly_km`).
     * Die Mitte der Spanne, bei „mehr“ ein vorsichtiger Wert — sobald eigene
     * Läufe da sind, zählen die ({@see \App\Services\WeeklyVolumeService::stated()}).
     */
    public const STARTING_VOLUMES = [
        'none'    => 0,
        'upto10'  => 8,
        '10to25'  => 18,
        '25to40'  => 32,
        'more'    => 45,
    ];

    public const TRAINING_MODELS = ['polarized', 'norwegian'];

    /** Rad nur im Winter (November bis März) oder das ganze Jahr. */
    public const BIKE_SEASONS = ['winter', 'all_year'];

    /** Lockere Läufe ersetzen, eigene Radintervalle, oder beides. */
    public const BIKE_PURPOSES = ['easy', 'intervals', 'both'];

    protected $casts = [
        'heart_rate_zones' => 'array',
        'pace_zones' => 'array',
        'threshold_pace_history' => 'array',
        'has_completed_setup' => 'boolean',
        'threshold_pace_calculated_at' => 'datetime',
        'threshold_entered_on'         => 'date',
        'threshold_pace_calculating' => 'boolean',
        'paces_vdot'                 => 'float',
        'weekly_availability'        => 'array',
        'strength_enabled'           => 'boolean',
        'strength_days_per_week'     => 'integer',
        'strength_equipment'         => 'array',
        'return_to_run_dismissed_at' => 'datetime',
        'training_paused_from'       => 'date',
        'training_paused_until'      => 'date',
        'illness_pause_from'         => 'date',
        'illness_pause_until'        => 'date',
        'memory_reviewed_at'         => 'datetime',
        'today_cleared_on'           => 'date',
        'training_model_next_from'   => 'date',
        'has_lactate_meter'          => 'boolean',
        'hills_available'            => 'boolean',
        'bike_enabled'               => 'boolean',
        'bike_max_per_week'          => 'integer',
        'bike_preferred_days'        => 'array',
        'running_experience_years'   => 'integer',
        'starting_weekly_km'         => 'integer',
        'starting_weekly_km_on'      => 'date',
        'ftp'                        => 'integer',
        'swim_css_sec'               => 'integer',
        'tri_pool_days'              => 'array',
        'tri_bike_outdoor_days'      => 'array',
        'tri_doubles'                => 'boolean',
        'tri_pool_length'            => 'integer',
        'tri_ftp_reminded_on'        => 'date',
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Calculate heart rate zones based on threshold HR
     */
    public function calculateHeartRateZones(): array
    {
        if (!$this->threshold_heart_rate || !$this->max_heart_rate) {
            return [];
        }

        $lthr = $this->threshold_heart_rate;
        $maxhr = $this->max_heart_rate;
        $hrr = $maxhr - 60; // Heart Rate Reserve

        return [
            'z1' => ['name' => 'Zone 1 (Recovery)', 'min' => 60, 'max' => (int)($lthr * 0.81)],
            'z2' => ['name' => 'Zone 2 (Aerobic)', 'min' => (int)($lthr * 0.81), 'max' => $lthr],
            'z3' => ['name' => 'Zone 3 (Tempo)', 'min' => $lthr, 'max' => (int)($lthr * 1.06)],
            'z4' => ['name' => 'Zone 4 (Threshold)', 'min' => (int)($lthr * 1.06), 'max' => (int)($lthr * 1.15)],
            'z5' => ['name' => 'Zone 5 (VO2 Max)', 'min' => (int)($lthr * 1.15), 'max' => $maxhr],
        ];
    }

    /** @var array{key: string, value: array|null}|null */
    private ?array $vdotMemo = null;

    /**
     * Der VDOT mit seiner Herkunft — siehe {@see VdotService}.
     *
     * Pro Instanz gemerkt, solange sich die Schwellenpace nicht ändert:
     * Zonen, Prognose und Plan fragen ihn innerhalb eines Requests mehrfach.
     *
     * @return array{value: float, source: string, label: string, from_threshold: float|null, from_effort: float|null, from_garmin: float|null, from_runs: float|null}|null
     */
    public function vdotInfo(): ?array
    {
        $key = (string) $this->threshold_speed;

        if ($this->vdotMemo === null || $this->vdotMemo['key'] !== $key) {
            $this->vdotMemo = ['key' => $key, 'value' => app(VdotService::class)->forProfile($this)];
        }

        return $this->vdotMemo['value'];
    }

    public function vdot(): ?float
    {
        return $this->vdotInfo()['value'] ?? null;
    }

    private const VDOT_SOURCE_NAMES = [
        'threshold'   => 'Deine Läufe',
        'best_effort' => 'Bestzeit',
        'runs'        => 'Deine Läufe',
        'garmin'      => 'VO2max der Uhr',
    ];

    /**
     * Schreibt eine Schwelle aus einem Formular, das nicht „selbst
     * eingetragen“ meint (Ich → Laufen, Onboarding). Diese Wege nannten
     * ihre Schwelle vor Schritt 6 „aus deinen Läufen“; ändert sich die
     * Zahl, gilt das wieder, sonst bliebe „selbst eingetragen am <altes
     * Datum>“ an einer Zahl stehen, die dort nie eingetragen wurde.
     */
    public function setThresholdFromForm(float $minutes): void
    {
        $before = $this->threshold_speed > 0 ? PaceFormat::fromMinutes((float) $this->threshold_speed) : null;

        if ($before !== PaceFormat::fromMinutes($minutes)) {
            $this->threshold_entered_on = null;
        }

        $this->threshold_speed = $minutes;
    }

    /**
     * Die Schwellenpace, die der Athlet sieht — aus dem VDOT, mit Herkunft.
     *
     * Vorher zeigten Mehr, Heute und Profil die gemessene Schwelle (4:35),
     * während Zonen und Tempoläufe aus dem VDOT rechneten (4:11), sobald
     * Garmins VO2max oder eine Bestzeit ihn anhob — drei Schwellen auf
     * einmal (Usability-Befund N10). Jan, 03.11.2026: überall die aus dem
     * VDOT, mit der Quelle.
     *
     * @return array{pace: string, source: string, label: string, measured: string|null, sources: list<array{key: string, name: string, pace: string, label: string, used: bool, note: string|null}>}|null
     */
    public function thresholdDisplay(): ?array
    {
        $info = $this->vdotInfo();

        if (! $info) {
            return null;
        }

        $measured = $this->threshold_speed > 0 ? PaceFormat::fromMinutes((float) $this->threshold_speed) : null;
        $seconds  = (int) round(Vdot::paceAt($info['value'], Vdot::THRESHOLD));
        $pace     = PaceFormat::fromSeconds($seconds);
        // Selbst eingetragen (Schritt 6, „Dein Plan steht“): oben und in der
        // Liste der Quellen dieselbe Herkunft.
        $entered  = $this->threshold_entered_on
            ? 'selbst eingetragen am '.$this->threshold_entered_on->format('d.m.')
            : null;

        return [
            'pace'     => $pace,
            'pace_sec' => $seconds,
            'source'   => $info['source'],
            'label'    => $info['source'] !== 'threshold' ? $info['label']
                : ($entered ?? 'aus deinen Läufen'),
            // Die gemessene nur nennen, wenn sie abweicht — sonst doppelt.
            'measured' => $measured !== $pace ? $measured : null,
            // Jede Quelle mit der Schwelle, die aus ihr folgen würde; die
            // schnellste zählende gilt (siehe VdotService).
            'sources'  => array_values(array_map(fn (string $key, array $c) => [
                'key'   => $key,
                'name'  => $key === 'threshold' && $entered ? 'Deine Schwelle' : (self::VDOT_SOURCE_NAMES[$key] ?? $key),
                'pace'  => PaceFormat::fromSeconds(Vdot::paceAt($c['vdot'], Vdot::THRESHOLD)),
                'label' => $key === 'threshold' ? ($entered ?? 'aus deinen letzten Läufen berechnet') : $c['label'],
                'used'  => $key === $info['source'],
                'note'  => ! in_array($key, $info['ignored'] ?? [], true) ? null : (isset($info['candidates']['runs'])
                    // Jan, 04.12.2026: eigene Läufe schlagen die Uhr.
                    ? 'zählt nicht, deine Läufe zeigen deutlich weniger'
                    : 'zählt nur ohne Messung aus deinen Läufen'),
            ], array_keys($info['candidates'] ?? []), $info['candidates'] ?? [])),
        ];
    }

    /**
     * Die Pace-Zonen kommen aus dem VDOT und werden nicht mehr gespeichert.
     *
     * Die Spalte `pace_zones` wurde an drei Stellen geschrieben (Schwellen-
     * Job, Onboarding, Profil) und an fünf gelesen. Mit den Bestzeiten als
     * zweiter VDOT-Quelle wäre sie nach jedem schnellen Lauf veraltet. Der
     * gespeicherte Wert zählt nur noch, solange es keinen VDOT gibt.
     */
    public function getPaceZonesAttribute($value): ?array
    {
        $zones = $this->calculatePaceZones();

        return $zones ?: ($value ? json_decode($value, true) : null);
    }

    /**
     * Die fünf Pace-Zonen, Grenzen als Anteil am VO2max aus {@see Vdot::ZONES}.
     *
     * Vorher feste Abstände zur Schwellenpace (Z2 = T + 0:46 bis + 1:21),
     * die für einen 3:30-Läufer etwas anderes bedeuteten als für einen
     * 6:00-Läufer.
     */
    public function calculatePaceZones(): array
    {
        $vdot = $this->vdot();

        if (! $vdot) {
            return [];
        }

        $names = [1 => 'Zone 1 (Recovery)', 2 => 'Zone 2 (Easy)', 3 => 'Zone 3 (Tempo)', 4 => 'Zone 4 (Threshold)', 5 => 'Zone 5 (VO2 Max)'];
        $zones = [];

        foreach (Vdot::ZONES as $zone => [$fast, $slow]) {
            $zones["z{$zone}"] = [
                'name'     => $names[$zone],
                'min_pace' => $fast !== null ? PaceFormat::fromSeconds(Vdot::paceAt($vdot, $fast)) : '0:00',
                'max_pace' => $slow !== null ? PaceFormat::fromSeconds(Vdot::paceAt($vdot, $slow)) : '∞',
            ];
        }

        return $zones;
    }

    /**
     * Läuft an diesem Tag eine Trainingspause?
     *
     * Gemeldet: krank eingetragen, im Coach-Chat „zwei Wochen Laufpause nach
     * einer Weisheitszahn-OP" gesagt — und die Tagesempfehlung blieb beim
     * lockeren Lauf. Der Coach hatte sich die Pause nur als Notiz gemerkt,
     * und keine Notiz wirkt auf einen Plan. Die Pause steht deshalb als
     * Datum im Profil, und Tagesempfehlung, Gerüst und Telegram fragen hier.
     */
    public function isPausedOn(\Carbon\CarbonInterface|string|null $day = null): bool
    {
        if (! $this->training_paused_until) {
            return false;
        }

        $day = ($day ? \Carbon\Carbon::parse($day) : now())->startOfDay();

        // Eine Pause hat einen Anfang (seit 04.12.2026). Ohne ihn zählte
        // jeder Tag vor ihrem Ende als Pause, auch der Lauf von vor einem
        // Jahr. Ältere Zeilen ohne Anfang verhalten sich wie bisher.
        if ($this->training_paused_from && $day->lt($this->training_paused_from->copy()->startOfDay())) {
            return false;
        }

        return $day->lte($this->training_paused_until->copy()->startOfDay());
    }

    /**
     * Die letzte Pause als Zeitraum, auch nachdem sie vorbei ist — bis die
     * nächste sie ersetzt. Ansichten zeigen ihre Tage als „Pause“
     * ({@see \App\Services\Plan\TrainingWeek::pause()}).
     *
     * @return array{from: \Carbon\CarbonImmutable, until: \Carbon\CarbonImmutable, reason: ?string}|null
     */
    public function pauseSpan(): ?array
    {
        if (! $this->training_paused_until) {
            return null;
        }
        $until = \Carbon\CarbonImmutable::parse($this->training_paused_until)->startOfDay();
        $from  = $this->training_paused_from
            ? \Carbon\CarbonImmutable::parse($this->training_paused_from)->startOfDay()
            : $until;

        return ['from' => $from->gt($until) ? $until : $from, 'until' => $until, 'reason' => $this->training_pause_reason ?: null];
    }

    /**
     * Eine Pause setzen. Klingt der Grund nach Krankheit, merkt sich das
     * Profil Anfang und Ende auch über das Ende der Pause hinaus — danach
     * schlägt die Tagesform-Prüfung einige Tage nichts Härteres vor
     * ({@see \App\Services\Wellbeing\HarderProposal}, Jan 04.12.2026).
     */
    public function startPause(string $until, ?string $reason): void
    {
        // Eine verlängerte Pause behält ihren Anfang.
        $running = $this->isPausedOn(today());

        $attrs = [
            'training_paused_from'  => $running && $this->training_paused_from
                ? $this->training_paused_from->toDateString()
                : today()->toDateString(),
            'training_paused_until' => $until,
            'training_pause_reason' => $reason,
        ];

        if (\App\Services\Wellbeing\HarderProposal::looksIll($reason)) {
            $attrs['illness_pause_from']  = $running && $this->illness_pause_from ? $this->illness_pause_from->toDateString() : today()->toDateString();
            $attrs['illness_pause_until'] = $until;
        }

        $this->update($attrs);
    }

    /**
     * Die Pause endet heute: ihr letzter Tag war gestern. Zeitraum und Grund
     * bleiben stehen, damit die Woche die Pausentage weiter zeigt; begann
     * sie erst heute, bleibt nichts von ihr.
     */
    public function endPause(): void
    {
        $yesterday = today()->subDay();
        $began     = $this->training_paused_from;
        $keep      = $began && $began->lte($yesterday);

        $attrs = $keep
            ? ['training_paused_until' => $yesterday->toDateString()]
            : ['training_paused_from' => null, 'training_paused_until' => null, 'training_pause_reason' => null];

        if ($this->illness_pause_from && $this->illness_pause_until?->gte(today())) {
            $attrs['illness_pause_until'] = $yesterday->lt($this->illness_pause_from) ? null : $yesterday->toDateString();
            if ($attrs['illness_pause_until'] === null) {
                $attrs['illness_pause_from'] = null;
            }
        }

        $this->update($attrs);
    }

    /**
     * Das Trainingsmodell, das an einem Tag gilt.
     *
     * Ein Wechsel wartet bis zum nächsten Wochenplan (Montag nach dem
     * Speichern) — bis dahin plant jede Neuberechnung mit dem alten Modell
     * weiter. Ab dem Montag gilt das neue, auch wenn niemand es „umgelegt"
     * hat: das Datum entscheidet, nicht ein Kommando.
     */
    public function trainingModelOn(\Carbon\CarbonInterface|string|null $day = null): string
    {
        $day = $day ? \Carbon\Carbon::parse($day) : now();

        if ($this->training_model_next && $this->training_model_next_from
            && $day->startOfDay()->gte($this->training_model_next_from->copy()->startOfDay())) {
            return $this->training_model_next;
        }

        return $this->training_model ?: 'polarized';
    }

    /**
     * Einen fälligen Wechsel festschreiben. Nur fürs Aufräumen — wer das
     * gültige Modell wissen will, fragt {@see trainingModelOn()}, und das
     * stimmt auch ohne diesen Aufruf.
     */
    public function settlePendingTrainingModel(): void
    {
        if ($this->training_model_next && $this->training_model_next_from
            && now()->startOfDay()->gte($this->training_model_next_from->copy()->startOfDay())) {
            $this->forceFill([
                'training_model'           => $this->training_model_next,
                'training_model_next'      => null,
                'training_model_next_from' => null,
            ])->save();
        }
    }

    /**
     * Ein neues Modell wählen. Ohne laufenden Plan gilt es sofort (im
     * Onboarding gibt es keine Woche, die umgeworfen werden könnte), sonst
     * ab dem nächsten Montag. Wer zurück zum gerade gültigen Modell wechselt,
     * nimmt den offenen Wechsel zurück.
     */
    public function chooseTrainingModel(string $model, bool $immediately): void
    {
        $current = $this->trainingModelOn();

        if ($immediately) {
            $this->training_model           = $model;
            $this->training_model_next      = null;
            $this->training_model_next_from = null;
            return;
        }

        // Ein fälliger Wechsel wird jetzt festgeschrieben, damit das alte
        // Modell nicht wieder auftaucht.
        $this->training_model           = $current;
        $this->training_model_next      = $model === $current ? null : $model;
        $this->training_model_next_from = $model === $current ? null : now()->startOfWeek()->addWeek();
    }

    /**
     * Heute bewusst leer: die eingeplante Einheit ohne Plan wurde gelöscht
     * oder ausgelassen. Dann kommt kein neuer Tagesvorschlag, bis der Athlet
     * ihn holt (Jan, 28.11.2026).
     */
    public function clearedToday(): bool
    {
        return $this->today_cleared_on?->isToday() ?? false;
    }
}
