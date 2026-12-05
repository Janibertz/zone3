<script setup>
/**
 * Eine Sprechblase mit Absender: der Coach mit seinen Initialen in seiner
 * Farbe, oder — solange noch kein Coach gewählt ist — Zone3 mit dem Zeichen.
 *
 * Im Onboarding über jeder Frage (Jan, 07.11.2026) und als Antwort direkt
 * unter der Eingabe. {name} und {coach} ersetzt die Komponente; die Texte
 * pflegt der Admin. Maße nach dem Mockup „Onboarding“ (04.12.2026): Absender
 * 36 px, Blase 16 px Schrift, Spitze unten links.
 */
import { computed } from 'vue';
import ZoneIcon from '@/Components/Brand/ZoneIcon.vue';
import { coachAvatarStyle, coachInitials } from '@/Composables/useCoachAvatar';

const props = defineProps({
    /** Ohne Coach spricht Zone3. */
    coach: { type: Object, default: null },
    text:  { type: String, default: '' },
    name:  { type: String, default: '' },
});

const body = computed(() => (props.text ?? '')
    .replaceAll('{name}', props.name || '')
    .replaceAll('{coach}', props.coach?.name ?? 'dein Coach')
    // „Hi , ich…“ ohne Namen.
    .replace(/\s+,/g, ','));
</script>

<template>
    <div v-if="body" class="flex items-start gap-2.5">
        <span v-if="coach" class="flex h-9 w-9 shrink-0 items-center justify-center rounded-full text-[13px] font-bold text-white"
            :style="coachAvatarStyle(coach)" aria-hidden="true">{{ coachInitials(coach) }}</span>
        <ZoneIcon v-else class="h-9 w-9 !rounded-full" />
        <p class="min-w-0 flex-1 rounded-[18px] rounded-bl-[4px] bg-surface px-3.5 py-3 text-[16px] leading-[1.4] text-ink">
            <span class="sr-only">{{ coach?.name ?? 'Zone3' }}: </span>{{ body }}
        </p>
    </div>
</template>
