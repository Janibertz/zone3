<?php

namespace App\Services;

/**
 * Eine Bestzeit, wie ein Mensch sie tippt (01.01.2027, Jan: bei 10 km „55“
 * getippt, zurück kam „Bitte die Zeit als h:mm:ss oder mm:ss eingeben“ —
 * „Das versteht ein User auch nicht.“).
 *
 * - Eine Zahl ohne Doppelpunkt sind Minuten: „55“ → 55:00, „105“ → 1:45:00.
 * - Vier Ziffern sind mm:ss („5545“ → 55:45), fünf oder sechs h:mm:ss.
 * - Punkt und Komma gelten wie ein Doppelpunkt (die Zahlentastatur am iPhone
 *   hat keinen Doppelpunkt).
 * - Zwei Teile sind mm:ss; beim Halbmarathon und Marathon ist „1:45“ eine
 *   Stunde und 45 Minuten, solange der erste Teil unter 10 liegt (niemand
 *   läuft einen Halbmarathon unter zehn Minuten); ebenso eine Zahl unter 10
 *   („4“ beim Marathon → 4:00:00).
 *
 * Dieselbe Regel steht im Browser in `raceTime()` aus `useFormat.js`;
 * `RaceTimeTest` prüft die Regel, `scripts/check-format.mjs` und
 * `OnboardingFourStepsTest` dieselben Fälle im Browser und am Endpunkt.
 */
class RaceTime
{
    /** Der eine Satz für eine Eingabe, die keine Zeit ist; gleich `RACE_TIME_HINT` in useFormat.js. */
    public const HINT = 'Tipp die Minuten, z. B. 55, oder 1:45:00.';

    private const HOURS_FIRST = ['half_marathon', 'marathon'];

    /** Die Zeit als „m:ss“ bzw. „h:mm:ss“, oder null, wenn die Eingabe keine Zeit ist. */
    public static function normalize(?string $input, ?string $distance = null): ?string
    {
        $seconds = self::seconds($input, $distance);

        return $seconds === null ? null : self::format($seconds);
    }

    public static function seconds(?string $input, ?string $distance = null): ?int
    {
        $text = str_replace(['.', ','], ':', trim((string) $input));
        if (! preg_match('/^\d+(:\d{1,2}){0,2}$/', $text)) {
            return null;
        }
        $parts = explode(':', $text);

        if (count($parts) === 1) {
            $digits = $parts[0];
            $len    = strlen($digits);
            if ($len <= 3) {
                // „4“ beim Marathon sind vier Stunden, nicht vier Minuten.
                $hours   = in_array($distance, self::HOURS_FIRST, true) && (int) $digits < 10;
                $seconds = (int) $digits * ($hours ? 3600 : 60);
            } elseif ($len === 4) {
                [$m, $s] = [(int) substr($digits, 0, 2), (int) substr($digits, 2)];
                if ($s >= 60) {
                    return null;
                }
                $seconds = $m * 60 + $s;
            } elseif ($len <= 6) {
                [$h, $m, $s] = [(int) substr($digits, 0, -4), (int) substr($digits, -4, 2), (int) substr($digits, -2)];
                if ($m >= 60 || $s >= 60) {
                    return null;
                }
                $seconds = $h * 3600 + $m * 60 + $s;
            } else {
                return null;
            }
        } elseif (count($parts) === 2) {
            [$a, $b] = array_map('intval', $parts);
            if ($b >= 60) {
                return null;
            }
            $seconds = in_array($distance, self::HOURS_FIRST, true) && $a < 10
                ? $a * 3600 + $b * 60
                : $a * 60 + $b;
        } else {
            [$h, $m, $s] = array_map('intval', $parts);
            if ($m >= 60 || $s >= 60) {
                return null;
            }
            $seconds = $h * 3600 + $m * 60 + $s;
        }

        return $seconds > 0 && $seconds < 86400 ? $seconds : null;
    }

    public static function format(int $seconds): string
    {
        $h = intdiv($seconds, 3600);
        $m = intdiv($seconds % 3600, 60);
        $s = $seconds % 60;

        return $h > 0 ? sprintf('%d:%02d:%02d', $h, $m, $s) : sprintf('%d:%02d', $m, $s);
    }
}
