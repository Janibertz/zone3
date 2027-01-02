<script setup>
import { computed } from 'vue';
import { sessionType } from '@/Composables/useSessionTypes';
import { activityTone } from '@/Composables/useActivityTypes';

/**
 * Der Monat im mutigen Design (Paket 6, Board „Monat“, Jan 24.12.2026): jeder
 * Tag ist ein Feld. Erledigt = ganz in der Farbe der Einheit mit dunkler
 * Zahl, geplant = Karte mit Farbkante unten, Pause gestreift, heute mit Ring.
 * Darüber der Phasenstreifen des Monats: geschafft grün, die laufende Phase
 * orange, was kommt grau.
 *
 * Die Felder rechnet die Seite (`cells` in `Calendar.vue`); hier wird nur
 * gezeichnet. Ziehen auf einen Tag geht wie im alten Raster über
 * `data-drop-date`.
 */
const props = defineProps({
    cells:       { type: Array, required: true },
    selectedKey: { type: String, default: null },
    /** Der Tag, über dem beim Ziehen gerade losgelassen würde. */
    overDate:    { type: String, default: null },
    /** `{ from, segments }` aus `PeriodizationService::track()`, oder null. */
    phaseTrack:  { type: Object, default: null },
    phaseLabels: { type: Object, default: () => ({}) },
    todayKey:    { type: String, required: true },
    /** Desktop: flache, breite Felder mit dem Titel der Einheit darin. */
    desk:        { type: Boolean, default: false },
    /** Desktop: darf man diese Einheit auf einen anderen Tag ziehen? */
    movable:     { type: Function, default: null },
    draggingId:  { type: Number, default: null },
});
defineEmits(['select', 'grab']);

const canGrab = (c) => !!(props.desk && !c.event && c.main && props.movable?.(c.main));
const cellTitle = (c) => (c.event ? c.event.name : c.main && c.main.status !== 'skipped' ? c.main.title : c.acts[0]?.display_name ?? null);

const label = (c) => new Date(c.key + 'T00:00:00').toLocaleDateString('de-DE', { weekday: 'long', day: 'numeric', month: 'long' });

/** Wie ein Tag aussieht: `done` · `open` · `faded` · `pause` · `empty`. */
function look(c) {
    if (c.event) return { state: 'done', tone: sessionType('race_prep') };
    const main = c.main;
    if (c.pause && (!main || main.status === 'skipped')) return { state: 'pause' };
    if (main && main.status === 'skipped') return { state: 'empty' };
    if (main) {
        const tone = sessionType(main.type, main.sport_type);
        if (main.status === 'completed' || c.acts.length) return { state: 'done', tone };
        if (main.status === 'missed') return { state: 'faded', tone };
        // Was heute ansteht, steht schon in voller Farbe da (wie im Wochenplan).
        return { state: c.isToday ? 'done' : 'open', tone };
    }
    if (c.acts.length) return { state: 'done', tone: activityTone(c.acts[0].type) };
    return { state: 'empty' };
}

const days = computed(() => props.cells.map((c) => ({ ...c, ...look(c) })));

function cellClass(c) {
    if (!c.inMonth) return 'invisible';
    const ring = c.isToday
        ? 'ring-[3px] ring-ink ring-offset-[3px] ring-offset-canvas z-[1]'
        : c.key === props.selectedKey ? 'ring-2 ring-ink-3 ring-offset-2 ring-offset-canvas' : '';
    if (props.overDate && props.overDate === c.drop) return 'bg-accent-soft text-ink ring-2 ring-inset ring-accent';
    const fill = {
        done:  `${c.tone?.dot} ${c.tone?.on}`,
        open:  'bg-surface text-ink border-b-[5px]',
        faded: 'bg-surface text-ink-3 border-b-[5px] border-dashed',
        pause: 'bg-pause-stripes text-ink-3',
        empty: 'text-ink-3',
    }[c.state];

    return `${fill} ${ring}`;
}

/* ── Phasenstreifen ─────────────────────────────────────────────── */

const pad = (n) => String(n).padStart(2, '0');
const isoOf = (d) => `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`;

const phaseByDay = computed(() => {
    const map = new Map();
    if (!props.phaseTrack?.from) return map;
    const d = new Date(props.phaseTrack.from + 'T00:00:00');
    (props.phaseTrack.segments ?? []).forEach((seg) => {
        for (let i = 0; i < seg.days; i++) {
            map.set(isoOf(d), seg);
            d.setDate(d.getDate() + 1);
        }
    });
    return map;
});

