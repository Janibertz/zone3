<script setup>
import { useNewNav } from '@/Composables/useNewNav';
import { useBackTarget } from '@/Composables/useBackTarget';

/**
 * Der eine Zurück-Knopf (Navigation, Teil 1, nur mit Vorschau):
 * „‹ {Name der Zielseite}“, nie „Zurück“ allein, nie nur ein Pfeil oder ✕.
 * Geht dorthin, woher man kam; ohne Verlauf zur Elternseite `href`.
 *
 * Ohne Vorschau steht der alte Knopf aus dem Slot da, unverändert.
 *
 * `tone`: `accent` (Akzent auf Papier/Nacht), `inherit` (Farbe des
 * Untergrunds, z. B. dunkel auf einer Sportfläche oder weiß auf einem Foto).
 */
defineOptions({ inheritAttrs: false });

const props = defineProps({
    /** Elternseite, wenn es keine Seite davor gibt. */
    href:  { type: String, required: true },
    /** Name der Elternseite; ohne kommt er aus der Adresse. */
    label: { type: String, default: null },
    tone:  { type: String, default: 'accent' },
});

const preview = useNewNav();
const back = useBackTarget(() => ({ href: props.href, label: props.label }));
</script>

<template>
    <a
        v-if="preview"
        v-bind="$attrs"
        :href="back.target.value.href"
        data-back-link
        class="-ml-2 inline-flex h-11 max-w-full items-center gap-0.5 rounded-field px-2 text-[17px] font-semibold transition-[opacity,transform] duration-150 ease-out-strong hover:opacity-70 active:scale-[0.97]"
        :class="tone === 'accent' ? 'text-accent' : 'text-current'"
        @click="back.go"
    >
        <svg class="h-5 w-5 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.6" aria-hidden="true">
            <path stroke-linecap="round" stroke-linejoin="round" d="M15.75 19.5 8.25 12l7.5-7.5" />
        </svg>
        <span class="truncate">{{ back.target.value.label }}</span>
    </a>
    <slot v-else />
</template>
