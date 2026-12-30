<script setup>
/**
 * „Schwelle im Verlauf“ unter Statistik → Form (Jan, 30.12.2026, Mockup
 * „Schwelle im Verlauf“ abgenommen). Oben die geltende Schwelle mit der
 * Veränderung im Zeitraum, darunter die Kurve: oben ist schneller,
 * orange die Messungen aus den Läufen, blaue Rauten Bestzeiten.
 *
 * Die Daten kommen fertig aus `ThresholdTrend::forUser()` (ein Jahr zurück);
 * hier wird nur nach 3, 6 oder 12 Monaten gefiltert und gezeichnet. Linie,
 * Veränderung und „Erste · Schnellste · Jetzt“ lesen alle `trend.series`
 * (was galt, bis zur geltenden Schwelle von heute) — so kann „Jetzt“ nie
 * schneller sein als „Schnellste“, und ein Wechsel der Quelle ist kein
 * Formgewinn.
 * Beschriftungen stehen als HTML neben dem SVG, nie im SVG: gestreckt
 * landete Schrift dort einmal bei 6 px (03.11.2026).
 */
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { pace, paceTicks, secondsSpan } from '@/Composables/useFormat';

const props = defineProps({
    trend: { type: Object, required: true },
    hasPredictions: { type: Boolean, default: false },
});

const RANGES = [
    { months: 3, name: '3 Monate' },
    { months: 6, name: '6 Monate' },
    { months: 12, name: 'Jahr' },
];
const months = ref(6);
const picked = ref(null);
watch(months, () => { picked.value = null; });

const day = (iso) => {
    const [y, m, d] = String(iso).split('-').map(Number);
    return new Date(y, m - 1, d);
};
const short = (date) => `${date.getDate()}.${date.getMonth() + 1}.`;

const end = computed(() => day(props.trend.to));
const start = computed(() => {
    const s = new Date(end.value);
    s.setMonth(s.getMonth() - months.value);
    return s;
});

const all = computed(() => ({
    m: (props.trend.measurements ?? []).map((p) => ({ ...p, t: day(p.date), kind: 'm' })),
    b: (props.trend.bests ?? []).map((p) => ({ ...p, t: day(p.date), kind: 'b' })),
    // Was galt: Messungen bis zum ersten gemerkten Stand, dann die Stände, am Ende heute.
    g: (props.trend.series ?? []).map((p) => ({ ...p, t: day(p.date), kind: 's' })),
}));

const inRange = (p) => p.t >= start.value && p.t <= end.value;
const points = computed(() => all.value.m.filter(inRange));
const bests = computed(() => all.value.b.filter(inRange));

/** Der Wert, der zu Beginn des Zeitraums galt: der letzte Punkt der Reihe davor, sonst der erste darin. */
const startPoint = computed(() => all.value.g.filter((p) => p.t < start.value).at(-1) ?? all.value.g.find(inRange) ?? null);

/** Die Linie: ab dem Startwert (am Beginn des Zeitraums) bis zur geltenden Schwelle von heute. */
const line = computed(() => {
    const s = startPoint.value;
    if (!s) return [];
    const head = s.t < start.value ? { ...s, t: start.value, clamped: true } : s;
    return [head, ...all.value.g.filter((p) => inRange(p) && p !== s)];
});
const enough = computed(() => line.value.length + bests.value.length >= 2);

const nowPoint = computed(() => all.value.g.at(-1) ?? null);
const now = computed(() => props.trend.now?.pace_sec ?? nowPoint.value?.pace_sec ?? null);

