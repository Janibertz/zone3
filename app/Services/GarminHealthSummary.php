<?php

namespace App\Services;

use App\Models\GarminDailyMetric;
use Carbon\CarbonImmutable;

/**
 * Fasst die Garmin-Gesundheitswerte für die Planung zusammen.
 *
 * Wichtig ist dabei nicht der Absolutwert: eine HRV von 45 ms ist für den
 * einen hervorragend und für den anderen ein Warnsignal. Aussagekräftig ist
 * nur die Abweichung von der eigenen Grundlinie. Deshalb wird hier immer der
 * 7-Tage-Schnitt gegen die 60-Tage-Grundlinie gestellt und als Prozentwert
 * beschrieben — damit kann ein Sprachmodell etwas anfangen, mit „45" nicht.
 */
class GarminHealthSummary
{
    private const RECENT_DAYS   = 7;
    private const BASELINE_DAYS = 60;

    /** Ab dieser Abweichung vom eigenen Schnitt wird es erwähnenswert. */
    private const NOTABLE_PCT = 5.0;

    /** Unter 34 % ist WHOOPs Recovery rot. */
    public const RECOVERY_RED = 34;

    /**
     * @return array{
     *     has_data: bool, days: int,
     *     lines: list<string>, flags: list<string>
     * }
     */
    public function forUser(int $userId, ?CarbonImmutable $today = null): array
    {
        $today = $today ?? CarbonImmutable::today();

        $rows = GarminDailyMetric::leading()->where('user_id', $userId)
            ->where('date', '>=', $today->subDays(self::BASELINE_DAYS)->toDateString())
            ->orderBy('date')
            ->get();

        if ($rows->isEmpty()) {
            return ['has_data' => false, 'days' => 0, 'lines' => [], 'flags' => []];
        }

        $recentFrom = $today->subDays(self::RECENT_DAYS)->toDateString();
        $recent     = $rows->filter(fn ($r) => $r->date->toDateString() >= $recentFrom);

        $lines = [];
        $flags = [];

        // HRV und Ruhepuls sind die beiden Werte, an denen sich Überlastung
        // am frühesten zeigt — fallende HRV bei steigendem Ruhepuls.
        $hrv = $this->compare($rows, $recent, 'hrv');
        if ($hrv) {
            $lines[] = sprintf(
                'HRV: %s ms im 7-Tage-Schnitt (Grundlinie %s ms, %s)',
                $hrv['recent'], $hrv['baseline'], $this->deltaLabel($hrv['pct'])
            );
            if ($hrv['pct'] <= -self::NOTABLE_PCT) {
                $flags[] = 'HRV liegt deutlich unter der Grundlinie';
            }
        }

        $rhr = $this->compare($rows, $recent, 'resting_hr');
        if ($rhr) {
            $lines[] = sprintf(
                'Ruhepuls: %s bpm im 7-Tage-Schnitt (Grundlinie %s bpm, %s)',
                $rhr['recent'], $rhr['baseline'], $this->deltaLabel($rhr['pct'])
            );
            if ($rhr['pct'] >= self::NOTABLE_PCT) {
                $flags[] = 'Ruhepuls liegt deutlich über der Grundlinie';
            }
        }

        $sleep = $this->average($recent, 'sleep_hours');
        if ($sleep !== null) {
            $score = $this->average($recent, 'sleep_score');
            $lines[] = sprintf(
                'Schlaf: %.1f h pro Nacht (7 Tage)%s',
                $sleep, $score !== null ? sprintf(', Schlafscore %d/100', round($score)) : ''
            );
            if ($sleep < 6.5) {
                $flags[] = sprintf('chronisch wenig Schlaf (%.1f h)', $sleep);
            }
        }

        $battery = $this->average($recent, 'body_battery_high');
        if ($battery !== null) {
            $low = $this->average($recent, 'body_battery_low');
            $lines[] = sprintf(
                'Body Battery: lädt im Schnitt auf %d%s',
                round($battery), $low !== null ? sprintf(', fällt auf %d', round($low)) : ''
            );
            if ($battery < 60) {
                $flags[] = sprintf('Body Battery erreicht nur %d — unvollständige Erholung', round($battery));
            }
        }

        // WHOOPs Recovery: unter 34 % ist bei WHOOP Rot.
        $recovery = $this->average($recent, 'recovery_score');
        if ($recovery !== null) {
            $lines[] = sprintf('Recovery (WHOOP): %d %% im 7-Tage-Schnitt', round($recovery));
            if ($recovery < self::RECOVERY_RED) {
                $flags[] = sprintf('Recovery im Schnitt nur %d %%', round($recovery));
            }
        }

        $stress = $this->average($recent, 'stress_avg');
        if ($stress !== null) {
            $lines[] = sprintf('Stresslevel: %d/100 im Tagesschnitt', round($stress));
            if ($stress > 50) {
                $flags[] = 'dauerhaft erhöhter Stresswert';
            }
        }

        // Atemfrequenz und Blutsauerstoff kommen bisher nur aus Apple Health
        // (seit 08.11.2026). Eine steigende Atemfrequenz in der Nacht zeigt
        // einen Infekt oft vor dem ersten Symptom.
        $resp = $this->compare($rows, $recent, 'respiration_rate');
        if ($resp) {
            $lines[] = sprintf(
                'Atemfrequenz nachts: %s/min im 7-Tage-Schnitt (Grundlinie %s/min, %s)',
                $resp['recent'], $resp['baseline'], $this->deltaLabel($resp['pct'])
            );
            if ($resp['pct'] >= self::NOTABLE_PCT) {
                $flags[] = 'Atemfrequenz liegt über der Grundlinie';
            }
        }

        $spo2 = $this->average($recent, 'spo2');
        if ($spo2 !== null) {
            $lines[] = sprintf('Blutsauerstoff: %.0f %% im 7-Tage-Schnitt', $spo2);
            if ($spo2 < 94) {
                $flags[] = sprintf('Blutsauerstoff niedrig (%.0f %%)', $spo2);
            }
        }

        return [
            'has_data' => ! empty($lines),
            'days'     => $rows->count(),
            'lines'    => $lines,
            'flags'    => $flags,
        ];
    }

