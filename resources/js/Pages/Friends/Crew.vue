<script setup>
import BackLink from '@/Components/UI/BackLink.vue';
import { computed, ref } from 'vue';
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import PageHeader from '@/Components/UI/PageHeader.vue';
import ConfirmSheet from '@/Components/UI/ConfirmSheet.vue';
import UserAvatar from '@/Components/UserAvatar.vue';
import CrewBar from '@/Components/Friends/CrewBar.vue';
import CrewAvatars from '@/Components/Friends/CrewAvatars.vue';
import CheerSheet from '@/Components/Friends/CheerSheet.vue';
import CrewChat from '@/Components/Friends/CrewChat.vue';
import Toggle from '@/Components/UI/Toggle.vue';
import CrewShareSheet from '@/Components/Share/CrewShareSheet.vue';
import axios from 'axios';
import { agoLabel, crewLine, dayLabel, memberCount, weekRange } from '@/Composables/useFriends';
import { useBold } from '@/Composables/useBold';
import { useBelowLg } from '@/Composables/useBelowLg';
import CrewWeek from '@/Components/Friends/Bold/CrewWeek.vue';

/**
 * Die Crew (Paket C, 11.12.2026, Mockup „Crew-Seite“): das Wochenziel, wer
 * noch dran ist, die letzten Wochen. Alles kommt fertig aus `Crews::page()`;
 * die Crew sieht nur Zahlen der Planeinheiten, nie Gesundheitswerte.
 *
 * Seit 13.12.2026 mit Chat (Mockup „Zone3 Crew-Chat“): der Schalter
 * „Woche | Chat“ wechselt auf derselben Seite, `?tab=chat` öffnet ihn direkt
 * (dorthin führt die Mitteilung).
 */
const props = defineProps({
    crew:    { type: Object, required: true },
    week:    { type: Object, required: true },
    people:  { type: Array, default: () => [] },
    history: { type: Array, default: () => [] },
    /** `CrewChat::summary()`: unread, muted, last. */
    chat:    { type: Object, default: () => ({ unread: 0, muted: false, last: null }) },
    tab:     { type: String, default: 'woche' },
    /** Punkte P3, nur in der Vorschau: Figuren, „Neu bei euch“, Hinweis. */
    avatars: { type: Object, default: null },
});

const view = ref(props.tab === 'chat' ? 'chat' : 'woche');
const unread = ref(props.chat.unread);
function show(tab) {
    view.value = tab;
    // Die Adresse folgt dem Schalter, ohne die Seite neu zu laden.
    const url = new URL(window.location.href);
    tab === 'chat' ? url.searchParams.set('tab', 'chat') : url.searchParams.delete('tab');
    window.history.replaceState(window.history.state, '', url);
    if (tab === 'woche') router.reload({ only: ['chat', 'week', 'people'], onSuccess: () => { unread.value = props.chat.unread; } });
}

const muted = ref(props.chat.muted);
async function setMuted(on) {
    muted.value = !on;
    try { await axios.patch(route('friends.crews.chat.mute', props.crew.id), { muted: !on }); } catch { muted.value = on; }
}

const flash = computed(() => usePage().props.flash ?? {});

// Mutiges Design (Paket 6, Board „Crew“): nur in der Vorschau und am Telefon.
const newLook = useBold();
const belowLg = useBelowLg();
const bold = computed(() => newLook.value && belowLg.value);
// Desktop in der Vorschau: derselbe Kopf und dieselbe lila Wochenkarte, nur breiter.
const desk = computed(() => newLook.value && !belowLg.value);
const fresh = computed(() => bold.value || desk.value);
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

const sharing = ref(false);
const leaving = ref(false);
const leave = () => router.delete(route('friends.crews.leave', props.crew.id));
const report = () => router.post(route('friends.crews.report', props.crew.id), {}, { preserveScroll: true });
</script>

