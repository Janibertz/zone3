/**
 * Jack Daniels' VDOT im Browser: dieselbe Rechnung wie `App\Services\Vdot`
 * und `RacePredictionService::forVdot()` (Daniels/Gilbert).
 *
 * Die eine Stelle im Frontend, die aus einer Bestzeit eine Prognose macht
 * (Rechner auf der Startseite, Jan 31.12.2026). Sie speichert nichts und
 * fragt keinen Server. Ändert sich die Formel in PHP, ändert sie sich hier,
 * und `scripts/check-vdot.mjs` bekommt neue Werte aus PHP.
 */

/** Wie RacePredictionService::ANCHORS. */
export const DISTANCES = [
    { key: '5km', km: 5, label: '5 km', short: '5 km' },
    { key: '10km', km: 10, label: '10 km', short: '10 km' },
    { key: 'half_marathon', km: 21.0975, label: 'Halbmarathon', short: 'HM' },
    { key: 'marathon', km: 42.195, label: 'Marathon', short: 'Marathon' },
];

/** Außerhalb davon ist die Eingabe kein Lauf, den die Formel beschreibt. */
export const VDOT_MIN = 20;
export const VDOT_MAX = 85;

function vo2(metersPerMinute) {
    return -4.6 + 0.182258 * metersPerMinute + 0.000104 * metersPerMinute ** 2;
}

function fractionSustained(minutes) {
    return 0.8 + 0.1894393 * Math.exp(-0.012778 * minutes) + 0.2989558 * Math.exp(-0.1932605 * minutes);
}

/** VDOT aus einer Leistung: Strecke in Metern, Zeit in Sekunden (Vdot::fromPerformance). */
export function vdotFromPerformance(meters, seconds) {
    if (!(meters > 0) || !(seconds > 0)) return null;
    const minutes = seconds / 60;
    return vo2(meters / minutes) / fractionSustained(minutes);
}

/** Die Zeit in Sekunden, die diese Form über eine Strecke hergibt (Vdot::raceSeconds, Bisektion). */
export function raceSeconds(vdot, meters) {
    let lo = 60;
    let hi = 60 * 60 * 30;
    for (let i = 0; i < 60; i++) {
        const mid = (lo + hi) / 2;
        if (vdotFromPerformance(meters, mid) > vdot) lo = mid;
        else hi = mid;
    }
    return (lo + hi) / 2;
}

/** Wie RacePredictionService::forVdot(): Gesamtzeit auf ganze Sekunden, Pace daraus. */
export function predict(vdot, key) {
    const km = DISTANCES.find((d) => d.key === key)?.km;
    if (!km || !(vdot > 0)) return null;
    const total = Math.round(raceSeconds(vdot, km * 1000));
    return { total_sec: total, pace_sec: total / km };
}

/** Sekunden je km für ein Ziel, abgerundet wie PaceFormat::target (3:30 Marathon → 4:58, nicht 4:59). */
export function targetPace(totalSeconds, km) {
    return totalSeconds > 0 && km > 0 ? Math.floor(totalSeconds / km) : null;
}

/** Trägt die Formel diese Leistung? */
export function plausible(vdot) {
    return vdot != null && Number.isFinite(vdot) && vdot >= VDOT_MIN && vdot <= VDOT_MAX;
}
