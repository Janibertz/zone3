/**
 * Single source of truth for how a training session type looks.
 *
 * Dashboard und Trainingsplan hatten getrennte Tabellen — die eine mit
 * neun Typen, die andere mit fuenfzehn. Hier stehen sie einmal.
 */
export const SESSION_TYPES = {
    rest:              { label: 'Ruhetag',                  accent: 'neutral',
        icon: `<path stroke-linecap="round" stroke-linejoin="round" d="M21 12a2.25 2.25 0 0 0-2.25-2.25H15a3 3 0 1 1-6 0H5.25A2.25 2.25 0 0 0 3 12m18 0v6a2.25 2.25 0 0 1-2.25 2.25H5.25A2.25 2.25 0 0 1 3 18v-6m18 0V9M3 12V9m18 0a2.25 2.25 0 0 0-2.25-2.25H5.25A2.25 2.25 0 0 0 3 9m18 0V6a2.25 2.25 0 0 0-2.25-2.25H5.25A2.25 2.25 0 0 0 3 6v3" />` },
    easy_run:          { label: 'Lockerer Lauf',            accent: 'easy',
        icon: `<path stroke-linecap="round" stroke-linejoin="round" d="M15.59 14.37a6 6 0 0 1-5.84 7.38v-4.8m5.84-2.58a14.98 14.98 0 0 0 6.16-12.12A14.98 14.98 0 0 0 9.631 8.41m5.96 5.96a14.926 14.926 0 0 1-5.841 2.58m-.119-8.54a6 6 0 0 0-7.381 5.84h4.8m2.581-5.84a14.927 14.927 0 0 0-2.58 5.84m2.699 2.7c-.103.021-.207.041-.311.06a15.09 15.09 0 0 1-2.448-2.448 14.9 14.9 0 0 1 .06-.312m-2.24 2.39a4.493 4.493 0 0 0-1.757 4.306 4.493 4.493 0 0 0 4.306-1.758M16.5 9a1.5 1.5 0 1 1-3 0 1.5 1.5 0 0 1 3 0Z" />` },
    tempo_run:         { label: 'Tempolauf',                accent: 'tempo',
        icon: `<path stroke-linecap="round" stroke-linejoin="round" d="m3.75 13.5 10.5-11.25L12 10.5h8.25L9.75 21.75 12 13.5H3.75z" />` },
    interval:          { label: 'Intervall',                accent: 'interval',
        icon: `<path stroke-linecap="round" stroke-linejoin="round" d="M3.75 3v11.25A2.25 2.25 0 0 0 6 16.5h2.25M3.75 3h-1.5m1.5 0h16.5m0 0h1.5m-1.5 0v11.25A2.25 2.25 0 0 1 18 16.5h-2.25m-7.5 0h7.5m-7.5 0-1 3m8.5-3 1 3m0 0 .5 1.5m-.5-1.5h-9.5m0 0-.5 1.5" />` },
    long_run:          { label: 'Langer Lauf',              accent: 'long',
        icon: `<path stroke-linecap="round" stroke-linejoin="round" d="M9 6.75V15m6-6v8.25m.503 3.498 4.875-2.437c.381-.19.622-.58.622-1.006V4.82c0-.836-.88-1.38-1.628-1.006l-3.869 1.934c-.317.159-.69.159-1.006 0L9.503 3.252a1.125 1.125 0 0 0-1.006 0L3.622 5.689C3.24 5.88 3 6.27 3 6.695V19.18c0 .836.88 1.38 1.628 1.006l3.869-1.934c.317-.159.69-.159 1.006 0l4.994 2.497c.317.158.69.158 1.006 0Z" />` },
    race_prep:         { label: 'Rennvorbereitung',         accent: 'race',
        icon: `<path stroke-linecap="round" stroke-linejoin="round" d="M11.48 3.499a.562.562 0 0 1 1.04 0l2.125 5.111a.563.563 0 0 0 .475.345l5.518.442c.499.04.701.663.321.988l-4.204 3.602a.563.563 0 0 0-.182.557l1.285 5.385a.562.562 0 0 1-.84.61l-4.725-2.885a.562.562 0 0 0-.586 0L6.982 20.54a.562.562 0 0 1-.84-.61l1.285-5.386a.562.562 0 0 0-.182-.557l-4.204-3.602a.562.562 0 0 1 .321-.988l5.518-.442a.563.563 0 0 0 .475-.345L11.48 3.5Z" />` },
    progressive_run:   { label: 'Progressiver Lauf',        accent: 'easy',
        icon: `<path stroke-linecap="round" stroke-linejoin="round" d="M2.25 18 9 11.25l4.306 4.306a11.95 11.95 0 0 1 5.814-5.518l2.74-1.22m0 0-5.94-2.281m5.94 2.281-2.28 5.941" />` },
    test_run:          { label: 'Testlauf',                 accent: 'race',
        icon: `<path stroke-linecap="round" stroke-linejoin="round" d="M12 6v6h4.5m4.5 0a9 9 0 1 1-18 0 9 9 0 0 1 18 0z" />` },
    back_to_back_long: { label: 'Back-to-Back',             accent: 'long',
        icon: `<path stroke-linecap="round" stroke-linejoin="round" d="M9 6.75V15m6-6v8.25m.503 3.498 4.875-2.437c.381-.19.622-.58.622-1.006V4.82c0-.836-.88-1.38-1.628-1.006l-3.869 1.934c-.317.159-.69.159-1.006 0L9.503 3.252a1.125 1.125 0 0 0-1.006 0L3.622 5.689C3.24 5.88 3 6.27 3 6.695V19.18c0 .836.88 1.38 1.628 1.006l3.869-1.934c.317-.159.69-.159 1.006 0l4.994 2.497c.317.158.69.158 1.006 0Z" />` },
    time_on_feet:      { label: 'Time on Feet',             accent: 'long',
        icon: `<path stroke-linecap="round" stroke-linejoin="round" d="M12 6v6h4.5m4.5 0a9 9 0 1 1-18 0 9 9 0 0 1 18 0z" />` },
    yard_simulation:   { label: 'Yard-Simulation',          accent: 'race',
        icon: `<path stroke-linecap="round" stroke-linejoin="round" d="M21 12a9 9 0 1 1-18 0 9 9 0 0 1 18 0Zm-9-5.25v5.25l3.5 2" />` },
    night_run:         { label: 'Nachtlauf',                accent: 'easy',
        icon: `<path stroke-linecap="round" stroke-linejoin="round" d="M21.752 15.002A9.72 9.72 0 0 1 18 15.75c-5.385 0-9.75-4.365-9.75-9.75 0-1.33.266-2.597.748-3.752A9.753 9.753 0 0 0 3 11.25C3 16.635 7.365 21 12.75 21a9.753 9.753 0 0 0 9.002-5.998Z" />` },
    strength:          { label: 'Kraft',                    accent: 'strength',
        icon: `<path stroke-linecap="round" stroke-linejoin="round" d="M6.115 5.19l.319 1.913A6 6 0 008.11 10.36L9.75 12l-.387.775c-.217.433-.132.956.21 1.298l1.348 1.348c.21.21.329.497.329.795v1.089c0 .426.24.815.622 1.006l.153.076c.433.217.956.132 1.298-.21l.723-.723a8.7 8.7 0 002.288-4.042 1.087 1.087 0 00-.358-1.099l-1.33-1.108c-.251-.21-.582-.299-.905-.245l-1.17.195a1.125 1.125 0 01-.98-.314l-.295-.295a1.125 1.125 0 010-1.591l.13-.132a1.125 1.125 0 011.3-.21l.603.302a.809.809 0 001.086-1.086L14.25 7.5l1.256-.837a4.5 4.5 0 001.528-1.732l.146-.292M6.115 5.19A9 9 0 1017.18 4.64M6.115 5.19A8.965 8.965 0 0112 3c1.929 0 3.716.607 5.18 1.64" />` },
    core:              { label: 'Core',                     accent: 'strength',
        icon: `<path stroke-linecap="round" stroke-linejoin="round" d="M15.59 14.37a6 6 0 01-5.84 7.38v-4.8m5.84-2.58a14.98 14.98 0 006.16-12.12A14.98 14.98 0 009.631 8.41m5.96 5.96a14.926 14.926 0 01-5.841 2.58m-.119-8.54a6 6 0 00-7.381 5.84h4.8" />` },
    mobility:          { label: 'Mobility',                 accent: 'strength',
        icon: `<path stroke-linecap="round" stroke-linejoin="round" d="M15.59 14.37a6 6 0 01-5.84 7.38v-4.8m5.84-2.58a14.98 14.98 0 006.16-12.12A14.98 14.98 0 009.631 8.41m5.96 5.96a14.926 14.926 0 01-5.841 2.58m-.119-8.54a6 6 0 00-7.381 5.84h4.8" />` },
    // Importierter Fremdsport: Schwimmen, Rad, Yoga. Landete frueher als
    // "Lockerer Lauf" in der Liste — die Sportart steht in sport_type.
    // Eigenes Rad-Workout aus dem Builder (Workout.type, Paket 2). Eine
    // eingeplante Radeinheit ist weiter cross_training mit sport_type.
    bike:              { label: 'Rad',                      accent: 'bike',
        icon: `<path stroke-linecap="round" stroke-linejoin="round" d="M5.5 17.5a3.5 3.5 0 1 0 0-7 3.5 3.5 0 0 0 0 7Zm13 0a3.5 3.5 0 1 0 0-7 3.5 3.5 0 0 0 0 7ZM5.5 14l4-6.5h5l4 6.5M9.5 7.5 12 14h-6.5M15 5h2" />` },
    // Eigenes Schwimm-Workout aus dem Builder (Workout.type, Paket 4). Eine
    // eingeplante Schwimmeinheit ist cross_training mit sport_type Swim.
    swim:              { label: 'Schwimmen',                accent: 'swim',
        icon: `<path stroke-linecap="round" stroke-linejoin="round" d="M2.25 15c1.5 0 1.5-1.5 3-1.5s1.5 1.5 3 1.5 1.5-1.5 3-1.5 1.5 1.5 3 1.5 1.5-1.5 3-1.5 1.5 1.5 3 1.5M2.25 19.5c1.5 0 1.5-1.5 3-1.5s1.5 1.5 3 1.5 1.5-1.5 3-1.5 1.5 1.5 3 1.5 1.5-1.5 3-1.5 1.5 1.5 3 1.5M8.25 11.25 12 7.5l3 2.25M15.75 6a1.5 1.5 0 1 0 0-3 1.5 1.5 0 0 0 0 3Z" />` },
    cross_training:    { label: 'Alternativtraining',       accent: 'bike',
        icon: `<path stroke-linecap="round" stroke-linejoin="round" d="M7.5 21 3 16.5m0 0L7.5 12M3 16.5h13.5m0-13.5L21 7.5m0 0L16.5 12M21 7.5H7.5" />` },
};

