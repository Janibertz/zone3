<script setup>
/**
 * „Dein Weg bis …“ (Board D, Jan 02.01.2027, nur in der Vorschau): der
 * Wochenumfang bis zum Rennen als Säulen, darunter die Stufe
 * Vorsichtig · Normal · Mutig. Alle drei Stufen kommen fertig vom Server
 * (`VolumeCurve`, dieselbe Formel wie das Gerüst); der Schalter wechselt im
 * Browser und zeigt sofort, was die Stufe heißt. Gesichert wird erst mit
 * „Übernehmen“, weil eine geschriebene nächste Woche dann neu rechnet und
 * zu den drei Neuberechnungen am Tag zählt.
 */
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import axios from 'axios';
import { router } from '@inertiajs/vue3';
import { fmtNum, hours } from '@/Composables/useFormat';

const props = defineProps({
    curve:   { type: Object, required: true },
    eventId: { type: Number, required: true },
    desk:    { type: Boolean, default: false },
});

const STEPS = [
    { key: 'careful', label: 'Vorsichtig' },
    { key: 'normal',  label: 'Normal' },
    { key: 'bold',    label: 'Mutig' },
];
const PHASE = {
    base:      { name: 'Grundlage', bar: 'bg-sport-easy' },
    build:     { name: 'Aufbau',    bar: 'bg-brand' },
    peak:      { name: 'Spitze',    bar: 'bg-accent' },
    taper:     { name: 'Taper',     bar: 'bg-sport-tempo' },
    race_week: { name: 'Rennen',    bar: 'bg-sport-race' },
};

const saved  = ref(props.curve.step);
const step   = ref(props.curve.step);
const unit   = ref('km');
const saving = ref(false);
const note   = ref(null);

const current = computed(() => props.curve.steps[step.value]);
const weeks   = computed(() => current.value.weeks);
const past    = computed(() => props.curve.past ?? []);

/** Säulen: gelaufene Wochen, dann die geplanten bis zur Rennwoche. */
const bars = computed(() => [
    ...past.value.map(w => ({ ...w, past: true })),
    ...weeks.value,
]);

const value = (w) => unit.value === 'km' ? w.km : w.min;
/**
 * Ein Maßstab für alle drei Stufen: die höchste Säule über Vorsichtig, Normal
 * und Mutig. Sonst streckt sich jede Stufe auf volle Höhe, und Mutig sieht
 * niedriger aus als Vorsichtig, obwohl die Wochen länger sind (Jan, 02.01.2027).
 */
const top   = computed(() => Math.max(
    ...past.value.map(value),
    ...Object.values(props.curve.steps).flatMap(s => s.weeks.map(value)),
    1,
));
const cap   = computed(() => unit.value === 'km' ? props.curve.time_km : props.curve.time_min);
/** Die Linie „deine Zeit“ steht nur, wenn sie in die Nähe der Säulen reicht. */
const showCap = computed(() => cap.value && cap.value <= top.value * 1.25);
const scale   = computed(() => (showCap.value ? Math.max(top.value, cap.value) : top.value) * 1.04);
const height  = (v) => `${Math.max(3, (v / scale.value) * 100)}%`;

const amount = (w) => unit.value === 'km'
    ? { value: fmtNum(w.km), unit: 'km' }
    : hours(w.min * 60);
const capLabel = computed(() => {
    if (!cap.value) return null;
    const a = unit.value === 'km' ? { value: fmtNum(cap.value), unit: 'km' } : hours(cap.value * 60);
    return `deine Zeit: ${a.value}\u00a0${a.unit}`;
});

const raceFlag = computed(() => {
    const [, m, d] = props.curve.race_on.split('-').map(Number);
    return `${d}.${m}.`;
});

/** „Halbmarathon Hannover“ → „Hannover“; sonst der ganze Name. */
const place = computed(() => {
    const name = props.curve.name ?? '';
    const short = name.replace(/^(halbmarathon|marathon|hm|\d+([,.]\d+)?\s*km(-lauf)?|\d+k)\s+/i, '').trim();
    return short || name;
});

/** Die Phasen der geplanten Wochen als Gruppen für Streifen und Namen. */
const groups = computed(() => {
    const out = [];
    for (const w of weeks.value) {
        const last = out[out.length - 1];
        if (last && last.phase === w.phase) last.n++;
        else out.push({ phase: w.phase, n: 1 });
    }
    return out;
});

