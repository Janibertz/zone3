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
import { clock, hours, paceTicks, secondsSpan, hoursFromDecimal, keepUnits, pace, paceFromMinutes, paceFromSpeed, speedOf } from '../resources/js/Composables/useFormat.js';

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


// Zahl und Einheit bleiben zusammen (geschütztes Leerzeichen, 30.12.2026)
const NB = '\u00A0';
assert.equal(keepUnits('Schwelle 3 × 10 min'), `Schwelle 3${NB}×${NB}10${NB}min`);
assert.equal(keepUnits('Schwelle 3 × 10 min · 11 km'), `Schwelle 3${NB}×${NB}10${NB}min · 11${NB}km`);
assert.equal(keepUnits('8 × 400 m'), `8${NB}×${NB}400${NB}m`);
assert.equal(keepUnits('Locker 45 min.'), `Locker 45${NB}min.`);
assert.equal(keepUnits('10,5 km locker'), `10,5${NB}km locker`);
// Kein Einheitenzeichen: ein Wort, das nur so anfängt, und Text ohne Zahl.
assert.equal(keepUnits('3 Minuten'), '3 Minuten');
assert.equal(keepUnits('5 Mal um den See'), '5 Mal um den See');
assert.equal(keepUnits('4x4 min'), `4x4${NB}min`);
assert.equal(keepUnits('Locker am Kanal'), 'Locker am Kanal');
assert.equal(keepUnits('Schwelle 4:16 /km'), `Schwelle 4:16${NB}/km`);
assert.equal(keepUnits('Tempo 1:52 /100 m'), `Tempo 1:52${NB}/100${NB}m`);
assert.equal(keepUnits(null), '');
assert.equal(keepUnits(''), '');

console.log('Formatierer in Ordnung.');

// Abstand (Veränderung der Schwelle)
assert.equal(secondsSpan(18), '18 s');
assert.equal(secondsSpan(-18), '18 s');
assert.equal(secondsSpan(59.6), '1:00 min');
assert.equal(secondsSpan(126), '2:06 min');
assert.equal(secondsSpan(null), null);

// Achse der Schwelle: drei bis fünf Beschriftungen, egal wie groß die Spanne
for (const [lo, hi] of [[281, 295], [475, 609], [285, 291], [240, 250], [200, 800], [301, 802], [478, 594]]) {
    const t = paceTicks(lo, hi);
    assert.ok(t.length >= 2 && t.length <= 5, `paceTicks(${lo}, ${hi}) gibt ${t.length}`);
    assert.ok(t[0] <= lo && t.at(-1) >= hi, `paceTicks(${lo}, ${hi}) deckt die Werte nicht ab`);
}
// Jede Spanne bis 30 min: 2 bis 5 Marken, Werte immer auf der Achse (30.12.2026: bei 8–10 min stand die Achse zu 102 Linien übereinander).
for (let lo = 150; lo < 900; lo += 7) {
    for (let w = 1; w < 1200; w += 13) {
        const t = paceTicks(lo, lo + w);
        assert.ok(t.length >= 2 && t.length <= 5 && t[0] <= lo && t.at(-1) >= lo + w, `paceTicks(${lo}, ${lo + w})`);
    }
}

