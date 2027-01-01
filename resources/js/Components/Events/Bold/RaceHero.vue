<script setup>
/**
 * Mutiges Design, Paket 6: der Kopf der Rennen-Seite am Telefon.
 * Oben das Foto bis unter die Statusleiste, darunter die schräg angeschnittene
 * Fläche in der Rennfarbe mit Countdown, Ziel, Prognose und Phasenstreifen.
 * Ein Tipp auf die Fläche öffnet die Details (Plan, Bearbeiten, Löschen).
 */
import { Link } from '@inertiajs/vue3';

defineProps({
    /** Das groß gezeigte Rennen, null = noch kein Ziel. */
    event:     { type: Object, default: null },
    eyebrow:   { type: String, default: '' },
    count:     { type: Object, default: () => ({ value: '', unit: '' }) },
    /** „Ziel“, „Prognose“, „Zielpace“: nur was es gibt. */
    stats:     { type: Array, default: () => [] },
    line:      { type: String, default: '' },
    /** Ohne (Navigation, Teil 1): die Seite ist eine Ansicht des Plan-Tabs. */
    backHref:  { type: String, default: null },
    /** Im Plan-Tab: das Foto beginnt unter dem Kopf, nicht unter der Statusleiste. */
    inTab:     { type: Boolean, default: false },
});
defineEmits(['create', 'open']);
</script>

<template>
    <header data-testid="bold-race-hero">
        <div class="relative bg-black" :class="inTab ? 'h-[200px]' : 'h-[250px]'">
            <img src="/images/moments/rennen.jpg" alt="" aria-hidden="true" class="absolute inset-0 h-full w-full object-cover object-[center_30%]" />
            <div class="absolute inset-x-0 top-0 flex items-center pl-3 pr-4"
                :class="[backHref ? 'justify-between' : 'justify-end', inTab ? 'pt-3' : 'pt-[calc(env(safe-area-inset-top)+8px)]']"
                data-race-hero-top>
                <Link v-if="backHref" :href="backHref" aria-label="Zurück" class="flex h-11 w-11 items-center justify-center text-white drop-shadow-[0_1px_3px_rgba(0,0,0,0.7)] transition-transform active:scale-90">
                    <svg class="h-6 w-6" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M15 5l-7 7 7 7" /></svg>
                </Link>
                <button type="button" class="flex h-11 items-center rounded-full bg-accent px-4 text-[14px] font-extrabold text-on-accent transition-transform active:scale-95" @click="$emit('create')">Rennen eintragen</button>
            </div>
        </div>

        <button v-if="event" type="button" class="relative -mt-16 block w-full bg-sport-race px-5 pb-[22px] pt-16 text-left text-white transition-opacity active:opacity-90"
            style="clip-path: polygon(0 44px, 100% 0, 100% 100%, 0 100%)" @click="$emit('open')">
            <span class="block text-[12px] font-extrabold uppercase tracking-[0.08em]">{{ eyebrow }}</span>
            <span lang="de" class="mt-1.5 block hyphens-auto text-[30px] font-black leading-none tracking-[-0.04em] [overflow-wrap:anywhere]">{{ event.name }}</span>
            <span class="mt-3 flex items-end gap-2.5">
                <span class="font-rounded font-black leading-[0.9] tracking-[-0.05em]" :class="count.unit ? 'text-[96px]' : 'text-[64px]'">{{ count.value }}</span>
                <span v-if="count.unit" class="pb-3 text-[18px] font-black">{{ count.unit }}</span>
            </span>
            <span v-if="stats.length" class="mt-2.5 flex flex-wrap gap-x-[22px] gap-y-2">
                <span v-for="s in stats" :key="s.label" class="block">
                    <span class="block text-[12px] font-extrabold uppercase tracking-[0.08em]">{{ s.label }}</span>
                    <span class="mt-1 block whitespace-nowrap font-rounded text-[28px] font-black leading-none tracking-[-0.03em] max-[359px]:text-[23px]">{{ s.value }}</span>
                </span>
            </span>
            <span v-if="event.phase_track?.length" class="mt-4 flex h-2 gap-[3px]" aria-hidden="true">
                <i v-for="(seg, i) in event.phase_track" :key="i" class="block rounded"
                    :class="seg.state === 'next' ? 'bg-[#0B0B12]/35' : 'bg-[#0B0B12]'" :style="{ flex: Math.max(seg.days, 3) }" />
            </span>
            <span v-if="line" class="mt-1.5 block text-[13px] font-extrabold">{{ line }}</span>
        </button>
    </header>
</template>
