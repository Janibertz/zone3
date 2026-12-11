<script setup>
import { computed, ref } from 'vue';
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import PageHeader from '@/Components/UI/PageHeader.vue';
import ConfirmSheet from '@/Components/UI/ConfirmSheet.vue';
import UserAvatar from '@/Components/UserAvatar.vue';
import CrewBar from '@/Components/Friends/CrewBar.vue';
import CheerSheet from '@/Components/Friends/CheerSheet.vue';
import { crewLine, dayLabel, memberCount, weekRange } from '@/Composables/useFriends';

/**
 * Die Crew (Paket C, 11.12.2026, Mockup „Crew-Seite“): das Wochenziel, wer
 * noch dran ist, die letzten Wochen. Alles kommt fertig aus `Crews::page()`;
 * die Crew sieht nur Zahlen der Planeinheiten, nie Gesundheitswerte.
 */
const props = defineProps({
    crew:    { type: Object, required: true },
    week:    { type: Object, required: true },
    people:  { type: Array, default: () => [] },
    history: { type: Array, default: () => [] },
});

const flash = computed(() => usePage().props.flash ?? {});
const counts = computed(() => props.week.pct !== null);
const line = computed(() => crewLine({ ...props.week, waiting: props.crew.waiting }));

// Anfeuern: die Karte kommt aus `FriendFeed::planned()`, das Blatt ist dasselbe wie in der Timeline.
const cheering = ref(null);
const cheered = ref({});
const cardOf = (p) => (p.next ? { ...p.next, ...(cheered.value[p.id] ?? {}) } : null);
const onCheered = (card) => { cheered.value = { ...cheered.value, [card.user.id]: { cheered: true, cheer: card.cheer, cheers: card.cheers } }; };

function nextLine(p) {
    const n = p.next;
    if (!n) return null;
    return `${dayLabel(n.date)}: ${n.title || n.label}`;
}

const leaving = ref(false);
const leave = () => router.delete(route('friends.crews.leave', props.crew.id));
const report = () => router.post(route('friends.crews.report', props.crew.id), {}, { preserveScroll: true });
</script>

