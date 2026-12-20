<?php

namespace App\Services\Nutrition;

use App\Models\TrainingSession;
use App\Models\User;
use App\Services\WeatherService;
use Illuminate\Support\Carbon;

/**
 * Verpflegung zu einer Einheit, aus festen Regeln, ohne KI (seit 20.12.2026,
 * Konzept „Verpflegung in Zone3“, Mockup „Zone3 Verpflegung“, Jans Antworten
 * vom 19./20.12.2026).
 *
 * Die eine Stelle, die sagt, ob und was zur Verpflegung einer Einheit steht.
 * Details (Planseite, Einheit ohne Plan) und Telegram-Briefing lesen daraus.
 *
 * - Unter 75 Minuten steht nichts. Nur an einem heißen Tag (Vorhersage ab
 *   25 °C) und ab 45 Minuten ein Satz zum Trinken, mit Elektrolyten.
 * - Ab 75 Minuten: 30–60 g Kohlenhydrate pro Stunde ab Minute 45, trinken nach
 *   Durst, vorher 2–3 h kohlenhydratreich essen. Über 150 Minuten 60 g,
 *   mehr nur, wenn geübt; dazu „danach innerhalb einer Stunde essen“.
 * - Heiß und ab 75 Minuten: 400–800 ml pro Stunde mit Elektrolyten
 *   (300–600 mg Natrium), nie mehr als 800 ml.
 * - Auf der Rolle zählt jeder Tag wie ein heißer (kein Fahrtwind).
 * - Schwimmen: nur ein Hinweis davor, im Wasser nichts.
 * - Kraft, Rumpf, Mobilität, Ruhetag: nichts. Rennen kommen mit dem
 *   Rennplan (Paket V2) und stehen hier noch nicht.
 *
 * Kein Körpergewicht, keine Kalorien, keine Marken.
 */
class Fueling
{
    public const MIN_MINUTES      = 75;
    public const HEAT_MIN_MINUTES = 45;
    public const LONG_MINUTES     = 150;
    public const HEAT_C           = 25;

    public const KIND_CARBS      = 'carbs';
    public const KIND_HEAT       = 'heat';
    public const KIND_HEAT_SHORT = 'heat_short';
    public const KIND_SWIM       = 'swim';

    private const NO_FUELING = ['rest', 'strength', 'core', 'mobility', 'race_prep'];

    public function __construct(private WeatherService $weather) {}

    /**
     * Für eine Einheit von heute oder später, die noch ansteht. Fragt die
     * Wettervorhersage (gemerkt), ruft nie ein Modell.
     */
    public function forSession(TrainingSession $session, ?User $user = null): ?array
    {
        if (! in_array($session->status, ['planned', 'missed'], true)
            || ! $session->planned_date
            || $session->planned_date->copy()->startOfDay()->lt(today())) {
            return null;
        }

        $sport = $this->sport($session);
        if ($sport === null || (int) $session->duration_min < self::HEAT_MIN_MINUTES) {
            return null;
        }

        // Nur wo die Vorhersage etwas ändert: draußen und ab 45 Minuten.
        $temp = null;
        if (in_array($sport, ['run', 'bike', 'other'], true)) {
            $user ??= $session->user;
            $temp = $user ? $this->weather->maxTempOn($user, $session->planned_date->toDateString()) : null;
        }

        return $this->build($sport, (int) $session->duration_min, $temp, $session->planned_date);
    }

