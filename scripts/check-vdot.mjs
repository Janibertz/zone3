/**
 * Prüft den VDOT-Rechner im Browser (`resources/js/Composables/useVdot.js`)
 * gegen die Werte aus PHP (`App\Services\Vdot`, `RacePredictionService::forVdot`,
 * `PaceFormat::target`). Der Rechner auf der Startseite und die App sollen für
 * dieselbe Bestzeit dieselbe Prognose nennen, auf die Sekunde.
 *
 * Die Zahlen unten sind mit PHP erzeugt (31.12.2026):
 *   Vdot::raceSeconds($vdot, $meter) gerundet, Vdot::fromPerformance() auf
 *   sechs Stellen, PaceFormat::target(). Ändert sich die Formel in PHP, hier
 *   neu erzeugen.
 *
 * Läuft in der CI neben `check-format.mjs`; lokal `node scripts/check-vdot.mjs`.
 */
import assert from 'node:assert/strict';
import {
    DISTANCES, VDOT_MIN, VDOT_MAX, vdotFromPerformance, raceSeconds, predict, targetPace, plausible,
} from '../resources/js/Composables/useVdot.js';
import { clock, pace } from '../resources/js/Composables/useFormat.js';

// Vdot::raceSeconds(), gerundet wie RacePredictionService::format().
const TABLE = [
    [20, 2559, 5334, 11712, 23735], [25, 2139, 4455, 9834, 20054], [30, 1841, 3829, 8477, 17389],
    [35, 1619, 3362, 7453, 15366], [38.5, 1494, 3100, 6874, 14217], [40, 1446, 3001, 6654, 13777],
    [42.3, 1379, 2861, 6343, 13155], [45, 1309, 2713, 6014, 12496], [47.7, 1245, 2582, 5719, 11901],
    [50, 1196, 2480, 5491, 11440], [52.5, 1147, 2378, 5264, 10979], [55, 1102, 2286, 5056, 10555],
    [60, 1023, 2122, 4689, 9802], [65, 955, 1982, 4374, 9155], [70, 896, 1861, 4103, 8593],
    [75, 844, 1755, 3866, 8099], [80, 798, 1662, 3657, 7663], [85, 757, 1579, 3471, 7275],
];
const KEYS = ['5km', '10km', 'half_marathon', 'marathon'];

// Die Distanzen wie RacePredictionService::ANCHORS.
assert.deepEqual(DISTANCES.map((d) => [d.key, d.km]), [['5km', 5], ['10km', 10], ['half_marathon', 21.0975], ['marathon', 42.195]]);
assert.equal(VDOT_MIN, 20);
assert.equal(VDOT_MAX, 85);

for (const [vdot, ...seconds] of TABLE) {
    KEYS.forEach((key, i) => {
        const km = DISTANCES.find((d) => d.key === key).km;
        assert.equal(Math.round(raceSeconds(vdot, km * 1000)), seconds[i], `VDOT ${vdot}, ${key}`);
        assert.equal(predict(vdot, key).total_sec, seconds[i], `predict ${vdot}, ${key}`);
    });
}

// Vdot::fromPerformance(), sechs Stellen.
for (const [m, s, v] of [
    [5000, 1600, 35.48414], [10000, 3000, 40.01205], [10000, 3370, 34.900472],
    [21097.5, 7200, 36.459159], [42195, 14400, 37.904316], [5000, 1200, 49.806233],
]) {
    assert.equal(Math.round(vdotFromPerformance(m, s) * 1e6) / 1e6, v, `VDOT aus ${m} m in ${s} s`);
}
assert.equal(vdotFromPerformance(0, 100), null);
assert.equal(vdotFromPerformance(5000, 0), null);

// Prognose Halbmarathon wie im Mockup und in der App (forVdot: Zeit, Pace gerundet).
const hm = (m, s) => predict(vdotFromPerformance(m, s), 'half_marathon');
assert.equal(clock(hm(5000, 1600).total_sec), '2:02:47');
assert.equal(pace(hm(5000, 1600).pace_sec), '5:49');
assert.equal(clock(hm(10000, 3370).total_sec), '2:04:31');
assert.equal(pace(hm(10000, 3370).pace_sec), '5:54');
assert.equal(clock(hm(10000, 3000).total_sec), '1:50:52');
assert.equal(pace(hm(10000, 3000).pace_sec), '5:15');
assert.equal(clock(hm(42195, 14400).total_sec), '1:56:06');

// Zielpace abgerundet wie PaceFormat::target (ein Ziel weist an).
assert.equal(pace(targetPace(7199, 21.0975)), '5:41');
assert.equal(pace(targetPace(7200, 21.0975)), '5:41');
assert.equal(pace(targetPace(6000, 21.0975)), '4:44');
assert.equal(pace(targetPace(5400, 21.0975)), '4:15');

// Nur VDOT 20–85 gilt, sonst Hinweis statt Ergebnis.
assert.equal(plausible(vdotFromPerformance(5000, 1600)), true);
assert.equal(plausible(vdotFromPerformance(5000, 300)), false);   // 5 km in 5 min
assert.equal(plausible(vdotFromPerformance(42195, 60)), false);
assert.equal(plausible(vdotFromPerformance(5000, 3 * 3600)), false);
assert.equal(plausible(null), false);

console.log('VDOT-Rechner stimmt mit PHP überein.');
