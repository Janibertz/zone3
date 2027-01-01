<?php

namespace App\Services;

use App\Http\Controllers\StatisticsController;
use App\Models\Activity;
use App\Models\BestEffort;
use App\Models\Event;
use App\Models\TrainingSession;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * Der Rückblick auf ein Jahr oder einen Monat (seit 18.12.2026 neu, Jan:
 * „so modern und cool wie Spotify Wrapped“, Prototyp abgenommen).
 *
 * Er gilt für **alle Sportarten**, ohne Alltag ({@see Activity::isEveryday()}:
 * Gehen, kurze Wanderungen, kurze Radwege). Jede Folie der Story bekommt hier
 * ihren fertigen Inhalt; die Seite zeichnet nur. Kein Modellaufruf — der Satz
 * des Coaches kommt getrennt über einen POST ({@see \App\Http\Controllers\WrappedController::review()}).
 */
class WrappedService
{
    public const WEEKDAYS = ['Montag', 'Dienstag', 'Mittwoch', 'Donnerstag', 'Freitag', 'Samstag', 'Sonntag'];
    private const WEEKDAYS_PLURAL = ['Montage', 'Dienstage', 'Mittwoche', 'Donnerstage', 'Freitage', 'Samstage', 'Sonntage'];
    private const WEEKDAYS_SHORT = ['Mo', 'Di', 'Mi', 'Do', 'Fr', 'Sa', 'So'];
    public const MONTHS = ['Januar', 'Februar', 'März', 'April', 'Mai', 'Juni', 'Juli', 'August', 'September', 'Oktober', 'November', 'Dezember'];
    private const MONTHS_SHORT = ['Jan', 'Feb', 'Mär', 'Apr', 'Mai', 'Jun', 'Jul', 'Aug', 'Sep', 'Okt', 'Nov', 'Dez'];
    private const HOUR_WORDS = ['zwölf', 'eins', 'zwei', 'drei', 'vier', 'fünf', 'sechs', 'sieben', 'acht', 'neun', 'zehn', 'elf'];

    /** Die Gruppen des Mix, in der Farbe der Folie. */
    private const GROUPS = [
        'run'      => ['label' => 'Laufen',    'color' => '#0A84FF', 'with' => 'beim Laufen',   'how' => 'zu Fuß',      'photo' => 'lang'],
        'ride'     => ['label' => 'Rad',       'color' => '#BF5AF2', 'with' => 'auf dem Rad',   'how' => 'mit dem Rad', 'photo' => 'rad'],
        'swim'     => ['label' => 'Schwimmen', 'color' => '#30D158', 'with' => 'im Wasser',     'how' => 'im Wasser',   'photo' => 'schwimmen'],
        'strength' => ['label' => 'Kraft',     'color' => '#FF375F', 'with' => 'bei der Kraft', 'how' => null,          'photo' => 'kraft'],
        'walk'     => ['label' => 'Wandern',   'color' => '#FF9F0A', 'with' => 'beim Wandern',  'how' => 'zu Fuß',      'photo' => 'feld'],
        'other'    => ['label' => 'Sonstiges', 'color' => '#64D2FF', 'with' => 'bei anderem',   'how' => null,          'photo' => 'feld'],
    ];

    /** Luftlinie ab Berlin in km — der Vergleich auf der Folie „Zusammen“. */
    private const DISTANCES = [
        ['Hamburg', 255], ['München', 504], ['Zürich', 670], ['Paris', 878], ['London', 930],
        ['Rom', 1184], ['Barcelona', 1500], ['Moskau', 1610], ['Madrid', 1870], ['Lissabon', 2310],
        ['Kairo', 2890], ['Teneriffa', 3680], ['New York', 6385],
    ];

    /** Die sechs Trainingstypen in der Reihenfolge des Rasters. */
    public const TYPES = [
        'morning'  => 'Morgenmensch',
        'long'     => 'Langstrecke',
        'allround' => 'Allrounder',
        'tempo'    => 'Tempojäger',
        'steady'   => 'Uhrwerk',
        'weekend'  => 'Wochenendheld',
    ];

    private const QUALITY = ['tempo_run', 'interval', 'progressive_run'];

