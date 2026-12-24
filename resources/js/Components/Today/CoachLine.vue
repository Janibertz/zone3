<script setup>
/**
 * Ein Satz vom Coach, aus den Daten gerechnet (`App\Services\Today\TodayExtras`),
 * kein Modellaufruf. „Antworten“ öffnet den Coach-Chat. Der Coach steht mit
 * seinem Porträt davor (`CoachAvatar`, seit 05.12.2026, vorher Initialen). Mit `review` hängt die Zeile zum
 * Wochenrückblick daran (Sonntagabend bis Montagabend).
 */
import CoachAvatar from '@/Components/Coach/CoachAvatar.vue';

defineProps({
    text:   { type: String, required: true },
    coach:  { type: Object, default: null },
    review: { type: Boolean, default: false },
    /** Vorschau ab `lg` (Board „Desktop · Heute“): die Blase wie am Telefon, größer. */
    desk:   { type: Boolean, default: false },
});
defineEmits(['reply', 'review']);
</script>

<template>
    <section v-if="desk" aria-label="Coach" data-testid="bold-coach-desk" class="flex items-end gap-3">
        <CoachAvatar :coach="coach" class="h-[52px] w-[52px] shrink-0 text-[16px]" />
        <div class="min-w-0 flex-1 rounded-[24px] rounded-bl-[6px] bg-sport-easy px-[18px] py-[15px] text-[#0B0B12]">
            <p class="text-[17px] font-extrabold leading-[1.3]">
                <span class="sr-only">{{ coach?.name ?? 'Dein Coach' }}: </span>{{ text }}
            </p>
            <div class="mt-2.5 flex flex-wrap gap-2">
                <button type="button" class="inline-flex h-10 items-center rounded-full bg-[#0B0B12] px-4 text-[14px] font-extrabold text-white transition active:scale-95"
                    @click="$emit('reply')">Antworten</button>
                <button v-if="review" type="button" class="inline-flex h-10 items-center rounded-full px-4 text-[14px] font-extrabold shadow-[inset_0_0_0_2px_#0B0B12] transition active:scale-95"
                    @click="$emit('review')">Deine Woche im Rückblick</button>
            </div>
        </div>
    </section>

    <!-- Telefon (Mockup „Zone3 mutig“): der Coach spricht in einer Blase. -->
    <section v-else aria-label="Coach" class="flex items-end gap-2.5 lg:hidden">
        <CoachAvatar :coach="coach" class="h-10 w-10 shrink-0 text-[14px]" />
        <div class="min-w-0 flex-1 rounded-[22px] rounded-bl-[6px] bg-sport-easy px-4 py-3.5 text-[#0B0B12]">
            <p class="text-[15px] font-bold leading-[1.3]">
                <span class="sr-only">{{ coach?.name ?? 'Dein Coach' }}: </span>{{ text }}
            </p>
            <button v-if="review" type="button" class="mt-3 flex min-h-[44px] w-full items-center justify-between gap-3 rounded-[14px] bg-[#0B0B12] px-3.5 py-2.5 text-left text-white transition active:scale-[0.99]"
                @click="$emit('review')">
                <span class="min-w-0">
                    <span class="block text-[15px] font-extrabold">Deine Woche im Rückblick</span>
                    <span class="block text-[13px] text-white/70">{{ coach?.name ?? 'Dein Coach' }} hat sie zusammengefasst</span>
                </span>
                <svg class="h-4 w-4 shrink-0 text-white/70" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.6" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="m8.25 4.5 7.5 7.5-7.5 7.5" /></svg>
            </button>
        </div>
    </section>

    <!-- Desktop: die Karte wie bisher, bis der Desktop sein eigenes Mockup hat. -->
    <section v-if="!desk" aria-label="Coach" class="hidden h-full flex-col gap-4 rounded-[24px] bg-surface p-7 lg:flex">
        <div class="flex items-center gap-3">
            <CoachAvatar :coach="coach" class="h-14 w-14 text-[18px]" />
            <div class="min-w-0">
                <p class="text-[17px] font-bold text-ink">{{ coach?.name ?? 'Dein Coach' }}</p>
                <p class="text-[13px] text-ink-3">dein Coach</p>
            </div>
        </div>
        <p class="text-[22px] font-bold leading-[29px] tracking-[-0.02em] text-ink">{{ text }}</p>
        <button v-if="review" type="button" class="-mx-1 flex items-center justify-between gap-3 rounded-[12px] bg-surface-2 px-3.5 py-3 text-left transition active:scale-[0.99]"
            @click="$emit('review')">
            <span class="min-w-0">
                <span class="block text-[15px] font-bold text-ink">Deine Woche im Rückblick</span>
                <span class="block text-[13px] text-ink-3">{{ coach?.name ?? 'Dein Coach' }} hat sie zusammengefasst</span>
            </span>
            <svg class="h-4 w-4 shrink-0 text-ink-3" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.6" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="m8.25 4.5 7.5 7.5-7.5 7.5" /></svg>
        </button>
        <div class="mt-auto">
            <button type="button" class="inline-flex h-10 items-center rounded-full bg-surface-2 px-4 text-[15px] font-semibold text-accent transition active:scale-95"
                @click="$emit('reply')">Antworten</button>
        </div>
    </section>
</template>
