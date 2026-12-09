/**
 * Freunde (Paket A, 09.12.2026): was die Seiten gemeinsam brauchen.
 * Die fünf Reaktionen doppeln `SessionReaction::KINDS`.
 */
export const REACTIONS = [
    { kind: 'fire',    emoji: '🔥', label: 'Feuer' },
    { kind: 'respect', emoji: '🙌', label: 'Respekt' },
    { kind: 'thumb',   emoji: '👍', label: 'Daumen' },
    { kind: 'strong',  emoji: '💪', label: 'Stark' },
    { kind: 'heart',   emoji: '❤️', label: 'Herz' },
];

export const reaction = (kind) => REACTIONS.find((r) => r.kind === kind) ?? REACTIONS[0];

/** Die Sterne aus „Wie lief's?“ als Wort. */
export const FEELINGS = { 1: 'zäh', 2: 'mühsam', 3: 'okay', 4: 'gut', 5: 'stark' };

/** Was ein Freund vom Plan sieht. */
export const PLAN_LEVELS = [
    { value: 'none', label: 'Nichts',      hint: 'Nur was du erledigt hast.' },
    { value: 'week', label: 'Woche',       hint: 'Die laufende Woche und die nächsten sieben Tage.' },
    { value: 'full', label: 'Ganzer Plan', hint: 'Alles, was im Plan steht.' },
];

export const planLevel = (value) => PLAN_LEVELS.find((l) => l.value === value) ?? PLAN_LEVELS[0];

/** Das Datum des Geräts als JJJJ-MM-TT (nicht toISOString: das ist UTC). */
function localDate(d = new Date()) {
    return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
}

function shift(days) {
    const d = new Date();
    d.setDate(d.getDate() + days);
    return localDate(d);
}

/** „Heute“, „Morgen“, „Gestern“, sonst „Freitag“ (diese Woche) oder „Fr 19.12.“. */
export function dayLabel(date, { long = false } = {}) {
    if (date === localDate()) return 'Heute';
    if (date === shift(1)) return 'Morgen';
    if (date === shift(-1)) return 'Gestern';
    const d = new Date(`${date}T12:00:00`);
    const diff = Math.round((d - new Date(`${localDate()}T12:00:00`)) / 86400000);
    if (diff > 0 && diff < 7) return d.toLocaleDateString('de-DE', { weekday: 'long' });
    return d.toLocaleDateString('de-DE', long
        ? { weekday: 'long', day: 'numeric', month: 'long' }
        : { weekday: 'short', day: 'numeric', month: 'numeric' });
}

/** „Heute 07:10“, „Gestern“, „Mo 08.12.“ — wann eine Einheit stattfand. */
export function whenLabel(at, date) {
    const label = dayLabel(date);
    if (label !== 'Heute') return label;
    const d = new Date(at);
    return `Heute ${d.toLocaleTimeString('de-DE', { hour: '2-digit', minute: '2-digit' })}`;
}

/** „läuft morgen“, „läuft heute“, „läuft am Freitag“. */
export function dayPhrase(date) {
    const label = dayLabel(date);
    if (label === 'Heute') return 'heute';
    if (label === 'Morgen') return 'morgen';
    return `am ${label}`;
}

/** Das Verb zur geplanten Einheit: „läuft“, „fährt“, „schwimmt“, „trainiert“. */
export function verbFor(card) {
    if (['strength', 'core', 'mobility'].includes(card.type)) return 'trainiert';
    if (card.type === 'cross_training') {
        if (/rad|ride|zwift/i.test(card.label)) return 'fährt';
        if (/schwimm/i.test(card.label)) return 'schwimmt';
        return 'trainiert';
    }
    return 'läuft';
}
