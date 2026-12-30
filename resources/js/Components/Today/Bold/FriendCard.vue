<script setup>
/**
 * Eine erledigte Einheit eines Freunds auf „Heute“ im mutigen Design
 * (Telefon, Board „Heute · weiter unten“, Jan 23.12.2026). Dieselbe Karte
 * und dasselbe Verhalten wie `FeedCard` in der schmalen Fassung (Reagieren
 * schreibt sofort, „Kommentieren“ öffnet die Einheit bei den Freunden),
 * nur anders gezeichnet: Chip in voller Typfarbe, Knöpfe 44 px hoch.
 */
import { computed, ref } from 'vue';
import UserAvatar from '@/Components/UserAvatar.vue';
import { sessionType } from '@/Composables/useSessionTypes';
import { REACTIONS, reaction, whenLabel } from '@/Composables/useFriends';
import { keepUnits } from '@/Composables/useFormat';

const props = defineProps({
    card: { type: Object, required: true },
});
const emit = defineEmits(['update', 'open']);

const meta = computed(() => sessionType(props.card.type, props.card.sport_type));
const picking = ref(false);
const busy = ref(false);

const shown = computed(() => {
    if (props.card.reactions.mine) return reaction(props.card.reactions.mine);
    const kinds = Object.keys(props.card.reactions.kinds ?? {});
    return kinds.length ? reaction(kinds[0]) : REACTIONS[0];
});

async function react(kind) {
    if (busy.value) return;
    busy.value = true;
    picking.value = false;
    try {
        const { data } = await axios.post(route('friends.react', props.card.id), { kind });
        emit('update', data.card);
    } finally {
        busy.value = false;
    }
}

function tapReaction() {
    if (props.card.mine) emit('open', props.card);
    else if (props.card.reactions.mine) react(props.card.reactions.mine);
    else picking.value = !picking.value;
}
</script>

<template>
    <article class="flex min-w-0 flex-col gap-3 rounded-[22px] bg-surface p-3.5">
        <!-- Bei 320 px bleiben neben Bild und Marke rund 130 px: Titel und Satz brechen um
             (mit Silbentrennung) statt mit „…“ zu enden, die Marke rückt unter 360 px darunter. -->
        <div class="flex items-center gap-2.5">
            <UserAvatar :user="card.user" class="shrink-0" />
            <div class="min-w-0 flex-1">
                <p class="hyphens-auto text-[15px] font-extrabold leading-[1.2] text-ink [overflow-wrap:anywhere]" lang="de" data-friend-card-title>{{ card.mine ? 'Du' : card.user.first }} · {{ keepUnits(card.title || card.label) }}</p>
                <p class="line-clamp-3 hyphens-auto text-[13px] font-semibold leading-snug text-ink-3 [overflow-wrap:anywhere]" lang="de" data-friend-card-note><span class="whitespace-nowrap">{{ whenLabel(card.at, card.date) }}</span><template v-if="card.note"> · „{{ card.note }}“</template></p>
                <span class="mt-1.5 inline-block rounded-full px-2 py-[5px] text-[11px] font-extrabold uppercase leading-none tracking-[0.08em] text-[#0B0B12] min-[360px]:hidden" :class="meta.dot">{{ meta.label }}</span>
            </div>
            <span class="shrink-0 rounded-full px-2 py-[5px] text-[11px] font-extrabold uppercase leading-none tracking-[0.08em] text-[#0B0B12] max-[359px]:hidden" :class="meta.dot">{{ meta.label }}</span>
        </div>
        <div class="relative flex flex-wrap gap-2">
            <button type="button" :aria-label="card.mine ? 'Reaktionen' : 'Reagieren'" :aria-pressed="card.reactions.mine ? 'true' : 'false'"
                class="inline-flex h-11 items-center rounded-full bg-accent px-4 text-[15px] font-black text-on-accent transition active:scale-[0.97]"
                @click="tapReaction">
                {{ shown.label }}<template v-if="card.reactions.total"> · {{ card.reactions.total }}</template>
            </button>
            <div v-if="picking" class="absolute bottom-12 left-0 z-10 flex gap-1 rounded-full bg-surface p-1 shadow-[0_6px_24px_rgb(0_0_0/0.18)] ring-1 ring-line">
                <button v-for="r in REACTIONS" :key="r.kind" type="button" :aria-label="r.label"
                    class="flex h-11 w-11 items-center justify-center rounded-full text-[22px] transition active:scale-90" @click="react(r.kind)">{{ r.emoji }}</button>
            </div>
            <button type="button" class="inline-flex h-11 items-center rounded-full px-4 text-[15px] font-extrabold text-ink shadow-[inset_0_0_0_2px_rgb(var(--z-border-strong))] transition active:scale-[0.97]"
                @click="emit('open', card)">
                {{ card.mine ? 'Kommentare' : 'Kommentieren' }}<template v-if="card.comments"> · {{ card.comments }}</template>
            </button>
        </div>
    </article>
</template>