/**
 * Die Namen unter dem Streifen stehen unter ihrer Phase; ein Name, der dort
 * keinen Platz hat, fällt weg (bei 320 px passte sonst nichts in eine Zeile).
 */
const strip = ref(null);
const stripWidth = ref(0);
let observer = null;
onMounted(() => {
    if (!strip.value || typeof ResizeObserver === 'undefined') return;
    observer = new ResizeObserver(([entry]) => { stripWidth.value = entry.contentRect.width; });
    observer.observe(strip.value);
});
onBeforeUnmount(() => observer?.disconnect());
const SHORT = { gelaufen: 'gel.', Grundlage: 'Grundl.' };
const cells = computed(() => [
    ...(past.value.length ? [{ n: past.value.length, name: 'gelaufen', bar: 'bg-surface-3' }] : []),
    ...groups.value.map(g => ({ n: g.n, name: PHASE[g.phase]?.name ?? '', bar: PHASE[g.phase]?.bar })),
]);

/**
 * Jeder Name steht genau unter seinem Streifen: er beginnt, wo der Streifen
 * beginnt; läuft er rechts aus dem Bild, endet er, wo sein Streifen endet.
 * Stoßen zwei Namen aneinander, rückt der spätere in die nächste Zeile —
 * verschoben wird kein Name (Tester, 02.01.2027: „Taper“ stand unter der
 * Spitze). Reicht es mit den langen Namen nicht, gelten Kurzformen in 10 px.
 */
const GAP_PX = 3;
function layoutLabels(names, charPx, gap, maxRows) {
    const W = stripWidth.value;
    const total = cells.value.reduce((t, c) => t + c.n, 0) || 1;
    const usable = W - GAP_PX * (cells.value.length - 1);
    const rowEnds = [];
    let start = 0;
    const items = [];
    for (const [i, c] of cells.value.entries()) {
        const cellStart = start;
        const cellEnd = start + (c.n / total) * usable;
        start = cellEnd + GAP_PX;
        const w = names[i].length * charPx + 2;
        let x = cellStart;
        // Passt der Name nicht nach rechts, endet er mit seinem Streifen
        // (per `right`, damit die echte Breite zählt, nicht die Schätzung).
        const right = x + w > W ? Math.max(0, W - cellEnd) : null;
        if (right !== null) x = Math.max(0, cellEnd - w);
        let row = rowEnds.findIndex(end => x >= end + gap);
        if (row === -1) {
            if (rowEnds.length >= maxRows) return null;
            row = rowEnds.length;
            rowEnds.push(0);
        }
        rowEnds[row] = x + w;
        items.push({ name: names[i], x, right, row });
    }
    return items;
}
const labels = computed(() => {
    if (!stripWidth.value) return { size: 11, rows: 1, items: [] };
    const full  = cells.value.map(c => c.name);
    const short = cells.value.map(c => SHORT[c.name] ?? c.name);
    const tries = [[full, 6.4, 6, 11, 1], [short, 5.8, 4, 10, 1], [full, 6.4, 6, 11, 2], [short, 5.8, 4, 10, 3]];
    for (const [names, charPx, gap, size, maxRows] of tries) {
        const items = layoutLabels(names, charPx, gap, maxRows);
        if (items) return { size, items, rows: Math.max(1, ...items.map(l => l.row + 1)) };
    }
    return { size: 10, rows: 1, items: [] };
});

const peak   = computed(() => current.value.peak);
const before = computed(() => current.value.before_race);

/** Zahl in der gewählten Einheit, für den Satz. */
const said = (w) => { const a = amount(w); return `${a.value}\u00a0${a.unit}`; };
const sentence = computed(() => {
    const pct = current.value.pct;
    if (step.value === 'careful') {
        return `Langsamer Aufbau: weniger Risiko für Überlastung, aber die höchste Woche bleibt bei ${said(peak.value)}. Gut nach einer Pause oder Verletzung.`;
    }
    if (step.value === 'bold') {
        const cap = current.value.first_cap;
        return `Schneller an der Spitze${cap > 0 ? `: ab Woche ${cap + 1} reicht deine Zeit nicht für mehr` : ''}. Mehr Belastung heißt mehr Risiko. Zeigen Uhr oder Tagesform mehrere Tage Ermüdung, zieht Zone3 eine leichtere Woche vor.`;
    }
    return `So plant Zone3 heute: jede Belastungswoche höchstens ${pct}\u00a0% mehr, nach drei Belastungswochen eine leichtere.`;
});
const dot = computed(() => ({ careful: 'bg-sport-easy', normal: 'bg-sport-tempo', bold: 'bg-sport-interval' })[step.value]);

