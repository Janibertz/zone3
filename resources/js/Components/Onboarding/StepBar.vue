<script setup>
/**
 * Der Kopf des Onboardings: Zurück, vier Abschnitte, „2/4“.
 *
 * Jan, 05.12.2026: der Balken ist das Wichtigste am Onboarding — vier kurze
 * Fragen, dann geht es los. Derselbe Kopf steht über „Dein Plan steht“, dort
 * voll. Maße nach dem Mockup: Knopf 32 px, Abschnitte 4 px hoch, 5 px Abstand.
 */
defineProps({
    /** Wie viele Abschnitte gefüllt sind (0 = Willkommen). */
    step:  { type: Number, default: 0 },
    total: { type: Number, default: 4 },
    /** Zurück-Knopf anzeigen; ohne bleibt der Platz frei, damit nichts springt. */
    back:  { type: Boolean, default: false },
    /** Auf dem Foto: helle Abschnitte statt grauer. */
    onPhoto: { type: Boolean, default: false },
    /** Triathlon (dunkel, Mockup T1): orange Abschnitte. */
    tri: { type: Boolean, default: false },
    /** Mutiges Design (Board „Onboarding“): dicke Abschnitte, Zurück ohne Kreis. */
    bold: { type: Boolean, default: false },
    /**
     * Wie weit der laufende Abschnitt ist (0 bis 1). Im Onboarding mit einer
     * Frage je Seite (01.01.2027, nur in der Vorschau) füllt sich der
     * Abschnitt Frage für Frage; ohne Angabe ist er ganz voll.
     */
    part: { type: Number, default: null },
});

defineEmits(['back']);
</script>

<template>
    <div v-if="bold" class="flex items-center gap-2.5" data-bold-stepbar role="group" :aria-label="step ? `Schritt ${step} von ${total}` : `${total} Schritte`">
        <button v-if="back" type="button" aria-label="Zurück"
            class="-ml-2.5 -mr-1.5 flex h-11 w-11 shrink-0 items-center justify-center text-ink transition active:opacity-60"
            @click="$emit('back')">
            <svg class="h-6 w-6" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.8" stroke-linecap="round" stroke-linejoin="round"><path d="M15 5l-7 7 7 7" /></svg>
        </button>
        <div class="flex flex-1 gap-[5px]" aria-hidden="true">
            <i v-for="n in total" :key="n" class="relative block h-2 flex-1 overflow-hidden rounded-full transition-colors duration-300"
                :class="n < step || (n === step && part === null) ? 'bg-accent' : 'bg-ink/15'">
                <b v-if="n === step && part !== null" class="absolute inset-y-0 left-0 block rounded-full bg-accent transition-[width] duration-300 ease-out-strong"
                    :style="{ width: `${Math.max(0.12, Math.min(1, part)) * 100}%` }" />
            </i>
        </div>
        <span v-if="step && back" class="shrink-0 text-[14px] font-black tabular-nums text-ink">{{ step }}/{{ total }}</span>
    </div>
    <div v-else class="flex items-center gap-2.5" role="group" :aria-label="step ? `Schritt ${step} von ${total}` : `${total} Schritte`">
        <button v-if="back" type="button" aria-label="Zurück"
            class="flex h-8 w-8 shrink-0 items-center justify-center rounded-full transition active:opacity-60"
            :class="onPhoto ? 'bg-white/20 text-white' : (tri ? 'bg-[#1C1C26] text-white' : 'bg-surface-2 text-ink-2')"
            @click="$emit('back')">
            <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round"><path d="m15 5-7 7 7 7" /></svg>
        </button>
        <div class="flex flex-1 gap-[5px]" aria-hidden="true">
            <i v-for="n in total" :key="n" class="block h-1 flex-1 rounded-full transition-colors duration-300"
                :class="n <= step ? (onPhoto ? 'bg-white' : (tri ? 'bg-[#FF7A1A]' : 'bg-accent')) : (onPhoto ? 'bg-white/30' : (tri ? 'bg-[#2A2A35]' : 'bg-surface-3'))" />
        </div>
        <span v-if="step" class="shrink-0 text-[13px] tabular-nums" :class="onPhoto ? 'text-white/80' : (tri ? 'text-[#A1A1AA]' : 'text-ink-3')">{{ step }}/{{ total }}</span>
    </div>
</template>