/**
 * Name einer Sportart, die nicht am Typ hängt: Rad, Schwimmen, Koppel
 * (Rad + Lauf), Triathlon-Rennen. null = der Typ sagt es (Laufen, Kraft).
 */
const SPORT_NAMES = { Ride: 'Rad', VirtualRide: 'Rad', Swim: 'Schwimmen', Brick: 'Koppel', Triathlon: 'Triathlon' };
export function sportName(sportType) {
    return SPORT_NAMES[sportType] ?? null;
}

/**
 * Farbe je Laufart und Sportart („Zone3 mutig“, 23.12.2026): locker grün,
 * lang lime, Tempo gelb, Intervall rot, Rennen blau, Rad lila, Schwimmen
 * türkis, Kraft rosa. `dot` ist die kräftige Fläche (trägt dunkle Schrift,
 * `on`), `pill` die blasse mit Schrift in der Farbe, `plain` Schrift auf
 * einer Karte, `hex` dieselbe Fläche für Canvas-Bilder.
 */
// Klassen ausgeschrieben: Tailwind findet nur, was wörtlich im Code steht.
const ACCENTS = {
    easy: { bg: 'bg-sport-easy-soft', text: 'text-sport-easy-ink', plain: 'text-sport-easy-ink', dot: 'bg-sport-easy', on: 'text-[#0B0B12]', pill: 'bg-sport-easy-soft text-sport-easy-ink', border: 'border-sport-easy/40', ring: 'ring-sport-easy', hex: '#2BD67B' },
    long: { bg: 'bg-sport-long-soft', text: 'text-sport-long-ink', plain: 'text-sport-long-ink', dot: 'bg-sport-long', on: 'text-[#0B0B12]', pill: 'bg-sport-long-soft text-sport-long-ink', border: 'border-sport-long/40', ring: 'ring-sport-long', hex: '#C6F432' },
    tempo: { bg: 'bg-sport-tempo-soft', text: 'text-sport-tempo-ink', plain: 'text-sport-tempo-ink', dot: 'bg-sport-tempo', on: 'text-[#0B0B12]', pill: 'bg-sport-tempo-soft text-sport-tempo-ink', border: 'border-sport-tempo/40', ring: 'ring-sport-tempo', hex: '#FFC21A' },
    interval: { bg: 'bg-sport-interval-soft', text: 'text-sport-interval-ink', plain: 'text-sport-interval-ink', dot: 'bg-sport-interval', on: 'text-[#0B0B12]', pill: 'bg-sport-interval-soft text-sport-interval-ink', border: 'border-sport-interval/40', ring: 'ring-sport-interval', hex: '#FF4D6D' },
    race: { bg: 'bg-sport-race-soft', text: 'text-sport-race-ink', plain: 'text-sport-race-ink', dot: 'bg-sport-race', on: 'text-[#0B0B12]', pill: 'bg-sport-race-soft text-sport-race-ink', border: 'border-sport-race/40', ring: 'ring-sport-race', hex: '#0A84FF' },
    bike: { bg: 'bg-sport-bike-soft', text: 'text-sport-bike-ink', plain: 'text-sport-bike-ink', dot: 'bg-sport-bike', on: 'text-[#0B0B12]', pill: 'bg-sport-bike-soft text-sport-bike-ink', border: 'border-sport-bike/40', ring: 'ring-sport-bike', hex: '#7B5CFF' },
    swim: { bg: 'bg-sport-swim-soft', text: 'text-sport-swim-ink', plain: 'text-sport-swim-ink', dot: 'bg-sport-swim', on: 'text-[#0B0B12]', pill: 'bg-sport-swim-soft text-sport-swim-ink', border: 'border-sport-swim/40', ring: 'ring-sport-swim', hex: '#00B4D8' },
    strength: { bg: 'bg-sport-strength-soft', text: 'text-sport-strength-ink', plain: 'text-sport-strength-ink', dot: 'bg-sport-strength', on: 'text-[#0B0B12]', pill: 'bg-sport-strength-soft text-sport-strength-ink', border: 'border-sport-strength/40', ring: 'ring-sport-strength', hex: '#FF7FBF' },
    neutral: { bg: 'bg-surface-2', text: 'text-ink-2', plain: 'text-ink-3', dot: 'bg-ink-3', on: 'text-white', pill: 'bg-surface-2 text-ink-2', border: 'border-line', ring: 'ring-white', hex: '#2A2A35' },
};

