<?php

namespace App\Services\Today;

use App\Models\TrainingSession;
use App\Models\User;
use App\Services\Plan\TrainingToday;
use App\Services\Plan\TrainingWeek;
use App\Services\Watch\AppleWorkoutWriter;
use Carbon\CarbonImmutable;

/**
 * „Heute“ als ein Datenobjekt (04.12.2026, Paket 2 der Plattform-Analyse).
 *
 * Bis dahin schickte der Server drei lose Teile (`todayPlanSession`,
 * `todayRecommendationSession`, `todayMore`), und `Dashboard.vue` entschied
 * im Browser, was oben steht, in welcher Reihenfolge, mit welchem Abzeichen
 * und wohin „Details“ führt. Zwei Stellen mit je eigenen Regeln: ohne Plan
 * stand ein erledigter Lauf doppelt im Aufmacher (einmal als Einheit, einmal
 * als Aktivität), vor dem Planstart wählte der Server die erste Einheit nach
 * `sort_order`, die Folien dahinter aber nach der Rangfolge.
 *
 * Jetzt entscheidet hier eine Stelle, die Seite zeichnet nur:
 *
 * - **`state`**: `plan`, `before_start`, `no_plan` ({@see TrainingToday::state()}).
 * - **`hero`**: was oben steht, als fertige Folien in Anzeige-Reihenfolge.
 *   `kind` ist `pause` (Trainingspause), `plan` (ein Plan läuft: die Einheit
 *   von heute, sonst die nächste mit Datum) oder `scheduled` (ohne Plan oder
 *   vor dem Planstart: die eingeplante Einheit von heute). Ohne Aufmacher
 *   `null` — dann darf die Seite den Tagesvorschlag holen (der bleibt ein
 *   eigener Abruf, damit der Seitenaufbau nie ein Modell ruft).
 * - **`more`**: was heute sonst schon gelaufen ist, für die Folien hinter
 *   dem Tagesvorschlag. Nur ohne `hero`.
 * - **`next`**: „Als Nächstes“. **`week`**: die Woche aus {@see TrainingWeek}.
 *
 * Was vorn steht, entscheidet {@see TrainingToday} (offen vor erledigt, Lauf
 * vor Rad vor Kraft) — für alle drei Zustände. Wer eine Regel für „Heute“
 * ändert, ändert sie hier und legt in `TodayViewTest` einen Fall an.
 */
class TodayView
{
    public const KIND_PAUSE     = 'pause';
    public const KIND_PLAN      = 'plan';
    public const KIND_SCHEDULED = 'scheduled';

    public function __construct(
        private TrainingToday $today,
        private TrainingWeek $week,
        private TodayExtras $extras,
    ) {}

