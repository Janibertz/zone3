/**
 * Was der Kopf einer Einheit zeigt (Mockup „Zone3 Einheit-Details neu“,
 * 20.12.2026): Farbe, Chip, drei Zahlen und das Höhenprofil. Eine Stelle für
 * die Ansicht (`SessionHero.vue`) und das Bild zum Teilen (Jan, 22.12.2026:
 * „diese Bilder der Einheit auch teilen“, `drawSessionBanner()`), damit das
 * geteilte Banner genau so aussieht wie in der App.
 */
import { fmtNum } from '@/Composables/useFormat';
import { paceValue, sessionType, stepProfile, swimSummary, withDayPart, zoneSpan } from '@/Composables/useSessionTypes';

const STRENGTH = ['strength', 'core', 'mobility'];
const BIKE = ['Ride', 'VirtualRide', 'GravelRide', 'MountainBikeRide', 'EBikeRide'];

/** Eine Farbe je Typ („Zone3 mutig“). Die Fläche trägt dunkle Schrift, nur der Ruhetag weiße. */
export function heroColor(session) {
    return sessionType(session.type, session.sport_type).hex;
}

/**
 * @param {object} s       Einheit (type, sport_type, sport_label, title, Zahlen, status)
 * @param {Array|null} steps
 * @returns {{color: string, ink: string, chip: string, numbers: Array, bars: Array}}
 */
export function heroParts(s, steps = null) {
    const isStrength = STRENGTH.includes(s.type);
    const isSwim = s.sport_type === 'Swim';
    const isBike = BIKE.includes(s.sport_type);

    const zone = isStrength ? null : zoneSpan(s, steps);
    const chip = withDayPart(s.sport_label || sessionType(s.type).label, s) + (zone ? ` · Zone ${zone}` : '');

    // Die Pace des härtesten Abschnitts, sonst die der Einheit.
    let pace = null;
    if (s.status !== 'completed') {
        const work = (steps ?? [])
            .filter((x) => x.type === 'work' && paceValue(x.pace_target))
            .sort((a, b) => (Number(b.zone) || 0) - (Number(a.zone) || 0))[0];
        if (work) pace = paceValue(work.pace_target);
    }
    pace ??= paceValue(s.pace_target);

    const numbers = [];
    if (s.type !== 'rest') {
        if (isStrength) {
            const ex = s.exercises ?? [];
            if (s.duration_min) numbers.push({ label: 'Dauer', value: String(s.duration_min), unit: 'min' });
            if (ex.length) {
                numbers.push({ label: 'Übungen', value: String(ex.length) });
                numbers.push({ label: 'Sätze', value: String(ex.reduce((n, e) => n + (Number(e.sets) || 0), 0)) });
            }
        } else {
            const swim = s.status !== 'completed' ? swimSummary(steps) : null;
            if (swim) {
                numbers.push({ label: 'Strecke', value: fmtNum(swim.meters, 0), unit: 'm' });
                if (s.duration_min) numbers.push({ label: 'Dauer', value: `~${s.duration_min}`, unit: 'min' });
                if (swim.pace) numbers.push({ label: 'Tempo /100 m', value: swim.pace });
            } else {
                if (s.distance_km && !isBike) numbers.push({ label: 'Distanz', value: fmtNum(s.distance_km), unit: 'km' });
                if (s.duration_min) numbers.push({ label: 'Dauer', value: String(s.duration_min), unit: 'min' });
                if (pace && !isBike && !isSwim) numbers.push({ label: 'Pace /km', value: pace, small: pace.length > 5 });
            }
        }
    }

    const color = heroColor(s);
    // Die kräftigen Flächen tragen dunkle Schrift, nur der Ruhetag (dunkel) weiße.
    const ink = color === '#2A2A35' ? '#FFFFFF' : '#0B0B12';

    return {
        color,
        ink,
        chip,
        numbers,
        bars: isStrength ? [] : stepProfile(steps ?? []),
    };
}