<template>
    <Head :title="crew.name" />

    <AuthenticatedLayout :wide="desk">
        <div class="min-h-screen bg-canvas">
            <header v-if="fresh" class="px-4 pt-2" :class="desk ? 'mx-auto w-full max-w-[1100px] lg:px-8 lg:pt-6' : ''" data-testid="bold-crew-head">
                <BackLink :href="route('friends.index', { tab: 'crew' })" label="Freunde" tone="accent" class="-mb-2">
                    <Link :href="route('friends.index', { tab: 'crew' })" class="-mb-3.5 -ml-2.5 flex h-11 w-11 items-center justify-center text-ink active:opacity-60" aria-label="Zurück">
                        <svg class="h-6 w-6" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M15 5l-7 7 7 7" /></svg>
                    </Link>
                </BackLink>
                <p class="mt-3 text-[11px] font-black uppercase tracking-[0.08em] text-ink-3">Crew · {{ memberCount(crew.members) }}</p>
                <div class="mt-1 flex items-end justify-between gap-3">
                    <h1 class="min-w-0 text-[38px] font-black leading-none tracking-[-0.045em] text-ink max-[359px]:text-[32px]" lang="de" style="hyphens: auto">{{ crew.name }}</h1>
                    <Link v-if="crew.founder" :href="route('friends.crews.manage', crew.id)" class="flex h-11 shrink-0 items-center gap-1.5 rounded-full bg-surface px-4 text-[14px] font-extrabold text-ink active:scale-[0.97]">
                        Verwalten<span v-if="crew.requests" class="flex h-5 min-w-5 items-center justify-center rounded-full bg-danger px-1 text-[12px] font-black text-white">{{ crew.requests }}</span>
                    </Link>
                </div>
                <div class="mt-4 flex rounded-full bg-surface p-1" role="tablist" aria-label="Ansicht">
                    <button v-for="t in [{ value: 'woche', label: 'Woche' }, { value: 'chat', label: 'Chat' }]" :key="t.value" type="button" role="tab"
                        :aria-selected="view === t.value"
                        class="flex h-10 flex-1 items-center justify-center gap-1.5 rounded-full text-[14px] font-extrabold transition"
                        :class="view === t.value ? 'bg-ink text-canvas' : 'text-ink-2'" @click="show(t.value)">
                        {{ t.label }}
                        <span v-if="t.value === 'chat' && unread && view !== 'chat'" class="flex h-5 min-w-5 items-center justify-center rounded-full bg-danger px-1 text-[12px] font-black text-white" :aria-label="`${unread} neu`">{{ unread }}</span>
                    </button>
                </div>
            </header>
            <PageHeader v-else width="max-w-2xl" :title="crew.name" :back="route('friends.index', { tab: 'crew' })"
                :subtitle="`${memberCount(crew.members)} · Woche vom ${weekRange(week.from, week.until)}`">
                <template v-if="crew.founder" #action>
                    <Link :href="route('friends.crews.manage', crew.id)" class="text-[17px] text-accent transition-opacity active:opacity-60">
                        Verwalten<span v-if="crew.requests" class="ml-1.5 rounded-full bg-accent px-1.5 py-0.5 text-[12px] font-semibold text-on-accent">{{ crew.requests }}</span>
                    </Link>
                </template>
            </PageHeader>

            <div v-if="!fresh" class="mx-auto max-w-2xl px-4 pt-3 lg:px-8">
                <div class="flex rounded-[9px] bg-surface-2 p-0.5" role="tablist" aria-label="Ansicht">
                    <button v-for="t in [{ value: 'woche', label: 'Woche' }, { value: 'chat', label: 'Chat' }]" :key="t.value" type="button" role="tab"
                        :aria-selected="view === t.value"
                        class="flex min-h-[32px] flex-1 items-center justify-center gap-1.5 rounded-[7px] px-3 py-1.5 text-[13px] font-semibold transition duration-200 ease-out-strong"
                        :class="view === t.value ? 'bg-surface text-ink shadow-[0_1px_3px_rgb(0_0_0/0.12),0_1px_1px_rgb(0_0_0/0.04)] dark:bg-surface-3' : 'text-ink-2'"
                        @click="show(t.value)">
                        {{ t.label }}
                        <span v-if="t.value === 'chat' && unread && view !== 'chat'" class="rounded-full bg-accent px-1.5 text-[12px] font-semibold leading-[18px] text-on-accent" :aria-label="`${unread} neu`">{{ unread }}</span>
                    </button>
                </div>
            </div>

            <div v-if="view === 'chat'" class="mx-auto px-4 pt-3 lg:px-8" :class="desk ? 'max-w-[1100px]' : 'max-w-2xl'">
                <CrewChat :crew="crew" @read="unread = 0" />
            </div>

            <div v-else class="mx-auto px-4 pb-10 pt-4 lg:px-8" :class="[fresh ? 'space-y-4' : 'space-y-7', desk ? 'max-w-[1100px]' : 'max-w-2xl']">
                <p v-if="flash.success" class="rounded-card bg-success-soft px-4 py-3 text-[15px] text-success-ink">{{ flash.success }}</p>

                <CrewWeek v-if="fresh" :crew="crew" :week="week" :people="people" :history="history" :chat="chat" :unread="unread"
                    :line="line" :card-of="cardOf" @chat="show('chat')" @cheer="cheering = $event" @share="sharing = true" />

                <section v-if="!fresh" class="rounded-card bg-surface px-4 py-4" aria-label="Wochenziel">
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
                        <button type="button" data-testid="crew-share-button" class="mt-3 text-[15px] font-semibold text-accent transition-opacity active:opacity-60" @click="sharing = true">Als Story teilen</button>
                    </template>
                    <template v-else>
                        <p class="mt-1 text-[17px] text-ink">Ziel {{ week.target }}&nbsp;%</p>
                        <p class="mt-1 text-[15px] text-ink-3">{{ line }}</p>
                    </template>
                </section>

                <button v-if="!fresh" type="button" class="!mt-3 flex min-h-[60px] w-full items-center gap-3 rounded-card bg-surface px-4 py-2.5 text-left transition active:scale-[0.99]"
                    aria-label="Zum Chat" @click="show('chat')">
                    <template v-if="chat.last">
                        <UserAvatar :user="chat.last.author" />
                        <span class="min-w-0 flex-1">
                            <span class="block truncate text-[15px] text-ink"><span class="font-semibold">{{ chat.last.author.me ? 'Du' : chat.last.author.first }}</span> <span class="text-[13px] text-ink-3">{{ agoLabel(chat.last.at) }}</span></span>
                            <span class="block truncate text-[15px] text-ink-2">{{ chat.last.text }}</span>
                        </span>
                    </template>
                    <span v-else class="min-w-0 flex-1 text-[15px] text-ink-3">Noch keine Nachrichten. Schreib die erste.</span>
                    <span class="shrink-0 text-[15px] font-semibold text-accent">Chat ›</span>
                </button>

                <CrewAvatars v-if="avatars" :people="people" :week="week" :avatars="avatars" />

                <section v-if="!fresh" aria-label="Wer ist dran">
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

                <section v-if="history.length && !fresh" aria-label="Letzte Wochen">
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

                <section aria-label="Mitteilungen">
                    <h2 class="mx-1 mb-2 text-[13px] font-semibold text-ink-3">Mitteilungen</h2>
                    <div class="flex min-h-[60px] items-center gap-3 rounded-card bg-surface px-4 py-2.5">
                        <span class="min-w-0 flex-1">
                            <span class="block text-[17px] text-ink">Chat-Mitteilungen</span>
                            <span class="block text-[13px] text-ink-3">Höchstens eine pro Stunde, über Telegram oder Push</span>
                        </span>
                        <Toggle :model-value="!muted" label="Chat-Mitteilungen" @update:model-value="setMuted" />
                    </div>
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
        <CrewShareSheet :show="sharing" :name="crew.name" :week="week" :members="crew.members" :range="weekRange(week.from, week.until)" @close="sharing = false" />
        <ConfirmSheet :show="leaving" :title="`„${crew.name}“ verlassen?`"
            message="Deine Einheiten zählen dann nicht mehr für das Wochenziel. Zurück kommst du nur mit einer neuen Einladung oder Anfrage."
            confirm-label="Verlassen" @confirm="leave" @close="leaving = false" />
    </AuthenticatedLayout>
</template>