    /**
     * @return array{
     *   date: string, state: string, bridge: ?array, plan_href: string,
     *   hero: ?array{kind: string, slides: list<array<string, mixed>>},
     *   more: list<array<string, mixed>>, next: list<array<string, mixed>>, week: array<string, mixed>
     * }
     */
    public function for(User $user): array
    {
        $day   = CarbonImmutable::today();
        $plan  = $user->activeTrainingPlan;
        $state = $this->today->state($user, $day);

        $decision = $this->today->decide($user, $day);
        $sessions = $decision['sessions'];
        $pause    = $decision['pause'];

        // Was vorn steht: die Pause, sonst die Einheit von heute, sonst — nur
        // wenn ein Plan läuft — die nächste geplante mit Datum.
        $kind = null;
        $lead = null;
        if ($pause) {
            $kind = self::KIND_PAUSE;
        } elseif ($lead = $decision['lead']) {
            $kind = $state === TrainingToday::PLAN ? self::KIND_PLAN : self::KIND_SCHEDULED;
        } elseif ($state === TrainingToday::PLAN && ($lead = $this->week->nextAfter($user, $day))) {
            $kind = self::KIND_PLAN;
        }

        $main = match (true) {
            (bool) $pause => $this->pauseSlide($pause, $day),
            (bool) $lead  => $this->slide($lead, $user, $day),
            default       => null,
        };

        // Die übrigen Einheiten von heute und Aktivitäten von heute, die an
        // keiner Einheit hängen (Jan, 17.11.2026: „alle Einheiten egal ob
        // Plan oder nicht“). Gehen, Wandern und Yoga nicht — dieselbe Grenze
        // wie unter „Zuletzt“.
        $more = [];
        foreach ($sessions as $s) {
            if ($s->id === $lead?->id || $s->type === 'rest') {
                continue;
            }
            if ($s->was_unplanned && $s->sport_type && ! in_array($s->sport_type, TodayExtras::LAST_TYPES, true)) {
                continue;
            }
            $more[] = $this->slide($s, $user, $day);
        }
        $shown = $sessions->pluck('activity_id')->filter()->values()->all();
        foreach ($this->extras->todayActivitySlides($user, $shown) as $slide) {
            $more[] = $slide;
        }

        // Der feste Termin, den noch kein Plan trägt, neben einer
        // eingeplanten Einheit (Laufclub-Tag mit Kraft): er steht als eigene
        // Folie da, wie im Widget und in der Live Activity (Jan, 04.12.2026).
        // Ohne Einheit bleibt es beim Tagesvorschlag, der den Termin kennt.
        $appointment = ! $pause && $decision['lead'] && $decision['appointment']
            ? $this->appointmentSlide($decision['appointment'], $day)
            : null;

        $later = $plan ? $user->planStartsLater() : null;

        return [
            'date'      => $day->toDateString(),
            'state'     => $state,
            // Vor dem Planstart: wann es losgeht (für den Satz über dem Vorschlag).
            'bridge'    => $state === TrainingToday::BEFORE_START ? $later : null,
            'plan_href' => $plan?->event_id ? "/events/{$plan->event_id}/plan" : '/events',
            // Diese Woche steht nichts mehr an (Jan, 02.01.2027), wie im Widget.
            'week_empty' => $main ? null : app(TrainingToday::class)->weekEmpty($user, $day),
            'hero'      => $main ? ['kind' => $kind, 'slides' => $this->arrange($main, $more, $kind, $appointment, $decision['appointment_leads'])] : null,
            'more'      => $main ? [] : array_map(fn ($s) => $this->finish($s, false, null), $more),
            'next'      => $this->next($user, $day, $lead && ($lead->planned_date->isSameDay($day) || ! $later) ? $lead->id : null),
            'week'      => $this->week->present($this->week->week($user, $day)),
        ];
    }

    /**
     * Die Folien in der Reihenfolge, in der sie stehen: offene von heute,
     * dann Erledigtes, eine Einheit von einem anderen Tag (die nächste
     * Planeinheit) ganz hinten. Ein Ruhetag fällt weg, sobald heute anderes
     * da ist — eine Trainingspause nicht. Der feste Termin steht vor oder
     * hinter der Einheit vorn, wie die Rangfolge es sagt.
     *
     * @return list<array<string, mixed>>
     */
    private function arrange(array $main, array $more, string $kind, ?array $appointment = null, bool $appointmentLeads = false): array
    {
        $slides = [$this->finish($main, true, $kind), ...array_map(fn ($s) => $this->finish($s, false, $kind), $more)];
        if ($appointment) {
            array_splice($slides, $appointmentLeads ? 0 : 1, 0, [$appointment]);
        }

        if (count($slides) > 1) {
            $shown  = array_values(array_filter($slides, fn ($s) => $s['type'] !== 'rest' || ! empty($s['pause'])));
            $slides = $shown ?: $slides;
        }

        $rank = fn (array $s) => ! $s['is_today'] ? 2 : ($s['status'] === 'completed' ? 1 : 0);
        usort($slides, fn ($a, $b) => $rank($a) <=> $rank($b)); // stabil seit PHP 8

        return $slides;
    }

