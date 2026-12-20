/**
 * Triathlon (geschlossene Beta, Paket T1): Farben und Distanzen aus dem
 * abgenommenen Mockup „Zone3 Triathlon T1“ an einer Stelle.
 *
 * Die Distanzen spiegeln `App\Services\Triathlon\TriathlonDistance` (nur, was
 * T1 anbietet: Volks, Sprint, Olympisch). Wer dort etwas ändert, zieht es hier nach.
 */
export const TRI = {
    bg:        '#0B0B12',
    tile:      '#1C1C26',
    orange:    '#FF7A1A',
    swim:      '#00B4D8',
    bike:      '#7B5CFF',
    bikeLight: '#A894FF',
    run:       '#2BD67B',
    dim:       '#A1A1AA',
    line:      '#3F3F4A',
    mute:      '#8B8B96',
};

export const TRI_DISTANCES = [
    { value: 'tri_volks',   label: 'Volkstriathlon', short: 'Volkstriathlon', swim_m: 500,  bike_km: 20, run_km: 5,  free: true,  peak: [3, 5] },
    { value: 'tri_sprint',  label: 'Sprint',         short: 'Sprint',         swim_m: 750,  bike_km: 20, run_km: 5,  free: false, peak: [4, 7] },
    { value: 'tri_olympic', label: 'Olympisch',      short: 'Olympisch',      swim_m: 1500, bike_km: 40, run_km: 10, free: false, peak: [6, 10] },
];

const num = (n, digits = 1) => Number(n).toLocaleString('de-DE', { maximumFractionDigits: digits });

export function legsLabel(d) {
    return `${num(d.swim_m, 0)} m · ${num(d.bike_km)} km · ${num(d.run_km)} km`;
}

export function isTriDistance(value) {
    return typeof value === 'string' && value.startsWith('tri_');
}

/** 330 → „5,5 Stunden“, 45 → „45 Minuten“. */
export function hoursText(minutes) {
    if (minutes < 60) return `${minutes} Minuten`;
    const h = Math.round(minutes / 30) / 2;
    return `${num(h)} ${h === 1 ? 'Stunde' : 'Stunden'}`;
}

const WEEK = ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'];

/** Der Zustand des Zeit-Schritts aus dem gespeicherten Raster und den Triathlon-Einstellungen. */
export function triTimeFrom(grid, tri = {}) {
    const pool = tri.pool_days ?? [];
    const outdoor = tri.bike_outdoor_days ?? [];
    const open = WEEK.filter(k => grid?.[k]?.available);
    const minutes = open.map(k => grid[k].duration_min).filter(Boolean);
    const max = minutes.length ? Math.max(...minutes) : 120;
    const longDay = open.find(k => grid[k].duration_min === max && max > Math.min(...minutes)) ?? null;
    const rest = open.filter(k => k !== longDay).map(k => grid[k].duration_min);
    const perDay = rest.length ? rest.sort((a, b) => rest.filter(v => v === b).length - rest.filter(v => v === a).length)[0] : 60;
    const state = (k) => {
        if (!open.includes(k)) return grid ? 'off' : null;
        if (pool.includes(k)) return 'pool';
        if (outdoor.includes(k)) return 'outdoor';
        return 'train';
    };
    const fresh = !grid;
    return {
        days: Object.fromEntries(WEEK.map(k => [k, fresh
            ? ({ monday: 'train', tuesday: 'pool', thursday: 'pool', friday: 'train', saturday: 'outdoor', sunday: 'train' }[k] ?? 'off')
            : state(k)])),
        perDay: [30, 45, 60, 90].includes(perDay) ? perDay : 60,
        longDay: longDay ?? 'saturday',
        longMin: longDay ? max : 120,
        doubles: !!tri.doubles,
        pool_length: tri.pool_length === 50 ? 50 : 25,
        indoor_tool: tri.indoor_tool ?? 'zwift',
    };
}

/** Das Wochenraster für `onboarding.availability`. */
export function triGrid(time) {
    return Object.fromEntries(WEEK.map(k => {
        const on = (time.days[k] ?? 'off') !== 'off';
        return [k, { available: on, duration_min: on ? (k === time.longDay ? time.longMin : time.perDay) : 0 }];
    }));
}

/** Was `triathlon.settings` speichert. */
export function triSettings(time) {
    return {
        pool_days: WEEK.filter(k => time.days[k] === 'pool'),
        bike_outdoor_days: WEEK.filter(k => time.days[k] === 'outdoor'),
        doubles: !!time.doubles,
        pool_length: time.pool_length,
        indoor_tool: time.indoor_tool,
    };
}