const BIKE_SPORTS = ['Ride', 'VirtualRide', 'GravelRide', 'MountainBikeRide', 'EBikeRide', 'Brick'];

/**
 * @param {string} type        Typ der Einheit
 * @param {string|null} sport  `sport_type`: Schwimmen und Rad haben eine eigene Farbe
 */
export function sessionType(type, sportType = null) {
    const meta = SESSION_TYPES[type] ?? SESSION_TYPES.easy_run;
    const accent = sportType === 'Swim' ? 'swim' : (BIKE_SPORTS.includes(sportType) ? 'bike' : meta.accent);
    return { ...meta, accent, ...ACCENTS[accent] };
}

/**
 * Die Pace-Vorgabe einer Einheit mit genau einer Einheit dahinter.
 *
 * Angezeigt wurde „5:08–5:43 min/km /km": die Karte haengte „/km" an, und
 * seit die Tempotabelle im Plan-Prompt die Paces als „min/km" nennt, schreibt
 * das Modell die Einheit selbst mit in pace_target. Beides zusammen ergab den
 * doppelten Zusatz. Hier wird ein vorhandener Zusatz abgeraeumt, egal in
 * welcher Schreibweise er kommt.
 */
/**
 * Der nackte Pace-Wert, ohne Einheit.
 *
 * Das Modell schreibt die Einheit selbst ins Feld ("5:07–5:42 min/km").
 * Wer sie danebenschreibt, bekommt "5:07–5:42 min/km /km" — genau das
 * stand auf der Planseite.
 */
