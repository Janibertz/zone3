<?php

namespace App\Services\Run;

use App\Services\PaceFormat;

/**
 * Woher das Tempo eines Abschnitts stammt.
 *
 * Jeder Abschnitt aus dem Katalog trägt neben `pace_target` einen
 * `pace_key`: den Namen des Tempos in der Tabelle des Athleten
 * (`threshold`, `easy`, `interval` …) oder eine kleine Rechnung darauf
 * (`threshold+10`). Ändert sich die Schwelle, lässt sich so jeder Abschnitt
 * neu ausrechnen, ohne den Ablauf anzufassen — und ein Abschnitt ohne
 * Schlüssel (Wunsch-Tempo aus dem Coach-Chat, Builder-Workout, das
 * Renntempo der Woche) bleibt, wie er ist.
 *
 * Der Katalog ({@see RunWorkouts}) rechnet seine abgeleiteten Tempi über
 * {@see resolve()}; so gibt es für „10 s langsamer als die Schwelle" genau
 * eine Formel.
 */
final class PaceKeys
{
    /**
     * Ein Renntempo-Abschnitt auf der Rampe von der Form zum Ziel
     * (PlanContextBuilder::racePaceOn()). Die Tabelle kennt den Schlüssel
     * nicht, also folgt er keiner neuen Schwelle; nur eine neue Zielzeit
     * rechnet ihn nach ({@see RacePaceRefresh}). In `fixed` beim Bauen
     * heißt er: aus `target_pace` wird `race`, statt den Schlüssel zu nehmen.
     */
    public const RACE = 'race';

    /**
     * Das Tempo zu einem Schlüssel, oder null, wenn die Tabelle es nicht
     * hergibt.
     *
     *  - `threshold`            ein Eintrag der Tabelle
     *  - `threshold+10`, `threshold-8`  Sekunden je km langsamer bzw.
     *    schneller; schneller wird abgerundet (eine Vorgabe, siehe
     *    {@see PaceFormat::target()})
     *  - `interval.slow`        das langsame Ende eines Bereichs
     *  - `long~marathon`        die Mitte zwischen zwei Tempi
     *  - `easy>threshold:2:8`   Schritt 2 von 8 auf dem Weg vom ersten zum
     *    zweiten Tempo
     */
    public static function resolve(string $key, array $paces): ?string
    {
        if (preg_match('/^(\w+)>(\w+):(\d+):(\d+)$/', $key, $m)) {
            $from = self::mid($paces[$m[1]] ?? null);
            $to   = self::mid($paces[$m[2]] ?? null);
            $n    = (int) $m[4];
            if ($from === null || $to === null || $n < 2) {
                return null;
            }

            return PaceFormat::fromSeconds($from + ($to - $from) * (int) $m[3] / ($n - 1));
        }

        if (preg_match('/^(\w+)~(\w+)$/', $key, $m)) {
            $a = self::mid($paces[$m[1]] ?? null);
            $b = self::mid($paces[$m[2]] ?? null);

            return $a === null || $b === null ? null : PaceFormat::fromSeconds(($a + $b) / 2);
        }

        if (preg_match('/^(\w+)\.slow$/', $key, $m)) {
            $values = self::seconds($paces[$m[1]] ?? null);

            return $values ? PaceFormat::fromSeconds(max($values)) : null;
        }

        if (preg_match('/^(\w+)([+-])(\d+)$/', $key, $m)) {
            $base = self::mid($paces[$m[1]] ?? null);
            if ($base === null) {
                return null;
            }

            return $m[2] === '+'
                ? PaceFormat::fromSeconds($base + (int) $m[3])
                : PaceFormat::target($base - (int) $m[3]);
        }

        $pace = $paces[$key] ?? null;

        return is_string($pace) && $pace !== '' ? $pace : null;
    }

    /**
     * Die Einträge der Tabelle, von denen ein Schlüssel abhängt.
     *
     * @return list<string>
     */
    public static function bases(string $key): array
    {
        preg_match_all('/[a-z_]+/', preg_replace('/\.slow$/', '', $key), $m);

        return array_values(array_unique($m[0]));
    }

    /** Sekunden je km; bei einem Bereich die Mitte. */
    public static function mid(?string $pace): ?float
    {
        $values = self::seconds($pace);

        return $values ? array_sum($values) / count($values) : null;
    }

