<script setup>
import { ref, watch } from 'vue';
import { Link, router } from '@inertiajs/vue3';
import FeedCard from '@/Components/Friends/FeedCard.vue';
import UpcomingCard from '@/Components/Friends/UpcomingCard.vue';
import CheerSheet from '@/Components/Friends/CheerSheet.vue';
import MeetupCard from '@/Components/Friends/MeetupCard.vue';
import CrewCard from '@/Components/Friends/CrewCard.vue';
import BoldFriendCard from '@/Components/Today/Bold/FriendCard.vue';

/**
 * „Deine Freunde“ auf Heute (Paket A, 09.12.2026, Mockup „Heute“): wen man
 * heute noch anfeuern kann und was Freunde gerade erledigt haben. Der Block
 * steht nur da, wenn es etwas zu tun oder zu sehen gibt; alles Weitere
 * steht auf der Freunde-Seite.
 */
const props = defineProps({
    /** `FriendFeed::today()`: count, unseen, cheers, done, next, meetups, crews. */
    friends: { type: Object, required: true },
    /** Vorschau (mutiges Design, Telefon): erledigte Einheiten als `Bold/FriendCard`. */
    bold: { type: Boolean, default: false },
});

const next = ref([...props.friends.next]);
const done = ref([...props.friends.done]);
watch(() => props.friends, (f) => { next.value = [...f.next]; done.value = [...f.done]; });

const cheering = ref(null);

function cheered(card) {
    next.value = next.value.map((c) => (c.user.id === card.user.id && c.date === card.date ? card : c));
}

function updated(card) {
    done.value = done.value.map((c) => (c.id === card.id ? { ...c, ...card } : c));
}
</script>

<template>
    <section v-if="next.length || done.length || friends.meetups?.length || friends.crews?.length" aria-label="Deine Freunde" class="min-w-0">
        <div class="mx-1 mb-2.5 flex items-baseline justify-between lg:mx-0 lg:mb-3">
            <h2 class="text-[20px] font-extrabold tracking-[-0.02em] text-ink lg:text-[22px]" :class="bold ? '!text-[22px] !font-black !tracking-[-0.03em]' : ''">Deine Freunde</h2>
            <Link :href="route('friends.index')" class="text-[15px] font-semibold text-accent" :class="bold ? '!font-extrabold' : ''">Alle</Link>
        </div>
        <div class="grid grid-cols-[minmax(0,1fr)] gap-3 lg:grid-cols-3 lg:gap-5">
            <MeetupCard v-for="c in friends.meetups ?? []" :key="`m-${c.id}`" :card="c" :wrap="bold" />
            <CrewCard v-for="c in friends.crews ?? []" :key="`c-${c.id}`" :card="c" compact />
            <UpcomingCard v-for="c in next" :key="`n-${c.user.id}-${c.date}`" :card="c" @cheer="cheering = $event" />
            <template v-if="bold">
                <BoldFriendCard v-for="c in done" :key="`d-${c.id}`" :card="c" @update="updated"
                    @open="router.visit(route('friends.index', { einheit: c.id }))" />
            </template>
            <template v-else>
                <FeedCard v-for="c in done" :key="`d-${c.id}`" :card="c" compact @update="updated"
                    @open="router.visit(route('friends.index', { einheit: c.id }))" />
            </template>
        </div>
        <CheerSheet :card="cheering" @close="cheering = null" @cheered="cheered" />
    </section>
</template>
