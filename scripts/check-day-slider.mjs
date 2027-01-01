/**
 * Prüft die Regler je Tag aus `resources/js/Composables/useDaySliders.js`.
 *
 * Eine Zahl aus dem Profil, die keine Stufe ist, bleibt, wie sie ist: das
 * Onboarding rundete 75 still auf eine Stufe (01.01.2027). Läuft in der CI
 * neben `check-format.mjs`; lokal `node scripts/check-day-slider.mjs`.
 */
import assert from 'node:assert/strict';
import { STOPS, stopsFor, indexIn, dayLabel, longDayOf } from '../resources/js/Composables/useDaySliders.js';

// 75 bleibt 75: eigene Stufe zwischen 60 und 90.
const s75 = stopsFor(75);
assert.deepEqual(s75, [0, 30, 45, 60, 75, 90, 120, 180]);
assert.equal(s75[indexIn(s75, 75)], 75);

// Eine Stufe bringt keine zweite mit.
assert.deepEqual(stopsFor(60), STOPS);
assert.deepEqual(stopsFor(0), STOPS);

// 240 wird die letzte Stufe.
const s240 = stopsFor(240);
assert.equal(s240.at(-1), 240);
assert.equal(indexIn(s240, 240), s240.length - 1);

// 0 heißt frei.
assert.equal(indexIn(STOPS, 0), 0);
assert.equal(dayLabel(0), 'frei');
assert.equal(dayLabel(null), 'frei');

// Anzeige
assert.equal(dayLabel(45), '45 min');
assert.equal(dayLabel(60), '1 h');
assert.equal(dayLabel(120), '2 h');
assert.equal(dayLabel(90), '1,5 h');
assert.equal(dayLabel(75), '1:15 h');
assert.equal(dayLabel(135), '2:15 h');

// Der lange Tag: einziger längster ab 70 Minuten.
assert.equal(longDayOf([{ key: 'mo', minutes: 60 }, { key: 'sa', minutes: 90 }]), 'sa');
assert.equal(longDayOf([{ key: 'mo', minutes: 90 }, { key: 'sa', minutes: 90 }]), null, 'Gleichstand: kein langer Tag');
assert.equal(longDayOf([{ key: 'mo', minutes: 60 }, { key: 'sa', minutes: 45 }]), null, 'unter 70 Minuten');
assert.equal(longDayOf([{ key: 'mo', minutes: 120, available: false }, { key: 'sa', minutes: 90 }]), 'sa');

console.log('Regler je Tag: ok');
