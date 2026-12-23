<script setup>
/**
 * Soll und Ist als Karte mit schrägem Sticker (Board „Aktivität“): die Zahl
 * groß auf einer Farbfläche, daneben der Satz und eine Zeile mit Ziel und
 * Puls. Ein Tipp klappt auf, wie gerechnet wurde (Slot).
 */
import { ref } from 'vue';

defineProps({
    score:    { type: Number, required: true },
    sentence: { type: String, default: '' },
    line:     { type: String, default: '' },
});

const open = ref(false);
/** Ab 80 Limette wie im Mockup, darunter Gelb, unter 60 Rot. */
const sticker = (n) => (n >= 80 ? 'bg-sport-long' : n >= 60 ? 'bg-sport-tempo' : 'bg-sport-interval');
</script>

<template>
    <section data-testid="bold-score" class="rounded-[26px] bg-surface">
        <button type="button" class="flex w-full items-center gap-4 p-4 text-left" :aria-expanded="open" aria-controls="bold-score-more" @click="open = !open">
            <span class="flex h-[92px] w-[92px] shrink-0 -rotate-[4deg] flex-col items-center justify-center rounded-[26px] text-[#0B0B12] motion-reduce:rotate-0" :class="sticker(score)">
                <span class="font-rounded text-[44px] font-black leading-none tracking-[-0.05em] tabular-nums">{{ score }}</span>
                <span class="mt-0.5 text-[11px] font-black leading-none">von 100</span>
            </span>
            <span class="min-w-0 flex-1">
                <span class="block text-[11px] font-extrabold uppercase tracking-[0.08em] text-sport-easy-ink">Soll und Ist</span>
                <span class="mt-1 block hyphens-auto text-[19px] font-black leading-[1.15] tracking-[-0.03em] text-ink" lang="de">{{ sentence }}</span>
                <span v-if="line" class="mt-1 block text-[14px] font-semibold tabular-nums text-ink-3">{{ line }}</span>
            </span>
            <svg class="h-4 w-4 shrink-0 text-ink-3 transition-transform duration-200 ease-in-out-strong" :class="open ? 'rotate-90' : ''" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.6" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="m8.25 4.5 7.5 7.5-7.5 7.5" /></svg>
        </button>
        <div v-if="open" id="bold-score-more" class="px-4 pb-4"><slot /></div>
    </section>
</template>