    public function generate(User $user, string $period = 'year', ?int $year = null, ?int $month = null): array
    {
        $period = $period === 'month' ? 'month' : 'year';
        $year   = $year ?: (int) now()->year;

        if ($period === 'month') {
            $month = ($month >= 1 && $month <= 12) ? $month : (int) now()->month;
            $start = Carbon::create($year, $month, 1)->startOfDay();
            $end   = (clone $start)->endOfMonth();
            $label = self::MONTHS[$month - 1] . ' ' . $year;
        } else {
            $month = null;
            $start = Carbon::create($year, 1, 1)->startOfDay();
            $end   = (clone $start)->endOfYear();
            $label = (string) $year;
        }

        $base = ['period' => $period, 'period_label' => $label, 'year' => $year, 'month' => $month, 'name' => $this->firstName($user)];

        $all = $this->training($user, $start, $end);
        if ($all->isEmpty()) {
            return $base + ['has_data' => false];
        }

        $isYear = $period === 'year';
        $hours  = $all->sum('moving_time') / 3600;

        $totals = [
            'km'          => (int) round($all->sum('distance') / 1000),
            'hours'       => (int) round($hours),
            'sessions'    => $all->count(),
            'active_days' => $all->map(fn ($a) => $a->start_date->toDateString())->unique()->count(),
            'elevation'   => (int) round($all->sum('total_elevation_gain')),
        ];

        $mix  = $this->mix($all);
        $type = $this->type($user, $all, $start, $end);
        $form = $this->form($user, $start, $end, $isYear);

        return $base + [
            'has_data' => true,
            'first'    => $this->first($all->first(), $isYear),
            'quiz'     => $this->quiz($hours, $user->id . $label),
            'totals'   => $totals + ['compare' => $this->compare($totals['km'], $mix['rows'])],
            'mix'      => $mix,
            'type'     => $type,
            'top'      => $this->top($user, $all, $start, $end),
            'moment'   => $this->moment($all),
            'book'     => $this->book($user, $all, $start, $end, $isYear, $label),
            'form'     => $form,
            'share'    => [
                'km'    => $totals['km'],
                'hours' => $totals['hours'],
                'type'  => $type['label'],
                'last'  => $form
                    ? ['value' => $form['to'], 'label' => 'Schwelle /km']
                    : ['value' => (string) $totals['sessions'], 'label' => 'Einheiten'],
            ],
        ];
    }

    /** Ab wann im Dezember der Rückblick auf Heute erscheint (Jan: „Ende Dezember“). */
    public const TEASER_FROM_DAY = 20;

    /**
     * Der Rückblick auf das Jahr als Moment auf Heute: vom 20. Dezember bis
     * Ende Januar, einmal je Jahr und Konto, nur mit Training im Jahr. Im
     * Januar ist es der Rückblick auf das vorige Jahr.
     *
     * @return array{year: int, name: string}|null
     */
    public function teaser(User $user): ?array
    {
        $year = $this->teaserYear($user);
        if ($year === null || (int) $user->moment_wrapped_seen === $year) {
            return null;
        }

        return ['year' => $year, 'name' => $this->firstName($user)];
    }

    /**
     * Die kleine Kachel auf Heute (18.12.2026, Jan): nach „Später“ bleibt sie
     * im selben Zeitraum stehen, bis der Rückblick des Jahres geöffnet wurde.
     *
     * @return array{year: int}|null
     */
    public function tile(User $user): ?array
    {
        $year = $this->teaserYear($user);
        if ($year === null
            || (int) $user->moment_wrapped_seen !== $year
            || (int) $user->wrapped_opened === $year) {
            return null;
        }

        return ['year' => $year];
    }

    /** Merkt, dass der Rückblick eines Jahres geöffnet wurde. */
    public function markOpened(User $user, int $year): void
    {
        if ((int) $user->wrapped_opened >= $year) {
            return;
        }
        $user->forceFill(['wrapped_opened' => $year])->save();
    }

    /** Das Jahr, dessen Rückblick gerade auf Heute dran ist, sonst null. */
    private function teaserYear(User $user): ?int
    {
        $today = now();
        $year  = match (true) {
            $today->month === 12 && $today->day >= self::TEASER_FROM_DAY => (int) $today->year,
            $today->month === 1 => (int) $today->year - 1,
            default => null,
        };
        if ($year === null || (int) $user->wrapped_opened === $year) {
            return null;
        }

        $has = Activity::where('user_id', $user->id)
            ->whereBetween('start_date', [Carbon::create($year, 1, 1)->startOfDay(), Carbon::create($year, 12, 31)->endOfDay()])
            ->get(['type', 'distance', 'moving_time', 'elapsed_time'])
            ->contains(fn (Activity $a) => ! $a->isEveryday());

        return $has ? $year : null;
    }

    /**
     * Das Jahr, das der Rückblick ohne Angabe öffnet, und das die Zeile
     * „Rückblick“ unter „Ich“ nennt (eine Stelle, 01.01.2027: die Zeile rechnete
     * im Browser das laufende Jahr, die Seite öffnete das vorige). Im Januar
     * das abgelaufene Jahr, wenn es dort Training gab (wie die Karte auf
     * Heute), sonst das jüngste Jahr mit Training, ohne Training das laufende.
     */
    public function defaultYear(User $user, ?array $periods = null): int
    {
        $years    = ($periods ?? $this->availablePeriods($user))['years'];
        $previous = (int) now()->year - 1;

        if (now()->month === 1 && in_array($previous, $years, true)) {
            return $previous;
        }

        return (int) ($years[0] ?? now()->year);
    }