    /**
     * Was die Seite zum Zeichnen braucht und nicht selbst entscheiden soll:
     * Schlüssel, Abzeichen, wohin „Details“ führt, ob „Tauschen“ geht.
     */
    private function finish(array $slide, bool $main, ?string $kind): array
    {
        $done    = $slide['status'] === 'completed';
        $planned = $slide['status'] === 'planned';
        $rest    = $slide['type'] === 'rest';

        $badge = match (true) {
            $done                                   => 'Erledigt',
            ! $slide['is_today']                    => CarbonImmutable::parse($slide['session_date'])->locale('de')->isoFormat('dd, D. MMM'),
            $main && $kind === self::KIND_SCHEDULED => 'Eingeplant',
            default                                 => null,
        };

        // „Details“: erledigt mit Aktivität → die Aktivität (eine Detailseite,
        // Jan 06.11.2026); offen ohne Plan → das Details-Sheet auf Heute;
        // sonst die Einheit auf der Planseite bzw. der Kalender. Ein Ruhetag
        // hat keine.
        $href  = null;
        $sheet = false;
        if (! $rest) {
            if ($done && $slide['activity_id']) {
                $href = route('activities.show', $slide['activity_id']) . '?back=' . rawurlencode('/dashboard');
            } elseif ($slide['id'] && ! empty($slide['planless']) && $planned) {
                $sheet = true;
            } elseif ($slide['id'] && ! empty($slide['event_id'])) {
                $href = "/events/{$slide['event_id']}/plan?open={$slide['id']}";
            } elseif ($slide['id']) {
                $href = route('calendar');
            }
        }

        return [
            ...$slide,
            'key'          => $main ? 'main' : ($slide['slide_id'] ?? "session-{$slide['id']}"),
            'main'         => $main,
            'badge'        => $badge,
            'details_href' => $href,
            'sheet'        => $sheet,
            // Eine andere Einheit eintauschen: nur die offene Einheit vorn, wenn ein
            // Plan läuft, nie ein Rennen (Jan, 31.12.2026).
            'swap'         => $main && $kind === self::KIND_PLAN && $planned && ! $rest
                && $slide['type'] !== 'race_prep' && (bool) $slide['id'],
        ];
    }

    /** Eine Einheit in der Form, die der Aufmacher liest. */
    private function slide(TrainingSession $s, User $user, CarbonImmutable $day): array
    {
        $plan = $user->activeTrainingPlan;

        return TodayExtras::withMeasured([
            'id'           => $s->id,
            'type'         => $s->type,
            'sport_type'   => $s->sport_type,
            'title'        => $s->title,
            'day_part'     => $s->dayPartLabel(),
            'description'  => $s->description,
            // Der Kennenlernlauf zeigt seinen Satz auch am Telefon.
            'intro'        => $s->status === 'planned' && $s->isIntroRun(),
            'steps'        => $s->steps,
            'distance_km'  => $s->distance_km,
            'duration_min' => $s->duration_min,
            'pace_target'  => $s->pace_target,
            'zone'         => $s->zone,
            'intensity'    => $s->intensity,
            'status'       => $s->status,
            'activity_id'  => $s->activity_id,
            'event_id'     => $s->event_id,
            // Ohne Plan keine Planseite: Details öffnen das eigene Sheet (28.11.2026).
            'planless'     => ! $s->training_plan_id,
            'plan_id'      => $plan?->id,
            'event_name'   => $s->training_plan_id ? $plan?->event?->name : null,
            'session_date' => $s->planned_date->format('Y-m-d'),
            'is_today'     => $s->planned_date->isSameDay($day),
            'zwo_url'      => $s->goesToIndoorApp() ? route('training-sessions.zwo', $s) : null,
            'garmin_bike'  => \App\Services\Garmin\GarminBikeBuilder::supports($s),
            'watch_url'    => AppleWorkoutWriter::offered($s, ! $user->offersAppleWatch()) ? route('training-sessions.apple-workout', $s) : null,
        ], $s->activity_id ? $s->activity : null);
    }

