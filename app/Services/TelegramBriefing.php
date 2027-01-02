<?php

namespace App\Services;

use App\Models\TrainingSession;
use App\Models\User;
use App\Services\Coach\CoachVoice;
use App\Services\Plan\TrainingToday;
use App\Services\Plan\WeekPreview;
use App\Services\Readiness\ReadinessService;
use App\Observers\SessionRecommendationObserver;
use Carbon\CarbonImmutable;
use App\Services\Nutrition\Fueling;

/**
 * Was heute ansteht, als Nachricht — ohne KI-Aufruf.
 *
 * Das Morgen-Briefing und der Befehl /heute zeigen dieselbe Einheit; das
 * Briefing hängt die Garmin-Werte der Nacht und die Frage nach der
 * Tagesform an. Die Zahlen stehen schon in der Einheit und in den
 * Garmin-Werten; ein Modell, das sie umformuliert, kostet Geld und kann
 * sich verrechnen.
 */
class TelegramBriefing
{
    public function today(User $user, bool $morning = false): string
    {
        $plan = $user->activeTrainingPlan;

        // Was „Heute“ zeigt, aus derselben Stelle wie Heute, Widget und
        // Live Activity (`TrainingWeek`): Plan und eingeplante ohne Plan,
        // ohne ausgelassene.
        // Gruß, Frage und Ruhetag-Satz spricht der Coach in seinem Ton
        // ({@see CoachVoice}); was heute ansteht, ist für alle dasselbe.
        $name     = $user->name ? strtok($user->name, ' ') : null;
        $hello    = $name
            ? CoachVoice::line($user->coach, 'briefing_hello', 'Guten Morgen, {name}!', ['name' => $name])
            : CoachVoice::line($user->coach, 'briefing_hello_plain', 'Guten Morgen!');
        $greeting = $morning ? $hello . "\n\n" : '';

        $text = $greeting . $this->sessions($user, $plan);

        // Morgens kommt die Frage nach der Tagesform an jedem Tag dazu —
        // auch bei Ruhetag und Pause: gerade dann sagt sie, wann es
        // wieder losgehen kann.
        if (! $morning) {
            return $text;
        }

        $parts = [$text];

        if ($garmin = $this->garminNight($user)) {
            $parts[] = $garmin;
        }

        if ($preview = $this->weekPreview($user)) {
            $parts[] = "**Vorschau nächste Woche:**\n" . WeekPreview::telegramLine($preview);
        }

        if (! $this->checkedInToday($user)) {
            $parts[] = CoachVoice::line($user->coach, 'briefing_checkin', 'Wie fühlst du dich heute? Trag kurz deine Tagesform in der App ein.');
        }

        return implode("\n\n", $parts);
    }

    /**
     * Der Knopf unter dem Morgen-Briefing — nur solange die Tagesform fehlt.
     * Er öffnet das Dashboard mit offenem Check-in.
     *
     * @return array<int, array<int, array{text:string, url:string}>>|null
     */
    public function morningButtons(User $user): ?array
    {
        $row = [];
        if ($this->weekPreview($user)) {
            $row[] = ['text' => 'Vorschau ansehen', 'url' => route('plan.home')];
        }
        if (! $this->checkedInToday($user)) {
            $row[] = ['text' => 'Tagesform eintragen', 'url' => url('/tagesform')];
        }

        return $row ? [$row] : null;
    }

    /**
     * Die Wochenvorschau, nur am Donnerstag und nur mit Vorschau-Schalter.
     * Rechnet ohne Modell ({@see WeekPreview::current()}).
     */
    private function weekPreview(User $user): ?array
    {
        if (! now()->isThursday() || ! $user->seesPreview()) {
            return null;
        }

        try {
            return app(WeekPreview::class)->current($user);
        } catch (\Throwable $e) {
            report($e);

            return null;
        }
    }

    public function checkedInToday(User $user): bool
    {
        return $user->wellbeingEntries()->whereDate('date', now()->toDateString())->exists();
    }