    /** Jahre und abgeschlossene Monate mit Training, für die Auswahl oben. */
    public function availablePeriods(User $user): array
    {
        $dates = Activity::where('user_id', $user->id)
            ->orderByDesc('start_date')
            ->get(['type', 'distance', 'moving_time', 'elapsed_time', 'start_date'])
            ->reject(fn (Activity $a) => $a->isEveryday())
            ->pluck('start_date');

        $years = $dates->map(fn ($d) => (int) $d->year)->unique()->values()->all();

        // Der laufende Monat erscheint erst, wenn er vorbei ist.
        $currentMonth = now()->format('Y-m');

        $months = $dates->map(fn ($d) => $d->format('Y-m'))
            ->unique()
            ->reject(fn ($ym) => $ym >= $currentMonth)
            ->take(12)
            ->map(function ($ym) {
                [$y, $m] = explode('-', $ym);
                return ['value' => $ym, 'year' => (int) $y, 'month' => (int) $m, 'label' => self::MONTHS[(int) $m - 1] . ' ' . $y];
            })->values()->all();

        return ['years' => $years ?: [(int) now()->year], 'months' => $months];
    }

    /** Alles, was Training war, ältestes zuerst. */
    private function training(User $user, Carbon $start, Carbon $end): Collection
    {
        return Activity::where('user_id', $user->id)
            ->whereBetween('start_date', [$start, $end])
            ->orderBy('start_date')
            ->get(['id', 'name', 'source', 'type', 'distance', 'moving_time', 'elapsed_time', 'total_elevation_gain', 'start_date', 'start_lat'])
            ->reject(fn (Activity $a) => $a->isEveryday())
            ->values();
    }

    private static function group(Activity $a): string
    {
        return StatisticsController::groupOf($a->type);
    }

    // ── Folie 2: die erste Einheit ──

    private function first(Activity $a, bool $isYear): array
    {
        $d     = $a->start_date;
        $group = self::group($a);
        $out   = $this->outdoor($a);
        $dark  = $this->dark($d);

        $text = $isYear ? 'Deine erste Einheit des Jahres.' : 'Deine erste Einheit im ' . self::MONTHS[$d->month - 1] . '.';
        if ($out && $dark) {
            $text .= ' Noch dunkel, und du warst draußen.';
        } elseif ($dark) {
            $text .= ' Noch dunkel, und du hast trotzdem angefangen.';
        }

        return [
            'when'  => self::WEEKDAYS[$d->dayOfWeekIso - 1] . ', ' . $d->day . '. ' . self::MONTHS[$d->month - 1] . ', um ' . $d->format('G:i') . ' Uhr.',
            'text'  => $text,
            'title' => $a->display_name,
            'line'  => $this->line($a),
            'photo' => self::GROUPS[$group]['photo'],
        ];
    }

    /** „8,2 km · 46:10 · 5:38 /km“ — je nach Sport. */
    private function line(Activity $a): string
    {
        $time  = $this->clock((int) ($a->moving_time ?: $a->elapsed_time));
        $group = self::group($a);
        $m     = (float) $a->distance;

        if ($m <= 0 || in_array($group, ['strength', 'other'], true)) {
            return $time;
        }
        if ($group === 'swim') {
            $per100 = $a->moving_time > 0 ? (int) round($a->moving_time / ($m / 100)) : 0;
            return $this->num($m) . ' m · ' . $time . ($per100 ? ' · ' . PaceFormat::fromSeconds($per100) . ' /100 m' : '');
        }
        $km = $this->num($m / 1000, 1) . ' km';
        if ($group === 'ride') {
            return $km . ' · ' . $time . ($a->moving_time > 0 ? ' · ' . $this->num($m / 1000 / ($a->moving_time / 3600), 1) . ' km/h' : '');
        }

        return $km . ' · ' . $time . ($a->moving_time > 0 ? ' · ' . PaceFormat::fromSeconds((int) round($a->moving_time / ($m / 1000))) . ' /km' : '');
    }

    private function outdoor(Activity $a): bool
    {
        return $a->start_lat !== null && ! str_starts_with((string) $a->type, 'Virtual');
    }