    /**
     * Die Werte von heute Nacht — nicht der Wochenschnitt.
     *
     * Für den Plan ist der 7-Tage-Schnitt die richtige Auflösung: er zeigt
     * einen Trend und lässt sich von einer schlechten Nacht nicht aus der
     * Ruhe bringen. Für die Frage „was mache ich heute" ist er zu träge.
     * Wer nach vier Stunden Schlaf mit einer HRV 20 % unter der Grundlinie
     * aufsteht, soll heute etwas anderes laufen — und nicht erst, wenn der
     * Wochenschnitt nachgezogen hat.
     *
     * Verglichen wird trotzdem gegen die eigene Grundlinie: 45 ms HRV sind
     * für den einen ein Bestwert und für den anderen ein Warnsignal.
     *
     * `values` und `flagged` sind dieselben Werte als Zahlen — für das
     * Morgen-Briefing, das sie selbst formuliert, statt die Prompt-Zeilen
     * zu zeigen.
     *
     * @return array{
     *     has_data: bool, lines: list<string>, flags: list<string>,
     *     values: array<string, array{value: float|int, pct?: float|null, score?: int|null}>,
     *     flagged: list<string>
     * }
     */
    public function forDay(int $userId, ?CarbonImmutable $day = null): array
    {
        $day = $day ?? CarbonImmutable::today();

        $today = GarminDailyMetric::leading()->where('user_id', $userId)
            ->whereDate('date', $day->toDateString())
            ->first();

        if (! $today) {
            return ['has_data' => false, 'lines' => [], 'flags' => [], 'values' => [], 'flagged' => []];
        }

        $baseline = GarminDailyMetric::leading()->where('user_id', $userId)
            ->where('date', '>=', $day->subDays(self::BASELINE_DAYS)->toDateString())
            ->where('date', '<', $day->toDateString())
            ->get();

        $lines   = [];
        $flags   = [];
        $values  = [];
        $flagged = [];

        $against = function (string $field, ?float $value) use ($baseline): ?float {
            $avg = $this->average($baseline, $field);

            return ($avg === null || $avg == 0.0 || $value === null) ? null : ($value - $avg) / $avg * 100;
        };

        if ($today->hrv !== null) {
            $pct = $against('hrv', $today->hrv);
            $values['hrv'] = ['value' => $today->hrv, 'pct' => $pct];
            $lines[] = sprintf('HRV heute Nacht: %.0f ms%s', $today->hrv,
                $pct === null ? '' : sprintf(' (%s)', $this->deltaLabel($pct)));

            // Unter −10 % ist keine Tagesschwankung mehr.
            if ($pct !== null && $pct <= -10) {
                $flags[]   = sprintf('HRV %.0f %% unter der Grundlinie', abs($pct));
                $flagged[] = 'hrv';
            }
        }

        if ($today->resting_hr !== null) {
            $pct = $against('resting_hr', $today->resting_hr);
            $values['resting_hr'] = ['value' => $today->resting_hr, 'pct' => $pct];
            $lines[] = sprintf('Ruhepuls heute: %d bpm%s', $today->resting_hr,
                $pct === null ? '' : sprintf(' (%s)', $this->deltaLabel($pct)));

            if ($pct !== null && $pct >= 7) {
                $flags[]   = sprintf('Ruhepuls %.0f %% über der Grundlinie', $pct);
                $flagged[] = 'resting_hr';
            }
        }

        if ($today->sleep_hours !== null) {
            $values['sleep'] = ['value' => $today->sleep_hours, 'score' => $today->sleep_score];
            $lines[] = sprintf('Schlaf letzte Nacht: %.1f h%s', $today->sleep_hours,
                $today->sleep_score !== null ? sprintf(' (Score %d/100)', $today->sleep_score) : '');

            if ($today->sleep_hours < 5.5) {
                $flags[]   = sprintf('nur %.1f h Schlaf', $today->sleep_hours);
                $flagged[] = 'sleep';
            }
        }

        if ($today->body_battery_high !== null) {
            $values['body_battery'] = ['value' => $today->body_battery_high];
            $lines[] = sprintf('Body Battery: auf %d geladen', $today->body_battery_high);

            if ($today->body_battery_high < 50) {
                $flags[]   = sprintf('Body Battery nur bei %d', $today->body_battery_high);
                $flagged[] = 'body_battery';
            }
        }

        if ($today->recovery_score !== null) {
            $values['recovery'] = ['value' => $today->recovery_score];
            $lines[] = sprintf('Recovery (WHOOP) heute: %d %%', $today->recovery_score);

            if ($today->recovery_score < self::RECOVERY_RED) {
                $flags[]   = sprintf('Recovery nur %d %%', $today->recovery_score);
                $flagged[] = 'recovery';
            }
        }

        // Polars Nightly Recharge, 1 sehr schlecht … 6 sehr gut.
        if ($today->recharge_status !== null) {
            $values['recharge'] = ['value' => $today->recharge_status];
            $lines[] = sprintf('Nightly Recharge (Polar): Stufe %d von 6', $today->recharge_status);

            if ($today->recharge_status <= 2) {
                $flags[]   = sprintf('Nightly Recharge nur Stufe %d', $today->recharge_status);
                $flagged[] = 'recharge';
            }
        }

        return [
            'has_data'  => ! empty($lines),
            'lines'     => $lines,
            'flags'     => $flags,
            'values'    => $values,
            'flagged'   => $flagged,
        ];
    }

