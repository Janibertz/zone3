<script setup>
import { computed } from 'vue';
import { Link } from '@inertiajs/vue3';
import Face from './Face.vue';
import { sessionType } from '@/Composables/useSessionTypes';
import { fmtNum, keepUnits } from '@/Composables/useFormat';
import { dayLabel } from '@/Composables/useFriends';

// „Lena · morgen“: nach dem Punkt klein, Wochentage bleiben groß.
const when = (date) => { const l = dayLabel(date); return ['Heute', 'Morgen', 'Gestern'].includes(l) ? l.toLowerCase() : l; };

/**
 * „Steht an“ im mutigen Design: Karte mit Farbkante in der Farbe der Einheit,
 * rechts „Anfeuern“ als orange Pille bzw. „Angefeuert“ als Text. Ohne Tempo.
 */
const props = defineProps({
    card: { type: Object, required: true },
});

defineEmits(['cheer']);

const meta = computed(() => sessionType(props.card.type, props.card.sport_type));

const facts = computed(() => keepUnits([
    props.card.title || props.card.label,
    props.card.distance_km ? `${fmtNum(props.card.distance_km)} km` : (props.card.duration_min ? `${props.card.duration_min} min` : null),
].filter(Boolean).join(' · ')));
</script>

<template>
    <article class="relative flex items-center gap-3 overflow-hidden rounded-[24px] bg-surface py-3.5 pl-[22px] pr-3.5" data-testid="bold-upcoming">
        <span class="absolute inset-y-0 left-0 w-2" :class="meta.dot" aria-hidden="true" />
        <Link :href="route('friends.show', card.user.id)" class="shrink-0" :aria-label="card.user.first">
            <Face :user="card.user" class="h-10 w-10 text-[14px]" />
        </Link>
        <div class="min-w-0 flex-1">
            <p class="text-[16px] font-black leading-tight text-ink" lang="de" style="hyphens: auto; overflow-wrap: anywhere">{{ card.user.first }} · <span class="whitespace-nowrap">{{ when(card.date) }}</span></p>
            <p class="mt-0.5 text-[13px] font-bold leading-snug text-ink-3" lang="de" style="hyphens: auto">{{ facts }}</p>
        </div>
        <button v-if="!card.cheered" type="button"
            class="flex h-11 shrink-0 items-center rounded-full bg-accent px-4 text-[14px] font-black text-on-accent transition active:scale-[0.97]"
            @click="$emit('cheer', card)">
            Anfeuern
        </button>
        <button v-else type="button"
            class="flex h-11 shrink-0 items-center px-2 text-[13px] font-black text-accent active:opacity-60"
            @click="$emit('cheer', card)">
            Angefeuert
        </button>
    </article>
</template>
