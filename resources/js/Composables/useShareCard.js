/**
 * Eine geteilte Einheit als Karte (Mockups „Zone3 Einheiten teilen“, Jan
 * 14.12.2026). Die Karte kommt fertig aus `SessionShares::card()`; hier steht
 * nur, wie sie sich liest. Ohne Tempi (`paces = false`) steht die Zone, nie
 * eine Pace.
 */
import { sessionType, stepRows, zoneSpan, paceValue, stepAmount } from '@/Composables/useSessionTypes';
import { fmtNum } from '@/Composables/useFormat';

/** „Tempolauf · Zone 2–4“ */
export function typeLine(card) {
    const label = card.type_label ?? sessionType(card.type).label;
    const zone = zoneSpan(card, card.steps);
    return [label, zone ? `Zone ${zone}` : null].filter(Boolean).join(' · ');
}

/** Textfarbe der Typzeile. */
export function typeClass(card) {
    return sessionType(card.sport_type ? 'cross_training' : card.type).text;
}

/** Die großen Zahlen der Karte: „11,2 km“, „55 min“. */
export function numbers(card) {
    return [
        card.distance_km ? `${fmtNum(card.distance_km, 1)} km` : null,
        card.duration_min ? `${Math.round(card.duration_min)} min` : null,
    ].filter(Boolean);
}

/** Der Ablauf in einer Zeile: „15 · 25 min Schwelle · 15“. */
export function compactLine(card) {
    const rows = stepRows(card.steps);
    // Ein Abschnitt allein („45 min Lockerer Lauf“) sagt nichts, was die Zahlen nicht sagen.
    if (rows.length < 2) return '';
    return rows.map((r) => {
        if (r.kind === 'warmup' || r.kind === 'cooldown') return (r.value ?? '').replace(/\s*min$/, '');
        return r.name;
    }).filter(Boolean).join(' · ');
}

/**
 * Die Abschnitte als Zeilen mit Zone, Dauer und (nur mit Tempi) Pace —
 * auch beim Ein- und Auslaufen, anders als `stepRows`.
 */
/** „4 × 1000 m Intervall“; trägt der Name die Menge schon („12 min Schwelle“), steht sie nur einmal da. */
function repeated(s, reps) {
    const amount = stepAmount(s);
    const label = s.label ?? '';
    if (reps <= 1) return label || 'Belastung';
    const withAmount = amount && label.startsWith(amount) ? label : [amount, label].filter(Boolean).join(' ');
    return `${reps} × ${withAmount || 'Belastung'}`;
}

export function stepList(card) {
    const steps = Array.isArray(card.steps) ? card.steps : [];
    const rows = [];
    for (let i = 0; i < steps.length; i++) {
        const s = steps[i];
        const reps = Number(s.repetitions) > 1 ? Number(s.repetitions) : 1;
        if (s.type === 'rest' && (reps > 1 || steps[i - 1]?.repetitions > 1)) continue;
        const name = s.type === 'warmup' ? (s.label ?? (s.swim ? 'Einschwimmen' : 'Einlaufen'))
            : s.type === 'cooldown' ? (s.label ?? (s.swim ? 'Ausschwimmen' : 'Auslaufen'))
            : s.type === 'rest' ? (s.label ?? 'Pause')
            : repeated(s, reps);
        rows.push({
            zone: Number(s.zone) || (s.type === 'rest' ? 1 : 2),
            name,
            amount: reps > 1 ? null : stepAmount(s),
            pace: card.paces ? (paceValue(s.pace_target) ?? (s.pace_100m ? `${s.pace_100m} /100 m` : null)) : null,
        });
    }
    return rows;
}

/** Die härteste Pace mit ihrem Namen: „Schwelle 4:41“. */
export function hardest(card) {
    const work = (card.steps ?? []).filter((s) => s.type === 'work' && s.pace_target);
    const pick = [...work].sort((a, b) => (b.zone ?? 0) - (a.zone ?? 0))[0];
    if (!pick) return null;
    const value = String(paceValue(pick.pace_target) ?? '').split(/[–-]/)[0].trim();
    const label = { 5: 'Intervall', 4: 'Schwelle', 3: 'Tempo' }[Number(pick.zone)] ?? 'Pace';
    return value ? `${label} ${value}` : null;
}

/**
 * Einen Link teilen: das Teilen-Menü des Telefons, sonst in die
 * Zwischenablage. Gibt `shared`, `copied`, `cancelled` oder `failed` zurück.
 */
export async function shareLink(url, { title = null, text = null, menu = true } = {}) {
    if (menu && navigator.share) {
        try {
            await navigator.share({ url, title: title ?? undefined, text: text ?? undefined });
            return 'shared';
        } catch (e) {
            if (e?.name === 'AbortError') return 'cancelled';
        }
    }
    try {
        await navigator.clipboard.writeText(url);
        return 'copied';
    } catch {
        return 'failed';
    }
}

/** Wie ein Datum als Chip aussieht: „Sa“ / „19.“ */
export function dayChip(date) {
    const d = new Date(`${date}T12:00:00`);
    return {
        date,
        day: d.toLocaleDateString('de-DE', { weekday: 'short' }).replace('.', ''),
        num: `${d.getDate()}.`,
    };
}

/** Die nächsten `n` Tage ab heute als `YYYY-MM-DD` (lokales Datum, nicht UTC). */
export function nextDays(n = 15) {
    const out = [];
    const d = new Date();
    d.setHours(12, 0, 0, 0);
    for (let i = 0; i < n; i++) {
        const x = new Date(d);
        x.setDate(d.getDate() + i);
        out.push(`${x.getFullYear()}-${String(x.getMonth() + 1).padStart(2, '0')}-${String(x.getDate()).padStart(2, '0')}`);
    }
    return out;
}
