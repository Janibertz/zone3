<script setup>
/**
 * Die Sonntagsfrage mit Vorschau (Mockup „Zone3 Wochenvorschau“,
 * Bildschirm 4): „Passt die Vorschau so?“ mit den Tagen als Säulen (Höhe =
 * ungefähre Minuten, Ruhe gestrichelt) und dem Satz, was ansteht.
 */
import { computed } from 'vue';
import { sessionType } from '@/Composables/useSessionTypes';

const props = defineProps({
    preview: { type: Object, required: true },
    saving:  { type: Boolean, default: false },
});
const emit = defineEmits(['confirm', 'change']);

const max = computed(() => Math.max(1, ...props.preview.rows.map(r => r.day_minutes ?? r.minutes ?? 0)));
const bar = (r) => r.type === 'rest' || !(r.day_minutes ?? r.minutes)
    ? { rest: true }
    : { rest: false, height: Math.max(18, Math.round((r.day_minutes ?? r.minutes) / max.value * 100)), cls: sessionType(r.type, r.sport).dot };
</script>

<template>
    <section data-week-ask class="flex flex-col gap-3.5 rounded-3xl bg-surface px-4 py-[18px]">
        <div>
            <p class="text-[13px] font-black text-accent">Deine nächste Woche</p>
            <h2 class="text-[24px] font-black leading-tight tracking-[-0.02em] text-ink">Passt die Vorschau so?</h2>
        </div>

        <div class="grid grid-cols-7 gap-[5px]" aria-hidden="true">
            <div v-for="r in preview.rows" :key="r.date" class="flex flex-col items-center gap-1.5">
                <div class="flex h-[92px] w-full items-end">
                    <i v-if="bar(r).rest" class="block h-[14px] w-full rounded-lg border-2 border-dashed border-line-strong" />
                    <i v-else class="block w-full rounded-lg" :class="bar(r).cls" :style="{ height: bar(r).height + '%' }" />
                </div>
                <span class="text-[12px] font-extrabold text-ink-3">{{ r.weekday }}</span>
            </div>
        </div>

        <p class="text-[15px] text-ink">{{ preview.sentence }}</p>

        <div class="flex gap-2">
            <button type="button" data-week-ask-ok :disabled="saving"
                class="flex min-h-12 flex-1 items-center justify-center rounded-[14px] bg-accent px-4 text-[16px] font-[850] text-on-accent transition active:scale-[0.98] disabled:opacity-60"
                @click="emit('confirm')">Passt so</button>
            <button type="button" data-week-ask-change
                class="flex min-h-12 flex-1 items-center justify-center rounded-[14px] border-2 border-ink px-4 text-[16px] font-[850] text-ink transition active:scale-[0.98]"
                @click="emit('change')">Zeiten ändern</button>
        </div>
    </section>
</template>