    /**
     * Die Regeln selbst, ohne Datenbank und ohne Wetterabruf.
     *
     * @param  string  $sport  run | bike | indoor | swim | other
     */
    public function build(string $sport, int $minutes, ?int $maxTemp, Carbon $date): ?array
    {
        $indoor = $sport === 'indoor';
        $hot    = $indoor || ($sport !== 'swim' && $maxTemp !== null && $maxTemp >= self::HEAT_C);

        if ($minutes < self::HEAT_MIN_MINUTES) {
            return null;
        }

        if ($minutes < self::MIN_MINUTES) {
            if (! $hot) {
                return null;
            }

            return $this->withLine([
                'kind'  => self::KIND_HEAT_SHORT,
                'label' => $this->heatLabel($indoor, $date),
                'text'  => $indoor
                    ? 'Auf der Rolle ohne Fahrtwind: stell dir etwas zu trinken hin, am besten mit Elektrolyten.'
                    : $this->heatDay($date) . ': nimm etwas zu trinken mit, am besten mit Elektrolyten.',
                'note'  => 'Unter 75 Minuten keine Kohlenhydrate.',
                'temp'  => $indoor ? null : $maxTemp,
            ]);
        }

        if ($sport === 'swim') {
            return $this->withLine([
                'kind'     => self::KIND_SWIM,
                'headline' => 'Vorher essen',
                'text'     => '2–3 Stunden vorher kohlenhydratreich. Im Wasser brauchst du nichts.',
                'chips'    => [],
            ]);
        }

        $long  = $minutes > self::LONG_MINUTES;
        $carbs = [
            'amount' => $long ? '60 g' : '30–60 g',
            'text'   => "Kohlenhydrate pro Stunde, ab Minute\u{00A0}45",
            'more'   => $long ? 'Bis 90 g nur, wenn du das im Training geübt hast.' : null,
        ];

        $chips = ['Vorher: 2–3 h kohlenhydratreich'];
        if ($long) {
            $chips[] = 'Danach: innerhalb einer Stunde essen';
        }

        if ($hot) {
            return $this->withLine([
                'kind'   => self::KIND_HEAT,
                'label'  => $this->heatLabel($indoor, $date),
                'temp'   => $indoor ? null : $maxTemp,
                'drink'  => '400–800 ml',
                'text'   => 'Mit Elektrolyten, 300–600 mg Natrium pro Stunde. Nicht mehr als 800 ml.',
                'source' => $indoor ? 'Ohne Fahrtwind schwitzt du mehr als draußen.' : 'Vorhersage für deinen Ort.',
                'carbs'  => $carbs,
                // Mockup „Einheit-Details neu“: aufgeklappt stehen die Hinweise darunter.
                'chips'  => $chips,
            ]);
        }

        return $this->withLine([
            'kind'  => self::KIND_CARBS,
            'carbs' => $carbs,
            'chips' => array_merge(['Trinken nach Durst'], $chips),
        ]);
    }

    /** Die Zeile für Telegram, aus denselben Teilen wie die Karte. */
    private function withLine(array $f): array
    {
        $carbs = isset($f['carbs'])
            ? "{$f['carbs']['amount']} Kohlenhydrate pro Stunde, ab Minute 45."
                . ($f['carbs']['more'] ? ' ' . $f['carbs']['more'] : '')
            : null;

        $f['line'] = match ($f['kind']) {
            self::KIND_CARBS      => "Verpflegung: {$carbs} Trinken nach Durst.",
            self::KIND_SWIM       => 'Verpflegung: 2–3 Stunden vorher kohlenhydratreich essen. Im Wasser brauchst du nichts.',
            self::KIND_HEAT_SHORT => $f['text'],
            self::KIND_HEAT       => ($f['temp'] !== null ? "{$f['label']} ({$f['temp']}°)" : $f['label'])
                . ': 400–800 ml pro Stunde trinken, mit Elektrolyten (300–600 mg Natrium pro Stunde), nicht mehr als 800 ml. '
                . "Dazu {$carbs}",
        };

        return $f;
    }

    private function sport(TrainingSession $session): ?string
    {
        if (in_array($session->type, self::NO_FUELING, true)) {
            return null;
        }

        if ($session->isRun()) {
            return 'run';
        }

        return match (true) {
            $session->sport_type === 'VirtualRide'                                  => 'indoor',
            in_array($session->sport_type, TrainingSession::BIKE_SPORTS, true)      => 'bike',
            in_array($session->sport_type, TrainingSession::SWIM_SPORTS, true)      => 'swim',
            $session->type === 'cross_training'                                     => 'other',
            default                                                                 => 'run',
        };
    }

    private function heatLabel(bool $indoor, Carbon $date): string
    {
        if ($indoor) {
            return 'Auf der Rolle';
        }

        return $this->heatDay($date);
    }

    /** „Heiß heute“, „Heiß morgen“, „Heiß am Samstag“. */
    private function heatDay(Carbon $date): string
    {
        $day = $date->copy()->startOfDay();

        return match (true) {
            $day->isToday()    => 'Heiß heute',
            $day->isTomorrow() => 'Heiß morgen',
            default            => 'Heiß am ' . $day->locale('de')->isoFormat('dddd'),
        };
    }
}