const label = computed(() => bars.value
    .map(w => `${w.past ? 'gelaufen' : (PHASE[w.phase]?.name ?? '')}${w.recovery ? ' leicht' : ''} ${amount(w).value} ${amount(w).unit}`)
    .join(', '));

async function save() {
    saving.value = true;
    note.value = null;
    try {
        const { data } = await axios.patch(route('events.volume-step', props.eventId), { step: step.value });
        saved.value = data.step;
        if (data.replanning) {
            note.value = 'Gespeichert. Die nächste Woche wird angepasst, das dauert ein bis zwei Minuten.';
            router.reload({ preserveScroll: true });
        } else if (data.limit) {
            note.value = `Gespeichert. ${data.limit} Die nächste Woche plant Zone3 am Sonntag mit der neuen Stufe.`;
        } else {
            note.value = 'Gespeichert. Gilt ab der nächsten Woche, die laufende bleibt, wie sie ist.';
        }
    } catch (e) {
        note.value = e.response?.data?.error ?? 'Das hat nicht geklappt. Bitte versuch es noch einmal.';
    } finally {
        saving.value = false;
    }
}
</script>

<template>
    <section data-volume-curve :data-volume-step="saved" class="rounded-[26px] bg-surface px-3.5 pb-3.5 pt-4 text-ink" :class="desk ? 'lg:px-7 lg:pb-7 lg:pt-6' : ''">
        <div class="flex items-center justify-between gap-3">
            <div class="min-w-0">
                <h2 lang="de" class="hyphens-auto text-[20px] font-black leading-tight tracking-[-0.02em]">Dein Weg bis {{ place }}</h2>
                <p class="text-[13px] font-bold text-ink-3">{{ curve.weeks }} {{ curve.weeks === 1 ? 'Woche' : 'Wochen' }} · Säule = eine Woche</p>
            </div>
            <div class="flex shrink-0 gap-0.5 rounded-full bg-surface-2 p-[3px] text-[12px] font-extrabold" role="group" aria-label="Einheit">
                <button v-for="u in [{ k: 'km', l: 'km' }, { k: 'h', l: 'Std.' }]" :key="u.k" type="button"
                    :data-volume-unit="u.k" :aria-pressed="unit === u.k"
                    class="rounded-full px-2.5 py-[5px] transition-colors"
                    :class="unit === u.k ? 'bg-ink text-canvas' : 'text-ink'" @click="unit = u.k">{{ u.l }}</button>
            </div>
        </div>

        <div :class="desk ? 'lg:grid lg:grid-cols-[minmax(0,1fr)_360px] lg:gap-8' : ''">
            <div>
                <div class="relative mt-11 flex h-[170px] items-end gap-[3px]" role="img" :aria-label="label">
                    <div v-for="(w, i) in bars" :key="i" class="relative flex h-full min-w-0 flex-1 flex-col items-center justify-end"
                        :data-volume-week="w.past ? 'past' : w.phase" :data-volume-now="w.now ? '' : null">
                        <i class="block w-full rounded-t-[6px] rounded-b-[2px] transition-[height] duration-300 ease-out-strong"
                            :class="[
                                w.past ? 'bg-surface-3' : PHASE[w.phase]?.bar,
                                w.recovery && !w.past ? 'vc-rec' : '',
                                w.race ? 'ring-[3px] ring-inset ring-white' : '',
                            ]"
                            :style="{ height: height(value(w)) }" />
                        <span v-if="w.now" class="absolute -bottom-2 h-1.5 w-1.5 rounded-full bg-accent" />
                        <span v-if="w.race" class="absolute -right-0.5 -top-[30px] rotate-[5deg] whitespace-nowrap rounded-[8px] bg-sport-race px-[7px] py-1 text-[11px] font-black text-white motion-reduce:rotate-0">{{ raceFlag }}</span>
                    </div>
                    <div v-if="showCap" class="pointer-events-none absolute inset-x-0 border-t-2 border-dashed border-ink/45" :style="{ bottom: height(cap) }">
                        <span class="absolute -top-5 left-0 whitespace-nowrap text-[11px] font-extrabold text-ink-3" data-volume-cap>{{ capLabel }}</span>
                    </div>
                </div>

                <div ref="strip" class="mt-3 flex gap-[3px]" aria-hidden="true">
                    <i v-for="(c, i) in cells" :key="i" class="block h-2.5 min-w-0 rounded-full" :class="c.bar" :style="{ flex: c.n }" data-volume-phase />
                </div>
                <div class="relative mt-1.5 font-extrabold text-ink-3" :style="{ fontSize: `${labels.size}px`, height: `${labels.rows * 16}px` }" aria-hidden="true">
                    <span v-for="(l, i) in labels.items" :key="i" class="absolute whitespace-nowrap leading-4" :style="l.right === null ? { left: `${l.x}px`, top: `${l.row * 16}px` } : { right: `${l.right}px`, top: `${l.row * 16}px` }" data-volume-phase-label>{{ l.name }}</span>
                </div>
                <p class="mt-2 text-[12px] font-semibold text-ink-3" data-volume-forecast>Ab der übernächsten Woche eine Hochrechnung, jede Woche neu gerechnet.</p>
            </div>

            <div>
                <p class="mt-4 text-[13px] font-extrabold text-ink-3" id="volume-step-question">Wie schnell soll der Umfang wachsen?</p>
                <div class="mt-1.5 flex gap-1 rounded-full bg-surface-2 p-1" role="radiogroup" aria-labelledby="volume-step-question">
                    <button v-for="s in STEPS" :key="s.key" type="button" role="radio" :aria-checked="step === s.key"
                        :data-volume-choice="s.key"
                        class="flex h-[52px] min-w-0 flex-1 flex-col items-center justify-center rounded-full leading-[1.1] transition-colors"
                        :class="step === s.key ? 'bg-accent text-on-accent' : 'text-ink'" @click="step = s.key; note = null">
                        <span class="text-[15px] font-extrabold max-[359px]:text-[13px]">{{ s.label }}</span>
                        <small class="text-[11px] font-bold opacity-70">+{{ curve.steps[s.key].pct }}&nbsp;%</small>
                    </button>
                </div>

                <div class="mt-3 grid grid-cols-2 gap-2">
                    <div class="min-w-0 rounded-[18px] bg-surface-2 p-3" data-volume-peak>
                        <small class="block text-[11px] font-extrabold uppercase tracking-[0.06em] text-ink-3">Höchste Woche</small>
                        <b class="font-rounded text-[26px] font-black tracking-[-0.03em]">{{ amount(peak).value }}<em class="ml-0.5 text-[13px] not-italic text-ink-3">{{ amount(peak).unit }}</em></b>
                        <small class="block text-[12px] font-bold text-ink-3">Woche&nbsp;{{ peak.index + 1 }}</small>
                    </div>
                    <div v-if="before" class="min-w-0 rounded-[18px] bg-surface-2 p-3" data-volume-before>
                        <small class="block text-[11px] font-extrabold uppercase tracking-[0.06em] text-ink-3">Woche vor dem Rennen</small>
                        <b class="font-rounded text-[26px] font-black tracking-[-0.03em]">{{ amount(before).value }}<em class="ml-0.5 text-[13px] not-italic text-ink-3">{{ amount(before).unit }}</em></b>
                    </div>
                </div>

                <div class="mt-3 grid grid-cols-[10px_minmax(0,1fr)] items-start gap-2.5 rounded-[18px] bg-surface-2 px-3.5 py-3 text-[15px] leading-[1.4]" data-volume-sentence>
                    <i class="mt-1.5 block h-2.5 w-2.5 rounded-full" :class="dot" />
                    <span>{{ sentence }}</span>
                </div>

                <button v-if="step !== saved" type="button" data-volume-save :disabled="saving"
                    class="mt-3 flex h-12 w-full items-center justify-center rounded-full bg-accent text-[15px] font-black text-on-accent transition-transform duration-150 ease-out-strong active:scale-[0.97] disabled:opacity-60"
                    @click="save">
                    {{ STEPS.find(s => s.key === step).label }} übernehmen
                </button>
                <p v-if="step !== saved" class="mt-2 text-[13px] text-ink-3">Gilt ab der nächsten Woche, die laufende bleibt, wie sie ist.</p>
                <p v-if="note" class="mt-2 text-[13px] font-semibold text-ink-3" data-volume-note role="status">{{ note }}</p>
            </div>
        </div>
    </section>
</template>

<style scoped>
.vc-rec {
    background-image: repeating-linear-gradient(135deg, rgb(0 0 0 / 0.18) 0 4px, transparent 4px 8px);
}
</style>
