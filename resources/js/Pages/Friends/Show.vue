<script setup>
import { computed, ref, watch } from 'vue';
import { Head, router, usePage } from '@inertiajs/vue3';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import PageHeader from '@/Components/UI/PageHeader.vue';
import AppSheet from '@/Components/UI/AppSheet.vue';
import ConfirmSheet from '@/Components/UI/ConfirmSheet.vue';
import UserAvatar from '@/Components/UserAvatar.vue';
import FeedCard from '@/Components/Friends/FeedCard.vue';
import UpcomingCard from '@/Components/Friends/UpcomingCard.vue';
import CheerSheet from '@/Components/Friends/CheerSheet.vue';
import SessionSheet from '@/Components/Friends/SessionSheet.vue';
import MeetupSheet from '@/Components/Friends/MeetupSheet.vue';
import FriendAvatar from '@/Components/Friends/FriendAvatar.vue';
import AppButton from '@/Components/UI/AppButton.vue';
import { sessionType } from '@/Composables/useSessionTypes';
import { PLAN_LEVELS, planLevel } from '@/Composables/useFriends';

/**
 * Ein Freund (Paket A, 09.12.2026, Mockup „Freund“): seine Woche, was
 * ansteht (zum Anfeuern), was er erledigt hat, und was ihr euch zeigt.
 * Ohne Freigabe des Plans gibt es nur das Erledigte.
 */
const props = defineProps({
    friend:  { type: Object, required: true },
    goal:    { type: Object, default: null },
    week:    { type: Object, required: true },
    planned: { type: Array, default: () => [] },
    feed:    { type: Array, default: () => [] },
    shows:   { type: Object, required: true },
    /** Punkte P3, nur in der Vorschau: Avatar, Platz und Raum, nie Punkte. */
    avatar:  { type: Object, default: null },
});

const flash = computed(() => usePage().props.flash ?? {});

const planned = ref([...props.planned]);
const feed = ref([...props.feed]);
watch(() => props.planned, (v) => { planned.value = [...v]; });
watch(() => props.feed, (v) => { feed.value = [...v]; });

const cheering = ref(null);
const opened = ref(null);
const menu = ref(false);
const planning = ref(false);
const confirm = ref(null); // 'remove' | 'block'
const busy = ref(false);

function cheered(card) {
    planned.value = planned.value.map((c) => (c.date === card.date ? card : c));
}

function updated(card) {
    feed.value = feed.value.map((c) => (c.id === card.id ? { ...c, ...card } : c));
    if (opened.value?.id === card.id) opened.value = { ...opened.value, ...card };
}

const goalLine = computed(() => {
    if (!props.goal) return null;
    if (!props.goal.date) return props.goal.name;
    const d = new Date(`${props.goal.date}T12:00:00`).toLocaleDateString('de-DE', { day: 'numeric', month: 'long' });
    return `${props.goal.name} · ${d}`;
});

const weekdays = ['Mo', 'Di', 'Mi', 'Do', 'Fr', 'Sa', 'So'];

function dayClass(day) {
    const meta = day.type ? sessionType(day.type) : null;
    if (day.state === 'done') return [meta?.dot ?? 'bg-ink-3', 'text-white'];
    if (day.state === 'open') return ['bg-surface-2 ring-1 ring-inset ring-line', 'text-ink-2'];
    if (day.state === 'missed') return ['bg-surface-2 opacity-50', 'text-ink-3'];
    return ['bg-transparent', 'text-ink-3/60'];
}

function setLevel(value) {
    if (value === props.shows.mine) return;
    router.patch(route('friends.update', props.friend.id), { plan_level: value }, { preserveScroll: true });
}

function act() {
    busy.value = true;
    const done = { onFinish: () => { busy.value = false; confirm.value = null; } };
    if (confirm.value === 'block') router.post(route('friends.block', props.friend.id), {}, done);
    else router.delete(route('friends.destroy', props.friend.id), done);
}

const theirs = computed(() => {
    const level = planLevel(props.shows.theirs).label;
    const plan = props.shows.theirs === 'none' ? 'vom Plan nichts' : (props.shows.theirs === 'week' ? 'die Woche' : 'den ganzen Plan');
    const numbers = props.shows.numbers ? 'mit Zahlen' : 'ohne Zahlen';
    return { level, text: `${props.friend.first} teilt mit dir: ${plan}, ${numbers}.` };
});
</script>