export function paceValue(paceTarget) {
    if (!paceTarget || paceTarget === 'null') return null;

    const strip = (p) => p.replace(/\s*(min)?\s*\/\s*km\.?\s*$/i, '').trim();
    const parts = String(paceTarget).split(';').map(strip).filter(Boolean);

    if (parts.length > 1) return mainPace(parts);

    return parts[0] || null;
}

/**
 * Mehrere Paces in einem Feld — „E 4:59–5:58 min/km; T 4:20 /km" — sind die
 * Ansage für jeden Abschnitt, nicht eine Zahl. Gross oben gehört die
 * schnellste hin, also die des Hauptteils; der Rest steht im Ablauf. Vorher
 * stand der ganze Text in einer Zeile und lief am iPhone aus dem Bild.
 */
function mainPace(parts) {
    const toSec = (m) => Number(m[1]) * 60 + Number(m[2]);
    let best = null;

    for (const part of parts) {
        const range = part.match(/\d+:\d{2}(?:\s*[–-]\s*\d+:\d{2})?/);
        if (!range) continue;
        const fastest = Math.min(...[...range[0].matchAll(/(\d+):(\d{2})/g)].map(toSec));
        if (!best || fastest < best.sec) best = { sec: fastest, text: range[0].replace(/\s*[–-]\s*/, '–') };
    }

    return best?.text ?? parts[0];
}

