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

/** Eine Farbe je Typ, kräftig genug für weiße Schrift (Kontrast ≥ 4,5:1). */
export function heroColor(session) {
    const t = session.type;
    if (session.sport_type === 'Swim') return '#0A5EB0';
    if (BIKE.includes(session.sport_type)) return '#0E7C86';
    if (STRENGTH.includes(t)) return '#48484A';
    return {
        long_run: '#5856D6', back_to_back_long: '#5856D6', time_on_feet: '#5856D6',
        tempo_run: '#C45C00',
        interval: '#D70015',
        easy_run: '#248A3D', progressive_run: '#248A3D', night_run: '#248A3D',
        race_prep: '#0071E3', test_run: '#0071E3', yard_simulation: '#0071E3',
        rest: '#636366',
    }[t] ?? '#0071E3';
}

/**
 * @param {object} s       Einheit (type, sport_type, sport_label, title, Zahlen, status)
 * @param {Array|null} steps
 * @returns {{color: string, chip: string, numbers: Array, bars: Array}}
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

    return {
        color: heroColor(s),
        chip,
        numbers,
        bars: isStrength ? [] : stepProfile(steps ?? []),
    };
}