    /**
     * Der feste Termin als Folie: ohne Zahlen und ohne Ablauf — den gibt der
     * Termin vor. „Details“ führt in den Kalender, wie die Kachel unter
     * „Als Nächstes“. Knöpfe (Tauschen, Uhr) hat er keine.
     */
    private function appointmentSlide(array $a, CarbonImmutable $day): array
    {
        return [
            'id' => null, 'type' => $a['type'], 'sport_type' => null,
            'title' => $a['title'], 'description' => $a['description'],
            'steps' => null, 'distance_km' => null, 'duration_min' => null, 'pace_target' => null,
            'zone' => null, 'intensity' => null, 'status' => 'appointment', 'activity_id' => null,
            'event_id' => null, 'planless' => true, 'plan_id' => null, 'event_name' => null,
            'session_date' => $day->toDateString(), 'is_today' => true, 'zwo_url' => null, 'watch_url' => null,
            'appointment' => true,
            'key' => 'appointment', 'main' => false, 'badge' => 'Fester Termin',
            'details_href' => route('calendar'), 'sheet' => false, 'swap' => false,
        ];
    }

    /**
     * Trainingspause: oben steht sie als Ruhetag, überall gleich (Jan,
     * 02.12.2026). Die nächste Einheit steht dann unter „Als Nächstes“.
     */
    private function pauseSlide(array $pause, CarbonImmutable $day): array
    {
        return [
            'id' => null, 'type' => 'rest', 'sport_type' => null,
            'title' => $pause['title'], 'description' => $pause['description'],
            'steps' => null, 'distance_km' => null, 'duration_min' => null, 'pace_target' => null,
            'zone' => null, 'intensity' => 'low', 'status' => 'planned', 'activity_id' => null,
            'event_id' => null, 'planless' => true, 'plan_id' => null, 'event_name' => null,
            'session_date' => $day->toDateString(), 'is_today' => true, 'zwo_url' => null, 'watch_url' => null,
            'pause' => true,
        ];
    }

    /**
     * „Als Nächstes“ (Jan, 10.11.2026): die folgenden Einheiten als wischbare
     * Kacheln. Ohne Ruhetage, ohne die oben schon gezeigte, höchstens zwei
     * Wochen voraus — weiter vorn ändert der Plan sich noch. Dazu der feste
     * Termin ohne Planeinheit (ab morgen — heute nennt ihn der Tagesvorschlag).
     *
     * Ab morgen (seit 04.12.2026): jede Einheit von heute steht schon als
     * Folie im Aufmacher. Vorher fehlte hier nur die vorderste, und die
     * Kraft am Abend stand zweimal auf der Seite.
     *
     * @return list<array<string, mixed>>
     */
    private function next(User $user, CarbonImmutable $day, ?int $hideId): array
    {
        $eventId = $user->activeTrainingPlan?->event_id;

        return $this->week->sessions($user, $day, $day->addDays(14))
            ->filter(fn ($t) => $t->status === 'planned' && $t->type !== 'rest' && $t->id !== $hideId
                && ! $t->planned_date->isSameDay($day))
            ->map(fn ($t) => [
                'id'           => $t->id,
                'date'         => $t->planned_date->format('Y-m-d'),
                'type'         => $t->type,
                'sport_type'   => $t->sport_type,
                'title'        => $t->title,
                'day_part'     => $t->dayPartLabel(),
                'distance_km'  => $t->distance_km ? (float) $t->distance_km : null,
                'duration_min' => $t->duration_min ? (int) $t->duration_min : null,
                // Kraft, Rumpf, Mobilität: die Kachel der Vorschau nennt die Zahl der Übungen.
                'exercises'    => is_array($t->exercises) && $t->exercises ? count($t->exercises) : null,
                // Ohne Plan öffnet die Kachel das Details-Sheet auf Heute (Jan, 28.11.2026).
                'href'         => $t->training_plan_id && $eventId ? "/events/{$eventId}/plan?open={$t->id}" : null,
                'sheet'        => ! $t->training_plan_id,
            ])
            ->concat(array_map(fn ($a) => [
                'id'           => $a['id'],
                'date'         => $a['planned_date'],
                'type'         => $a['type'],
                'sport_type'   => null,
                'title'        => $a['title'],
                'distance_km'  => null,
                'duration_min' => null,
                'href'         => '/calendar',
                'appointment'  => true,
            ], $this->week->appointments($user, $day->addDay(), $day->addDays(14))))
            ->sortBy('date')
            ->take(6)
            ->values()
            ->all();
    }
}
