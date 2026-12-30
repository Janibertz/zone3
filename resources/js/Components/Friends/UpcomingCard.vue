<script setup>
import { computed } from 'vue';
import { Link } from '@inertiajs/vue3';
import UserAvatar from '@/Components/UserAvatar.vue';
import StepProfile from '@/Components/UI/StepProfile.vue';
import { sessionType } from '@/Composables/useSessionTypes';
import { fmtNum, keepUnits } from '@/Composables/useFormat';
import { dayLabel, dayPhrase, verbFor } from '@/Composables/useFriends';

/**
 * Die kommende Einheit eines Freundes mit „Anfeuern“ (Mockup: vorher statt
 * nachher). Die Karte kommt aus `FriendFeed::planned()`, ohne Tempo.
 */
const props = defineProps({
    card:   { type: Object, required: true },
    /** Auf der Seite des Freundes: Tag statt Name als Kopf. */
    byDay:  { type: Boolean, default: false },
});

defineEmits(['cheer']);

const meta = computed(() => sessionType(props.card.type, props.card.sport_type));

const facts = computed(() => keepUnits([
    props.byDay ? null : dayLabel(props.card.date, { long: true }),
    props.card.day_part,
    props.card.duration_min ? `${props.card.duration_min} min` : null,
    props.card.distance_km ? `${fmtNum(props.card.distance_km)} km` : null,
].filter(Boolean).join(' · ')));
</script>

<template>
    <article class="rounded-card bg-surface px-4 py-3.5">
        <div class="flex items-center gap-3">
            <template v-if="byDay">
                <span class="h-9 w-1 shrink-0 rounded-full" :class="meta.dot" />
                <div class="min-w-0 flex-1">
                    <p class="text-[13px] font-semibold text-ink-3">{{ dayLabel(card.date, { long: true }) }}</p>
                    <p class="truncate text-[17px] font-semibold text-ink">{{ card.title || card.label }}</p>
                </div>
            </template>
            <template v-else>
                <Link :href="route('friends.show', card.user.id)" class="shrink-0"><UserAvatar :user="card.user" /></Link>
                <div class="min-w-0 flex-1">
                    <p class="text-[15px] leading-snug text-ink">
                        <span class="font-semibold">{{ card.user.first }}</span>
                        {{ verbFor(card) }} {{ dayPhrase(card.date) }} <span class="font-semibold">{{ keepUnits(card.title || card.label) }}</span>
                    </p>
                </div>
            </template>
            <span class="shrink-0 rounded-full px-2 py-0.5 text-[12px] font-semibold" :class="meta.pill">{{ meta.label }}</span>
        </div>

        <p v-if="facts" class="mt-1.5 text-[13px] text-ink-3" :class="byDay ? 'pl-4' : 'pl-12'">{{ facts }}</p>

        <StepProfile v-if="card.profile" :steps="card.profile" :height="28" class="mt-3" />

        <div class="mt-3 flex items-center gap-3">
            <button
                v-if="!card.cheered" type="button"
                class="flex h-10 items-center gap-1.5 rounded-full bg-accent px-4 text-[15px] font-semibold text-on-accent transition active:scale-[0.97]"
                @click="$emit('cheer', card)"
            >
                Anfeuern
            </button>
            <button
                v-else type="button"
                class="flex h-10 items-center gap-1.5 rounded-full bg-accent-soft px-4 text-[15px] font-semibold text-accent-ink transition active:scale-[0.97]"
                @click="$emit('cheer', card)"
            >
                <span aria-hidden="true">✓</span> Angefeuert
            </button>
            <span v-if="card.cheers > (card.cheered ? 1 : 0)" class="text-[13px] text-ink-3">
                {{ card.cheers }} feuern an
            </span>
        </div>
    </article>
</template>