    /** Grob, ohne Ort: in den dunklen Monaten früh am Morgen oder am Abend. */
    private function dark(Carbon $d): bool
    {
        $h = $d->hour + $d->minute / 60;
        return match (true) {
            in_array($d->month, [11, 12, 1, 2], true) => $h < 7.5 || $h >= 17,
            in_array($d->month, [3, 10], true)        => $h < 6.5 || $h >= 19,
            default                                   => $h < 5,
        };
    }

    // ── Folie 3: die Schätzfrage ──

    private function quiz(float $hours, string $seed): ?array
    {
        $h = (int) round($hours);
        if ($h < 3) {
            return null;
        }

        // Die richtige Antwort steht nicht immer in der Mitte.
        $pos    = crc32($seed) % 3;
        $factor = [[1, 1.35, 1.7], [0.6, 1, 1.4], [0.45, 0.7, 1]][$pos];
        $opts   = [];
        foreach ($factor as $i => $f) {
            $v = $i === $pos ? $h : (int) round($h * $f);
            $opts[] = max(1, $v);
        }
        // Gleiche Zahlen auseinanderziehen (kleine Werte).
        for ($i = 1; $i < 3; $i++) {
            if ($opts[$i] <= $opts[$i - 1]) $opts[$i] = $opts[$i - 1] + 1;
        }

        return ['hours' => $h, 'options' => $opts, 'answer' => $pos, 'fact' => $this->hoursFact($hours)];
    }

    private function hoursFact(float $hours): string
    {
        if ($hours >= 24) {
            $days = $hours / 24;
            $n    = (int) floor($days);
            $frac = $days - $n;
            $say  = fn (int $k) => $k === 1 ? 'einen vollen Tag' : $this->word($k) . ' volle Tage';
            return match (true) {
                $frac >= 0.6  => 'Das sind fast ' . $say($n + 1) . ' am Stück.',
                $frac >= 0.25 => 'Das sind mehr als ' . $say($n) . ' am Stück.',
                default       => 'Das sind ' . $say($n) . ' am Stück.',
            };
        }
        $days = $hours / 8;
        if ($days >= 1.5) {
            return 'Das sind ' . ($days - floor($days) >= 0.6 ? 'fast ' . $this->word((int) ceil($days)) : 'gut ' . $this->word((int) floor($days))) . ' Arbeitstage.';
        }

        return 'Das ist mehr als ein ganzer Arbeitstag.';
    }

    private function word(int $n): string
    {
        $w = ['null', 'ein', 'zwei', 'drei', 'vier', 'fünf', 'sechs', 'sieben', 'acht', 'neun', 'zehn', 'elf', 'zwölf'];
        return $w[$n] ?? (string) $n;
    }

    // ── Folie 4: zusammen ──

    private function compare(int $km, array $rows): string
    {
        $hows = collect($rows)
            ->filter(fn ($r) => $r['km'] > 0 && self::GROUPS[$r['key']]['how'])
            ->sortBy(fn ($r) => array_search($r['key'], ['ride', 'run', 'walk', 'swim'], true))
            ->map(fn ($r) => self::GROUPS[$r['key']]['how'])
            ->unique()->values()->all();

        $how = match (count($hows)) {
            0       => '',
            1       => ' Alles ' . $hows[0] . '.',
            default => ' ' . ucfirst(implode(', ', array_slice($hows, 0, -1)) . ' und ' . end($hows)) . '.',
        };

        $dest = null;
        foreach (self::DISTANCES as [$city, $d]) {
            if ($km >= $d) $dest = $city;
        }
        if ($dest) {
            return "Weiter als von Berlin nach {$dest}, Luftlinie.{$how}";
        }

        $marathons = $km / 42.195;
        if ($marathons >= 1.5) {
            return 'Das sind ' . $this->num($marathons, 1) . ' Marathons.' . $how;
        }

        return trim($how) ?: 'Jeder Kilometer zählt.';
    }

    // ── Folie 5: der Mix ──

