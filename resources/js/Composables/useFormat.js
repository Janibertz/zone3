/**
 * Zahlen so, wie sie in der App stehen: deutsch und wie eine Uhr.
 *
 * Die Seiten hatten je eigene Formatierer, und sie stimmten nicht überein:
 * „10.50 km" auf der einen, „10,5 km" auf der anderen, „46m 22s" neben
 * „46:22". Seit dem Redesign (28.10.2026) gilt eine Schreibweise — 10,5 km,
 * 1.160 m, 46:22, 1:02:10 — und sie steht hier.
 */

/** 10,5 · 1.160 — höchstens `digits` Nachkommastellen. */
export function fmtNum(value, digits = 1) {
    return Number(value || 0).toLocaleString('de-DE', { maximumFractionDigits: digits });
}

/**
 * Hält in einem Text Zahl und Einheit zusammen: „Schwelle 3 × 10 min“ bricht
 * nie zwischen „10“ und „min“ um und nie mitten in „3 × 10“. Titel von
 * Einheiten kommen als Text vom Server; in schmalen Karten (320 px) stand
 * sonst „… 3 × 10“ in der einen und „min“ in der nächsten Zeile
 * (30.12.2026). Setzt geschützte Leerzeichen (U+00A0), kein HTML.
 */
const UNITS = '/km|/100|min|km|m|s|h|Std\\.?|W|kg|bpm|%';
const NUMBER_UNIT = new RegExp(`(\\d) (?=(?:${UNITS})(?![\\p{L}\\d]))`, 'gu');

export function keepUnits(text) {
    if (!text) return text ?? '';

    return String(text)
        .replace(/(\d) × (?=\d)/g, '$1\u00A0×\u00A0')
        .replace(NUMBER_UNIT, '$1\u00A0');
}

