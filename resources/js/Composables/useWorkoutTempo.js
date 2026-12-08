/**
 * Tempo eines Builder-Abschnitts: Zone, Renntempo oder „Schwelle ±“
 * (Jan, 08.12.2026). Gegenstück zu `WorkoutPaceResolver::tempo()` in PHP —
 * die Zonen hier färben nur Zeile, Band und Profil; das Tempo selbst rechnet
 * der Server aus dem VDOT.
 */
import { pace } from '@/Composables/useFormat';

export const RACES = [
    { id: '5k',       label: '5 km',         short: '5 km',     zone: 5 },
    { id: '10k',      label: '10 km',        short: '10 km',    zone: 4 },
    { id: 'half',     label: 'Halbmarathon', short: 'HM',       zone: 4 },
    { id: 'marathon', label: 'Marathon',     short: 'Marathon', zone: 3 },
];

export const OFFSET_MIN = -90;
export const OFFSET_MAX = 120;

/** Wie `WorkoutPaceResolver::thresholdZone()`. */
export function thresholdZone(offset) {
    if (offset <= -8) return 5;
    if (offset <= 14) return 4;
    return 3;
}

export function tempoMode(item) {
    return item?.pace_mode === 'race' || item?.pace_mode === 'threshold' ? item.pace_mode : 'zone';
}

/** Die Zone, die ein Abschnitt durch seine Tempo-Wahl hat. */
export function tempoZone(item) {
    const mode = tempoMode(item);
    if (mode === 'race') return RACES.find(r => r.id === item.race)?.zone ?? 4;
    if (mode === 'threshold') return thresholdZone(Number(item.threshold_offset ?? 0));
    return Number(item?.pace_zone ?? item?.zone ?? 0);
}

/** „−10 s“, „+15 s“, „±0“. */
export function offsetLabel(offset) {
    const o = Number(offset ?? 0);
    if (o === 0) return '±0 s';
    return `${o > 0 ? '+' : '−'}${Math.abs(o)} s`;
}

/** Heutige Sekunden je km für die Wahl, oder null ohne Form. */
export function tempoSeconds(item, tempo) {
    if (!tempo?.threshold) return null;
    const mode = tempoMode(item);
    if (mode === 'race') return tempo.races?.[item.race] ?? null;
    if (mode === 'threshold') return tempo.threshold + Number(item.threshold_offset ?? 0);
    const z = Math.max(1, Number(item?.pace_zone ?? item?.zone ?? 0));
    return tempo.zones?.[z] ?? null;
}

/** Kurztext für die Zeile: „Schwelle −10 s“, „Renntempo 10 km“, „Zone 4“. */
export function tempoShort(item) {
    const mode = tempoMode(item);
    if (mode === 'race') return `Renntempo ${RACES.find(r => r.id === item.race)?.label ?? ''}`.trim();
    if (mode === 'threshold') return Number(item.threshold_offset ?? 0) === 0 ? 'Schwelle' : `Schwelle ${offsetLabel(item.threshold_offset)}`;
    const z = Number(item?.pace_zone ?? 0);
    return z > 0 ? `Zone ${z}` : 'ohne Zone';
}

export function tempoPace(item, tempo) {
    const sec = tempoSeconds(item, tempo);
    return sec ? pace(sec) : null;
}