export function paceWithUnit(paceTarget) {
    const clean = paceValue(paceTarget);

    return clean ? `${clean} /km` : null;
}

/**
 * Was in diesem Abschnitt zu tun ist: Strecke, wenn das Workout eine nennt,
 * sonst Zeit.
 *
 * Gemeldet: „Ich habe ein Workout erstellt mit 500 m schnell und 500 m
 * langsam … Nun werden aber nicht die 500 M Intervalle angezeigt sondern
 * die 500 M werden in Minuten anhand der Pace berechnet." Die Minuten sind
 * eine Schaetzung aus der Pace — die 500 m sind die Ansage. Wer nach
 * Strecke laeuft, schaut auf die Runde und nicht auf die Uhr, und eine
 * Schaetzung an der Stelle der Ansage macht aus einem exakten Intervall ein
 * ungefaehres.
 *
 * duration_min bleibt am Abschnitt stehen: Balkenbreite und Gesamtdauer
 * brauchen eine Zahl. Angezeigt wird sie nur, wenn es keine Strecke gibt.
 */
export function stepAmount(step) {
    // Offen: kein Ende vorgegeben, der Athlet drückt die Rundentaste.
    if (step?.open) return 'bis Lap-Taste';

    const meters = Number(step?.distance_m ?? 0);

    // Schwimmen zählt in Metern, auch über 1.000 („1.500 m“, nicht „1,5 km“).
    if (meters > 0 && step?.swim) return `${meters.toLocaleString('de-DE')} m`;

    if (meters > 0) {
        if (meters < 1000) return `${meters} m`;

        const km = meters / 1000;

        return `${km.toFixed(Number.isInteger(km) ? 0 : 1).replace('.', ',')} km`;
    }

    return step?.duration_min ? formatMinutes(step.duration_min) : null;
}

/**
 * Minuten als Anzeige. Ein Builder-Abschnitt kann Sekunden tragen
 * (0.5 = 30 s) — „0.5 min" liest niemand gern.
 */
export function formatMinutes(min) {
    const sec = Math.round(Number(min) * 60);
    if (!sec) return null;
    if (sec % 60 === 0) return `${sec / 60} min`;
    if (sec < 60) return `${sec} s`;

    return `${Math.floor(sec / 60)}:${String(sec % 60).padStart(2, '0')} min`;
}

export function useSessionTypes() {
    return { sessionType, SESSION_TYPES, paceWithUnit, paceValue, stepAmount, formatMinutes };
}

/**
 * Die Abschnitte einer Einheit als kurze Zeilen für die Karte — wie in der
 * Story: „Einlaufen · 15 min", „3 × 10 min Schwelle · 4:09–4:15".
 *
 * Eine Wiederholung mit ihrer Trabpause wird eine Zeile; die Pause steht
 * in den Details. Rechts steht bei Belastung die Pace (das ist die Ansage),
 * sonst Strecke oder Dauer.
 */