/** Intensitätsfaktor (Rad) immer mit zwei Stellen: 0,80. */
export function fmtIf(value) {
    return Number(value || 0).toLocaleString('de-DE', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
}

/** Sekunden wie eine Uhr: 46:22 oder 1:02:10. */
export function clock(seconds) {
    if (!seconds && seconds !== 0) return '–';
    const s = Math.round(seconds);
    const h = Math.floor(s / 3600);
    const m = Math.floor((s % 3600) / 60);
    const pad = (n) => String(n).padStart(2, '0');

    return h > 0 ? `${h}:${pad(m)}:${pad(s % 60)}` : `${m}:${pad(s % 60)}`;
}

/**
 * Ein Abstand in Sekunden, ohne Vorzeichen: unter einer Minute „18 s“,
 * ab einer Minute wie eine Uhr „2:06 min“ (Veränderung der Schwelle).
 */
export function secondsSpan(seconds) {
    if (seconds == null || !Number.isFinite(seconds)) return null;
    const s = Math.round(Math.abs(seconds));

    return s < 60 ? `${s} s` : `${clock(s)} min`;
}

/**
 * Teilstriche einer Pace-Achse: Schritt nach Spanne (5, 10, 15, 30, 60, 120 s),
 * so dass drei bis fünf Beschriftungen entstehen. Werte in Sekunden je km.
 */
export function paceTicks(lo, hi) {
    const steps = [5, 10, 15, 30, 60, 120, 300, 600, 900, 1800];
    // Achse auf ganze Schritte erweitert: höchstens vier Abstände, also 2 bis 5 Marken.
    const fits = (st) => Math.ceil(hi / st) - Math.floor(lo / st) <= 4;
    const step = steps.find(fits) ?? steps.at(-1);
    const first = Math.floor(lo / step);
    const last = Math.max(Math.ceil(hi / step), first + 1);
    const ticks = [];
    for (let i = first; i <= last; i++) ticks.push(i * step);

    return ticks;
}

/** Stunden für Summen: 17:02 h. Unter einer Stunde in Minuten. */
export function hours(seconds) {
    const min = Math.round((seconds || 0) / 60);
    if (min < 60) return { value: String(min), unit: 'min' };

    return { value: `${Math.floor(min / 60)}:${String(min % 60).padStart(2, '0')}`, unit: 'h' };
}

/**
 * Sekunden je Strecke als M:SS — einmal auf ganze Sekunden runden, dann teilen.
 *
 * Fünf Seiten hatten dafür je einen eigenen Formatierer, und alle schnitten
 * die Minute ab und rundeten die Sekunde für sich: 359,6 s wurden „5:60“
 * statt „6:00“ (04.12.2026, Plattform-Analyse B8). Im Profil stand der Wert
 * so vorbelegt im Schwellenfeld. Wer ein Tempo anzeigt, nimmt `pace()`,
 * `paceFromMinutes()` oder `paceFromSpeed()` — nie wieder `Math.floor` und
 * `Math.round` nebeneinander (`FormatTest` hält das fest).
 */
function mss(sec) {
    const s = Math.round(sec);
    return `${Math.floor(s / 60)}:${String(s % 60).padStart(2, '0')}`;
}

/** Sekunden je km → „4:35“. Ohne Wert `null`. */
export function pace(secPerKm) {
    return secPerKm > 0 ? mss(secPerKm) : null;
}

/** Dezimalminuten je km (`threshold_speed`, 5.5 = 5:30) → „5:30“. */
export function paceFromMinutes(minutes) {
    return minutes > 0 ? mss(minutes * 60) : null;
}

/** Dezimalstunden (Schlaf, 7.99) → „8:00“ — auf ganze Minuten gerundet, dann geteilt. */
export function hoursFromDecimal(h) {
    if (h == null) return null;
    const min = Math.round(h * 60);

    return `${Math.floor(min / 60)}:${String(min % 60).padStart(2, '0')}`;
}

/** m/s → Pace je km. */
export function paceFromSpeed(mps) {
    return mps > 0 ? mss(1000 / mps) : null;
}

const RIDES = ['Ride', 'VirtualRide', 'EBikeRide'];

/**
 * Das Tempo einer Aktivität in der Einheit, die zu ihrem Sport passt:
 * Pace je km beim Laufen, je 100 m beim Schwimmen, km/h auf dem Rad.
 *
 * @returns {{ label: string, value: string, unit: string } | null}
 */
export function speedOf(activity) {
    const v = activity?.average_speed;
    if (!v || v <= 0) return null;

    if (RIDES.includes(activity.type)) return { label: 'Tempo', value: fmtNum(v * 3.6), unit: 'km/h' };
    if (activity.type === 'Swim')      return { label: 'Pace',  value: mss(100 / v), unit: '/100 m' };

    return { label: 'Pace', value: mss(1000 / v), unit: '/km' };
}

/** Strecke einer Aktivität: Schwimmen in Metern, sonst Kilometer. */
export function distanceOf(activity) {
    const m = activity?.distance || 0;
    if (m <= 0) return null;

    return activity.type === 'Swim'
        ? { value: fmtNum(m, 0), unit: 'm' }
        : { value: fmtNum(m / 1000), unit: 'km' };
}

/** Der eine Satz für eine Eingabe, die keine Zeit ist (gleich `RaceTime::HINT` in PHP). */
export const RACE_TIME_HINT = 'Tipp die Minuten, z. B. 55, oder 1:45:00.';

/**
 * Eine Bestzeit, wie ein Mensch sie tippt (01.01.2027, Jan: „55“ bei 10 km
 * wurde abgelehnt, „Das versteht ein User auch nicht.“). Dieselbe Regel wie
 * `App\Services\RaceTime::normalize()` in PHP:
 * eine Zahl ohne Doppelpunkt sind Minuten („55“ → 55:00, „105“ → 1:45:00),
 * vier Ziffern mm:ss, fünf oder sechs h:mm:ss; Punkt und Komma gelten wie ein
 * Doppelpunkt; zwei Teile sind mm:ss, beim Halbmarathon und Marathon unter 10
 * vorn Stunden und Minuten („1:45“ → 1:45:00, „4“ → 4:00:00). Gibt „m:ss“ bzw. „h:mm:ss“
 * zurück oder null.
 */
export function raceTime(input, distance = null) {
    const text = String(input ?? '').trim().replace(/[.,]/g, ':');
    if (!/^\d+(:\d{1,2}){0,2}$/.test(text)) return null;
    const parts = text.split(':');
    let seconds;
    if (parts.length === 1) {
        const d = parts[0];
        // „4“ beim Marathon sind vier Stunden, nicht vier Minuten.
        if (d.length <= 3) seconds = Number(d) * (['half_marathon', 'marathon'].includes(distance) && Number(d) < 10 ? 3600 : 60);
        else if (d.length === 4) {
            const m = Number(d.slice(0, 2)), s = Number(d.slice(2));
            if (s >= 60) return null;
            seconds = m * 60 + s;
        } else if (d.length <= 6) {
            const h = Number(d.slice(0, -4)), m = Number(d.slice(-4, -2)), s = Number(d.slice(-2));
            if (m >= 60 || s >= 60) return null;
            seconds = h * 3600 + m * 60 + s;
        } else return null;
    } else if (parts.length === 2) {
        const [a, b] = parts.map(Number);
        if (b >= 60) return null;
        seconds = ['half_marathon', 'marathon'].includes(distance) && a < 10 ? a * 3600 + b * 60 : a * 60 + b;
    } else {
        const [h, m, s] = parts.map(Number);
        if (m >= 60 || s >= 60) return null;
        seconds = h * 3600 + m * 60 + s;
    }
    if (!(seconds > 0 && seconds < 86400)) return null;
    const h = Math.floor(seconds / 3600), m = Math.floor((seconds % 3600) / 60), s = seconds % 60;
    const two = (n) => String(n).padStart(2, '0');
    return h > 0 ? `${h}:${two(m)}:${two(s)}` : `${m}:${two(s)}`;
}

/**
 * Setzt das Programm eine Zeit ins Feld (Vorgabe, Strecke gewechselt), zählt
 * sie wie selbst gesetzt: ihre Doppelpunkte wandern beim Tippen und Löschen
 * mit („1:02:00“ + „5“ ist keine „1:02:005“).
 */
export function markRaceTimeAuto(el) {
    if (el?.dataset) el.dataset.raceAuto = '1';
}

/**
 * Ein Feld, in dem mitten im Text getippt wurde: nimmt Zeichen weg, die dort
 * nicht hingehören, kürzt auf `max` und lässt den Cursor an seiner Stelle.
 */
function keepCursor(el, raw, foreign, max) {
    const pos = el.selectionStart;
    const before = raw.slice(0, pos).replace(foreign, '');
    const out = (before + raw.slice(pos).replace(foreign, '')).slice(0, max);
    if (out !== raw) {
        el.value = out;
        const at = Math.min(before.length, out.length);
        try { el.setSelectionRange(at, at); } catch { /* Feldtyp ohne Auswahl */ }
    }
    return out;
}

/**
 * Das Feld für eine Bestzeit beim Tippen: bis drei Ziffern bleibt die Zahl
 * stehen (Minuten, „105“ soll 1:45:00 sein, nicht 1:05), ab vier setzt es die
 * Doppelpunkte („5545“ → 55:45, „14500“ → 1:45:00). Wer selbst trennt (Punkt,
 * Komma, Doppelpunkt), bekommt Doppelpunkte und sonst seine Eingabe.
 *
 * Nur am Ende des Felds: steht der Cursor nach der Eingabe mitten in der Zeit
 * (eine Ziffer in „2:05:00“ geändert), bleibt der Wert, wie der Browser ihn
 * hat, ohne Buchstaben und höchstens 8 Zeichen, und der Cursor steht still (Prüfer, 01.01.2027: aus „2:05:00“ die 0
 * löschen ergab „25:00“). Gelesen wird ohnehin über `raceTime()`.
 */
export function raceTimeInput(event) {
    const el = event.target;
    const raw = String(el.value ?? '');
    if (typeof el.selectionStart === 'number' && el.selectionStart < raw.length) return keepCursor(el, raw, /[^\d:.,]/g, 8);
    // Hat das Feld die Doppelpunkte selbst gesetzt, gehen sie beim Löschen mit
    // („10:55“, eine Ziffer weg → „1055“ → „105“, nicht „10:5“). Eigene
    // Doppelpunkte bleiben stehen. Gemerkt am Feld (`data-race-auto`).
    // Ebenso beim Weitertippen einer Ziffer („15:00“ + „0“ → „1:50:00“). Nur ein
    // getippter Trenner macht die Doppelpunkte zu eigenen.
    // Eingefügtes (auch ein Vorschlag der Tastatur) behält seine Trenner immer:
    // „1.45“ beim Halbmarathon ist 1:45:00, nicht 145 Minuten.
    const type = String(event.inputType ?? '');
    const deleting = type.startsWith('delete');
    const pasted = type === 'insertFromPaste' || type === 'insertReplacementText' || type === 'insertFromDrop';
    const auto = el.dataset?.raceAuto === '1';
    const separatorTyped = pasted || (event.data == null ? !auto : /[:.,]/.test(event.data));
    let out;
    if (/[:.,]/.test(raw) && (pasted || !(auto && (deleting || !separatorTyped)))) {
        out = raw.replace(/[.,]/g, ':').replace(/[^\d:]/g, '').replace(/:{2,}/g, ':').slice(0, 8);
        if (el.dataset) el.dataset.raceAuto = '0';
    } else {
        const digits = raw.replace(/\D/g, '').slice(0, 6);
        out = digits;
        if (digits.length === 4) out = `${digits.slice(0, 2)}:${digits.slice(2)}`;
        if (digits.length > 4) out = `${digits.slice(0, -4)}:${digits.slice(-4, -2)}:${digits.slice(-2)}`;
        if (digits.length >= 4) out = out.replace(/^0(\d)/, '$1');
        if (el.dataset) el.dataset.raceAuto = '1';
    }
    if (el.value !== out) el.value = out;
    return out;
}

/**
 * Eingabe einer Uhrzeit-artigen Zahl (Pace M:SS, Zeit H:MM:SS) über die
 * Ziffern-Tastatur. iOS zeigt bei `inputmode="numeric"` keinen Doppelpunkt
 * und lässt nicht auf eine andere Tastatur wechseln — der Doppelpunkt kommt
 * deshalb von hier: „417“ wird beim Tippen „4:17“, „14500“ wird „1:45:00“.
 * Punkt, Komma oder ein getippter Doppelpunkt werden ignoriert, es zählen
 * nur die Ziffern. `parts` = 2 für M:SS, 3 für H:MM:SS.
 *
 * Benutzung: `:value="form.x" @input="form.x = clockInput($event)"`.
 */
export function clockInput(event, parts = 2) {
    const el = event.target;
    const value = String(el.value ?? '');
    // Mitten im Feld geändert: die Zeit wird trotzdem neu gesetzt (die
    // Ziffern-Tastatur am iPhone hat keinen Doppelpunkt), der Cursor bleibt
    // hinter derselben Ziffer.
    const mid = typeof el.selectionStart === 'number' && el.selectionStart < value.length;
    const digitsBefore = mid ? value.slice(0, el.selectionStart).replace(/\D/g, '').length : 0;
    const digits = value.replace(/\D/g, '').slice(0, parts * 2);
    let out = digits;
    if (digits.length > 2) out = `${digits.slice(0, -2)}:${digits.slice(-2)}`;
    if (parts === 3 && digits.length > 4) out = `${digits.slice(0, -4)}:${digits.slice(-4, -2)}:${digits.slice(-2)}`;
    // Führende Null weg („05:30“ → „5:30“), aber nicht die einzige Ziffer vor dem Doppelpunkt.
    out = out.replace(/^0(\d)/, '$1');
    if (el.value !== out) {
        el.value = out;
        if (mid) {
            let at = 0;
            for (let seen = 0; at < out.length && seen < digitsBefore; at++) if (/\d/.test(out[at])) seen++;
            try { el.setSelectionRange(at, at); } catch { /* Feldtyp ohne Auswahl */ }
        }
    }
    return out;
}
