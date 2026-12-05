/**
 * Der Coach als Kreis in seiner Farbe: mit gezeichnetem Porträt, wo es eines
 * gibt, sonst mit Initialen. Die Zuordnung `coaches.avatar_color` → Farbe und
 * `coaches.slug` → Porträt an einer Stelle. Feste Farben statt der
 * Theme-Töne: Weiß muss darauf hell wie dunkel lesbar bleiben (mindestens
 * 4,5:1), und der Coach soll im Dunkelmodus nicht die Farbe wechseln.
 *
 * Gezeichnet wird über `Components/Coach/CoachAvatar.vue` — keine eigenen
 * Kreise mit Initialen mehr bauen. Die Porträts liegen in
 * `resources/images/coaches/<slug>.svg` (120 × 120, runder Ausschnitt, Grund
 * in der Coach-Farbe) und laufen durch Vite, damit ein geändertes Bild eine
 * neue Adresse bekommt.
 */
import alex from '../../images/coaches/alex.svg';
import sara from '../../images/coaches/sara.svg';
import max from '../../images/coaches/max.svg';
import lasse from '../../images/coaches/lasse.svg';

const COLORS = {
    orange: '#C45C00',
    blue:   '#0071E3',
    green:  '#248A3D',
    purple: '#8A3FD1',
};

const PORTRAITS = { alex, sara, max, lasse };

export function coachAvatarStyle(coach) {
    return { backgroundColor: COLORS[coach?.avatar_color] ?? COLORS.blue };
}

export function coachInitials(coach) {
    return coach?.avatar_initials || (coach?.name ?? '').slice(0, 2).toUpperCase() || 'Z3';
}

/** Adresse des Porträts, oder null (ein Coach ohne Bild zeigt Initialen). */
export function coachPortrait(coach) {
    return PORTRAITS[coach?.slug] ?? null;
}
