/**
 * Was eine Aktivität für Bilder und Ansichten hergibt, an einer Stelle:
 * Strecke aus der Polyline, Zone je Tempo, Zeit je Zone — und seit
 * 30.12.2026 die Bausteine fürs Teilen-Bild „Mit Details“ (`detailFacts()`).
 *
 * Die Aktivitätsseite (`Activities/Show.vue`) und das Bild rechnen damit
 * dieselben Zonen und dieselbe Strecke; das Bild aus den Details einer
 * Einheit bekommt dieselben Felder über `GET activities.share-detail`.
 */
import { activityType, activityTone } from '@/Composables/useActivityTypes';
import { sessionType } from '@/Composables/useSessionTypes';
import { sharePhoto } from '@/Composables/useMomentPhotos';
import { DEFAULT_PHOTO } from '@/Composables/useRunStory';
import { clock, distanceOf, fmtNum, paceFromSpeed, speedOf } from '@/Composables/useFormat';

export const PACE_ZONES = ['z1', 'z2', 'z3', 'z4', 'z5'];

/** Google Encoded Polyline → [[lat, lng], …]. */
export function decodePolyline(encoded) {
    const coords = [];
    if (!encoded) return coords;
    let index = 0, lat = 0, lng = 0;
    while (index < encoded.length) {
        let shift = 0, result = 0, b;
        do { b = encoded.charCodeAt(index++) - 63; result |= (b & 0x1f) << shift; shift += 5; } while (b >= 0x20);
        lat += (result & 1) ? ~(result >> 1) : (result >> 1);
        shift = 0; result = 0;
        do { b = encoded.charCodeAt(index++) - 63; result |= (b & 0x1f) << shift; shift += 5; } while (b >= 0x20);
        lng += (result & 1) ? ~(result >> 1) : (result >> 1);
        coords.push([lat / 1e5, lng / 1e5]);
    }
    return coords;
}

/** „m:ss“ → Sekunden; „∞“ (Zone 1 nach unten offen) → Infinity. */
export function paceToSeconds(paceStr) {
    if (!paceStr) return null;
    if (paceStr === '∞') return Infinity;
    const parts = paceStr.split(':');
    if (parts.length !== 2) return null;
    return parseInt(parts[0]) * 60 + parseInt(parts[1]);
}

/** Zone (`z1`…`z5`) zu einer Geschwindigkeit in m/s, aus den Pace-Zonen des Profils. */
export function zoneOfSpeed(speed, paceZones) {
    if (!paceZones || !speed) return null;
    const sec = 1000 / speed;
    for (const key of PACE_ZONES) {
        const z = paceZones[key];
        if (!z) continue;
        if (sec >= (paceToSeconds(z.min_pace) ?? 0) && sec <= (paceToSeconds(z.max_pace) ?? Infinity)) return key;
    }
    return null;
}

/**
 * Sekunden je Zone aus den Runden, ohne Runden der ganze Lauf in einer.
 * Nur für Läufe mit Zonen; sonst null.
 *
 * @returns {Array<{key: string, seconds: number, pct: number, minutes: number}>|null}
 */
export function zoneSeconds(activity, paceZones) {
    if (activityType(activity.type).group !== 'run' || !paceZones) return null;
    const laps = Array.isArray(activity.laps) && activity.laps.length > 1
        ? activity.laps
        : [{ average_speed: activity.average_speed, moving_time: activity.moving_time }];
    const secs = Object.fromEntries(PACE_ZONES.map((z) => [z, 0]));
    laps.forEach((l) => {
        const z = zoneOfSpeed(l.average_speed, paceZones);
        if (z) secs[z] += l.moving_time || l.elapsed_time || 0;
    });
    const total = Object.values(secs).reduce((a, b) => a + b, 0);
    if (!total) return null;

    return PACE_ZONES.map((z) => ({ key: z, seconds: secs[z], pct: Math.round(secs[z] / total * 100), minutes: Math.round(secs[z] / 60) }));
}

// ── Teilen-Bild „Mit Details“ ───────────────────────────────────────────

