/**
 * Der Coach als Kreis mit Initialen in seiner Farbe — die Zuordnung
 * `coaches.avatar_color` → Farbe an einer Stelle. Feste Farben statt der
 * Theme-Töne: Weiß muss darauf hell wie dunkel lesbar bleiben (mindestens
 * 4,5:1), und der Coach soll im Dunkelmodus nicht die Farbe wechseln.
 * Dieselben Töne wie die Verläufe im Coach-Chat (dort jeweils der dunkle).
 */
const COLORS = {
    orange: '#C45C00',
    blue:   '#0071E3',
    green:  '#248A3D',
    purple: '#8A3FD1',
};

export function coachAvatarStyle(coach) {
    return { backgroundColor: COLORS[coach?.avatar_color] ?? COLORS.blue };
}

export function coachInitials(coach) {
    return coach?.avatar_initials || (coach?.name ?? '').slice(0, 2).toUpperCase() || 'Z3';
}
