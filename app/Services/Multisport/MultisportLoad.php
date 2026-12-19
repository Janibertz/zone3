<?php

namespace App\Services\Multisport;

/**
 * Belastungsgrenzen über alle Sportarten (Paket T0).
 *
 * - **80/20 über Sportarten:** höchstens 20 % der Ausdauerminuten
 *   (Schwimmen, Rad, Laufen) sind hart — dieselbe Grenze wie
 *   `WeeklyPatternService::HARD_SHARE` beim Laufen, nur über alle drei
 *   gezählt. Kraft zählt nicht mit.
 * - **TSS-Deckel:** die Fitness (CTL) soll je Woche höchstens um
 *   `CTL_RAMP_PER_WEEK` Punkte steigen. Mit der 42-Tage-Konstante ergibt
 *   das als Wochensumme `7 × CTL + 42 × Anstieg` (für die Steigerung gilt
 *   CTL_neu ≈ CTL + 7 × (TSS_Tag − CTL) / 42). Ohne Verlauf (CTL 0) sind
 *   das 210 Punkte, etwa dreieinhalb lockere Stunden.
 */
final class MultisportLoad
{
    public const HARD_SHARE = 0.20;

    public const CTL_RAMP_PER_WEEK = 5;

    /** Höchstens so viele harte Minuten trägt die Woche. */
    public static function hardMinutesCap(int $swimMin, int $bikeMin, int $runMin): int
    {
        return (int) floor(($swimMin + $bikeMin + $runMin) * self::HARD_SHARE);
    }

    /** Höchstens so viel TSS in der Woche bei dieser Fitness. */
    public static function weeklyTssCap(?float $ctl): int
    {
        $ctl = max(0.0, (float) $ctl);

        return (int) round(7 * $ctl + 42 * self::CTL_RAMP_PER_WEEK);
    }
}