<template>
    <Head :title="friend.name" />

    <AuthenticatedLayout>
        <div class="min-h-screen bg-canvas">
            <PageHeader width="max-w-2xl" :title="friend.name" :subtitle="goalLine" :back="route('friends.index', { tab: 'freunde' })">
                <template #action>
                    <button type="button" class="flex h-10 w-10 items-center justify-center rounded-full bg-surface text-ink transition active:scale-[0.95]" aria-label="Mehr" @click="menu = true">
                        <svg class="h-5 w-5" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><circle cx="5" cy="12" r="1.8" /><circle cx="12" cy="12" r="1.8" /><circle cx="19" cy="12" r="1.8" /></svg>
                    </button>
                </template>
            </PageHeader>

            <div class="mx-auto max-w-2xl space-y-6 px-4 pb-10 pt-3 lg:px-8">
                <p v-if="flash.success" class="rounded-card bg-success-soft px-4 py-3 text-[15px] text-success-ink">{{ flash.success }}</p>

                <AppButton variant="secondary" block @click="planning = true">Mit {{ friend.first }} zusammen laufen</AppButton>

                <FriendAvatar v-if="avatar" :first="friend.first" :avatar="avatar" />

                <!-- Die Woche -->
                <section v-if="week.total !== null" class="rounded-card bg-surface px-4 py-4">
                    <div class="flex items-baseline justify-between gap-3">
                        <h2 class="text-[17px] font-semibold text-ink">{{ friend.first }}s Woche</h2>
                        <span class="text-[15px] text-ink-3">{{ week.done }} von {{ week.total }} erledigt</span>
                    </div>
                    <div class="mt-3 grid grid-cols-7 gap-1.5">
                        <div v-for="(day, i) in week.days" :key="day.date" class="text-center">
                            <p class="text-[12px]" :class="day.today ? 'font-bold text-accent' : 'text-ink-3'">{{ weekdays[i] }}</p>
                            <div class="mt-1 flex h-11 items-center justify-center rounded-[10px] px-0.5 text-[11px] font-semibold leading-tight" :class="dayClass(day)">
                                <span class="line-clamp-2 break-words">{{ day.label ?? '·' }}</span>
                            </div>
                        </div>
                    </div>
                    <p class="mt-3 text-[13px] text-ink-3">Gefüllt = erledigt, Rahmen = steht noch an, blass = verpasst.</p>
                </section>

                <!-- Was ansteht -->
                <section v-if="planned.length">
                    <h2 class="mx-1 mb-2 text-[13px] font-semibold text-ink-3">Steht an</h2>
                    <div class="space-y-3">
                        <UpcomingCard v-for="c in planned" :key="c.date" :card="c" by-day @cheer="cheering = $event" />
                    </div>
                </section>

                <!-- Erledigt -->
                <section>
                    <h2 class="mx-1 mb-2 text-[13px] font-semibold text-ink-3">Erledigt</h2>
                    <div v-if="feed.length" class="space-y-3">
                        <FeedCard v-for="c in feed" :key="c.id" :card="c" :linked="false" @update="updated" @open="opened = $event" />
                    </div>
                    <p v-else class="rounded-card bg-surface px-4 py-4 text-[15px] text-ink-2">
                        In den letzten 30 Tagen hat {{ friend.first }} nichts geteilt.
                    </p>
                </section>

                <!-- Was ich zeige -->
                <section>
                    <h2 class="mx-1 mb-2 text-[13px] font-semibold text-ink-3">Was {{ friend.first }} von deinem Plan sieht</h2>
                    <div class="divide-y divide-line overflow-hidden rounded-card bg-surface">
                        <button v-for="l in PLAN_LEVELS" :key="l.value" type="button"
                            class="flex min-h-[52px] w-full items-center gap-3 px-4 py-2.5 text-left transition-colors active:bg-surface-2"
                            :aria-pressed="shows.mine === l.value" @click="setLevel(l.value)">
                            <span class="min-w-0 flex-1">
                                <span class="block text-[17px] text-ink">{{ l.label }}</span>
                                <span class="block text-[13px] text-ink-3">{{ l.hint }}</span>
                            </span>
                            <svg v-if="shows.mine === l.value" class="h-5 w-5 shrink-0 text-accent" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.6" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="m4.5 12.75 6 6 9-13.5" /></svg>
                        </button>
                    </div>
                </section>

                <p class="mx-1 text-[13px] text-ink-3">
                    {{ theirs.text }} Tagesform und Uhrwerte sieht niemand.
                </p>
            </div>
        </div>

        <CheerSheet :card="cheering" @close="cheering = null" @cheered="cheered" />
        <SessionSheet :card="opened" @close="opened = null" @update="updated" />

        <AppSheet :show="menu" dialog :title="friend.name" @close="menu = false">
            <div class="flex items-center gap-3 pb-3">
                <UserAvatar :user="friend" size="lg" />
                <p class="text-[15px] text-ink-2">Ihr seid in Zone3 verbunden.</p>
            </div>
            <div class="divide-y divide-line overflow-hidden rounded-card bg-surface-2">
                <button type="button" class="flex min-h-[48px] w-full items-center px-4 text-left text-[17px] text-danger" @click="menu = false; confirm = 'remove'">Freund entfernen</button>
                <button type="button" class="flex min-h-[48px] w-full items-center px-4 text-left text-[17px] text-danger" @click="menu = false; confirm = 'block'">Blockieren</button>
            </div>
        </AppSheet>

        <ConfirmSheet
            :show="!!confirm" :loading="busy"
            :title="confirm === 'block' ? `${friend.first} blockieren?` : `${friend.first} entfernen?`"
            :message="confirm === 'block'
                ? `Ihr seid dann nicht mehr verbunden, und ${friend.first} kann sich auch über deinen Link nicht wieder mit dir verbinden. ${friend.first} erfährt davon nichts.`
                : `Ihr seht dann nichts mehr voneinander. ${friend.first} erfährt davon nichts; über einen Link könnt ihr euch wieder verbinden.`"
            :confirm-label="confirm === 'block' ? 'Blockieren' : 'Entfernen'"
            @confirm="act" @close="confirm = null"
        />
        <MeetupSheet :show="planning" :friend-id="friend.id" @close="planning = false" />
    </AuthenticatedLayout>
</template>
