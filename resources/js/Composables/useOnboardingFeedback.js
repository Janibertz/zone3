/**
 * Die Antwort kommt schon beim Eintragen (Jan, 10.11.2026, Idee B aus dem
 * Kotcha-Onboarding). Feste Regeln im Browser, kein Modellaufruf — die
 * Antwort muss sofort da sein, sonst ist sie keine Rückmeldung.
 *
 * Die Sätze versprechen nur, was der Plan wirklich tut (Stand 05.12.2026,
 * `WeeklyPatternService`):
 *  - bis vier freie Tage wird an allen gelaufen, ab fünf bleibt einer frei;
 *  - eine zweite harte Einheit gibt es erst ab fünf Läufen, also ab sechs
 *    freien Tagen, und erst wenn der Aufbau beginnt;
 *  - der lange Lauf braucht einen Tag mit mindestens 70 Minuten;
 *  - wer noch gar nicht oder bis 10 km läuft, läuft vier Wochen nur locker,
 *    außer einem festen harten Termin (Laufclub mit Intervallen): der bleibt
 *    hart (`placeFixed()`), und der Satz nennt ihn.
 * Wer dort eine Regel ändert, liest diese Sätze mit.
 *
 * In den Schritten spricht Zone3, nicht der Coach — darum „wir“ und „der
 * Plan“, nie „ich“.
 */


/** Der lange Lauf braucht so viele Minuten am Tag (`MIN_LONG_RUN_MINUTES`). */
export const LONG_RUN_MINUTES = 70;

/** Wer so antwortet, läuft die ersten vier Wochen nur locker (`STARTER_MAX_KM`). */
const STARTERS = ['none', 'upto10'];

/** Ein fester Termin dieser Art bleibt hart, auch für Einsteiger (`HARD_TYPES`). */
const HARD_FIXED = ['tempo_run', 'interval', 'test_run', 'progressive_run'];

/** Zielpace abgerundet — eine Zielpace weist an, siehe PaceFormat::target(). */
function targetPace(totalSec, km) {
    const s = Math.floor(totalSec / km);
    return `${Math.floor(s / 60)}:${String(s % 60).padStart(2, '0')}`;
}

function clockOf(h, m) {
    return h > 0 ? `${h}:${String(m).padStart(2, '0')}` : `${m} Minuten`;
}


/** Wie viele ganze Wochen bis zum Renntag (null ohne gültiges Datum). */
export function weeksUntil(date) {
    if (!date) return null;
    // Gezählt werden Kalendertage, nicht Stunden: ein Renntag genau zehn
    // Wochen voraus sind zehn Wochen, auch am Abend (vorher „9 Wochen“).
    const day = new Date(`${date}T12:00:00`);
    if (Number.isNaN(day.getTime())) return null;
    const now = new Date();
    const today = new Date(now.getFullYear(), now.getMonth(), now.getDate(), 12);
    return Math.floor(Math.round((day - today) / 86400000) / 7);
}

/** Was die Zielzeit pro Kilometer heißt; ohne Zielzeit der Satz vom Ankommen. */
export function targetFeedback(form, race) {
    if (!race || form.race_distance === 'backyard_ultra') return '';
    const km = race.distance ?? (Number(form.distance_km) || null);
    const weeks = weeksUntil(form.race_date);
    const hours = Number(form.target_time_hours) || 0;
    const mins  = Number(form.target_time_minutes) || 0;
    const total = hours * 3600 + mins * 60;

    if (km && total > 0) {
        return `${clockOf(hours, mins)} ${hours > 0 ? 'heißt' : 'sind'} ${targetPace(total, km)} pro Kilometer.`;
    }
    if (total === 0 && weeks !== null && weeks >= 0) {
        return 'Ohne Zielzeit planen wir aufs Ankommen. Eine Zeit kannst du später eintragen.';
    }
    return '';
}

/** Wie viel Zeit bis zum Start bleibt. */
export function weeksFeedback(date) {
    const weeks = weeksUntil(date);
    if (weeks === null) return '';
    if (weeks < 0) return 'Das Datum liegt in der Vergangenheit.';
    if (weeks < 2) return 'Bis zum Start bleiben nur noch Tage: der Plan hält dich frisch für den Renntag.';
    if (weeks < 6) return `Nur ${weeks} Wochen bis zum Start: der Plan hält deine Form und bereitet den Renntag vor.`;
    if (weeks < 12) return `${weeks} Wochen bis zum Start: kurz, aber genug für einen gezielten Aufbau.`;
    return `${weeks} Wochen bis zum Start: genug für Grundlage, Aufbau und Tapering.`;
}