    private function mix(Collection $all): array
    {
        $rows = $all->groupBy(fn ($a) => self::group($a))
            ->map(fn ($g, $key) => [
                'key'   => $key,
                'label' => self::GROUPS[$key]['label'],
                'color' => self::GROUPS[$key]['color'],
                'km'    => (int) round($g->sum('distance') / 1000),
                'hours' => (int) round($g->sum('moving_time') / 3600),
                'sec'   => (int) $g->sum('moving_time'),
                'count' => $g->count(),
            ])->values();

        $byKm   = $rows->filter(fn ($r) => $r['km'] > 0 && $r['key'] !== 'strength')->sortByDesc('km')->values();
        $byTime = $rows->sortByDesc('sec')->values();
        $maxKm  = max(1, (int) $byKm->max('km'));
        $maxSec = max(1, (int) $rows->max('sec'));

        $ordered = $byKm->concat($rows->reject(fn ($r) => $byKm->contains('key', $r['key']))->sortByDesc('sec'))
            ->map(function ($r) use ($maxKm, $maxSec) {
                $distance = $r['km'] > 0 && $r['key'] !== 'strength';
                $hours    = $r['sec'] >= 3600 ? $this->num($r['hours']) . ' Std.' : $this->num($r['sec'] / 60) . ' Min.';
                $r['line']  = ($distance ? $this->num($r['km']) . ' km' : $this->num($r['count']) . '-mal') . ' · ' . $hours;
                $r['width'] = max(4, (int) round(($distance ? $r['km'] / $maxKm : $r['sec'] / $maxSec) * 100));
                unset($r['sec']);
                return $r;
            })->values()->all();

        $kmLead   = $byKm->first();
        $timeLead = $byTime->first();

        if ($rows->count() === 1) {
            $headline = 'Dein Training gehörte ganz ' . [
                'run' => 'dem Laufen', 'ride' => 'dem Rad', 'swim' => 'dem Schwimmen',
                'strength' => 'der Kraft', 'walk' => 'dem Wandern', 'other' => 'einer Sportart',
            ][$timeLead['key']] . '.';
            return ['headline' => $headline, 'note' => null, 'rows' => $ordered];
        }

        $headline = $kmLead
            ? 'Am meisten Kilometer machst du ' . self::GROUPS[$kmLead['key']]['with'] . '.'
            : 'Die meiste Zeit verbringst du ' . self::GROUPS[$timeLead['key']]['with'] . '.';

        $note = null;
        if ($kmLead && $timeLead['key'] !== $kmLead['key']) {
            $note = 'Gemessen an der Zeit liegt ' . self::GROUPS[$timeLead['key']]['label'] . ' vorn.';
        } elseif ($kmLead) {
            $note = 'Auch an der Zeit gemessen liegt ' . self::GROUPS[$kmLead['key']]['label'] . ' vorn.';
        }

        return ['headline' => $headline, 'note' => $note, 'rows' => $ordered];
    }

    // ── Folie 6: der Trainingstyp ──

    private function type(User $user, Collection $all, Carbon $start, Carbon $end): array
    {
        $n   = max(1, $all->count());
        $sec = max(1, (int) $all->sum('moving_time'));

        $morning = $all->filter(function ($a) {
            $endAt = (clone $a->start_date)->addSeconds((int) ($a->elapsed_time ?: $a->moving_time));
            return $endAt->isSameDay($a->start_date) && $endAt->format('H:i') <= '09:00';
        })->count() / $n;

        $weekend = $all->filter(fn ($a) => $a->start_date->dayOfWeekIso >= 6)->count() / $n;
        $long    = $all->filter(fn ($a) => $a->moving_time >= 90 * 60)->sum('moving_time') / $sec;

        $runIds  = $all->filter(fn ($a) => self::group($a) === 'run')->pluck('id');
        $quality = $runIds->isEmpty() ? 0 : TrainingSession::where('user_id', $user->id)
            ->where('status', 'completed')
            ->whereIn('type', self::QUALITY)
            ->whereIn('activity_id', $runIds)
            ->count();
        $tempo = $runIds->count() >= 4 ? $quality / $runIds->count() : 0;

        $groups = $all->groupBy(fn ($a) => self::group($a))
            ->filter(fn ($g) => $g->sum('moving_time') / $sec >= 0.10)->count();

        // Wochen bis heute (der laufende Zeitraum zählt nur, was schon war).
        $until = $end->isFuture() ? now() : $end;
        $weeks = [];
        for ($d = (clone $start)->startOfWeek(); $d <= $until; $d->addWeek()) {
            $weeks[$d->format('o-W')] = false;
        }
        foreach ($all as $a) {
            $weeks[$a->start_date->format('o-W')] = true;
        }
        $weekCount = count($weeks);
        $steadyRatio = count(array_filter($weeks)) / max(1, $weekCount);
        // Unter vier Wochen sagt die Regelmäßigkeit wenig; sie gewinnt dann nur, wenn sonst nichts passt.
        $steady = $weekCount >= 4 ? $steadyRatio : $steadyRatio * 0.3;

        $pct = fn (float $r) => (int) round($r * 100);

        $scores = [
            'morning'  => [$morning / 0.50, $pct($morning) . ' % deiner Einheiten waren vor neun Uhr vorbei. Der Tag gehörte dir, bevor er richtig anfing.'],
            'weekend'  => [$weekend / 0.45, $pct($weekend) . ' % deiner Einheiten lagen am Samstag oder Sonntag. Die Woche war Alltag, das Wochenende gehörte dem Training.'],
            'long'     => [$long / 0.35, $pct($long) . ' % deiner Trainingszeit steckten in Einheiten über anderthalb Stunden. Du magst es lang.'],
            'tempo'    => [$tempo / 0.30, $quality . ' harte Läufe hast du abgehakt, ' . $pct($tempo) . ' % aller Läufe. Du suchst das Tempo.'],
            'allround' => [$groups >= 3 ? $groups / 3 * 1.05 : 0, ucfirst($this->word($groups)) . ' Sportarten mit jeweils mindestens zehn Prozent deiner Zeit. Du lässt dich nicht festlegen.'],
            'steady'   => [$steady / 0.90, 'In ' . $pct($steadyRatio) . ' % aller Wochen hast du trainiert. Auf dich ist Verlass.'],
        ];

        uasort($scores, fn ($a, $b) => $b[0] <=> $a[0]);
        $key = array_key_first($scores);

        return ['key' => $key, 'label' => self::TYPES[$key], 'reason' => $scores[$key][1]];
    }