/** Aufeinanderfolgende Tage derselben Phase als ein Stück. */
const strip = computed(() => {
    const out = [];
    props.cells.filter((c) => c.inMonth).forEach((c) => {
        const seg = phaseByDay.value.get(c.key) ?? null;
        const last = out[out.length - 1];
        if (last && last.key === (seg?.key ?? null) && last.state === (seg?.state ?? null)) last.days += 1;
        else out.push({ key: seg?.key ?? null, state: seg?.state ?? null, days: 1, day: c.day });
    });
    return out;
});

const hasPhases = computed(() => strip.value.some((s) => s.key));
const STATE_BAR = { done: 'bg-sport-easy', current: 'bg-accent', next: 'bg-surface-3' };
const STATE_TEXT = { done: 'text-ink-3', current: 'text-accent', next: 'text-ink-3' };

/** Links die erste Phase des Monats, rechts die letzte mit ihrem ersten Tag. */
const stripLabels = computed(() => {
    const named = strip.value.filter((s) => s.key);
    if (!named.length) return null;
    const first = named[0];
    const last = named[named.length - 1];
    const name = (s) => props.phaseLabels[s.key] ?? s.key;

    return {
        left:  { text: name(first), tone: STATE_TEXT[first.state] },
        right: last !== first ? { text: `${name(last)} ab ${last.day}.`, tone: STATE_TEXT[last.state] } : null,
    };
});
</script>

<template>
    <div data-testid="bold-month" class="flex flex-col gap-4">
        <div v-if="hasPhases">
            <div class="flex h-2 gap-[3px]" aria-hidden="true">
                <i v-for="(s, i) in strip" :key="i" class="block rounded-[4px]" :class="s.key ? STATE_BAR[s.state] : 'bg-surface-2'" :style="{ flex: s.days }" />
            </div>
            <div v-if="stripLabels" class="mt-2 flex justify-between gap-3 text-[12px] font-extrabold">
                <span :class="stripLabels.left.tone">{{ stripLabels.left.text }}</span>
                <span v-if="stripLabels.right" :class="stripLabels.right.tone">{{ stripLabels.right.text }}</span>
            </div>
        </div>

        <div class="grid grid-cols-[repeat(7,minmax(0,1fr))] gap-1.5">
            <span v-for="d in ['Mo', 'Di', 'Mi', 'Do', 'Fr', 'Sa', 'So']" :key="d"
                class="text-center text-[10px] font-extrabold uppercase tracking-[0.08em] text-ink-3">{{ d }}</span>
            <button v-for="c in days" :key="c.key" type="button"
                :data-drop-date="c.drop"
                :data-state="c.inMonth ? c.state : null"
                :disabled="!c.inMonth"
                :aria-hidden="!c.inMonth"
                :aria-label="label(c) + (c.state === 'pause' ? ', Pause' : '')"
                :aria-pressed="c.key === selectedKey"
                class="relative flex min-w-0 rounded-[14px] font-rounded text-[15px] font-black transition-transform duration-150 ease-out-strong"
                :class="[cellClass(c), desk ? 'h-[104px] flex-col items-start justify-between gap-1 p-2.5 text-left active:scale-[0.98] 2xl:h-[116px]' : 'aspect-square items-center justify-center active:scale-[0.94]']"
                :style="['open', 'faded'].includes(c.state) && c.inMonth ? { borderBottomColor: c.tone.hex } : null"
                @click="$emit('select', c.key)">
                {{ c.day }}
                <template v-if="desk && c.inMonth">
                    <span v-if="c.state === 'pause'" class="font-sans text-[12px] font-extrabold leading-tight">Pause</span>
                    <span v-else-if="cellTitle(c)" :title="cellTitle(c)" lang="de" :data-drag-handle="canGrab(c) ? '' : null"
                        class="line-clamp-2 w-full hyphens-auto font-sans text-[12px] font-extrabold leading-[1.2] [overflow-wrap:anywhere]"
                        :class="[canGrab(c) ? 'cursor-grab' : '', draggingId && c.main && draggingId === c.main.id ? 'opacity-40' : '']"
                        @mousedown="canGrab(c) && $emit('grab', $event, c.main)">{{ cellTitle(c) }}</span>
                </template>
            </button>
        </div>
    </div>
</template>