const diff = computed(() => (startPoint.value && now.value ? now.value - startPoint.value.pace_sec : null));
const since = computed(() => {
    if (!startPoint.value) return null;
    const t = startPoint.value.t < start.value ? start.value : startPoint.value.t;
    return t.toLocaleString('de-DE', { month: 'long' });
});
const sentence = computed(() => {
    if (diff.value === null || !since.value) return null;
    if (diff.value === 0) return `seit ${since.value} gleich`;
    return `seit ${since.value} ${secondsSpan(diff.value)} ${diff.value < 0 ? 'schneller' : 'langsamer'}`;
});
/** Woher „Jetzt“ kommt; gilt sie nicht aus der Messung, steht das ausdrücklich da. */
const origin = computed(() => {
    const n = props.trend.now;
    if (!n?.label) return null;
    return n.source === 'threshold' ? n.label : `gilt ${n.label}`;
});
const sticker = computed(() => {
    if (diff.value === null || diff.value === 0) return null;
    return `${diff.value < 0 ? '−' : '+'}${secondsSpan(diff.value)}`;
});

const slower = computed(() => (diff.value ?? 0) > 0);

const rows = computed(() => {
    if (!line.value.length || !startPoint.value) return [];
    const fastest = line.value.reduce((a, b) => (b.pace_sec < a.pace_sec ? b : a));
    return [
        { name: 'Erste', pace: startPoint.value.pace_sec, date: short(startPoint.value.t) },
        { name: 'Schnellste', pace: fastest.pace_sec, date: short(fastest.t) },
        { name: 'Jetzt', pace: now.value, date: short(end.value) },
    ];
});

/* ── Zeichnen in echter Breite ─────────────────────────────────────── */

const box = ref(null);
const width = ref(320);
let observer = null;
onMounted(() => {
    if (!box.value) return;
    width.value = box.value.clientWidth || 320;
    observer = new ResizeObserver(([entry]) => { width.value = Math.round(entry.contentRect.width) || 320; });
    observer.observe(box.value);
});
onBeforeUnmount(() => observer?.disconnect());

const H = 210;
const LEFT = 38;   // Platz für die Pace links
const BOTTOM = 22; // Platz für die Monate

const chart = computed(() => {
    if (!enough.value) return null;

    const W = width.value;
    const values = [...points.value, ...bests.value, ...line.value].map((p) => p.pace_sec);
    // Schritt nach Spanne (3 bis 5 Beschriftungen), Achse auf ganze Schritte erweitert.
    const ticks = paceTicks(Math.min(...values) - 2, Math.max(...values) + 2);
    const step = ticks[1] - ticks[0];
    const lo = ticks[0];
    const hi = ticks[ticks.length - 1];
    const span = end.value - start.value || 1;

    const x = (t) => LEFT + ((t - start.value) / span) * (W - LEFT - 8);
    const y = (s) => 12 + ((s - lo) / (hi - lo)) * (H - BOTTOM - 20);

    const grid = [];
    for (let s = lo; s <= hi; s += step) grid.push({ y: y(s), text: pace(s) });

    const monthsOut = [];
    const every = months.value === 12 && W < 420 ? 2 : 1;
    let i = 0;
    for (let m = new Date(start.value.getFullYear(), start.value.getMonth() + 1, 1); m <= end.value; m.setMonth(m.getMonth() + 1)) {
        if (i++ % every === 0) monthsOut.push({ x: x(m), text: m.toLocaleString('de-DE', { month: 'short' }) });
    }

    let path = '';
    line.value.forEach((p, k) => { path += k ? ` H${x(p.t).toFixed(1)} V${y(p.pace_sec).toFixed(1)}` : `M${x(p.t).toFixed(1)} ${y(p.pace_sec).toFixed(1)}`; });
    if (line.value.length) path += ` H${x(end.value).toFixed(1)}`;

    const mark = (p, key) => ({ ...p, key, cx: x(p.t), cy: y(p.pace_sec) });

    return {
        W,
        grid,
        months: monthsOut,
        path,
        points: points.value.map((p, k) => mark(p, `m${k}`)),
        bests: bests.value.map((p, k) => mark(p, `b${k}`)),
        // Die geltende Schwelle als Punkt nur, wo sie nicht die Messung ist (Bestzeit, Uhr, Läufe).
        snaps: line.value.filter((p) => !p.clamped && p.source !== 'threshold').map((p, k) => mark(p, `s${k}`)),
    };
});