    // ── Folie 7: die Top 5 ──

    private function top(User $user, Collection $all, Carbon $start, Carbon $end): array
    {
        $cards = [];

        $runs = $all->filter(fn ($a) => self::group($a) === 'run' && $a->distance > 0);
        if ($r = $runs->sortByDesc('distance')->first()) {
            $cards[] = $this->card('Längster Lauf', $this->num($r->distance / 1000, 1), 'km', $r, $this->clock((int) $r->moving_time), 'lang');
        }

        $rides = $all->filter(fn ($a) => self::group($a) === 'ride' && $a->distance > 0);
        if ($r = $rides->sortByDesc('distance')->first()) {
            $cards[] = $this->card('Längste Fahrt', $this->num($r->distance / 1000), 'km', $r, $this->clock((int) $r->moving_time), 'rad');
        }

        $pr = BestEffort::where('user_id', $user->id)
            ->whereBetween('achieved_at', [$start, $end])
            ->get()
            ->sortByDesc('distance_m')
            ->first();
        if ($pr) {
            $label = BestEffortService::LABELS[$pr->distance_key] ?? $pr->distance_key;
            $pace  = $pr->distance_m > 0 ? PaceFormat::fromSeconds((int) round($pr->elapsed_time / ($pr->distance_m / 1000))) . ' /km' : '';
            $cards[] = [
                'title' => 'Schnellste ' . $label,
                'value' => $this->clock((int) $pr->elapsed_time),
                'unit'  => '',
                'what'  => 'Bestzeit',
                'when'  => trim($this->shortDate($pr->achieved_at) . ($pace ? ' · ' . $pace : '')),
                'photo' => 'rennen',
            ];
        }

        $swims = $all->filter(fn ($a) => self::group($a) === 'swim' && $a->distance > 0);
        if ($r = $swims->sortByDesc('distance')->first()) {
            $cards[] = $this->card('Längstes Schwimmen', $this->num($r->distance), 'm', $r, $this->clock((int) $r->moving_time), 'schwimmen');
        }

        $climb = $all->filter(fn ($a) => $a->total_elevation_gain >= 200)->sortByDesc('total_elevation_gain')->first();
        if ($climb) {
            $cards[] = $this->card('Meiste Höhenmeter', $this->num($climb->total_elevation_gain), 'm', $climb, $this->line($climb), 'feld');
        }

        $cards = array_slice($cards, 0, 4);

        // Die härteste Woche steht immer am Ende.
        $week = $all->groupBy(fn ($a) => $a->start_date->format('o-W'))
            ->sortByDesc(fn ($g) => $g->sum('moving_time'))
            ->first();
        $first = $week->first()->start_date;
        $km    = (int) round($week->sum('distance') / 1000);
        $cards[] = [
            'title' => 'Härteste Woche',
            'value' => $this->num($week->sum('moving_time') / 3600, 1),
            'unit'  => 'Std.',
            'what'  => 'Woche ' . (int) $first->isoWeek(),
            'when'  => $week->count() . ($week->count() === 1 ? ' Einheit' : ' Einheiten') . ($km > 0 ? ' · ' . $this->num($km) . ' km' : ''),
            'photo' => 'intervall',
        ];

        return $cards;
    }

    private function card(string $title, string $value, string $unit, Activity $a, string $detail, string $photo): array
    {
        return [
            'title' => $title,
            'value' => $value,
            'unit'  => $unit,
            'what'  => $a->display_name,
            'when'  => $this->shortDate($a->start_date) . ' · ' . $detail,
            'photo' => $photo,
        ];
    }

    // ── Folie 8: der Lieblingsmoment ──

