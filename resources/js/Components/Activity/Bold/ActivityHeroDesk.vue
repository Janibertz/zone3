<script setup>
import BackLink from '@/Components/UI/BackLink.vue';
/**
 * Der Kopf einer Aktivität am Desktop und am iPad (Board „Aktivität ·
 * Desktop“, Jan 24.12.2026): eine runde Fläche in der Farbe der Einheit,
 * links Typ, Tag und Titel, rechts Soll/Ist als schräger Sticker und die
 * großen Zahlen. Ein Tipp auf den Sticker klappt darunter auf, wie
 * gerechnet wurde (das macht die Seite).
 */
import { Link } from '@inertiajs/vue3';

defineProps({
    color:    { type: String, required: true },
    ink:      { type: String, default: '#0B0B12' },
    eyebrow:  { type: String, required: true },
    badge:    { type: String, default: null },
    title:    { type: String, required: true },
    // [{ value, unit }]
    numbers:  { type: Array, default: () => [] },
    score:    { type: Number, default: null },
    scoreOpen: { type: Boolean, default: false },
    backHref: { type: String, required: true },
});
defineEmits(['share', 'score']);

/** Ab 80 Limette, darunter Gelb, unter 60 Rot (wie `ScoreCard`). Auf einer
 *  Fläche derselben Farbe trägt der Sticker einen dunklen Rand. */
const sticker = (n) => (n >= 80 ? '#C6F432' : n >= 60 ? '#FFC21A' : '#FF4D6D');
</script>

<template>
    <header data-testid="bold-activity-hero-desk" class="relative isolate rounded-[36px] px-8 pb-7 pt-5"
        :style="{ backgroundColor: color, color: ink }">
        <div class="flex h-11 items-center justify-between">
            <BackLink :href="backHref" label="" tone="inherit">
                <Link :href="backHref" aria-label="Zurück" class="-ml-2 flex h-11 w-11 items-center justify-center rounded-full transition-transform active:scale-90">
                    <svg class="h-6 w-6" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M15 5l-7 7 7 7" /></svg>
                </Link>
            </BackLink>
            <button type="button" class="flex h-11 items-center rounded-full bg-[#0B0B12] px-5 text-[14px] font-black text-white transition-transform active:scale-95" @click="$emit('share')">Teilen</button>
        </div>

        <div class="mt-1 flex flex-wrap items-end justify-between gap-x-10 gap-y-6">
            <div class="min-w-0 flex-1 basis-[320px]">
                <div class="flex flex-wrap items-center gap-x-2.5 gap-y-1.5">
                    <span class="text-[12px] font-extrabold uppercase tracking-[0.08em]">{{ eyebrow }}</span>
                    <span v-if="badge" class="rounded-full bg-[#0B0B12] px-2.5 py-1 text-[12px] font-black leading-none" :style="{ color: ink === '#0B0B12' ? color : '#FFFFFF' }">{{ badge }}</span>
                </div>
                <h1 class="mt-2.5 hyphens-auto break-words font-black tracking-[-0.045em]" lang="de"
                    :class="title.length > 26 ? 'text-[34px] leading-[1.02] xl:text-[40px]' : 'text-[44px] leading-[0.98] xl:text-[52px]'">{{ title }}</h1>
            </div>

            <div class="flex shrink-0 items-end gap-9">
                <button v-if="score !== null" type="button" data-testid="bold-score-desk" :aria-expanded="scoreOpen" aria-controls="bold-score-more"
                    class="flex h-[96px] w-[100px] -rotate-[4deg] flex-col items-center justify-center rounded-[22px] text-[#0B0B12] shadow-[0_10px_24px_rgba(11,11,18,0.22)] transition-transform active:scale-95 motion-reduce:rotate-0"
                    :style="{ backgroundColor: sticker(score), outline: sticker(score) === color ? '3px solid #0B0B12' : 'none' }" @click="$emit('score')">
                    <span class="text-[11px] font-black uppercase leading-none tracking-[0.08em]">Soll / Ist</span>
                    <span class="mt-1 font-rounded text-[50px] font-black leading-none tracking-[-0.05em] tabular-nums">{{ score }}</span>
                </button>
                <div v-for="n in numbers" :key="n.unit" class="min-w-0">
                    <p class="whitespace-nowrap font-rounded text-[52px] font-black leading-none tracking-[-0.05em] tabular-nums xl:text-[66px]">{{ n.value }}</p>
                    <p class="mt-2 text-[13px] font-extrabold leading-none">{{ n.unit }}</p>
                </div>
            </div>
        </div>
    </header>
</template>
