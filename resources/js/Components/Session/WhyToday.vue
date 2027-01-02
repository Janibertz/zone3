<script setup>
/**
 * „Warum heute?“ (Schritt 6, nur mit Vorschau): warum die Einheit an ihrem
 * Tag so aussieht, in höchstens vier Zeilen. Was dasteht, rechnet der Server
 * (`App\Services\Plan\SessionReasons`) aus dem Gespeicherten, ohne Modell;
 * hier wird nur gezeichnet. Ohne Antwort steht nichts da.
 */
import { computed, ref, watch } from 'vue';
import axios from 'axios';
import { sessionType } from '@/Composables/useSessionTypes';
import { useWhyToday } from '@/Composables/useWhyToday';

const props = defineProps({
    sessionId: { type: Number, default: null },
});

const preview = useWhyToday();
const why = ref(null);
let asked = 0;

async function load(id) {
    why.value = null;
    if (!id || !preview.value) return;
    const mine = ++asked;
    try {
        const { data } = await axios.get(route('training-sessions.why', id));
        if (mine === asked) why.value = data.why ?? null;
    } catch {
        // Ein Hinweis, kein Muss: ohne Antwort kein Block.
    }
}

watch(() => props.sessionId, load, { immediate: true });

const maxMinutes = computed(() => {
    const bars = why.value?.rows?.find((r) => r.bars)?.bars ?? [];
    return Math.max(1, ...bars.map((b) => b.minutes));
});

function barHeight(bar) {
    if (!bar.minutes) return 4;
    return Math.max(8, Math.round((bar.minutes / maxMinutes.value) * 40));
}

function barClass(bar) {
    if (!bar.minutes || !bar.type) return 'bg-line';
    const t = sessionType(bar.type, bar.sport_type);
    return bar.done || bar.this ? t.dot : `${t.dot} opacity-45`;
}
</script>

<template>
    <section v-if="why" data-why-today aria-label="Warum diese Einheit" class="rounded-[20px] bg-surface-2 px-3.5 py-3.5">
        <h3 class="text-[17px] font-extrabold leading-tight text-ink">{{ why.title }}</h3>
        <ul class="mt-3 flex flex-col gap-3">
            <li v-for="row in why.rows" :key="row.key" :data-why-row="row.key"
                class="grid grid-cols-[36px_minmax(0,1fr)] items-start gap-3">
                <span v-if="row.badge" class="grid h-9 w-9 place-items-center rounded-[12px] bg-surface text-center font-rounded text-[11px] font-black leading-none tracking-[-0.02em] text-ink"
                    aria-hidden="true">{{ row.badge }}</span>
                <span v-else aria-hidden="true" />
                <div class="min-w-0" lang="de">
                    <p class="break-words text-[15px] font-bold leading-tight text-ink hyphens-auto">{{ row.head }}</p>
                    <p v-if="row.text" class="mt-0.5 break-words text-[14px] leading-[1.35] text-ink-2">{{ row.text }}</p>

                    <div v-if="row.bars" class="mt-2 grid grid-cols-7 gap-1" aria-hidden="true">
                        <div v-for="bar in row.bars" :key="bar.day" class="flex min-w-0 flex-col items-center gap-1">
                            <div class="flex h-10 w-full items-end">
                                <div class="w-full rounded-[4px]" :class="[barClass(bar), bar.this ? 'ring-2 ring-ink ring-offset-1 ring-offset-surface-2' : '']"
                                    :style="{ height: barHeight(bar) + 'px' }" />
                            </div>
                            <span class="text-[11px] font-semibold" :class="bar.this ? 'text-ink' : 'text-ink-3'">{{ bar.day }}</span>
                        </div>
                    </div>

                    <div v-if="row.meter" class="relative mt-2 h-2 overflow-hidden rounded-full bg-surface" aria-hidden="true">
                        <div class="h-full rounded-full" :class="row.meter.value > row.meter.limit ? 'bg-sport-interval' : 'bg-sport-easy'"
                            :style="{ width: Math.min(100, row.meter.value) + '%' }" />
                        <div class="absolute inset-y-0 w-0.5 bg-ink" :style="{ left: Math.min(100, row.meter.limit) + '%' }" />
                    </div>
                </div>
            </li>
        </ul>
        <p class="mt-3 text-[12px] leading-snug text-ink-3">{{ why.source }}</p>
    </section>
</template>