    private function moment(Collection $all): ?array
    {
        $slots = $all->groupBy(fn ($a) => $a->start_date->dayOfWeekIso . '-' . $a->start_date->hour);
        $best  = $slots->sortByDesc(fn ($g) => $g->count())->first();
        if (! $best || $best->count() < 2) {
            return null;
        }

        $a0      = $best->first()->start_date;
        $weekday = $a0->dayOfWeekIso;
        $hour    = $a0->hour;
        $minute  = (int) round($best->avg(fn ($a) => $a->start_date->minute));

        $at = $minute < 30
            ? 'kurz nach ' . self::HOUR_WORDS[$hour % 12]
            : 'gegen halb ' . self::HOUR_WORDS[($hour + 1) % 12];
        $at .= match (true) {
            $hour >= 18 => ' am Abend',
            $hour >= 13 => ' am Nachmittag',
            $hour === 12 && $minute < 30 => ' mittags',
            default     => '',
        };

        $outdoor = $best->filter(fn ($a) => $this->outdoor($a))->count() / $best->count();
        $where   = $outdoor >= 0.6 ? ' Draußen.' : ($outdoor <= 0.4 ? ' Drinnen.' : '');

        $sports = $best->groupBy(fn ($a) => self::group($a))->sortByDesc(fn ($g) => $g->count());
        $main   = $sports->keys()->first();
        $days   = $best->map(fn ($a) => $a->start_date->toDateString())->unique()->count();

        $text = $this->num($days) . ' ' . ($days === 1 ? self::WEEKDAYS[$weekday - 1] : self::WEEKDAYS_PLURAL[$weekday - 1])
            . ' sahen bei dir so aus. Meistens ' . self::GROUPS[$main]['with'];
        $second = $sports->keys()->get(1);
        if ($second && $sports[$second]->count() / $best->count() >= 0.25) {
            $text .= ', manchmal ' . self::GROUPS[$second]['with'];
        }

        return [
            'headline' => self::WEEKDAYS[$weekday - 1] . ', ' . $at . '.' . $where,
            'text'     => $text . '.',
            'photo'    => $main === 'run' ? 'rennen' : self::GROUPS[$main]['photo'],
        ];
    }

    // ── Folie 9: das Buch ──

    private function book(User $user, Collection $all, Carbon $start, Carbon $end, bool $isYear, string $label): array
    {
        $parts = $isYear
            ? [[1, 4, 'Jan – Apr'], [5, 8, 'Mai – Aug'], [9, 12, 'Sep – Dez']]
            : [[1, 10, '1. – 10.'], [11, 20, '11. – 20.'], [21, (int) $end->day, '21. – ' . $end->day . '.']];

        $races = $this->racesRun($user, $all, $start, $end);
        $prs   = BestEffort::where('user_id', $user->id)->whereBetween('achieved_at', [$start, $end])->get();

        $segments = [];
        foreach ($parts as [$from, $to, $range]) {
            $in = fn (Carbon $d) => ($isYear ? $d->month : $d->day) >= $from && ($isYear ? $d->month : $d->day) <= $to;
            $segments[] = [
                'range'    => $range,
                'sessions' => $all->filter(fn ($a) => $in($a->start_date)),
                'race'     => collect($races)->filter(fn ($r) => $in($r['date']))->sortByDesc('km')->first(),
                'pr'       => $prs->filter(fn ($p) => $in($p->achieved_at))->sortByDesc('distance_m')->first(),
            ];
        }

        $hours = array_map(fn ($s) => $s['sessions']->sum('moving_time') / 3600, $segments);
        $max   = max($hours);
        $avg   = array_sum($hours) / 3;
        $span  = $isYear ? 'Monate' : 'Tage';

        $chapters = [];
        foreach ($segments as $i => $s) {
            $n = $s['sessions']->count();
            $title = match (true) {
                $s['race'] !== null => $s['race']['name'] . ' in ' . $s['race']['time'],
                $s['pr'] !== null   => 'Bestzeit über ' . (BestEffortService::LABELS[$s['pr']->distance_key] ?? $s['pr']->distance_key) . ': ' . $this->clock((int) $s['pr']->elapsed_time),
                $n === 0            => 'Noch ohne Training',
                $hours[$i] === $max && $max > 0 => 'Die stärksten ' . $span . ', ' . $this->num($hours[$i]) . ' Stunden',
                $hours[$i] < $avg * 0.5 => 'Ruhigere ' . $span . ', ' . $n . ($n === 1 ? ' Einheit' : ' Einheiten'),
                default             => $n . ' Einheiten, meist ' . self::GROUPS[$s['sessions']->groupBy(fn ($a) => self::group($a))->sortByDesc(fn ($g) => $g->sum('moving_time'))->keys()->first()]['with'],
            };
            $chapters[] = ['range' => $s['range'], 'title' => $title];
        }

        $race  = collect($races)->sortByDesc('km')->first();
        $title = $race
            ? ($isYear ? 'Der lange Weg zur ' : 'Der Weg zur ') . $race['short']
            : $this->num((int) round(array_sum($hours))) . ' Stunden in Bewegung';

        return [
            'title'    => $title,
            'cover'    => 'Zone3 · ' . $label,
            'subtitle' => $isYear ? 'Ein Jahr in drei Kapiteln' : 'Ein Monat in drei Kapiteln',
            'chapters' => $chapters,
        ];
    }

