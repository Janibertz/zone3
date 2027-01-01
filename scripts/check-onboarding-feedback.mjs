/**
 * Prüft die Sätze aus `resources/js/Composables/useOnboardingFeedback.js`
 * gegen das, was `WeeklyPatternService` wirklich tut.
 *
 * Einsteiger laufen vier Wochen locker, ein fester harter Termin bleibt aber
 * hart (`StartingVolumeTest::test_a_starter_keeps_a_hard_fixed_appointment`).
 * Der Satz versprach „nur locker“, während der Balken des Termins rot war
 * (01.01.2027). Läuft in der CI; lokal `node scripts/check-onboarding-feedback.mjs`.
 */
import assert from 'node:assert/strict';
import { availabilityFeedback } from '../resources/js/Composables/useOnboardingFeedback.js';

const days = [
    { key: 'monday', full: 'Montag' }, { key: 'tuesday', full: 'Dienstag' }, { key: 'wednesday', full: 'Mittwoch' },
    { key: 'thursday', full: 'Donnerstag' }, { key: 'friday', full: 'Freitag' }, { key: 'saturday', full: 'Samstag' },
    { key: 'sunday', full: 'Sonntag' },
];
const grid = (minutes, extra = {}) => Object.fromEntries(days.map(d => [d.key, {
    available: (minutes[d.key] ?? 0) > 0, duration_min: minutes[d.key] ?? 0, ...(extra[d.key] ?? {}),
}]));

// Einsteiger ohne Termin: nur locker.
const plain = availabilityFeedback(grid({ monday: 60, wednesday: 60, friday: 60, saturday: 90 }), days, 'upto10');
assert.match(plain, /nur locker/);
assert.doesNotMatch(plain, /Termin/);

// Einsteiger mit Intervallen im Laufclub am Dienstag: der Termin bleibt hart.
const club = availabilityFeedback(
    grid({ tuesday: 60, wednesday: 60, friday: 60, saturday: 90 }, { tuesday: { fixed: { type: 'interval', label: 'Laufclub' } } }),
    days, 'none',
);
assert.match(club, /außer deinem Termin am Dienstag/, club);
assert.doesNotMatch(club, /der Rest ist locker/);

// Mit fünf Tagen: kein „der Rest ist locker“, das den Termin verschweigt.
const five = availabilityFeedback(
    grid({ monday: 45, tuesday: 60, wednesday: 45, friday: 45, saturday: 90 }, { tuesday: { fixed: { type: 'tempo_run', label: '' } } }),
    days, 'upto10',
);
assert.match(five, /außer deinem Termin am Dienstag/, five);
assert.doesNotMatch(five, /der Rest ist locker/, five);

// Ein lockerer Termin ist keine Ausnahme.
const easy = availabilityFeedback(
    grid({ tuesday: 60, wednesday: 60, friday: 60, saturday: 90 }, { tuesday: { fixed: { type: 'easy_run', label: '' } } }),
    days, 'none',
);
assert.doesNotMatch(easy, /außer/);

// Ein gesperrter Tag mit altem Termin zählt nicht.
const off = availabilityFeedback(
    grid({ wednesday: 60, friday: 60, saturday: 90 }, { tuesday: { fixed: { type: 'interval', label: '' } } }),
    days, 'none',
);
assert.doesNotMatch(off, /außer/);

console.log('Onboarding-Sätze: ok');