export function stepRows(steps) {
    if (!Array.isArray(steps) || !steps.length) return [];

    const rows = [];
    for (let i = 0; i < steps.length; i++) {
        const s = steps[i];
        const reps = Number(s.repetitions) > 1 ? Number(s.repetitions) : 1;
        const amount = stepAmount(s);

        if (s.type === 'rest') {
            // Gehört zur Wiederholung davor.
            if (reps > 1 || steps[i - 1]?.repetitions > 1) continue;
            rows.push({ kind: 'rest', name: s.label ?? 'Pause', value: amount });
            continue;
        }

        if (s.type === 'work') {
            const prefix = [reps > 1 ? `${reps} ×` : null, amount].filter(Boolean).join(' ');
            rows.push({
                kind: 'work',
                zone: Number(s.zone) || null,
                name: [prefix, s.label].filter(Boolean).join(' '),
                value: paceValue(s.pace_target) ?? (s.pace_100m ? `${s.pace_100m} /100 m` : null) ?? (reps > 1 ? null : amount),
            });
            continue;
        }

        rows.push({ kind: s.type, name: s.label ?? (s.type === 'warmup' ? (s.swim ? 'Einschwimmen' : 'Einlaufen') : (s.swim ? 'Ausschwimmen' : 'Auslaufen')), value: amount });
    }

    return rows;
}

/**
 * Zonenfarben wie bei den Runden einer Aktivität: Z1 grau, Z2 grün, Z3 blau,
 * Z4 orange, Z5 rot. Ein Belastungsabschnitt bekommt die Farbe seiner Zone —
 * sonst sahen beim langen Lauf mit Renntempo beide Teile gleich aus.
 */
export const ZONE_BAR = { 1: 'bg-ink-3', 2: 'bg-success', 3: 'bg-brand', 4: 'bg-warn', 5: 'bg-danger' };

/**
 * Die Zone einer Einheit als Text: „2“ oder, wenn die Belastungsabschnitte
 * verschiedene Zonen haben, „2–4“. Ein langer Lauf mit Renntempo stand
 * sonst als „Zone 2“ da.
 */
export function zoneSpan(session, steps = null) {
    const zones = (steps ?? session?.steps ?? [])
        .filter((s) => s.type === 'work' && Number(s.zone) > 0)
        .map((s) => Number(s.zone));
    if (!zones.length) return session?.zone ? String(session.zone) : null;
    const lo = Math.min(...zones), hi = Math.max(...zones);
    return lo === hi ? String(lo) : `${lo}–${hi}`;
}

/**
 * Der Ablauf als Band (Mockup „Zone3 mit mehr Leben“, 10.11.2026): jeder
 * Abschnitt ein Stück, so breit wie er dauert. Wiederholungen werden
 * ausgeschrieben, Strecken zählen mit 5:00/km als Zeit (wie im Builder).
 *
 * @returns {{ flex: number, kind: string, zone: number|null }[]}
 */
export function stepBand(steps) {
    if (!Array.isArray(steps) || !steps.length) return [];
    // Ein offener Abschnitt hat keine Länge; im Band steht er wie 10 min.
    const minutes = (s) => (s.open ? 10 : 0) || Number(s.duration_min) || (Number(s.distance_m) ? Number(s.distance_m) / 1000 * 5 : 0) || 1;

    return unfoldSteps(steps).map((s) => ({ flex: minutes(s), kind: s.type, zone: Number(s.zone) || null }));
}

/**
 * Die Schritte aufgefaltet, dieselbe Regel wie `WorkoutExecution::unfold()`
 * und die Uhren: aufeinanderfolgende Abschnitte mit derselben
 * Wiederholungszahl sind eine Runde und laufen im Wechsel (Over-Under:
 * 2 min, 1 min, 2 min, 1 min …). Eine Pause mit anderer Zahl hinter einer
 * Belastung steht zwischen den Runden, nach der letzten nur, wenn sie
 * mindestens so oft vorkommt.
 */
export function unfoldSteps(steps) {
    if (!Array.isArray(steps)) return [];
    const reps = (s) => (Number(s?.repetitions) > 1 ? Number(s.repetitions) : 1);
    const out = [];
    for (let i = 0; i < steps.length; i++) {
        const n = reps(steps[i]);
        const group = [steps[i]];
        while (n > 1 && i + 1 < steps.length && reps(steps[i + 1]) === n) group.push(steps[++i]);
        const last = group[group.length - 1];
        const pause = n > 1 && last.type === 'work' && steps[i + 1]?.type === 'rest' ? steps[i + 1] : null;
        for (let r = 0; r < n; r++) {
            out.push(...group);
            if (pause && (r < n - 1 || reps(pause) >= n)) out.push(pause);
        }
        if (pause) i++;
    }
    return out;
}

