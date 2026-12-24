/**
 * Die Zeitachse einer Fahrt in Zone3 Ride: wo man gerade ist und was der
 * Trainer jetzt halten soll. Reine Rechnung, geprüft von
 * `scripts/check-ftms.mjs`. Die Abschnitte kommen vom Server
 * (`App\Services\Ride\RidePlan::segments()`), Leistung als Anteil der FTP.
 */

export const totalSeconds = (segments) => segments.reduce((sum, s) => sum + s.seconds, 0);

/**
 * Abschnitt zu einer gefahrenen Zeit (ohne Pausen).
 *
 * @returns {{ index: number, into: number, left: number, done: boolean }}
 */
export function locate(segments, seconds) {
    let start = 0;

    for (let index = 0; index < segments.length; index++) {
        const end = start + segments[index].seconds;
        if (seconds < end) {
            return { index, into: seconds - start, left: end - seconds, done: false };
        }
        start = end;
    }

    const last = Math.max(0, segments.length - 1);

    return { index: last, into: segments[last]?.seconds ?? 0, left: 0, done: true };
}

/** Anteil der FTP zu einer Zeit: Rampen laufen gleichmäßig von `from` nach `to`. */
export function shareAt(segments, seconds) {
    const { index, into } = locate(segments, seconds);
    const s = segments[index];
    if (!s) return 0;

    const t = s.seconds > 0 ? Math.min(1, into / s.seconds) : 1;

    return s.from + (s.to - s.from) * t;
}

/** Zielleistung in Watt, mit der Feinstellung des Fahrers (`bias`, 1 = wie geplant). */
export function targetAt(segments, seconds, ftp, bias = 1) {
    // Feste Watt (Rampentest) kennen keine Feinstellung.
    const fixed = segments[locate(segments, seconds).index]?.fixed;

    return Math.round(shareAt(segments, seconds) * ftp * (fixed ? 1 : bias));
}

/** Gefahrene Sekunden, bei denen ein Abschnitt beginnt. */
export function startOf(segments, index) {
    return segments.slice(0, index).reduce((sum, s) => sum + s.seconds, 0);
}
