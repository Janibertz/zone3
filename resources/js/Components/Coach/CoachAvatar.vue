<script setup>
/**
 * Der Coach als Kreis: gezeichnetes Porträt in seiner Farbe, ohne Porträt
 * die Initialen (seit 05.12.2026, Jan: „den Coaches ein Gesicht geben“,
 * Mockup „Zone3 Coach-Gesichter“). Die eine Stelle für jede Ansicht, die
 * den Coach zeigt.
 *
 * Größe und Schriftgröße der Initialen kommen als Klassen vom Aufrufer
 * (`h-11 w-11 text-[15px]`), damit jede Stelle ihre eigene Größe behält.
 * Das Bild ist Schmuck: der Name steht immer daneben, darum `aria-hidden`.
 */
import { computed } from 'vue';
import { coachAvatarStyle, coachInitials, coachPortrait } from '@/Composables/useCoachAvatar';

const props = defineProps({
    coach: { type: Object, default: null },
});

const portrait = computed(() => coachPortrait(props.coach));
</script>

<template>
    <span class="flex shrink-0 select-none items-center justify-center overflow-hidden rounded-full font-bold text-white"
        :style="coachAvatarStyle(coach)" aria-hidden="true">
        <img v-if="portrait" :src="portrait" alt="" class="h-full w-full" draggable="false" />
        <template v-else>{{ coachInitials(coach) }}</template>
    </span>
</template>
