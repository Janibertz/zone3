<script setup>
import { computed, ref } from 'vue';
import { Link } from '@inertiajs/vue3';
import Face from './Face.vue';
import { sessionType, withDayPart } from '@/Composables/useSessionTypes';
import { clock, fmtNum, pace } from '@/Composables/useFormat';
import { FEELINGS, REACTIONS, reaction, whenLabel } from '@/Composables/useFriends';

/**
 * Eine erledigte Einheit in der Timeline im mutigen Design (Board „Freunde ·
 * Timeline“). Mit Zahlen ist die Karte eine volle Fläche in der Farbe der
 * Einheit mit dunkler Schrift, ohne Zahlen eine Karte mit Farbkante. Reagieren
 * und Teilen arbeiten wie in `FeedCard`.
 */
const props = defineProps({
    card: { type: Object, required: true },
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

const full = computed(() => numbers.value.length > 0 && props.card.shared);

const when = computed(() => {
    const label = whenLabel(props.card.at, props.card.date);
    return /^(Heute|Gestern)/.test(label) ? label.charAt(0).toLowerCase() + label.slice(1) : label;
});

const facts = computed(() => [
    props.card.feeling ? `Gefühl: ${FEELINGS[props.card.feeling]}` : null,
    props.card.planned_km ? `${fmtNum(props.card.planned_km)} km geplant` : null,
    props.card.unplanned ? 'außer Plan' : null,
].filter(Boolean).join(' · '));

const mine = computed(() => (props.card.reactions.mine ? reaction(props.card.reactions.mine) : null));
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

function tapReaction() {
    if (props.card.mine) return emit('open', props.card);
    if (props.card.reactions.mine) return react(props.card.reactions.mine);
    picking.value = !picking.value;
}
</script>

<template>
    <article class="relative rounded-[26px]" data-testid="bold-done"
        :class="full ? [meta.dot, meta.on ?? 'text-[#0B0B12]', 'px-[18px] py-4'] : 'overflow-hidden bg-surface py-4 pl-[26px] pr-[18px] text-ink'">
        <span v-if="!full" class="absolute inset-y-0 left-0 w-2" :class="meta.dot" aria-hidden="true" />

        <div class="flex items-center gap-2.5">
            <component :is="card.mine ? 'div' : Link" :href="card.mine ? undefined : route('friends.show', card.user.id)" class="shrink-0">
                <Face :user="card.user" :dark="full" class="h-9 w-9 text-[13px]" />
            </component>
            <p class="min-w-0 flex-1 truncate text-[15px] font-black">{{ card.mine ? 'Du' : card.user.first }} · {{ when }}</p>
            <Link v-if="card.href" :href="card.href" class="flex h-11 shrink-0 items-center text-[13px] font-black underline decoration-2 underline-offset-2 active:opacity-60"
                :class="full ? null : 'text-accent'">Details</Link>
        </div>

        <template v-if="full">
            <p class="mt-2 text-[11px] font-black uppercase tracking-[0.08em] opacity-70">{{ withDayPart(card.label, card) }}</p>
            <p class="mt-0.5 text-[22px] font-black leading-[1.1] tracking-[-0.03em]" lang="de" style="hyphens: auto">{{ card.title || card.label }}</p>
            <div class="mt-3 flex gap-6 max-[359px]:gap-4">
                <p v-for="n in numbers" :key="n.unit" class="font-rounded">
                    <span class="block text-[30px] font-black leading-none tracking-[-0.03em] max-[359px]:text-[25px]">{{ n.value }}</span>
                    <span class="mt-1 block text-[11px] font-extrabold uppercase tracking-[0.06em] opacity-70">{{ n.unit }}</span>
                </p>
            </div>
        </template>
        <template v-else>
            <p class="mt-2 text-[18px] font-black leading-tight tracking-[-0.02em]" lang="de" style="hyphens: auto">
                {{ card.title || withDayPart(card.label, card) }}
            </p>
            <p v-if="card.title" class="mt-0.5 text-[13px] font-bold text-ink-3">{{ withDayPart(card.label, card) }}</p>
        </template>

        <p v-if="card.together" class="mt-2 text-[13px] font-bold" :class="full ? 'opacity-80' : 'text-ink-3'">{{ card.together.line }} · {{ card.together.place }}</p>
        <p v-if="card.note" class="mt-2 text-[15px] font-bold leading-snug">„{{ card.note }}“</p>
        <p v-if="facts" class="mt-2 text-[13px] font-bold" :class="full ? 'opacity-70' : 'text-ink-3'">{{ facts }}</p>

        <!-- Nur der Athlet selbst sieht eine nicht geteilte Einheit. -->
        <div v-if="card.mine && !card.shared" class="mt-3 flex items-center justify-between gap-3">
            <span class="text-[13px] font-bold text-ink-3">Nur du siehst diese Einheit.</span>
            <button type="button" class="flex h-11 items-center rounded-full bg-accent px-4 text-[14px] font-black text-on-accent active:scale-[0.97]" @click="setShared(true)">Teilen</button>
        </div>

        <div v-else class="mt-3.5 flex flex-wrap items-center gap-2">
            <div class="relative">
                <button type="button"
                    class="flex h-11 items-center gap-1.5 rounded-full px-4 text-[14px] font-black transition active:scale-[0.97]"
                    :class="full ? 'bg-[#0B0B12] text-white' : 'bg-ink text-canvas'"
                    :aria-label="card.mine ? 'Reaktionen' : 'Reagieren'" :aria-pressed="!!mine" @click="tapReaction">
                    <span v-if="mine" aria-hidden="true">{{ mine.emoji }}</span>
                    <span>{{ (mine ?? top).label }}<template v-if="card.reactions.total"> · {{ card.reactions.total }}</template></span>
                </button>
                <div v-if="picking" class="absolute bottom-12 left-0 z-10 flex gap-1 rounded-full bg-surface p-1 shadow-[0_6px_24px_rgb(0_0_0/0.25)] ring-1 ring-ink/10">
                    <button v-for="r in REACTIONS" :key="r.kind" type="button"
                        class="flex h-11 w-11 items-center justify-center rounded-full text-[22px] transition active:scale-90"
                        :aria-label="r.label" @click="react(r.kind)">{{ r.emoji }}</button>
                </div>
            </div>
            <button type="button"
                class="flex h-11 items-center rounded-full border-2 px-4 text-[14px] font-black transition active:scale-[0.97]"
                :class="full ? 'border-[#0B0B12]' : 'border-ink/25'" @click="emit('open', card)">
                {{ card.mine ? 'Kommentare' : 'Kommentieren' }}<template v-if="card.comments"> · {{ card.comments }}</template>
            </button>
        </div>
    </article>
</template>