    private function sessions(User $user, $plan): string
    {
        // Die Reihenfolge entscheidet dieselbe Stelle wie für Heute, Widget
        // und Live Activity ({@see TrainingToday::decide()}).
        $today = app(TrainingToday::class)->decide($user);

        switch ($today['kind']) {
            case TrainingToday::KIND_PAUSE:
                return "**{$today['pause']['title']}.** Erhol dich gut.";
            case TrainingToday::KIND_REST:
                return CoachVoice::line($user->coach, 'briefing_rest', '**Heute: Ruhetag.** Erholung ist Teil des Trainings.');
            case TrainingToday::KIND_APPOINTMENT:
                return "**Heute: {$today['appointment']['title']}** (fester Termin). Den Ablauf gibt der Termin vor.";
            case TrainingToday::KIND_SUGGESTION:
                $rec = $this->suggestion($today['suggestion']);

                return '**Vorschlag für heute: ' . SessionRecommendationObserver::describe($rec) . '**'
                    . (($d = trim(strtok((string) ($rec['description'] ?? ''), "\n"))) !== '' ? "\n{$d}" : '');
            case TrainingToday::KIND_NONE:
                if (! $plan) {
                    return 'Du hast noch keinen aktiven Trainingsplan.';
                }
                // Wie im Widget und auf Heute (Jan, 02.01.2027).
                $empty = app(TrainingToday::class)->weekEmpty($user);

                return 'Heute steht nichts im Plan.' . ($empty
                    ? ' Diese Woche ist nichts mehr geplant.' . ($empty['line'] ? " {$empty['line']}" : '')
                    : '');
        }

        $sessions = $today['sessions'];

        // Doppel-Schwelle: beide Läufe standen schon in der Nachricht, aber
        // zweimal als „Heute:" — welcher morgens und welcher abends gelaufen
        // wird, sagte sie nicht.
        $runs  = $sessions->filter(fn ($s) => $s->isRun())->values();
        $label = function (TrainingSession $s) use ($runs): string {
            if ($runs->count() < 2 || ! $runs->contains('id', $s->id)) {
                // Lauf morgens, Kraft abends: die Tageszeit steht an der
                // Einheit, nicht mehr im Titel.
                return $s->dayPartLabel() ?? 'Heute';
            }

            return $runs->first()->id === $s->id ? 'Morgens' : 'Abends';
        };

        $lines = [];
        foreach ($sessions->where('type', '!=', 'rest') as $s) {
            $lines[] = '**' . $label($s) . ': ' . SessionRecommendationObserver::describe($s->only(['title', 'type', 'distance_km', 'duration_min', 'pace_target'])) . '**';

            $description = trim(strtok((string) $s->description, "\n"));
            if ($description !== '') {
                $lines[] = $description;
            }

            // Verpflegung aus festen Regeln, nur ab 75 Minuten oder an einem
            // heißen Tag ({@see Fueling}); Jan: Details und Telegram.
            if ($fueling = app(Fueling::class)->forSession($s, $user)) {
                $lines[] = $fueling['line'];
            }
        }

        // Der feste Termin neben einer eingeplanten Einheit (Laufclub-Tag mit
        // Kraft): er steht mit da, vorn oder hinten wie auf Heute und im
        // Widget (Jan, 04.12.2026 — vorher nannte die Nachricht nur die Kraft).
        if ($today['appointment']) {
            $line = "**Heute: {$today['appointment']['title']}** (fester Termin). Den Ablauf gibt der Termin vor.";
            $today['appointment_leads'] ? array_unshift($lines, $line) : array_push($lines, $line);
        }

        return implode("\n", $lines);
    }

    /** Vom gespeicherten Tagesvorschlag nur, was die Nachricht nennt. */
    private function suggestion(array $rec): array
    {
        return array_intersect_key($rec, array_flip(['title', 'type', 'distance_km', 'duration_min', 'pace_target', 'description']));
    }

    /**
     * Die Werte der letzten Nacht, ohne KI. Was Garmin noch nicht geschickt
     * hat (Schlaf kommt erst, wenn die Uhr synchronisiert hat), fehlt einfach
     * — das Briefing wartet nicht darauf.
     *
     * Ganz oben steht Zone3s eigene Readiness (seit 18.11.2026) — Garmins
     * Wert kommt über keine API. Schritte und Stress sagen morgens nichts.
     */
    private function garminNight(User $user): ?string
    {
        if (! $user->receivesHealthMetrics()) {
            return null;
        }

        $day    = app(GarminHealthSummary::class)->forDay($user->id, CarbonImmutable::today());
        $values = $day['values'];
        $lines  = [];

        if (isset($values['hrv'])) {
            $lines[] = sprintf('HRV %d ms%s', round($values['hrv']['value']), $this->versus($values['hrv']['pct']));
        }
        if (isset($values['resting_hr'])) {
            $lines[] = sprintf('Ruhepuls %d bpm%s', $values['resting_hr']['value'], $this->versus($values['resting_hr']['pct']));
        }
        if (isset($values['sleep'])) {
            $lines[] = 'Schlaf ' . number_format($values['sleep']['value'], 1, ',', '') . ' h'
                . ($values['sleep']['score'] !== null ? " (Score {$values['sleep']['score']})" : '');
        }
        if (isset($values['body_battery'])) {
            $lines[] = "Body Battery {$values['body_battery']['value']}";
        }
        if (isset($values['recovery'])) {
            $lines[] = "Recovery {$values['recovery']['value']} %";
        }
        if (isset($values['recharge'])) {
            $lines[] = "Nightly Recharge {$values['recharge']['value']}/6";
        }

        $readiness = app(ReadinessService::class)->forDay($user);

        if (! $lines && ! $readiness) {
            return null;
        }

        $text = '';
        if ($readiness) {
            $text = "**Readiness {$readiness['score']} · {$readiness['label']}**\n{$readiness['advice']}"
                . ($readiness['reasons'] ? ' (' . implode(', ', $readiness['reasons']) . ')' : '') . ".\n\n";
        }

        $text = rtrim($text . ($lines ? "**Deine Nacht**\n" . implode("\n", $lines) : ''));

        if ($day['flagged']) {
            $text .= "\nDeine Werte weichen heute deutlich von deinem Normalbereich ab. Hör beim Training besonders auf dich.";
        }

        return $text;
    }

    private function versus(?float $pct): string
    {
        if ($pct === null) {
            return '';
        }

        return abs($pct) < 5 ? ' · normal' : sprintf(' · %+d %% zu deinem Schnitt', round($pct));
    }
}