/**
 * Rennen: was die Zielzeit pro Kilometer heißt und wie viel Zeit bleibt.
 * Ohne Datum und ohne Zeit bleibt die Blase weg. Im Onboarding mit einer
 * Frage je Seite stehen die beiden Hälften einzeln (Datum, Zielzeit).
 */
export function goalFeedback(form, race) {
    if (!race) return '';
    return [targetFeedback(form, race), weeksFeedback(form.race_date)].filter(Boolean).join(' ');
}

/**
 * Ziel ohne Rennen: was der Block bringt. Hinter „Fit bleiben“ steht im Plan
 * „Form halten“, hinter „Wieder anfangen“ „Grundlage aufbauen“ — der Satz
 * schlägt die Brücke.
 */
export function openGoalFeedback(goal) {
    const focus = {
        base:     'Wir bauen Grundlage auf: viel locker, die Kilometer steigen langsam.',
        speed:    `Wir arbeiten an deiner Zeit über ${goal.race_distance === '5km' ? '5' : '10'} km: erst Grundlage, dann Schwelle und Intervalle.`,
        maintain: 'Wir halten deine Form: gleicher Umfang, genug Reize, keine Steigerung um jeden Preis.',
    }[goal.open_focus] ?? '';
    if (!focus) return '';

    return `${focus} Nach zwölf Wochen läufst du 5 km auf Zeit, dann sehen wir, was es gebracht hat.`;
}

/**
 * Was die Woche trägt.
 *
 * @param {Object} availability  Wochenraster (`monday` … `sunday`)
 * @param {Array}  days          [{ key }]
 * @param {String} volume        Antwort auf „Wie viel läufst du zurzeit?“ oder null
 */
export function availabilityFeedback(availability, days, volume = null) {
    const open = days.filter(d => availability[d.key]?.available);
    if (!open.length) return '';

    if (open.length < 3) {
        return `Mit ${open.length === 1 ? 'einem Tag' : 'zwei Tagen'} wird es knapp. Ab drei Tagen wird ein richtiger Aufbau daraus.`;
    }

    const minutes = open.map(d => (availability[d.key].duration_min || 0) + (availability[d.key].second_min || 0));
    const total   = minutes.reduce((a, b) => a + b, 0);
    const longRun = Math.max(...minutes) >= LONG_RUN_MINUTES;
    const starter = STARTERS.includes(volume);
    const hours   = (total / 60).toLocaleString('de-DE', { maximumFractionDigits: 1 });
    const head    = `${open.length} Tage, etwa ${hours} Stunden`;

    // Was pro Woche drin ist: langer Lauf (nur mit einem langen Tag) und
    // harte Einheiten (Einsteiger: erst nach vier Wochen).
    const two = open.length >= 6;
    let text;
    const hardFixed = starter ? open.find(d => HARD_FIXED.includes(availability[d.key].fixed?.type)) : null;
    if (starter) {
        const easy = hardFixed
            ? `In den ersten vier Wochen laufen wir nur locker, außer deinem Termin am ${hardFixed.full}. Danach kommt Tempo dazu.`
            : 'In den ersten vier Wochen laufen wir nur locker, dann kommt Tempo dazu.';
        text = longRun
            ? `${head}: reicht für einen langen Lauf pro Woche. ${easy}`
            : `${head}. ${easy}`;
    } else if (longRun) {
        text = two
            ? `${head}: reicht für einen langen Lauf und, sobald der Aufbau beginnt, zwei harte Einheiten pro Woche.`
            : `${head}: reicht für einen langen Lauf und eine harte Einheit pro Woche.`;
    } else {
        text = two
            ? `${head}: reicht für zwei harte Einheiten pro Woche, sobald der Aufbau beginnt.`
            : `${head}: reicht für eine harte Einheit pro Woche.`;
    }

    if (open.length >= 5) text += hardFixed ? ' Ein Tag bleibt frei.' : ' Ein Tag bleibt frei, der Rest ist locker.';
    if (!longRun) text += ` Für einen langen Lauf braucht es einen Tag mit mindestens ${LONG_RUN_MINUTES} Minuten. So planen wir erst einmal ohne.`;

    return text;
}
