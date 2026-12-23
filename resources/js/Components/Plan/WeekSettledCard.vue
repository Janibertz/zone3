<script setup>
/**
 * „Deine Woche steht“ (Mockup „Zone3 Wochenvorschau“, Bildschirm 3):
 * Sonntagabend und Montag, nachdem Zone3 die Woche geschrieben hat. Weicht
 * sie von der Vorschau vom Donnerstag ab, steht darunter was und warum
 * (Jan: nur bei echter Änderung).
 */
import { computed } from 'vue';
import { weekRange } from '@/Composables/useWeekPreview';

const props = defineProps({
    settled: { type: Object, required: true },
});

const range = computed(() => weekRange(props.settled.week, props.settled.until));
const sums = computed(() => {
    const t = props.settled.totals;
    const bits = [];
    if (t.run_km) bits.push(`${t.run_km.toLocaleString('de-DE')} km`);
    if (t.hours) bits.push(`${t.hours} h`);
    bits.push('Tempi aus deiner Form von heute');
    return bits.join(' · ');
});
</script>

<template>
    <section data-week-settled class="mb-5 flex flex-col gap-3">
        <div class="-rotate-1 rounded-3xl bg-sport-long px-4 pb-4 pt-[18px] text-[#0B0B12]">
            <p class="text-[13px] font-black">Deine Woche steht</p>
            <p class="text-[24px] font-black leading-tight tracking-[-0.02em]">{{ range }}</p>
            <p class="mt-0.5 text-[15px]">{{ sums }}</p>
        </div>
        <div v-if="settled.changes?.length" data-week-changes class="rounded-[22px] bg-[#0B0B12] p-4 text-[#F5F1EA] dark:bg-surface">
            <p class="text-[13px] font-black text-[rgb(var(--z-accent))]">Anders als die Vorschau</p>
            <div v-for="(c, i) in settled.changes" :key="i"
                class="grid grid-cols-[72px_minmax(0,1fr)] gap-2 py-2.5" :class="i ? 'border-t border-[#2b2b38]' : ''">
                <span class="text-[13px] font-extrabold text-[#9a9aa6]">{{ c.label }}</span>
                <span class="text-[15px]">{{ c.text }}</span>
            </div>
        </div>
    </section>
</template>
