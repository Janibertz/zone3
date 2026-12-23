<script setup>
import { computed, ref } from 'vue';
import { Link } from '@inertiajs/vue3';
import UserAvatar from '@/Components/UserAvatar.vue';
import { sessionType, withDayPart } from '@/Composables/useSessionTypes';
import { clock, fmtNum, pace } from '@/Composables/useFormat';
import { FEELINGS, REACTIONS, reaction, whenLabel } from '@/Composables/useFriends';

/**
 * Eine erledigte Einheit in der Timeline (Mockup „Freunde-Timeline“).
 * Die Karte kommt fertig aus `FriendFeed::card()`; hier wird nur gezeichnet.
 * Reagieren schreibt sofort und tauscht die Karte gegen die Antwort.
 */
const props = defineProps({
    card:    { type: Object, required: true },
    /** Schmal für Heute: ohne Zahlenreihe und ohne eigenes Menü. */
    compact: { type: Boolean, default: false },
    /** Der Name führt zum Freund (nicht auf dessen eigener Seite). */
    linked:  { type: Boolean, default: true },
});

const emit = defineEmits(['update', 'open']);

const meta = computed(() => sessionType(props.card.type, props.card.sport_type));
const picking = ref(false);
const busy = ref(false);

const numbers = computed(() => {
    const n = props.card.numbers;
    if (!n) return [];
    const out = [];
    if (n.distance_m) {
        out.push(n.swim || n.distance_m < 1000
            ? { value: Math.round(n.distance_m).toLocaleString('de-DE'), unit: 'm' }
            : { value: fmtNum(n.distance_m / 1000), unit: 'km' });
    }
    if (n.seconds) out.push({ value: clock(n.seconds), unit: 'Zeit' });
    if (n.pace_s) out.push({ value: pace(n.pace_s), unit: '/km' });
    return out;
});

const facts = computed(() => [
    props.card.feeling ? `Gefühl: ${FEELINGS[props.card.feeling]}` : null,
    props.card.planned_km ? `${fmtNum(props.card.planned_km)} km geplant` : null,
    props.card.unplanned ? 'außer Plan' : null,
].filter(Boolean).join(' · '));

const top = computed(() => {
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

async function setShared(shared) {
    const { data } = await axios.patch(route('friends.session.update', props.card.id), { shared });
    emit('update', data.card);
}
</script>

<template>
    <article class="rounded-card bg-surface px-4 py-3.5" :class="!card.shared ? 'opacity-70' : null">
        <div class="flex items-center gap-3">
            <component :is="linked && !card.mine ? Link : 'div'" :href="linked && !card.mine ? route('friends.show', card.user.id) : undefined" class="shrink-0">
                <UserAvatar :user="card.user" />
            </component>
            <div class="min-w-0 flex-1">
                <p class="truncate text-[15px] text-ink">
                    <span class="font-semibold">{{ card.mine ? 'Du' : card.user.first }}</span>
                    <span class="text-ink-3"> · {{ withDayPart(card.label, card) }}</span>
                </p>
                <p class="text-[13px] text-ink-3">{{ whenLabel(card.at, card.date) }} · Erledigt</p>
            </div>
            <span class="shrink-0 rounded-full px-2 py-0.5 text-[12px] font-semibold" :class="meta.pill">{{ meta.label }}</span>
        </div>

        <p v-if="card.title" class="mt-2.5 text-[17px] font-semibold leading-snug text-ink">{{ card.title }}</p>

        <p v-if="card.together" class="mt-1.5 text-[13px] font-semibold text-accent">{{ card.together.line }} · {{ card.together.place }}</p>

        <p v-if="card.note" class="mt-1.5 text-[15px] leading-snug text-ink">„{{ card.note }}“</p>

        <div v-if="numbers.length && !compact" class="mt-3 flex gap-6">
            <p v-for="n in numbers" :key="n.unit" class="font-rounded">
                <span class="text-[22px] font-bold text-ink">{{ n.value }}</span>
                <span class="ml-1 text-[13px] text-ink-3">{{ n.unit }}</span>
            </p>
        </div>

        <p v-if="facts" class="mt-2 text-[13px] text-ink-3">{{ facts }}</p>

        <!-- Nur der Athlet selbst sieht eine nicht geteilte Einheit. -->
        <div v-if="card.mine && !card.shared" class="mt-3 flex items-center justify-between gap-3 border-t border-line pt-3">
            <span class="text-[13px] text-ink-3">Nur du siehst diese Einheit.</span>
            <button type="button" class="text-[15px] font-semibold text-accent active:opacity-60" @click="setShared(true)">Teilen</button>
        </div>

        <div v-else class="mt-3 flex items-center gap-2 border-t border-line pt-2.5">
            <div class="relative">
                <button
                    type="button"
                    class="flex h-9 items-center gap-1.5 rounded-full px-3 text-[15px] font-semibold transition active:scale-[0.97]"
                    :class="card.reactions.mine ? 'bg-accent-soft text-accent-ink' : 'bg-surface-2 text-ink'"
                    :aria-label="card.mine ? 'Reaktionen' : 'Reagieren'"
                    @click="card.mine ? emit('open', card) : (card.reactions.mine ? react(card.reactions.mine) : (picking = !picking))"
                >
                    <span aria-hidden="true">{{ (card.reactions.mine ? reaction(card.reactions.mine) : top).emoji }}</span>
                    <span>{{ (card.reactions.mine ? reaction(card.reactions.mine) : top).label }}<template v-if="card.reactions.total"> · {{ card.reactions.total }}</template></span>
                </button>
                <div v-if="picking" class="absolute bottom-11 left-0 z-10 flex gap-1 rounded-full bg-surface p-1 shadow-[0_6px_24px_rgb(0_0_0/0.18)] ring-1 ring-line">
                    <button
                        v-for="r in REACTIONS" :key="r.kind" type="button"
                        class="flex h-10 w-10 items-center justify-center rounded-full text-[22px] transition active:scale-90 hover:bg-surface-2"
                        :aria-label="r.label" @click="react(r.kind)"
                    >{{ r.emoji }}</button>
                </div>
            </div>
            <button type="button" class="flex h-9 items-center rounded-full bg-surface-2 px-3 text-[15px] font-semibold text-ink transition active:scale-[0.97]" @click="emit('open', card)">
                {{ card.mine ? 'Kommentare' : 'Kommentieren' }}<template v-if="card.comments"> · {{ card.comments }}</template>
            </button>
            <span class="flex-1" />
            <Link v-if="card.href && !compact" :href="card.href" class="text-[15px] text-accent active:opacity-60">Details</Link>
        </div>
    </article>
</template>