/**
 * Höhe je Zone im Höhenprofil (Mockup „Zone3 Einheiten mit Profil und
 * Soll/Ist“, Jan 25.11.2026: „Geil so umsetzen!“). Breite = Dauer, Höhe =
 * Zone — eine Intervalleinheit sieht man so auf einen Blick als Zacken.
 */
export const ZONE_HEIGHT = { 1: 0.3, 2: 0.45, 3: 0.65, 4: 0.85, 5: 1 };

/**
 * Das Band als Höhenprofil: jedes Stück mit `height` (0–1). Abschnitte ohne
 * Zone bekommen die übliche: Pausen Zone 1, Ein-/Auslaufen und Belastung Zone 2.
 *
 * @returns {{ flex: number, kind: string, zone: number, height: number }[]}
 */
export function stepProfile(steps) {
    return stepBand(steps).map((seg) => {
        const zone = seg.zone || (seg.kind === 'rest' ? 1 : 2);
        return { ...seg, zone, height: ZONE_HEIGHT[zone] ?? ZONE_HEIGHT[2] };
    });
}

// ── Wochensummen ─────────────────────────────────────────────────────────────
const NON_RUN_TYPES = ['strength', 'core', 'mobility', 'rest'];

/** Ob Lauf, sagt der Server (`TrainingWeek`): ein Trail- oder Laufbandlauf ist einer. */
export const isRunSession = (s) => s.run ?? (!s.sport_label && !NON_RUN_TYPES.includes(s.type));

/**
 * „Verpasst“ (TrainingSession::STATUS_MISSED): der Tag ist ohne Training
 * verstrichen. Zählt weiter als geplant, lässt sich nachholen (auf heute oder
 * später legen) und wird blass gezeigt wie „Ausgelassen“.
 */
export const isMissed = (s) => s?.status === 'missed';

/**
 * Die Tageszeit steht als Label vor dem Typ („Morgens · Locker“), nicht mehr
 * im Titel — dort kürzte sie jeden Titel („Morgens: Locker mit L…“). Der
 * Server liefert `day_part` fertig als „Morgens“ / „Abends“ oder null.
 */
export const withDayPart = (label, session) => (session?.day_part ? `${session.day_part} · ${label}` : label);

/** Geplante km einer Einheit: der Sollwert vom Server, nicht die gelaufene Strecke. */
export const plannedKmOf = (s) => s.planned_km ?? s.distance_km ?? 0;

/**
 * Geplante Laufkilometer einer Liste von Einheiten — die eine Summe für
 * Wochenkopf, „Diese Woche“ und Wochenbalken der Planseite. Ausgelassene
 * gehören nicht zur Woche, ein ungeplanter Zusatzlauf ist nicht geplant
 * (dessen `planned_km` ist 0). Eine verpasste Einheit bleibt geplant: das
 * Wochenziel schrumpft nicht, weil ein Tag verstrichen ist (Jan, 04.12.2026).
 */
export function plannedRunKm(sessions) {
    return sessions
        .filter((s) => s.status !== 'skipped' && isRunSession(s))
        .reduce((t, s) => t + plannedKmOf(s), 0);
}

/**
 * Schwimmen (Paket 4): Meter und Haupttempo je 100 m aus den Schritten.
 * Eine Schwimmeinheit trägt keine `distance_km` — die Meter stehen nur in
 * den Abschnitten. Null, wenn die Schritte keine Schwimmschritte sind.
 */
export function swimSummary(steps) {
    if (!Array.isArray(steps) || !steps.some(s => s?.swim)) return null;
    const meters = steps.reduce((t, s) => t + Number(s.distance_m ?? 0) * (Number(s.repetitions) || 1), 0);
    const main = steps.filter(s => s.type === 'work' && s.pace_100m).sort((a, b) => (b.zone ?? 0) - (a.zone ?? 0))[0];
    return { meters, pace: main?.pace_100m ?? null };
}
