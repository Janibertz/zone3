<script setup>
import BackLink from '@/Components/UI/BackLink.vue';
/**
 * Der Kopf einer Aktivität im mutigen Design (Telefon, Board „Aktivität“,
 * Jan 23.12.2026): eine schräg angeschnittene Fläche in der Farbe der
 * Einheit bis unter die Statusleiste, darauf in Dunkel Zurück und Teilen,
 * Typ und Tag, der Titel und die großen Zahlen mit der Einheit darunter.
 */
import { computed } from 'vue';
import { Link } from '@inertiajs/vue3';

const props = defineProps({
    // Fläche und Schrift als Hex (`sessionType().hex`, dunkle Schrift außer auf Grau).
    color:    { type: String, required: true },
    ink:      { type: String, default: '#0B0B12' },
    eyebrow:  { type: String, required: true },
    badge:    { type: String, default: null },
    title:    { type: String, required: true },
    // [{ value, unit }]
    numbers:  { type: Array, default: () => [] },
    backHref: { type: String, required: true },
    hideActions: { type: Boolean, default: false },
});
defineEmits(['share']);

// Drei Zahlen müssen auch bei 320 px nebeneinander passen („1:55:12“).
const numberSize = computed(() => {
    const chars = props.numbers.reduce((n, x) => n + String(x.value).length, 0);
    if (chars > 15) return 'text-[30px] min-[380px]:text-[36px]';
    if (chars > 12) return 'text-[34px] min-[380px]:text-[42px]';
    return 'text-[38px] min-[380px]:text-[46px]';
});
</script>

<template>
    <header data-testid="bold-activity-hero" class="relative isolate px-5 pb-[58px] pt-[calc(env(safe-area-inset-top)+8px)]"
        :style="{ backgroundColor: color, color: ink, clipPath: 'polygon(0 0, 100% 0, 100% 100%, 0 calc(100% - 33px))' }">
        <div class="-ml-2 flex h-11 items-center justify-between">
            <template v-if="!hideActions">
                <BackLink :href="backHref" label="" tone="inherit">
                    <Link :href="backHref" aria-label="Zurück" class="flex h-11 w-11 items-center justify-center transition-transform active:scale-90">
                        <svg class="h-6 w-6" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M15 5l-7 7 7 7" /></svg>
                    </Link>
                </BackLink>
                <button type="button" class="flex h-11 items-center rounded-full bg-[#0B0B12] px-4 text-[14px] font-black text-white transition-transform active:scale-95" @click="$emit('share')">Teilen</button>
            </template>
        </div>

        <div class="mt-3.5 flex flex-wrap items-center gap-x-2 gap-y-1.5">
            <span class="text-[11px] font-extrabold uppercase tracking-[0.08em]">{{ eyebrow }}</span>
            <span v-if="badge" class="rounded-full bg-[#0B0B12] px-[9px] py-1 text-[11px] font-black leading-none" :style="{ color: ink === '#0B0B12' ? color : '#FFFFFF' }">{{ badge }}</span>
        </div>
        <h1 class="mt-2.5 hyphens-auto break-words font-black tracking-[-0.045em]" lang="de"
            :class="title.length > 26 ? 'text-[26px] leading-[1.02]' : 'text-[34px] leading-[0.98]'">{{ title }}</h1>

        <div v-if="numbers.length" class="mt-4 flex gap-[22px] max-[379px]:gap-4">
            <div v-for="n in numbers" :key="n.unit" class="min-w-0">
                <p class="whitespace-nowrap font-rounded font-black leading-none tracking-[-0.05em] tabular-nums" :class="numberSize">{{ n.value }}</p>
                <p class="mt-1 text-[12px] font-extrabold leading-none">{{ n.unit }}</p>
            </div>
        </div>
    </header>
</template>
