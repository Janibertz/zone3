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

/** Crew-Chat: die Tagesmarke („Heute“, „Gestern“, „Mo 08.12.“) und die Uhrzeit einer Nachricht. */
export const chatDay = (at) => dayLabel(localDate(new Date(at)));
export const chatTime = (at) => new Date(at).toLocaleTimeString('de-DE', { hour: '2-digit', minute: '2-digit' });

/** „gerade eben“, „vor 12 min“, „vor 3 Std.“, sonst der Tag. */
export function agoLabel(at) {
    const min = Math.floor((Date.now() - new Date(at).getTime()) / 60000);
    if (min < 1) return 'gerade eben';
    if (min < 60) return `vor ${min} min`;
    if (min < 24 * 60 && chatDay(at) === 'Heute') return `vor ${Math.floor(min / 60)} Std.`;
    return chatDay(at);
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

// ── Crew (Paket C, 11.12.2026) ──────────────────────────────────────────

/** „7. bis 13. Dezember“, über den Monatswechsel „29. Dezember bis 4. Januar“. */
export function weekRange(from, until) {
    const a = new Date(`${from}T12:00:00`);
    const b = new Date(`${until}T12:00:00`);
    const month = (d) => d.toLocaleDateString('de-DE', { month: 'long' });
    return a.getMonth() === b.getMonth()
        ? `${a.getDate()}. bis ${b.getDate()}. ${month(b)}`
        : `${a.getDate()}. ${month(a)} bis ${b.getDate()}. ${month(b)}`;
}

/** „6 Mitglieder“, „1 Mitglied“. */
export const memberCount = (n) => (n === 1 ? '1 Mitglied' : `${n} Mitglieder`);

/**
 * Der Satz unter dem Wochenziel. Die Zahlen kommen aus `Crews::standing()`:
 * `need` = so viele der offenen Einheiten braucht es noch, `possible` = ob
 * das noch geht.
 */
export function crewLine(c) {
    if (c.waiting > 0) {
        return c.waiting === 1 ? 'Noch eine Zusage, dann zählt euer Wochenziel.' : `Noch ${c.waiting} Zusagen, dann zählt euer Wochenziel.`;
    }
    if (c.pct === null || c.pct === undefined) return 'Diese Woche steht bei euch nichts im Plan.';
    if (c.reached) return c.open ? `Ziel geschafft. ${c.open === 1 ? 'Eine Einheit ist' : `${c.open} Einheiten sind`} noch offen.` : 'Ziel geschafft. Alle Einheiten der Woche sind durch.';
    if (!c.open) return 'Alle Einheiten der Woche sind durch. Das Ziel hat diesmal nicht geklappt.';
    const open = c.open === 1 ? 'Noch eine offen.' : `Noch ${c.open} offen.`;
    if (!c.possible) return `${open} Das Ziel ist diese Woche nicht mehr zu schaffen.`;
    if (c.open === 1) return `${open} Klappt sie, steht das Ziel.`;
    if (c.need === 1) return `${open} Klappt eine davon, steht das Ziel.`;
    if (c.need === c.open) return `${open} Klappen alle, steht das Ziel.`;
    return `${open} Klappen ${c.need} davon, steht das Ziel.`;
}
