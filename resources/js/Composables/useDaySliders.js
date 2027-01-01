import { usePreview } from './usePreview.js';
import { LONG_RUN_MINUTES } from './useOnboardingFeedback.js';

/**
 * Regler je Tag (seit 01.01.2027, nur in der Vorschau).
 *
 * Jan: „Was mir gar nicht gefällt ist die Verfügbarkeit pro Tag“, „Regler
 * auch in Spätere Wochen und der Sonntagsfrage“, „Regler im Profil ebenfalls,
 * dann ist es einheitlich.“ Die eine Stelle für die Stufen, die Anzeige und
 * den langen Tag; Onboarding, „Deine Woche“ und das Blatt einer Woche lesen
 * daraus. Die Zeile dazu ist `Components/Training/DaySliderRow.vue`.
 *
 * Läuft auch unter Node (`scripts/check-day-slider.mjs`), darum relative
 * Importe ohne `@/`.
 */

/** Die Stufen des Reglers: ganz links frei. */
export const STOPS = [0, 30, 45, 60, 90, 120, 180];

/**
 * Die Stufen für einen Tag: die festen plus die eigene Zahl des Tages, wenn
 * sie keine Stufe ist (75 aus dem Profil bleibt 75, nie gerundet).
 */
export function stopsFor(min) {
    const m = Math.round(Number(min) || 0);
    if (m <= 0 || STOPS.includes(m)) return STOPS;
    return [...STOPS, m].sort((a, b) => a - b);
}

/** Die Stelle einer Zahl unter den Stufen (die nächste, falls sie fehlt). */
export function indexIn(stops, min) {
    const m = Math.round(Number(min) || 0);
    const exact = stops.indexOf(m);
    if (exact >= 0) return exact;
    return stops.reduce((best, s, i) => (Math.abs(s - m) < Math.abs(stops[best] - m) ? i : best), 0);
}

/** „frei“, „45 min“, „2 h“, „1,5 h“, sonst „1:15 h“. */
export function dayLabel(min) {
    const m = Math.round(Number(min) || 0);
    if (m <= 0) return 'frei';
    if (m < 60) return `${m} min`;
    if (m % 60 === 0) return `${m / 60} h`;
    if (m % 30 === 0) return `${(m / 60).toLocaleString('de-DE')} h`;
    return `${Math.floor(m / 60)}:${String(m % 60).padStart(2, '0')} h`;
}

/**
 * Der lange Tag: der einzige längste Tag mit mindestens 70 Minuten
 * (`LONG_RUN_MINUTES`), sonst keiner. Dieselbe Regel wie im Onboarding.
 *
 * @param {Array<{key: string, minutes: number, available?: boolean}>} entries
 */
export function longDayOf(entries) {
    const open = entries.filter(e => (e.available ?? true) && (Number(e.minutes) || 0) > 0);
    const mins = open.map(e => Number(e.minutes) || 0);
    const top = Math.max(0, ...mins);
    if (top < LONG_RUN_MINUTES || mins.filter(m => m === top).length !== 1) return null;
    return open.find(e => (Number(e.minutes) || 0) === top).key;
}

/**
 * Der lange Lauf im Onboarding: der gewählte Tag wird der einzige längste
 * (kleinste Stufe ab 90 min über allen anderen; stehen andere Tage auf 3 h,
 * gehen sie auf 2 h). Gerechnet wird immer vom Stand vor der ersten Wahl
 * (`base`), nie von der letzten: wer umentscheidet, bekommt die Zeiten der
 * Regler zurück (01.01.2027). Ist der Tag dort schon der längste, bleibt
 * alles, wie es war. `base` bleibt unberührt.
 *
 * @param {Object<string, number>} base  Wochentag → Minuten (0 = frei)
 * @param {string} key                   der gewählte Tag
 * @returns {Object<string, number>}
 */
export function placeLongDay(base, key) {
    const out = { ...base };
    const entries = Object.entries(base).map(([k, minutes]) => ({ key: k, minutes }));
    if (longDayOf(entries) === key) return out;

    const others = entries.filter(e => e.key !== key && (Number(e.minutes) || 0) > 0);
    let topOther = Math.max(0, ...others.map(e => Number(e.minutes) || 0));
    if (topOther >= 180) {
        for (const e of others) if (out[e.key] > 120) out[e.key] = 120;
        topOther = 120;
    }
    out[key] = STOPS.find(s => s >= 90 && s > topOther) ?? 180;
    return out;
}

/**
 * Die eine Abfrage der Vorschau für die Regler in „Deine Woche“ und im Blatt
 * einer Woche. Kein Design, darum `usePreview()` und nicht `useBold()`: es
 * bleibt auch nach dem großen Update nur für Konten mit Vorschau.
 */
export function useSliderWeek() {
    return usePreview();
}
