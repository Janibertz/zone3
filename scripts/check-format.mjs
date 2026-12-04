/**
 * Prüft die Zahlen-Formatierer aus `resources/js/Composables/useFormat.js`.
 *
 * Ein Tempo wird einmal auf ganze Sekunden gerundet und dann geteilt. Fünf
 * Seiten hatten je einen eigenen Formatierer, der die Minute abschnitt und
 * die Sekunde für sich rundete — 359,6 s wurden „5:60“ (04.12.2026,
 * Plattform-Analyse B8). Die Werte hier sind genau die Grenzfälle.
 *
 * Läuft in der CI neben `check-bindings.mjs`; lokal `node scripts/check-format.mjs`.
 */
import assert from 'node:assert/strict';
import { clock, hours, hoursFromDecimal, pace, paceFromMinutes, paceFromSpeed, speedOf } from '../resources/js/Composables/useFormat.js';

// Sekunden je km
assert.equal(pace(359.6), '6:00');
assert.equal(pace(359.4), '5:59');
assert.equal(pace(275), '4:35');
assert.equal(pace(299.5), '5:00');
assert.equal(pace(0), null);
assert.equal(pace(null), null);

// Dezimalminuten (threshold_speed)
assert.equal(paceFromMinutes(5.5), '5:30');
assert.equal(paceFromMinutes(4.9999), '5:00');
assert.equal(paceFromMinutes(5.995), '6:00');
assert.equal(paceFromMinutes(4.3), '4:18');
assert.equal(paceFromMinutes(null), null);

// m/s
assert.equal(paceFromSpeed(1000 / 359.6), '6:00');
assert.equal(paceFromSpeed(0), null);
assert.equal(speedOf({ type: 'Run', average_speed: 1000 / 239.7 }).value, '4:00');

// Dezimalstunden (Schlaf)
assert.equal(hoursFromDecimal(7.995), '8:00');
assert.equal(hoursFromDecimal(7.5), '7:30');
assert.equal(hoursFromDecimal(0.99999), '1:00');
assert.equal(hoursFromDecimal(null), null);

// Uhr
assert.equal(clock(59.6), '1:00');
assert.equal(clock(3599.6), '1:00:00');
assert.equal(clock(2782), '46:22');
assert.deepEqual(hours(3570), { value: '1:00', unit: 'h' });

// Kein Ergebnis darf je „:60“ enthalten.
for (let s = 170; s <= 900; s += 0.1) {
    assert.ok(!pace(s).includes(':60'), `pace(${s})`);
    assert.ok(!paceFromMinutes(s / 60).includes(':60'), `paceFromMinutes(${s / 60})`);
}
for (let h = 0; h <= 12; h += 0.001) {
    assert.ok(!hoursFromDecimal(h).includes(':60'), `hoursFromDecimal(${h})`);
}

console.log('Formatierer in Ordnung.');