/** Was in Schritt 1 wählbar ist, in dieser Reihenfolge (Mockup „Zone3 Teilen-Bild mit Details“). */
export const NUMBER_KEYS = ['distance', 'time', 'pace', 'hr', 'elevation', 'score', 'start', 'weather'];
export const GRAPHIC_KEYS = ['laps', 'zones', 'route', 'plan', 'pace'];
/** Punkte vor den Grafik-Pillen, wie im Mockup. */
export const GRAPHIC_DOTS = { laps: '#FF9F0A', zones: '#2BD67B', route: '#FF4D6D', plan: '#0A84FF', pace: '#FFC21A' };
export const MAX_NUMBERS = 4;
export const MAX_GRAPHICS = 2;
/** Vorgabe (Jan, 30.12.2026): Distanz, Zeit, Pace und Runden, Zeit je Zone; Ø Puls aus. */
export const DEFAULT_NUMBERS = ['distance', 'time', 'pace'];
export const DEFAULT_GRAPHICS = ['laps', 'zones'];

const NEUTRAL = sessionType('rest').hex;

/**
 * Alles, was das Bild aus einer Aktivität zeigen kann, aus denselben Props
 * wie die Aktivitätsseite (`activity`, `paceZones`, `linkedSession`,
 * `execution`, `chart`). Was fehlt, steht nicht in `numbers`/`graphics`.
 */
export function detailFacts({ activity: a, paceZones = null, linkedSession = null, execution = null, chart = null }) {
    const sport = activityType(a.type);
    const run = sport.group === 'run';
    const ride = sport.group === 'ride';
    const planned = !!linkedSession && !linkedSession.was_unplanned;

    const typeLabel = planned && run ? sessionType(linkedSession.type).label : sport.label;
    const color = planned
        ? sessionType(linkedSession.type, linkedSession.sport_type).hex
        : (activityTone(a.type).hex ?? NEUTRAL);
    const ink = color === NEUTRAL ? '#FFFFFF' : '#0B0B12';

    const d = new Date(String(a.start_date).replace(' ', 'T'));
    const dateShort = d.toLocaleDateString('de-DE', { weekday: 'short', day: 'numeric', month: 'short' }).replace(',', '');
    const byPower = ride && a.type === 'VirtualRide' && !!a.average_watts;

    // ── Zahlen ───────────────────────────────────────────────────────
    const numbers = {};
    const dist = distanceOf(a);
    if (dist) numbers.distance = { label: 'Distanz', value: dist.value, unit: dist.unit, sub: dist.unit };
    if (a.moving_time) numbers.time = { label: 'Zeit', value: clock(a.moving_time), unit: null, sub: 'Zeit' };
    if (byPower) {
        numbers.pace = { label: 'Leistung', value: String(Math.round(a.average_watts)), unit: 'W', sub: 'W Ø', tempo: false };
    } else {
        const s = speedOf(a);
        if (s) numbers.pace = { label: ride ? 'Tempo' : 'Pace', value: s.value, unit: s.unit, sub: s.unit, tempo: true };
    }
    if (a.average_heartrate) numbers.hr = { label: 'Ø Puls', value: String(Math.round(a.average_heartrate)), unit: null, sub: 'Ø Puls' };
    if (a.total_elevation_gain > 0) numbers.elevation = { label: 'Höhenmeter', value: fmtNum(a.total_elevation_gain, 0), unit: 'm', sub: 'Höhenmeter' };
    if (execution?.score != null) numbers.score = { label: 'Soll/Ist-Wert', value: String(execution.score), unit: null, sub: 'Soll/Ist', listValue: `${execution.score} von 100` };
    if (!Number.isNaN(d.getTime())) numbers.start = { label: 'Startzeit', value: d.toLocaleTimeString('de-DE', { hour: '2-digit', minute: '2-digit' }), unit: null, sub: 'Start' };
    if (a.weather?.temp_c != null) {
        numbers.weather = { label: 'Wetter', value: `${a.weather.temp_c}°`, unit: null, sub: a.weather.description || 'Wetter' };
    }

    // ── Grafiken ─────────────────────────────────────────────────────
    const graphics = {};
    const laps = Array.isArray(a.laps) && a.laps.length > 1 ? a.laps : null;
    if (laps) {
        const usePower = byPower && laps.every((l) => l.average_watts != null);
        const vals = laps.map((l) => (usePower ? l.average_watts : l.average_speed) || 0);
        const pos = vals.filter((v) => v > 0);
        const low = pos.length ? Math.min(...pos) : 0;
        const span = pos.length ? Math.max(...pos) - low : 0;
        graphics.laps = laps.map((l, i) => {
            const v = vals[i];
            const zone = usePower
                ? (Number(l.ride?.zone) || null)
                : (run ? Number(zoneOfSpeed(l.average_speed, paceZones)?.slice(1)) || null : null);
            return {
                n: l.index ?? i + 1,
                width: v && span ? 0.26 + 0.74 * (v - low) / span : 0.7,
                zone,
                value: usePower ? `${Math.round(v)}` : (ride ? speedOf({ type: 'Ride', average_speed: v })?.value : (a.type === 'Swim' ? null : paceFromSpeed(v))),
                tempo: !usePower,
            };
        });
    }
    const zones = zoneSeconds(a, paceZones);
    if (zones) graphics.zones = zones.filter((z) => z.seconds > 0).map((z) => ({ zone: Number(z.key.slice(1)), pct: z.pct, minutes: z.minutes }));
    const coords = decodePolyline(a.polyline);
    if (coords.length > 1) graphics.route = coords;
    if (execution?.planned?.length && execution?.actual?.length) {
        graphics.plan = { planned: execution.planned, actual: execution.actual, total: execution.total ?? null };
    }
    const paceSeries = (chart?.pace ?? []).filter((v) => v != null);
    if (run && paceSeries.length >= 10) graphics.pace = chart.pace;

    const photo = sharePhoto(sport.group);

    return {
        title: planned ? (linkedSession.title || typeLabel) : (a.name || typeLabel),
        eyebrow: `${typeLabel} · ${dateShort}`,
        color,
        ink,
        numbers,
        graphics,
        // Läufe: das Läuferfeld wie bei „Lauf teilen“; Gehen, Wandern … haben keins.
        photo: photo === null ? DEFAULT_PHOTO : (photo ? photo.src : null),
        noun: { run: 'Lauf', ride: 'Fahrt', swim: 'Schwimmen', strength: 'Training' }[sport.group] ?? 'Aktivität',
        avgHr: a.average_heartrate ? Math.round(a.average_heartrate) : null,
        elevation: a.total_elevation_gain > 0 ? Math.round(a.total_elevation_gain) : null,
    };
}

