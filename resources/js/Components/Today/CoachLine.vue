<script setup>
/**
 * Ein Satz vom Coach, aus den Daten gerechnet (`App\Services\Today\TodayExtras`),
 * kein Modellaufruf. „Antworten“ öffnet den Coach-Chat. Der Coach steht als
 * Kreis mit Initialen in seiner Farbe davor (seit 04.12.2026, vorher der
 * erste Buchstabe in Akzent). Mit `review` hängt die Zeile zum
 * Wochenrückblick daran (Sonntagabend bis Montagabend).
 */
import { coachAvatarStyle, coachInitials } from '@/Composables/useCoachAvatar.js';

defineProps({
    text:   { type: String, required: true },
    coach:  { type: Object, default: null },
    review: { type: Boolean, default: false },
});
defineEmits(['reply', 'review']);
</script>

<template>
    <section aria-label="Coach" class="flex h-full flex-col gap-4 rounded-[20px] bg-surface p-[18px] lg:rounded-[24px] lg:p-7">
        <div class="flex items-start gap-3 lg:items-center">
            <span aria-hidden="true" class="flex h-10 w-10 shrink-0 items-center justify-center rounded-full text-[14px] font-extrabold tracking-[-0.01em] text-white lg:h-12 lg:w-12 lg:text-[16px]"
                :style="coachAvatarStyle(coach)">
                {{ coachInitials(coach) }}
            </span>
            <div class="min-w-0">
                <p class="hidden text-[17px] font-bold text-ink lg:block">{{ coach?.name ?? 'Dein Coach' }}</p>
                <p class="hidden text-[13px] text-ink-3 lg:block">dein Coach</p>
                <p class="text-[17px] font-semibold leading-[23px] text-ink lg:hidden">
                    <span class="sr-only">{{ coach?.name ?? 'Dein Coach' }}: </span>{{ text }}
                </p>
            </div>
        </div>
        <p class="hidden text-[22px] font-bold leading-[29px] tracking-[-0.02em] text-ink lg:block">{{ text }}</p>
        <button v-if="review" type="button" class="-mx-1 flex items-center justify-between gap-3 rounded-[12px] bg-surface-2 px-3.5 py-3 text-left transition active:scale-[0.99]"
            @click="$emit('review')">
            <span class="min-w-0">
                <span class="block text-[15px] font-bold text-ink">Deine Woche im Rückblick</span>
                <span class="block text-[13px] text-ink-3">{{ coach?.name ?? 'Dein Coach' }} hat sie zusammengefasst</span>
            </span>
            <svg class="h-4 w-4 shrink-0 text-ink-3" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.6" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="m8.25 4.5 7.5 7.5-7.5 7.5" /></svg>
        </button>
        <div class="mt-auto hidden lg:block">
            <button type="button" class="inline-flex h-10 items-center rounded-full bg-surface-2 px-4 text-[15px] font-semibold text-accent transition active:scale-95"
                @click="$emit('reply')">Antworten</button>
        </div>
    </section>
</template>
