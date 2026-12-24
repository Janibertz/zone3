/**
 * Prüft die Bluetooth-Übersetzung von Zone3 Ride (`resources/js/ride/ftms.js`)
 * und die Zeitachse (`resources/js/ride/timeline.js`) an festen Bytes.
 *
 * Läuft in der CI neben `check-format.mjs`; lokal `node scripts/check-ftms.mjs`.
 */
import assert from 'node:assert/strict';
import {
    parseControlResponse, parseCyclingPower, parseHeartRate, parseIndoorBikeData, parsePowerRange,
    requestControl, setSimulation, setTargetPower, start, stop,
} from '../resources/js/ride/ftms.js';
import { locate, startOf, targetAt, totalSeconds } from '../resources/js/ride/timeline.js';

const bytes = (...b) => new DataView(Uint8Array.from(b).buffer);

// Indoor Bike Data: Geschwindigkeit (Bit 0 = 0), Kadenz (Bit 2), Leistung (Bit 6).
// 30,00 km/h = 3000 → B8 0B; 90 U/min = 180 → B4 00; 245 W → F5 00.
let d = parseIndoorBikeData(bytes(0x44, 0x00, 0xb8, 0x0b, 0xb4, 0x00, 0xf5, 0x00));
assert.equal(Math.round(d.speed * 3.6 * 100) / 100, 30);
assert.equal(d.cadence, 90);
assert.equal(d.power, 245);
assert.equal(d.heartRate, undefined);

// Alle Felder davor gesetzt: Ø-Tempo, Ø-Kadenz, Distanz (3 Byte), Widerstand,
// Leistung, Ø-Leistung, Energie (5 Byte), Puls.
d = parseIndoorBikeData(bytes(
    0xfe, 0x03,
    0xb8, 0x0b, // Tempo
    0x00, 0x00, // Ø-Tempo
    0xaa, 0x00, // Kadenz 85
    0x00, 0x00, // Ø-Kadenz
    0x10, 0x27, 0x00, // 10.000 m
    0x05, 0x00, // Widerstand
    0x2c, 0x01, // 300 W
    0x00, 0x00, // Ø-Leistung
    0x00, 0x00, 0x00, 0x00, 0x00, // Energie
    0x96, // Puls 150
));
assert.equal(d.cadence, 85);
assert.equal(d.distance, 10000);
assert.equal(d.power, 300);
assert.equal(d.heartRate, 150);

// „More Data“ (Bit 0 = 1): keine Geschwindigkeit, die Leistung steht vorn.
d = parseIndoorBikeData(bytes(0x41, 0x00, 0x64, 0x00));
assert.equal(d.speed, undefined);
assert.equal(d.power, 100);

// Negative Leistung (sint16) und abgeschnittene Pakete werfen nicht.
assert.equal(parseIndoorBikeData(bytes(0x41, 0x00, 0xff, 0xff)).power, -1);
assert.deepEqual(parseIndoorBikeData(bytes(0x44, 0x00, 0xb8)), {});
assert.deepEqual(parseIndoorBikeData(bytes(0x44)), {});

// Ein Uint8Array mit Versatz im Puffer (so liefert es manche Brücke).
const padded = Uint8Array.from([9, 9, 0x41, 0x00, 0x64, 0x00]).subarray(2);
assert.equal(parseIndoorBikeData(padded).power, 100);

// Puls: 8 Bit und 16 Bit, 0 heißt kein Kontakt.
assert.equal(parseHeartRate(bytes(0x00, 0x8c)), 140);
assert.equal(parseHeartRate(bytes(0x01, 0x2c, 0x01)), 300);
assert.equal(parseHeartRate(bytes(0x16, 0x48, 0x20, 0x03)), 72);
assert.equal(parseHeartRate(bytes(0x00, 0x00)), null);
assert.equal(parseHeartRate(bytes(0x00)), null);

assert.equal(parseCyclingPower(bytes(0x00, 0x00, 0xfa, 0x00)), 250);
assert.deepEqual(parsePowerRange(bytes(0x00, 0x00, 0xd0, 0x07, 0x01, 0x00)), { min: 0, max: 2000, step: 1 });

assert.deepEqual(parseControlResponse(bytes(0x80, 0x05, 0x01)), { op: 5, result: 'ok' });
assert.deepEqual(parseControlResponse(bytes(0x80, 0x00, 0x05)), { op: 0, result: 'not_permitted' });
assert.equal(parseControlResponse(bytes(0x05, 0x00, 0x01)), null);

// Befehle
assert.deepEqual([...requestControl()], [0x00]);
assert.deepEqual([...start()], [0x07]);
assert.deepEqual([...stop()], [0x08, 0x01]);
assert.deepEqual([...stop(true)], [0x08, 0x02]);
assert.deepEqual([...setTargetPower(245)], [0x05, 0xf5, 0x00]);
assert.deepEqual([...setTargetPower(224.6)], [0x05, 0xe1, 0x00]);
assert.deepEqual([...setTargetPower(-20)], [0x05, 0x00, 0x00]);
// Flach, kein Wind, Crr 0,004 → 40, Cw 0,51 → 51.
assert.deepEqual([...setSimulation()], [0x11, 0x00, 0x00, 0x00, 0x00, 0x28, 0x33]);
// 2,5 % Steigung → 250 → FA 00; −1 % → −100 → 9C FF.
assert.deepEqual([...setSimulation({ grade: 2.5 })].slice(3, 5), [0xfa, 0x00]);
assert.deepEqual([...setSimulation({ grade: -1 })].slice(3, 5), [0x9c, 0xff]);

// Zeitachse: Einfahren als Rampe, ein Block, Ausfahren fallend.
const segments = [
    { i: 0, kind: 'warmup', seconds: 120, from: 0.5, to: 0.7 },
    { i: 1, kind: 'work', seconds: 180, from: 0.9, to: 0.9 },
    { i: 2, kind: 'cooldown', seconds: 60, from: 0.6, to: 0.45 },
];
assert.equal(totalSeconds(segments), 360);
assert.deepEqual(locate(segments, 0), { index: 0, into: 0, left: 120, done: false });
assert.deepEqual(locate(segments, 119.5), { index: 0, into: 119.5, left: 0.5, done: false });
assert.deepEqual(locate(segments, 120), { index: 1, into: 0, left: 180, done: false });
assert.deepEqual(locate(segments, 359), { index: 2, into: 59, left: 1, done: false });
assert.equal(locate(segments, 360).done, true);
assert.equal(locate(segments, 9999).index, 2);

// Ziel in Watt: Rampe in der Mitte = 60 % von 250 = 150 W.
assert.equal(targetAt(segments, 60, 250), 150);
assert.equal(targetAt(segments, 0, 250), 125);
assert.equal(targetAt(segments, 200, 250), 225);
// Mit +5 % auf alles.
assert.equal(targetAt(segments, 200, 250, 1.05), 236);
// Ausfahren fällt.
assert.equal(targetAt(segments, 330, 250), 131);

// Feste Watt (Rampentest): die Feinstellung greift nicht.
const ramp = [
    { seconds: 300, from: 0.4, to: 0.4 },
    { seconds: 60, from: 0.5, to: 0.5, fixed: true },
    { seconds: 60, from: 0.6, to: 0.6, fixed: true },
];
assert.equal(targetAt(ramp, 310, 200, 1.1), 100);
assert.equal(targetAt(ramp, 10, 200, 1.1), 88);
assert.equal(startOf(ramp, 2), 360);
assert.equal(startOf(ramp, 0), 0);

console.log('check-ftms: ok');
