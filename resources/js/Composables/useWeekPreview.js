/**
 * Hilfen für die Wochenvorschau (`WeekPreview` im Server).
 */

const MONTHS = ['Januar', 'Februar', 'März', 'April', 'Mai', 'Juni', 'Juli', 'August', 'September', 'Oktober', 'November', 'Dezember'];
const DAYS   = ['So', 'Mo', 'Di', 'Mi', 'Do', 'Fr', 'Sa'];
const LONG   = ['Sonntag', 'Montag', 'Dienstag', 'Mittwoch', 'Donnerstag', 'Freitag', 'Samstag'];

const at = (iso) => new Date(iso + 'T12:00:00');

/** „Mo 11. bis So 17. Januar“, über den Monat „Mo 28. Dezember bis So 3. Januar“. */
export function weekRange(from, until) {
    const a = at(from);
    const b = at(until);
    const left = a.getMonth() === b.getMonth()
        ? `${DAYS[a.getDay()]} ${a.getDate()}.`
        : `${DAYS[a.getDay()]} ${a.getDate()}. ${MONTHS[a.getMonth()]}`;
    return `${left} bis ${DAYS[b.getDay()]} ${b.getDate()}. ${MONTHS[b.getMonth()]}`;
}

/** „Donnerstag, 14. Januar“ */
export function longDate(iso) {
    const d = at(iso);
    return `${LONG[d.getDay()]}, ${d.getDate()}. ${MONTHS[d.getMonth()]}`;
}