// Bestzeit im Onboarding (01.01.2027, Jan: „55“ bei 10 km wurde abgelehnt).
// Eine Zahl ohne Doppelpunkt sind Minuten; beim Halbmarathon und Marathon ist
// „1:45“ eine Stunde und 45 Minuten. Dieselbe Regel steht in PHP
// (`App\Services\RaceTime::normalize()`), die Fälle hier wie in OnboardingFourStepsTest.
const { raceTime, raceTimeInput, markRaceTimeAuto, RACE_TIME_HINT } = await import('../resources/js/Composables/useFormat.js');
const typed = (value) => { const target = { value }; return { out: raceTimeInput({ target }), shown: target.value }; };
for (const [distance, input, meant] of [
    ['10km', '55', '55:00'], ['10km', ' 55 ', '55:00'], ['5km', '25', '25:00'], ['5km', '9', '9:00'],
    ['half_marathon', '105', '1:45:00'], ['half_marathon', '1:45', '1:45:00'], ['half_marathon', '1:45:00', '1:45:00'],
    ['marathon', '4', '4:00:00'], ['marathon', '240', '4:00:00'], ['marathon', '3.45', '3:45:00'],
    ['10km', '5545', '55:45'], ['half_marathon', '14500', '1:45:00'], ['5km', '24.30', '24:30'], ['5km', '24,30', '24:30'],
    ['10km', '52:00', '52:00'], ['10km', '0:52:00', '52:00'], ['5km', '1:45', '1:45'],
]) {
    assert.equal(raceTime(input, distance), meant, `raceTime(${JSON.stringify(input)}, ${distance})`);
    assert.equal(raceTime(meant, distance), meant, `raceTime(${meant}, ${distance}) zweimal`);
}
for (const bad of ['', 'schnell', '55:75', '1:75:00', '0', '1:2:3:4', ':', '1234567']) assert.equal(raceTime(bad, '10km'), null, `raceTime(${JSON.stringify(bad)})`);
// Beim Tippen: bis drei Ziffern bleibt die Zahl stehen (Minuten), ab vier setzt das Feld die Doppelpunkte.
assert.equal(typed('55').shown, '55');
assert.equal(typed('105').shown, '105');
assert.equal(typed('5545').shown, '55:45');
assert.equal(typed('14500').shown, '1:45:00');
assert.equal(typed('1:45').shown, '1:45');
assert.equal(typed('1.45').shown, '1:45');
// Löschen: ein Doppelpunkt, den das Feld gesetzt hat, geht mit (Prüfer,
// 01.01.2027: „10:55“, eine Ziffer weg, blieb „10:5“); ein eigener bleibt.
{
    const target = { value: '', dataset: {} };
    const type = (value, inputType = 'insertText', data = null) => { target.value = value; return raceTimeInput({ target, inputType, data }); };
    type('1055');
    assert.equal(target.value, '10:55');
    // Ziffer für Ziffer: die gesetzten Doppelpunkte wandern mit.
    const seq = { value: '', dataset: {} };
    for (const ch of '14500') { seq.value += ch; raceTimeInput({ target: seq, inputType: 'insertText', data: ch }); }
    assert.equal(seq.value, '1:45:00');
    assert.equal(type('10:5', 'deleteContentBackward'), '105');
    const own = { value: '', dataset: {} };
    const typeOwn = (value, inputType = 'insertText', data = null) => { own.value = value; return raceTimeInput({ target: own, inputType, data }); };
    typeOwn('1', 'insertText', '1'); typeOwn('1:', 'insertText', ':'); typeOwn('1:4', 'insertText', '4'); typeOwn('1:45', 'insertText', '5');
    assert.equal(typeOwn('1:4', 'deleteContentBackward'), '1:4');
}
// Eine Vorgabe des Programms (Rechner auf der Startseite: „1:02:00“) zählt wie
// selbst gesetzt: eine Ziffer dazu oder weg ergibt eine lesbare Zeit (Prüfer,
// 01.01.2027: „1:02:005“, gelöscht „1:02“ = 62 s).
{
    const field = { value: '1:02:00', dataset: {} };
    markRaceTimeAuto(field);
    assert.equal(field.dataset.raceAuto, '1');
    const more = { value: '1:02:005', dataset: { ...field.dataset } };
    raceTimeInput({ target: more, inputType: 'insertText', data: '5' });
    assert.equal(more.value, '10:20:05', 'Vorgabe + Ziffer');
    assert.equal(raceTime(more.value, '10km'), '10:20:05');
    const less = { value: '1:02:0', dataset: { raceAuto: '1' } };
    raceTimeInput({ target: less, inputType: 'deleteContentBackward' });
    assert.equal(less.value, '10:20', 'Vorgabe − Ziffer');
    assert.equal(raceTime(less.value, '10km'), '10:20');
    assert.doesNotMatch(less.value, /^\d:\d\d$/, 'nicht als Sekunden-Uhr „1:02“');
}
// Mitten in der Zeit ändern: der Wert bleibt, wie der Browser ihn hat (Prüfer,
// 01.01.2027: aus „2:05:00“ die 0 löschen ergab „25:00“).
{
    const mid = { value: '2:5:00', selectionStart: 2, dataset: { raceAuto: '1' } };
    assert.equal(raceTimeInput({ target: mid, inputType: 'deleteContentBackward' }), '2:5:00');
    assert.equal(mid.value, '2:5:00');
    Object.assign(mid, { value: '2:15:00', selectionStart: 3 });
    assert.equal(raceTimeInput({ target: mid, inputType: 'insertText', data: '1' }), '2:15:00');
    assert.equal(raceTime(mid.value, 'half_marathon'), '2:15:00');
    // Am Ende formatiert das Feld weiter.
    const end = { value: '1:02:005', selectionStart: 8, dataset: { raceAuto: '1' } };
    raceTimeInput({ target: end, inputType: 'insertText', data: '5' });
    assert.equal(end.value, '10:20:05');
    // Mitten im Feld: Buchstaben und Überlanges fallen weg, der Cursor bleibt.
    const caret = { value: '2:x05:00', selectionStart: 3, dataset: { raceAuto: '1' }, setSelectionRange(a) { this.at = a; } };
    assert.equal(raceTimeInput({ target: caret, inputType: 'insertText', data: 'x' }), '2:05:00');
    assert.equal(caret.value, '2:05:00');
    assert.equal(caret.at, 2);
    const long = { value: '1234:05:00', selectionStart: 4, dataset: {}, setSelectionRange() {} };
    raceTimeInput({ target: long, inputType: 'insertText', data: '4' });
    assert.ok(long.value.length <= 8, `höchstens 8 Zeichen, war ${long.value}`);
}
// Dasselbe für die Uhr-Felder (Schwelle unter Ich → Laufen, Live-Verfolgung).
{
    const { clockInput } = await import('../resources/js/Composables/useFormat.js');
    const caret = { value: '4:a30', selectionStart: 3, setSelectionRange(a) { this.at = a; } };
    assert.equal(clockInput({ target: caret }), '4:30');
    assert.equal(caret.at, 1);
    // Eine Ziffer nach dem Doppelpunkt: wieder eine gültige Uhr, nicht „5:130“.
    const more = { value: '5:130', selectionStart: 3, setSelectionRange(a) { this.at = a; } };
    assert.equal(clockInput({ target: more }), '51:30');
    // Doppelpunkt gelöscht: er kommt zurück (die iPhone-Tastatur hat keinen).
    const colon = { value: '430', selectionStart: 1, setSelectionRange(a) { this.at = a; } };
    assert.equal(clockInput({ target: colon }), '4:30');
    assert.equal(colon.at, 1);
    const long = { value: '45:300', selectionStart: 3, setSelectionRange() {} };
    assert.equal(clockInput({ target: long }), '45:30');
    const end = { value: '530', selectionStart: 3 };
    assert.equal(clockInput({ target: end }), '5:30');
}
// Einfügen behält die Trenner, auch in einem Feld mit gesetzten Doppelpunkten.
for (const inputType of ['insertFromPaste', 'insertReplacementText']) {
    const pasted = { value: '1.45', dataset: { raceAuto: '1' } };
    raceTimeInput({ target: pasted, inputType });
    assert.equal(pasted.value, '1:45', inputType);
    assert.equal(raceTime(pasted.value, 'half_marathon'), '1:45:00', `${inputType} beim Halbmarathon`);
}
// Ein Satz für eine Eingabe, die keine Zeit ist, im Browser wie am Server.
{
    const { readFileSync } = await import('node:fs');
    const php = readFileSync(new URL('../app/Services/RaceTime.php', import.meta.url), 'utf8');
    assert.ok(php.includes(`HINT = '${RACE_TIME_HINT}'`), 'RaceTime::HINT gleich RACE_TIME_HINT');
}
console.log('raceTime ok');