    /**
     * Der fertige Prompt-Abschnitt. Ohne Daten kommt bewusst ein Hinweis
     * zurück statt gar nichts — sonst bewertet das Modell das Fehlen als
     * „alles in Ordnung".
     */
    public function toPromptSection(array $summary): string
    {
        if (! $summary['has_data']) {
            return "Gesundheitswerte der Uhr: keine Daten vorhanden (Uhr nicht verbunden oder noch nicht synchronisiert). "
                 . "Stütze dich auf die Tagesform, die der Athlet einträgt.";
        }

        $text = "Gesundheitswerte der Uhr (gemessen, {$summary['days']} Tage Historie):\n- "
              . implode("\n- ", $summary['lines']);

        if ($summary['flags']) {
            $text .= "\n\n⚠️ Auffällig: " . implode('; ', $summary['flags']) . ".\n"
                . "Diese Werte sind gemessen und wiegen schwerer als die Selbsteinschätzung — "
                . "reduziere Umfang und Intensität der harten Einheiten spürbar, bevor daraus "
                . "eine Überlastung wird. Die Struktur der Woche bleibt dabei bestehen; "
                . "kürze die Einheiten, statt sie zu streichen.";
        } else {
            $text .= "\n\nDie Werte liegen im gewohnten Bereich — der geplante Aufbau kann normal weiterlaufen.";
        }

        return $text;
    }

    /** @return array{recent: float, baseline: float, pct: float}|null */
    private function compare($all, $recent, string $field): ?array
    {
        $recentAvg   = $this->average($recent, $field);
        $baselineAvg = $this->average($all, $field);

        if ($recentAvg === null || $baselineAvg === null || $baselineAvg == 0.0) {
            return null;
        }

        return [
            'recent'   => round($recentAvg, 1),
            'baseline' => round($baselineAvg, 1),
            'pct'      => round((($recentAvg - $baselineAvg) / $baselineAvg) * 100, 1),
        ];
    }

    private function average($rows, string $field): ?float
    {
        $values = $rows->pluck($field)->filter(fn ($v) => $v !== null);

        return $values->isEmpty() ? null : (float) $values->avg();
    }

    private function deltaLabel(float $pct): string
    {
        if (abs($pct) < self::NOTABLE_PCT) {
            return 'im gewohnten Bereich';
        }

        return sprintf('%+.1f %% gegenüber der Grundlinie', $pct);
    }
}
