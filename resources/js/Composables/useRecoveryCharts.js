import { ref, computed } from 'vue';
import { hoursFromDecimal } from '@/Composables/useFormat';
import { SLEEP_SCORE_ZONES, TONE_COLOR, zoneOf } from '@/Composables/useRecoveryGauges.js';

/**
 * Die Verläufe unter Statistik → Erholung: Zeitraum, Tage, je Kennzahl die
 * Punkte fürs Diagramm. Eine Stelle für die alte Ansicht (`GarminRecovery`)
 * und die mutige am Telefon (`Stats/Bold/RecoveryView`), damit beide dieselben
 * Zahlen zeigen.
 *
 * props: { metrics: { latest, series }, activities: [...] }
 * colors: andere Farben je Kennzahl (hrv, rhr, sleep, energy), sonst die Tokens.
 */
export function useRecoveryCharts(props, colors = {}) {
    /**
     * Farben kommen aus den Design-Tokens, damit Hell und Dunkel automatisch
     * mitgehen. In SVG-Attributen brauchen wir sie als CSS-Funktion.
     */
    const C = {
        hrv:    'rgb(var(--z-info))',
        rhr:    'rgb(var(--z-danger))',
        sleep:  'rgb(var(--z-accent))',
        energy: 'rgb(var(--z-success))',
        ...colors,
    };

    const rangeDays = ref(30);
    const RANGES = [14, 30, 60];

    function ymd(d) {
        return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
    }
    function fmtDM(dateStr) {
        const d = new Date(dateStr + 'T00:00:00');
        return `${String(d.getDate()).padStart(2, '0')}.${String(d.getMonth() + 1).padStart(2, '0')}`;
    }

    const seriesByDate = computed(() => {
        const m = {};
        (props.metrics?.series ?? []).forEach(r => { m[r.date] = r; });
        return m;
    });

    // Volle Kalenderspanne, damit fehlende Tage Lücken werden statt Nullen.
    const days = computed(() => {
        const out = [];
        const end = new Date(); end.setHours(0, 0, 0, 0);
        for (let i = rangeDays.value - 1; i >= 0; i--) {
            const d = new Date(end); d.setDate(end.getDate() - i);
            const r = seriesByDate.value[ymd(d)] || {};
            out.push({
                date: ymd(d),
                hrv:                r.hrv ?? null,
                resting_hr:         r.resting_hr ?? null,
                sleep_hours:        r.sleep_hours ?? null,
                sleep_score:        r.sleep_score ?? null,
                body_battery_low:   r.body_battery_low ?? null,
                body_battery_high:  r.body_battery_high ?? null,
                stress_avg:         r.stress_avg ?? null,
                steps:              r.steps ?? null,
                vo2max:             r.vo2max ?? null,
            });
        }
        return out;
    });

    function series(key) { return days.value.map(d => d[key]).filter(v => v !== null && v !== undefined); }
    function stat(key) {
        const a = series(key);
        if (!a.length) return null;
        const mean = a.reduce((s, v) => s + v, 0) / a.length;
        const sd = Math.sqrt(a.reduce((s, v) => s + (v - mean) ** 2, 0) / a.length);
        return { mean, sd, min: Math.min(...a), max: Math.max(...a), last: a[a.length - 1], n: a.length };
    }

    const daysWithData = computed(() =>
        days.value.filter(d => ['hrv', 'resting_hr', 'sleep_hours', 'sleep_score', 'body_battery_high', 'stress_avg', 'steps', 'vo2max']
            .some(k => d[k] !== null)).length);

    const hasData = computed(() => daysWithData.value > 0 || props.activities.length > 0);

    // ── Verläufe ────────────────────────────────────────────────────────────────
    /**
     * Ein Diagramm über 60 Tage mit drei Werten ist eine leere Fläche mit einem
     * Strich. Solange weniger Tage da sind, zeigt es nur die Tage seit dem
     * ersten Wert, mindestens eine Woche.
     */
    const chartDays = computed(() => {
        const first = days.value.findIndex(d => ['hrv', 'resting_hr', 'sleep_hours', 'sleep_score', 'body_battery_high']
            .some(k => d[k] !== null));
        if (first < 0) return days.value;

        return days.value.slice(Math.min(first, Math.max(0, days.value.length - 7)));
    });

    /** Bei einer Woche reicht der Wochentag; Datumsangaben stießen dort aneinander. */
    const dayLabel = (date) => chartDays.value.length <= 8
        ? new Date(date + 'T00:00:00').toLocaleDateString('de-DE', { weekday: 'short' }).replace('.', '')
        : fmtDM(date) + '.';
    const avg = (key) => {
        const a = chartDays.value.map(d => d[key]).filter(v => v !== null);
        return a.length ? a.reduce((s, v) => s + v, 0) / a.length : null;
    };
    /** „Ø 3 Tage" zählt die Tage mit Wert, nicht die Breite des Diagramms. */
    const avgLabel = (key) => {
        const n = chartDays.value.filter(d => d[key] !== null).length;
        return `Ø ${n} ${n === 1 ? 'Tag' : 'Tage'}`;
    };
    const hm = (h) => `${hoursFromDecimal(h)} h`;

    function line(key) {
        const points = chartDays.value.map(d => ({ date: d.date, label: dayLabel(d.date), value: d[key] }));
        const a = avg(key);

        return points.some(p => p.value !== null)
            ? { points, summary: { label: avgLabel(key), value: Math.round(a).toLocaleString('de-DE') } }
            : null;
    }

    const hrvChart = computed(() => {
        const c = line('hrv');
        const s = stat('hrv');
        // Der Normalbereich braucht ein paar Werte, sonst ist die Streuung Zufall.
        return c && { ...c, band: s && s.n >= 7 ? { from: s.mean - s.sd, to: s.mean + s.sd } : null };
    });
    const rhrChart = computed(() => line('resting_hr'));

    // ── Schlaf: Schlafwert in Garmins Stufen, ohne Wert die Stunden ──────────────
    const sleepChart = computed(() => {
        if (series('sleep_score').length) {
            const points = chartDays.value.map(d => ({
                date: d.date, label: dayLabel(d.date), value: d.sleep_score,
                color: d.sleep_score != null ? TONE_COLOR[zoneOf(SLEEP_SCORE_ZONES, d.sleep_score).tone] : null,
                note: d.sleep_score != null
                    ? [zoneOf(SLEEP_SCORE_ZONES, d.sleep_score).label, d.sleep_hours != null ? hm(d.sleep_hours) : null].filter(Boolean).join(' · ')
                    : null,
            }));
            return { score: true, points, summary: { label: avgLabel('sleep_score'), value: Math.round(avg('sleep_score')) } };
        }
        if (!series('sleep_hours').length) return null;

        const points = chartDays.value.map(d => ({
            date: d.date, label: dayLabel(d.date), value: d.sleep_hours,
            color: d.sleep_hours != null && d.sleep_hours < 6 ? C.rhr : C.sleep,
        }));
        return { score: false, points, summary: { label: avgLabel('sleep_hours'), value: avg('sleep_hours').toLocaleString('de-DE', { maximumFractionDigits: 1 }) } };
    });

    // ── Body Battery als Tagesspanne ─────────────────────────────────────────────
    const bbChart = computed(() => {
        if (!series('body_battery_high').length) return null;
        const points = chartDays.value.map(d => ({
            date: d.date, label: dayLabel(d.date), value: d.body_battery_high, lo: d.body_battery_low,
            color: d.body_battery_high != null && d.body_battery_high < 50 ? C.rhr : C.energy,
        }));
        return { points, summary: { label: `Höchstwert, ${avgLabel('body_battery_high')}`, value: Math.round(avg('body_battery_high')) } };
    });

    // ── Kilometer pro Kalenderwoche ──────────────────────────────────────────────
    function isoWeek(d) {
        const t = new Date(Date.UTC(d.getFullYear(), d.getMonth(), d.getDate()));
        const day = (t.getUTCDay() + 6) % 7; t.setUTCDate(t.getUTCDate() - day + 3);
        const first = new Date(Date.UTC(t.getUTCFullYear(), 0, 4));
        const week = 1 + Math.round(((t - first) / 86400000 - 3 + ((first.getUTCDay() + 6) % 7)) / 7);
        return `${t.getUTCFullYear()}-${String(week).padStart(2, '0')}`;
    }
    const rangeStart = computed(() => { const d = new Date(); d.setHours(0, 0, 0, 0); d.setDate(d.getDate() - (rangeDays.value - 1)); return d; });
    const actsInRange = computed(() => props.activities.filter(a => a.date && new Date(a.date + 'T00:00:00') >= rangeStart.value));
    const weeklyKm = computed(() => {
        const map = {};
        actsInRange.value.forEach(a => { if (!a.distance_km) return; const wk = isoWeek(new Date(a.date + 'T00:00:00')); map[wk] = (map[wk] || 0) + a.distance_km; });
        const nowWk = isoWeek(new Date());
        const keys = Object.keys(map).sort();
        if (!keys.length) return null;
        const points = keys.map(wk => ({
            date: wk, label: 'KW ' + Number(wk.slice(-2)), title: `KW ${Number(wk.slice(-2))}${wk === nowWk ? ' (läuft)' : ''}`,
            value: Math.round(map[wk] * 10) / 10,
            color: wk === nowWk ? 'rgb(var(--z-info) / 0.45)' : C.hrv,
        }));
        const done = keys.filter(k => k !== nowWk).map(k => map[k]);
        return {
            points,
            summary: done.length ? { label: 'Ø je Woche', value: (done.reduce((s, v) => s + v, 0) / done.length).toLocaleString('de-DE', { maximumFractionDigits: 1 }) } : null,
        };
    });

    // ── Rohdaten ─────────────────────────────────────────────────────────────────
    const rawOpen = ref(false);
    const dateSpan = computed(() => {
        const d = days.value;
        return d.length ? `${fmtDM(d[0].date)} – ${fmtDM(d[d.length - 1].date)}` : '';
    });
    /**
     * Zahl fuers Auge. Nicht darstellbare Werte werden zu „–" statt zu „NaN" —
     * genau das stand hier, weil unten das Ref selbst statt seines Werts
     * uebergeben wurde.
     */
    function nf(v, digits = 0) {
        const n = Number(v);

        return (v == null || !Number.isFinite(n))
            ? '–'
            : n.toLocaleString('de-DE', { minimumFractionDigits: digits, maximumFractionDigits: digits });
    }

    return { C, rangeDays, RANGES, fmtDM, days, daysWithData, hasData, hrvChart, rhrChart, sleepChart, bbChart, weeklyKm, rawOpen, dateSpan, nf, stat, hm };
}