/** Labels der Grafik-Pillen. */
export const GRAPHIC_LABELS = { laps: 'Runden', zones: 'Zeit je Zone', route: 'Strecke', plan: 'Soll/Ist-Profil', pace: 'Pace-Verlauf' };

/** Die Auswahl, mit der das Bild beginnt: gemerkt, sonst die Vorgabe, nur was es gibt. */
export function startSelection(facts, remembered = null) {
    const nums = Object.keys(facts.numbers);
    const graphs = Object.keys(facts.graphics);
    const pickNums = (remembered?.numbers ?? DEFAULT_NUMBERS).filter((k) => nums.includes(k)).slice(0, MAX_NUMBERS);
    const pickGraphs = (remembered?.graphics ?? DEFAULT_GRAPHICS).filter((k) => graphs.includes(k)).slice(0, MAX_GRAPHICS);
    // Ohne Gedächtnis auffüllen mit dem, was es gibt (Ø Puls bleibt aus).
    if (!remembered) {
        for (const k of NUMBER_KEYS) if (pickNums.length < 3 && nums.includes(k) && k !== 'hr' && !pickNums.includes(k)) pickNums.push(k);
        for (const k of GRAPHIC_KEYS) if (pickGraphs.length < MAX_GRAPHICS && graphs.includes(k) && !pickGraphs.includes(k)) pickGraphs.push(k);
    }
    return {
        numbers: NUMBER_KEYS.filter((k) => pickNums.includes(k)),
        graphics: GRAPHIC_KEYS.filter((k) => pickGraphs.includes(k)),
    };
}
