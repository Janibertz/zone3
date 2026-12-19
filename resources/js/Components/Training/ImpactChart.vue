<script setup>
import { computed } from 'vue';

/**
 * Kilometer pro Woche bis zum Rennen, vorher gegen nachher (Mockup
 * „Vorschau“): gestrichelt der Umriss von vorher, gefüllt das Neue. Grün
 * eine normale Woche, blau eine Entlastung, orange Taper und Rennwoche.
 */
const props = defineProps({
    before: { type: Array, required: true },
    after:  { type: Array, required: true },
    height: { type: Number, default: 170 },
});

const TAPER = ['Taper', 'Rennwoche', 'Testwoche'];

const weeks = computed(() => {
    const byWeek = new Map(props.before.map(w => [w.monday, w]));
    return props.after.map((w) => {
        const was = byWeek.get(w.monday);
        return {
            ...w,
            before: was?.km ?? null,
            tone: TAPER.includes(w.phase) ? 'bg-warn' : (w.recovery ? 'bg-accent' : 'bg-success'),
        };
    });
});

const max = computed(() => Math.max(1, ...weeks.value.flatMap(w => [w.km, w.before ?? 0])));
const h = (km) => Math.max(2, Math.round((km / max.value) * props.height));

/** Beschriftung unter der Achse: jetzt, Beginn von Aufbau und Spitze, Rennen. */
const marks = computed(() => {
    const out = [];
    const list = weeks.value;
    list.forEach((w, i) => {
        if (i === 0) out.push({ i, label: 'jetzt' });
        else if (i === list.length - 1) out.push({ i, label: 'Rennen' });
        else if (w.phase && w.phase !== list[i - 1].phase && ['Aufbau', 'Spitze'].includes(w.phase)) out.push({ i, label: w.phase });
    });
    return out;
});
</script>

<template>
    <div>
        <div class="flex items-end gap-[3px]" :style="{ height: `${height}px` }">
            <div v-for="w in weeks" :key="w.monday" class="relative flex h-full min-w-0 flex-1 items-end"
                :title="`${w.km.toLocaleString('de-DE')} km${w.before !== null && w.before !== w.km ? ` (vorher ${w.before.toLocaleString('de-DE')})` : ''}`">
                <div v-if="w.before !== null && w.before !== w.km" class="absolute inset-x-0 bottom-0 rounded-[3px] border border-dashed border-ink-3"
                    :style="{ height: `${h(w.before)}px` }" />
                <div class="relative w-full rounded-[3px]" :class="w.tone" :style="{ height: `${h(w.km)}px` }" />
            </div>
        </div>
        <div class="relative mt-1.5 h-4 text-[11px] text-ink-3">
            <span v-for="m in marks" :key="m.i" class="absolute whitespace-nowrap"
                :class="m.i === weeks.length - 1 ? 'right-0' : (m.i === 0 ? 'left-0' : '-translate-x-1/2')"
                :style="m.i > 0 && m.i < weeks.length - 1 ? { left: `${((m.i + 0.5) / weeks.length) * 100}%` } : null">{{ m.label }}</span>
        </div>
    </div>
</template>