const tip = computed(() => {
    const p = picked.value;
    if (!p) return null;
    if (p.kind === 'b') return `${short(p.t)}: ${pace(p.pace_sec)} /km · aus der Bestzeit ${p.distance} in ${p.time}`;
    if (p.kind === 's') return `${short(p.t)}: ${pace(p.pace_sec)} /km · gilt${p.label ? ` ${p.label}` : ''}`;
    return `${short(p.t)}: ${pace(p.pace_sec)} /km · gemessen aus deinen Läufen`;
});
</script>

<template>
    <section data-threshold-trend class="flex flex-col gap-3">
        <div class="relative overflow-hidden rounded-[26px] bg-sport-race px-[18px] pb-5 pt-5 text-white [clip-path:polygon(0_0,100%_0,100%_92%,0_100%)]">
            <span v-if="sticker" data-trend-sticker
                class="absolute right-3.5 top-4 rotate-[5deg] whitespace-nowrap rounded-[10px] px-2.5 py-1.5 text-[14px] font-black leading-none text-[#0B0B12] motion-reduce:rotate-0" :class="slower ? 'bg-sport-tempo' : 'bg-sport-long'">{{ sticker }}</span>
            <h2 class="text-[13px] font-bold opacity-85">Schwelle im Verlauf</h2>
            <p v-if="now" class="mt-0.5 flex items-end gap-1">
                <span class="font-rounded text-[56px] font-black leading-none tracking-[-0.04em] max-[359px]:text-[46px]">{{ pace(now) }}</span>
                <span class="pb-1.5 text-[18px] font-bold opacity-80">/km</span>
            </p>
            <p class="mt-1.5 pr-2 text-[13px] font-semibold opacity-85">
                <template v-if="sentence">{{ sentence }}</template><template v-if="sentence && origin"> · </template><template v-if="origin">{{ origin }}</template>
            </p>
        </div>

        <div class="rounded-[24px] bg-surface p-4">
            <div class="mb-2.5 flex gap-1.5">
                <button v-for="r in RANGES" :key="r.months" type="button" :data-trend-range="r.months" :aria-pressed="months === r.months"
                    class="min-h-[36px] whitespace-nowrap rounded-full px-3 text-[13px] font-extrabold transition active:opacity-60"
                    :class="months === r.months ? 'bg-accent text-on-accent' : 'bg-canvas text-ink'"
                    @click="months = r.months">{{ r.name }}</button>
            </div>

            <div ref="box" class="relative w-full" :style="{ height: `${H}px` }" data-trend-chart>
                <template v-if="chart">
                    <svg :width="chart.W" :height="H" :viewBox="`0 0 ${chart.W} ${H}`" class="absolute inset-0 block overflow-visible" role="img" aria-label="Verlauf der Schwellenpace, oben schneller">
                        <line v-for="g in chart.grid" :key="`g${g.y}`" :x1="LEFT" :x2="chart.W - 6" :y1="g.y" :y2="g.y" class="stroke-line" stroke-width="1" />
                        <path v-if="chart.path" :d="chart.path" fill="none" class="stroke-accent" stroke-width="3" stroke-linejoin="round" />
                        <g v-for="p in chart.snaps" :key="p.key" data-trend-point="snapshot" role="button" tabindex="0" :aria-label="`Geltende Schwelle ${pace(p.pace_sec)}`"
                            class="cursor-pointer outline-none" @click="picked = p" @keydown.enter="picked = p">
                            <circle :cx="p.cx" :cy="p.cy" r="14" fill="transparent" />
                            <circle :cx="p.cx" :cy="p.cy" r="3.5" class="fill-ink" />
                        </g>
                        <g v-for="p in chart.points" :key="p.key" data-trend-point="measurement" role="button" tabindex="0" :aria-label="`Messung ${pace(p.pace_sec)}`"
                            class="cursor-pointer outline-none" @click="picked = p" @keydown.enter="picked = p">
                            <circle :cx="p.cx" :cy="p.cy" r="14" fill="transparent" />
                            <circle :cx="p.cx" :cy="p.cy" :r="picked?.key === p.key ? 7 : 5" class="fill-surface stroke-accent" stroke-width="2.5" />
                        </g>
                        <g v-for="p in chart.bests" :key="p.key" data-trend-point="best" role="button" tabindex="0" :aria-label="`Bestzeit ${p.distance}`"
                            class="cursor-pointer outline-none" @click="picked = p" @keydown.enter="picked = p">
                            <circle :cx="p.cx" :cy="p.cy" r="14" fill="transparent" />
                            <rect :x="p.cx - 5" :y="p.cy - 5" width="10" height="10" class="fill-sport-race" :transform="`rotate(45 ${p.cx} ${p.cy})`" />
                        </g>
                    </svg>
                    <span v-for="g in chart.grid" :key="`l${g.y}`" class="pointer-events-none absolute left-0 -translate-y-1/2 text-[11px] font-semibold tabular-nums text-ink-3" :style="{ top: `${g.y}px` }">{{ g.text }}</span>
                    <span v-for="m in chart.months" :key="`m${m.x}`" class="pointer-events-none absolute bottom-0 -translate-x-1/2 whitespace-nowrap text-[11px] font-semibold text-ink-3" :style="{ left: `${m.x}px` }">{{ m.text }}</span>
                </template>
                <p v-else data-trend-empty class="flex h-full items-center justify-center px-6 text-center text-[14px] font-semibold text-ink-3">
                    Der Verlauf erscheint, sobald es mehr Messungen gibt.
                </p>
            </div>

            <template v-if="chart">
                <div class="mt-1.5 flex flex-wrap gap-x-3.5 gap-y-1 text-[12px] text-ink-3">
                    <span class="inline-flex items-center gap-1.5"><i class="inline-block h-[3px] w-3.5 rounded-full bg-accent" aria-hidden="true" />Schwelle, die galt</span>
                    <span v-if="chart.points.length" class="inline-flex items-center gap-1.5"><i class="inline-block h-2.5 w-2.5 rounded-full border-[2.5px] border-accent bg-surface" aria-hidden="true" />Messung</span>
                    <span v-if="chart.bests.length" class="inline-flex items-center gap-1.5"><i class="inline-block h-2.5 w-2.5 rotate-45 rounded-[2px] bg-sport-race" aria-hidden="true" />Bestzeit</span>
                    <span v-if="chart.snaps.length" class="inline-flex items-center gap-1.5"><i class="inline-block h-2 w-2 rounded-full bg-ink" aria-hidden="true" />Gilt</span>
                </div>
                <p class="mt-2.5 text-[13px] text-ink-3" data-trend-tip>{{ tip ?? 'Tipp auf einen Punkt für Details.' }}</p>
            </template>

            <div v-if="rows.length" class="mt-3 grid grid-cols-3 gap-2">
                <div v-for="r in rows" :key="r.name" class="min-w-0 rounded-[16px] bg-canvas p-2.5">
                    <span class="block truncate text-[12px] text-ink-3">{{ r.name }}</span>
                    <b class="block whitespace-nowrap font-rounded text-[22px] font-black leading-tight tracking-[-0.03em] text-ink max-[359px]:text-[19px]">{{ pace(r.pace) ?? '–' }}</b>
                    <span class="block text-[12px] tabular-nums text-ink-3">{{ r.date }}</span>
                </div>
            </div>

            <p v-if="hasPredictions" class="mt-3 text-[12px] text-ink-3">Die Prognosen darunter rechnen mit der Schwelle von heute.</p>
        </div>
    </section>
</template>
