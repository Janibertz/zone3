<script setup>
import { computed, ref } from 'vue';
import { DAY_KEYS, DAY_SHORT, PART_KINDS, minutesLabel, snapMinutes } from '@/Composables/useTrainingSetup';

/**
 * Die Woche als Säulen zum Ziehen (Konzept 3, Mockup „Studio“).
 *
 * Höhe = Zeit an dem Tag, darin farbig, was der Plan dort setzt (aus dem
 * Gerüst, ohne KI). Mit dem Finger über die Woche streichen setzt die Zeit
 * jedes Tages, über den man fährt („malen“); ein Tipp öffnet den Tag. Ein
 * freier Tag wird nur per Tipp wieder Trainingstag — sonst würde ein
 * Streichen ihn aus Versehen belegen.
 */
const props = defineProps({
    /** Wochenraster: { monday: { available, duration_min, second_min, fixed } … } */
    grid:     { type: Object, required: true },
    /** Tage aus der Übersicht (`parts` je Tag, null ohne Plan). */
    days:     { type: Array, required: true },
    hasPlan:  { type: Boolean, default: false },
    /** Am Desktop: der Tag, den die Tastatur bewegt. */
    selected: { type: Number, default: null },
    /** Höhe des Bereichs für die Säulen (ohne Beschriftung). */
    height:   { type: Number, default: 240 },
});

const emit = defineEmits(['change', 'tap', 'open', 'select', 'drop-bike']);

const area = ref(null);

// Maßstab: zwei Stunden füllen die Höhe, mehr staucht. Während einer Geste
// bleibt er fest, sonst wandert die Säule unter dem Finger weg.
const liveMax = computed(() => Math.max(120, ...DAY_KEYS.map(k => props.grid[k].available ? Number(props.grid[k].duration_min) || 0 : 0)));
const frozenMax = ref(null);
const maxMin = computed(() => frozenMax.value ?? liveMax.value);
const px = (min) => Math.max(36, Math.round((min / maxMin.value) * props.height));

const bars = computed(() => DAY_KEYS.map((key, i) => {
    const g = props.grid[key];
    const day = props.days[i] ?? {};
    // Die Teile passen nur zur Zeit, mit der sie gerechnet wurden.
    const parts = (day.parts ?? []).filter(p => p.minutes > 0);
    const total = parts.reduce((s, p) => s + p.minutes, 0);
    return {
        key, i,
        short: DAY_SHORT[i],
        available: g.available,
        minutes: Number(g.duration_min) || 0,
        fixed: g.fixed,
        second: g.second_min,
        parts: parts.map(p => ({ ...p, share: total ? p.minutes / total : 0 })),
        rest: props.hasPlan && day.parts !== null && parts.length === 0,
    };
}));

const kindClass = (kind) => PART_KINDS[kind]?.bg ?? 'bg-accent';

// ── Geste ───────────────────────────────────────────────────────────────────
let start = null;
let painted = false;

function columnAt(x) {
    const cols = area.value?.querySelectorAll('[data-col]') ?? [];
    let best = null;
    cols.forEach((el) => {
        const r = el.getBoundingClientRect();
        if (x >= r.left - 5 && x <= r.right + 5) best = Number(el.dataset.col);
    });
    return best;
}

function minutesAt(y) {
    const r = area.value.querySelector('[data-base]').getBoundingClientRect();
    return snapMinutes(((r.bottom - y) / props.height) * maxMin.value);
}

function onDown(e) {
    if (e.button !== undefined && e.button !== 0) return;
    start = { x: e.clientX, y: e.clientY, col: columnAt(e.clientX), id: e.pointerId };
    painted = false;
    frozenMax.value = liveMax.value;
}

function onMove(e) {
    if (!start || e.pointerId !== start.id) return;
    if (!painted) {
        if (Math.hypot(e.clientX - start.x, e.clientY - start.y) < 6) return;
        painted = true;
        area.value.setPointerCapture?.(e.pointerId);
    }
    e.preventDefault();
    const col = columnAt(e.clientX);
    if (col === null) return;
    const key = DAY_KEYS[col];
    if (!props.grid[key].available) return;
    const min = minutesAt(e.clientY);
    if (min !== Number(props.grid[key].duration_min)) {
        emit('change', { key, minutes: min });
    }
    emit('select', col);
}

function onUp(e) {
    if (!start) return;
    const was = start;
    start = null;
    frozenMax.value = null;
    if (!painted && was.col !== null) emit('tap', was.col);
    painted = false;
    area.value?.releasePointerCapture?.(e.pointerId);
}

function onCancel() {
    start = null;
    painted = false;
    frozenMax.value = null;
}

// Rad-Karte am Desktop auf einen Tag ziehen = Lieblingstag fürs Rad.
function onDragOver(e) {
    if (e.dataTransfer?.types?.includes('text/zone3-sport')) e.preventDefault();
}
function onDrop(e, i) {
    if (e.dataTransfer?.getData('text/zone3-sport') === 'bike') {
        e.preventDefault();
        emit('drop-bike', DAY_KEYS[i]);
    }
}
</script>

<template>
    <div ref="area" class="select-none" style="touch-action: none"
        @pointerdown="onDown" @pointermove="onMove" @pointerup="onUp" @pointercancel="onCancel">
        <div data-base class="flex items-end gap-2.5" :style="{ height: `${height + 34}px` }">
            <div v-for="b in bars" :key="b.key" :data-col="b.i"
                class="flex min-w-0 flex-1 flex-col items-center justify-end self-stretch"
                @dblclick="emit('open', b.i)" @dragover="onDragOver" @drop="onDrop($event, b.i)">
                <template v-if="b.available">
                    <span class="mb-1.5 whitespace-nowrap text-[15px] font-bold tabular-nums text-ink">
                        <span v-if="b.fixed" aria-hidden="true">📌</span>{{ minutesLabel(b.minutes) }}
                    </span>
                    <div class="relative flex w-full flex-col-reverse overflow-hidden rounded-[14px] transition-[height] duration-150 ease-out-strong"
                        :class="[
                            b.parts.length ? '' : (b.rest ? 'bg-surface-3' : 'bg-accent'),
                            selected === b.i ? 'ring-2 ring-ink ring-offset-2 ring-offset-canvas' : '',
                        ]"
                        :style="{ height: `${px(b.minutes)}px` }">
                        <div v-for="(p, n) in b.parts" :key="n" :class="kindClass(p.kind)" :style="{ flexGrow: p.share, flexBasis: 0 }" />
                        <span v-if="b.rest" class="absolute inset-x-0 bottom-2 text-center text-[11px] font-semibold text-ink-3">Ruhe</span>
                        <span class="absolute left-1/2 top-2 h-[5px] w-[22px] -translate-x-1/2 rounded-full bg-white/85" aria-hidden="true" />
                    </div>
                </template>
                <div v-else class="flex h-10 w-full items-center justify-center rounded-[14px] border-2 border-dashed border-line-strong text-[12px] text-ink-3"
                    :class="selected === b.i ? 'ring-2 ring-ink ring-offset-2 ring-offset-canvas' : ''">frei</div>
            </div>
        </div>
        <div class="mt-2 flex gap-2.5">
            <button v-for="b in bars" :key="b.key" type="button"
                class="flex-1 text-center text-[14px] font-bold"
                :class="b.available ? 'text-ink' : 'text-ink-3'"
                @pointerdown.stop @click="emit('tap', b.i)">{{ b.short }}</button>
        </div>
    </div>
</template>