<template>
    <Head :title="crew.name" />

    <AuthenticatedLayout>
        <div class="min-h-screen bg-canvas">
            <PageHeader width="max-w-2xl" :title="crew.name" :back="route('friends.index', { tab: 'crew' })"
                :subtitle="`${memberCount(crew.members)} · Woche vom ${weekRange(week.from, week.until)}`">
                <template v-if="crew.founder" #action>
                    <Link :href="route('friends.crews.manage', crew.id)" class="text-[17px] text-accent transition-opacity active:opacity-60">
                        Verwalten<span v-if="crew.requests" class="ml-1.5 rounded-full bg-accent px-1.5 py-0.5 text-[12px] font-semibold text-white">{{ crew.requests }}</span>
                    </Link>
                </template>
            </PageHeader>

            <div class="mx-auto max-w-2xl space-y-7 px-4 pb-10 pt-3 lg:px-8">
                <p v-if="flash.success" class="rounded-card bg-success-soft px-4 py-3 text-[15px] text-success-ink">{{ flash.success }}</p>

                <section class="rounded-card bg-surface px-4 py-4" aria-label="Wochenziel">
                    <div class="flex items-start gap-3">
                        <p class="min-w-0 flex-1 text-[13px] font-semibold text-ink-3">Wochenziel: Plantreue</p>
                        <span v-if="week.reached" class="shrink-0 rounded-full bg-success-soft px-2.5 py-1 text-[13px] font-semibold text-success-ink">Ziel geschafft</span>
                    </div>
                    <template v-if="counts">
                        <p class="mt-1 flex items-baseline gap-2">
                            <span class="font-rounded text-[44px] font-bold leading-[48px] tracking-[-0.02em] text-ink">{{ week.pct }}&nbsp;%</span>
                            <span class="text-[15px] text-ink-3">Ziel {{ week.target }}&nbsp;%</span>
                        </p>
                        <CrewBar class="mt-3" :pct="week.pct" :target="week.target" :reached="week.reached" />
                        <p class="mt-3 text-[15px] text-ink">{{ week.done }} von {{ week.total }} Einheiten erledigt</p>
                        <p class="text-[15px] text-ink-3">{{ line }}</p>
                    </template>
                    <template v-else>
                        <p class="mt-1 text-[17px] text-ink">Ziel {{ week.target }}&nbsp;%</p>
                        <p class="mt-1 text-[15px] text-ink-3">{{ line }}</p>
                    </template>
                </section>

                <section aria-label="Wer ist dran">
                    <h2 class="mx-1 mb-2 text-[13px] font-semibold text-ink-3">Wer ist dran</h2>
                    <ul class="divide-y divide-line overflow-hidden rounded-card bg-surface">
                        <li v-for="p in people" :key="p.id" class="flex min-h-[60px] items-center gap-3 px-4 py-2.5">
                            <component :is="p.friend ? Link : 'span'" :href="p.friend ? route('friends.show', p.id) : undefined" class="flex min-w-0 flex-1 items-center gap-3">
                                <UserAvatar :user="p" />
                                <span class="min-w-0 flex-1">
                                    <span class="block truncate text-[17px] text-ink">
                                        {{ p.me ? 'Du' : p.first }}<span v-if="p.founder" class="text-[13px] text-ink-3"> · {{ p.me ? 'gegründet' : 'Gründer' }}</span>
                                    </span>
                                    <span class="block truncate text-[13px] text-ink-3">
                                        <template v-if="p.total">{{ p.done }} von {{ p.total }}</template>
                                        <template v-else>Diese Woche ohne Planeinheit</template>
                                        <template v-if="nextLine(p)"> · {{ nextLine(p) }}</template>
                                    </span>
                                </span>
                            </component>
                            <button v-if="cardOf(p)" type="button"
                                class="shrink-0 rounded-full px-3.5 py-1.5 text-[15px] font-semibold transition active:scale-[0.97]"
                                :class="cardOf(p).cheered ? 'bg-surface-2 text-ink-2' : 'bg-accent-soft text-accent-ink'"
                                @click="cheering = cardOf(p)">
                                {{ cardOf(p).cheered ? 'Angefeuert' : 'Anfeuern' }}
                            </button>
                            <span v-else-if="p.total && p.done === p.total" class="flex h-7 w-7 shrink-0 items-center justify-center rounded-full bg-success-soft text-success-ink" aria-label="Alles erledigt">
                                <svg class="h-4 w-4" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m4.5 10.5 3.5 3.5 7.5-8" /></svg>
                            </span>
                        </li>
                    </ul>
                </section>

                <section v-if="history.length" aria-label="Letzte Wochen">
                    <h2 class="mx-1 mb-2 text-[13px] font-semibold text-ink-3">Letzte Wochen</h2>
                    <ul class="divide-y divide-line overflow-hidden rounded-card bg-surface">
                        <li v-for="w in history" :key="w.from">
                            <Link :href="route('friends.crews.week', [crew.id, w.from])" class="flex min-h-[52px] items-center gap-3 px-4 py-2.5 transition-colors active:bg-surface-2">
                                <span class="min-w-0 flex-1">
                                    <span class="block text-[17px] text-ink">{{ weekRange(w.from, w.until) }}</span>
                                    <span class="block text-[13px] text-ink-3">Ziel {{ w.target }}&nbsp;%</span>
                                </span>
                                <span class="shrink-0 rounded-full px-2.5 py-1 text-[13px] font-semibold"
                                    :class="w.reached ? 'bg-success-soft text-success-ink' : 'bg-surface-2 text-ink-2'">
                                    {{ w.pct }}&nbsp;%<template v-if="w.reached"> geschafft</template>
                                </span>
                            </Link>
                        </li>
                    </ul>
                </section>

                <p class="mx-1 text-[13px] text-ink-3">
                    Die Crew sieht nur, wie viele Einheiten erledigt sind. Tagesform, Puls und der Grund einer Pause bleiben bei dir.
                    Wer gerade keinen Plan hat oder pausiert, zählt in der Woche nicht mit.
                </p>

                <div v-if="!crew.founder" class="flex flex-col items-start gap-3 px-1">
                    <button type="button" class="text-[17px] text-danger transition-opacity active:opacity-60" @click="leaving = true">Crew verlassen</button>
                    <button type="button" class="text-[15px] text-ink-3 underline decoration-ink-3/40 underline-offset-2" @click="report">Crew melden</button>
                </div>
            </div>
        </div>

        <CheerSheet :card="cheering" @close="cheering = null" @cheered="onCheered" />
        <ConfirmSheet :show="leaving" :title="`„${crew.name}“ verlassen?`"
            message="Deine Einheiten zählen dann nicht mehr für das Wochenziel. Zurück kommst du nur mit einer neuen Einladung oder Anfrage."
            confirm-label="Verlassen" @confirm="leave" @close="leaving = false" />
    </AuthenticatedLayout>
</template>