    /** Eingetragene Rennen, zu denen es einen Lauf gibt (mindestens 90 % der Strecke). */
    private function racesRun(User $user, Collection $all, Carbon $start, Carbon $end): array
    {
        $out = [];
        $events = Event::races()->where('user_id', $user->id)
            ->whereDate('event_date', '>=', $start->toDateString())
            ->whereDate('event_date', '<=', $end->toDateString())
            ->get();

        foreach ($events as $e) {
            $km = $e->race_km;
            if (! $km) continue;
            $run = $all->filter(fn ($a) => self::group($a) === 'run'
                    && $a->start_date->isSameDay($e->event_date)
                    && $a->distance >= $km * 900)
                ->sortByDesc('distance')->first();
            if (! $run) continue;

            $sec = (int) ($run->elapsed_time ?: $run->moving_time);
            $out[] = [
                'name'  => $e->name,
                'km'    => $km,
                'date'  => $run->start_date,
                'time'  => $this->clock($sec),
                'short' => $sec >= 3600 ? intdiv($sec, 3600) . ':' . sprintf('%02d', intdiv($sec % 3600, 60)) : $this->clock($sec),
            ];
        }

        return $out;
    }

    // ── Folie 10: die Form ──

    private function form(User $user, Carbon $start, Carbon $end, bool $isYear): ?array
    {
        $history = collect((array) ($user->runnerProfile?->threshold_pace_history ?? []))
            ->map(function ($h) {
                try {
                    $date = Carbon::createFromFormat('d.m.Y', (string) ($h['date'] ?? ''))->startOfDay();
                } catch (\Throwable) {
                    return null;
                }
                $pace = (float) ($h['pace'] ?? 0);
                return $pace > 0 ? ['date' => $date, 'sec' => (int) round($pace * 60)] : null;
            })
            ->filter()
            ->filter(fn ($h) => $h['date']->between($start, $end))
            ->sortBy(fn ($h) => $h['date']->timestamp)
            ->values();

        if ($history->count() < 2) {
            return null;
        }

        $from  = $history->first();
        $to    = $history->last();
        $delta = $from['sec'] - $to['sec'];
        if ($delta < 3) {
            return null;
        }

        $days = max(1, $start->diffInDays($end));

        return [
            'from'     => PaceFormat::fromSeconds($from['sec']),
            'to'       => PaceFormat::fromSeconds($to['sec']),
            'delta'    => $delta,
            'headline' => $isYear
                ? 'Du bist fitter als im ' . self::MONTHS[$from['date']->month - 1] . '.'
                : 'Du bist fitter als am ' . $from['date']->day . '. ' . self::MONTHS[$from['date']->month - 1] . '.',
            'text'     => 'Deine Schwelle pro Kilometer. ' . $delta . ' Sekunden schneller, und das sieht man in jedem Tempolauf.',
            'points'   => $history->map(fn ($h) => [
                'x'   => round($start->diffInDays($h['date']) / $days, 3),
                'sec' => $h['sec'],
            ])->all(),
            'axis'     => $isYear ? ['Jan', 'Jul', 'Dez'] : ['1.', '15.', $end->day . '.'],
        ];
    }

    // ── Hilfen ──

    private function shortDate(Carbon $d): string
    {
        return self::WEEKDAYS_SHORT[$d->dayOfWeekIso - 1] . ' ' . $d->day . '. ' . self::MONTHS_SHORT[$d->month - 1];
    }

    /** 46:10 oder 2:06:41. */
    private function clock(int $sec): string
    {
        $h = intdiv($sec, 3600);
        $m = intdiv($sec % 3600, 60);
        $s = $sec % 60;
        return $h > 0 ? sprintf('%d:%02d:%02d', $h, $m, $s) : sprintf('%d:%02d', $m, $s);
    }

    private function num(float|int $v, int $dec = 0): string
    {
        return number_format((float) $v, $dec, ',', '.');
    }

    private function firstName(User $user): string
    {
        return trim(explode(' ', trim((string) $user->name))[0] ?? '');
    }
}