    /** @return list<int> */
    private static function seconds(?string $pace): array
    {
        if (! $pace || ! preg_match_all('/(\d+):(\d{2})/', $pace, $mm, PREG_SET_ORDER)) {
            return [];
        }

        return array_map(fn ($m) => (int) $m[1] * 60 + (int) $m[2], $mm);
    }

    /**
     * Den Schlüssel von Abschnitten nehmen, deren Tempo nicht aus der
     * Tabelle stammt — ein Wunsch des Athleten oder das Renntempo der Woche.
     *
     * @param  list<string>  $fixed  Einträge der Tabelle, die überschrieben wurden
     */
    public static function strip(array $steps, array $fixed): array
    {
        if ($fixed === []) {
            return $steps;
        }

        foreach ($steps as $i => $step) {
            $key = $step['pace_key'] ?? null;
            if ($key === 'target_pace' && in_array(self::RACE, $fixed, true)) {
                $steps[$i]['pace_key'] = self::RACE;
            } elseif ($key !== null && array_intersect(self::bases($key), $fixed)) {
                unset($steps[$i]['pace_key']);
            }
        }

        return $steps;
    }

    /**
     * Die Abschnitte mit einer neuen Tabelle neu ausrechnen. Der Ablauf
     * bleibt: ein Abschnitt nach Zeit behält seine Dauer, einer nach
     * Strecke seine Meter (dort folgt die geschätzte Dauer). Abschnitte
     * ohne Schlüssel bleiben, wie sie sind.
     *
     * @return array{0: array, 1: bool}  die Abschnitte, und ob sich etwas geändert hat
     */
    public static function repace(array $steps, array $paces): array
    {
        $changed = false;

        foreach ($steps as $i => $step) {
            $key = is_array($step) ? ($step['pace_key'] ?? null) : null;
            if (! is_string($key) || empty($step['pace_target'])) {
                continue;
            }

            $pace = self::resolve($key, $paces);
            if ($pace === null || $pace === $step['pace_target']) {
                continue;
            }

            $steps[$i]['pace_target'] = $pace;
            if (! empty($step['distance_m'])) {
                $steps[$i]['duration_min'] = round((float) $step['distance_m'] / 1000 * self::mid($pace) / 60, 2);
            }
            $changed = true;
        }

        return [$steps, $changed];
    }

    /**
     * Abschnitten ohne Schlüssel einen geben — für Einheiten, die gebaut
     * wurden, bevor es Schlüssel gab. Einen Schlüssel bekommt nur, was der
     * Katalog für diesen Baustein an einem Abschnitt derselben Art und Zone
     * genau so rechnen würde: Tempo, Art und Zone müssen stimmen, und es
     * darf dafür nur einen Schlüssel geben. Ein Wunsch-Tempo oder das
     * Renntempo der Woche bleibt ohne.
     *
     * @param  array  $fresh  derselbe Baustein, frisch aus dem Katalog gebaut (mit Schlüsseln)
     */
    public static function backfill(array $steps, array $fresh, array $paces): array
    {
        $known = [];
        foreach ($fresh as $step) {
            if (isset($step['pace_key'])) {
                $kind = ($step['type'] ?? '') . '|' . ($step['zone'] ?? '');
                // Der n-te von m Kilometern heißt je nach Länge anders —
                // dort zählt die Formel, nicht die Stelle.
                $known[$kind][preg_replace('/:\d+:\d+$/', '', $step['pace_key'])] = true;
            }
        }

        $ladder = array_values(array_filter($steps, fn ($s) => is_array($s) && ($s['type'] ?? '') === 'work'));

        foreach ($steps as $i => $step) {
            if (! is_array($step) || isset($step['pace_key']) || empty($step['pace_target'])) {
                continue;
            }

            $kind    = ($step['type'] ?? '') . '|' . ($step['zone'] ?? '');
            $matches = [];
            foreach (array_keys($known[$kind] ?? []) as $key) {
                if (str_contains($key, '>')) {
                    $n     = count($ladder);
                    $index = array_search($step, $ladder, true);
                    $key   = $index === false ? null : "{$key}:{$index}:{$n}";
                }
                if ($key !== null && self::resolve($key, $paces) === $step['pace_target']) {
                    $matches[$key] = true;
                }
            }

            // Zwei Schlüssel mit demselben Tempo (locker und lang liegen
            // dicht beieinander): dann lässt sich nicht sagen, welcher es war.
            if (count($matches) === 1) {
                $steps[$i]['pace_key'] = array_key_first($matches);
            }
        }

        return $steps;
    }
}
