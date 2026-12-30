<script setup>
import { computed, onMounted, ref, watch } from 'vue';
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import UserAvatar from '@/Components/UserAvatar.vue';
import FriendsHeader from '@/Components/Friends/FriendsHeader.vue';
import FeedCard from '@/Components/Friends/FeedCard.vue';
import UpcomingCard from '@/Components/Friends/UpcomingCard.vue';
import CheerSheet from '@/Components/Friends/CheerSheet.vue';
import SessionSheet from '@/Components/Friends/SessionSheet.vue';
import InviteCard from '@/Components/Friends/InviteCard.vue';
import MeetupCard from '@/Components/Friends/MeetupCard.vue';
import MeetupSheet from '@/Components/Friends/MeetupSheet.vue';
import CrewCard from '@/Components/Friends/CrewCard.vue';
import NewsList from '@/Components/Friends/NewsList.vue';
import AppButton from '@/Components/UI/AppButton.vue';
import { clock } from '@/Composables/useFormat';
import { dayLabel, memberCount, planLevel } from '@/Composables/useFriends';
import { useBold } from '@/Composables/useBold';
import { useBelowLg } from '@/Composables/useBelowLg';
import FriendsHead from '@/Components/Friends/Bold/FriendsHead.vue';
import NewsCard from '@/Components/Friends/Bold/NewsCard.vue';
import UpcomingRow from '@/Components/Friends/Bold/UpcomingRow.vue';
import DoneCard from '@/Components/Friends/Bold/DoneCard.vue';
import Podium from '@/Components/Friends/Bold/Podium.vue';
import Face from '@/Components/Friends/Bold/Face.vue';

/**
 * Freunde (Paket A, 09.12.2026, Mockups „Timeline“ und „Bestenliste“):
 * Timeline (was ansteht, was erledigt ist), Freundesliste, Bestenliste.
 * Was hier steht, hat `FriendVisibility` schon gefiltert; die Seite
 * zeichnet nur.
 */
const props = defineProps({
    tab:       { type: String, required: true },
    count:     { type: Number, default: 0 },
    /** Ungelesenes in den Crew-Chats (ohne stumme Crews): Zahl am Reiter „Crew“. */
    crewUnread: { type: Number, default: 0 },
    link:      { type: String, required: true },
    code:      { type: String, default: '' },
    upcoming:  { type: Array, default: () => [] },
    /** „Neu für dich“ (`FriendFeed::news()`): was die Zahl am Freunde-Knopf zählt. */
    news:      { type: Array, default: () => [] },
    feed:      { type: Array, default: () => [] },
    /** Paket B: kommende gemeinsame Läufe (`Meetups::upcoming()`). */
    meetups:   { type: Array, default: () => [] },
    friends:   { type: Array, default: () => [] },
    /** Paket C: Einladungen, eigene Crews, Crews der Freunde (`Crews::tab()`). */
    crews:     { type: Object, default: null },
    board:     { type: Object, default: null },
    distances: { type: Object, default: () => ({}) },
});

const flash = computed(() => usePage().props.flash ?? {});

// Mutiges Design (Paket 6, Boards „Freunde · Timeline“ und „Bestenliste“):
// nur in der Vorschau und nur am Telefon, sonst der alte Stand.
const newLook = useBold();
const belowLg = useBelowLg();
const bold = computed(() => newLook.value && belowLg.value);
// Desktop in der Vorschau: dieselben Bausteine, die Timeline in zwei Spalten.
const desk = computed(() => newLook.value && !belowLg.value);
const fresh = computed(() => bold.value || desk.value);

// ── Timeline ──────────────────────────────────────────────────────────
const upcoming = ref([...props.upcoming]);
const feed = ref([...props.feed]);
watch(() => props.upcoming, (v) => { upcoming.value = [...v]; });
watch(() => props.feed, (v) => { feed.value = [...v]; });

const cheering = ref(null);
const opened = ref(null);
const planning = ref(false);

function cheered(card) {
    upcoming.value = upcoming.value.map((c) => (c.user.id === card.user.id && c.date === card.date ? card : c));
}

function updated(card) {
    feed.value = feed.value.map((c) => (c.id === card.id ? { ...c, ...card } : c));
    if (opened.value?.id === card.id) opened.value = { ...opened.value, ...card };
}

/** Die erledigten Einheiten nach Tag: „Heute“, „Gestern“, „Mo 07.12.“. */
const days = computed(() => {
    const out = [];
    for (const card of feed.value) {
        const last = out[out.length - 1];
        if (last && last.date === card.date) last.cards.push(card);
        else out.push({ date: card.date, cards: [card] });
    }
    return out;
});

// Eine Mitteilung („Lena hat kommentiert“) öffnet die Einheit direkt.
onMounted(() => openSession(Number(new URLSearchParams(window.location.search).get('einheit'))));

async function openSession(id) {
    if (!id) return;
    const known = feed.value.find((c) => c.id === id);
    if (known) {
        opened.value = known;
        return;
    }
    try {
        const { data } = await axios.get(route('friends.session', id));
        opened.value = data.card;
    } catch {
        // Nicht mehr geteilt oder gelöscht: die Timeline reicht.
    }
}

// ── Crew ──────────────────────────────────────────────────────────────
const keep = { preserveScroll: true };
const joinCrew = (c) => router.post(route('friends.crews.accept', c.id), {}, keep);
const declineCrew = (c) => router.delete(route('friends.crews.decline', c.id), keep);
const askCrew = (c) => router.post(route('friends.crews.request', c.id), {}, keep);
const unaskCrew = (c) => router.delete(route('friends.crews.withdraw', c.id), keep);
const reportCrew = (c) => router.post(route('friends.crews.report', c.id), {}, keep);

function insideLine(c) {
    const who = c.more > 0 ? `${c.friend} und ${c.more === 1 ? 'ein weiterer Freund sind' : `${c.more} weitere Freunde sind`} dabei` : `${c.friend} ist dabei`;
    return `${who} · ${memberCount(c.members)}`;
}

// ── Bestenliste ───────────────────────────────────────────────────────
const lists = [
    { key: 'adherence', label: 'Plantreue' },
    { key: 'movement',  label: 'Bewegung' },
    { key: 'bests',     label: 'Bestzeiten' },
];
const list = ref('adherence');
const distance = ref('5k');

const rows = computed(() => {
    if (!props.board) return [];
    if (list.value === 'bests') return props.board.bests?.[distance.value] ?? [];
    return props.board[list.value] ?? [];
});

function hours(seconds) {
    const h = Math.floor(seconds / 3600);
    const m = Math.round((seconds % 3600) / 60);
    return h ? `${h} h ${String(m).padStart(2, '0')} min` : `${m} min`;
}

function value(row) {
    if (list.value === 'adherence') return row.pct === null ? '–' : `${row.pct} %`;
    if (list.value === 'movement') return row.seconds ? hours(row.seconds) : '–';
    return clock(row.seconds);
}

function foot(row) {
    if (list.value === 'adherence') {
        if (row.pct === null) return row.total ? `${row.done} von ${row.total} Planeinheiten, zu wenig für einen Platz` : 'Noch keine Planeinheit in diesem Monat';
        return `${row.done} von ${row.total} Planeinheiten${row.new ? ' · Neu dabei' : ''}`;
    }
    if (list.value === 'movement') return row.count === 1 ? '1 Einheit' : `${row.count} Einheiten`;
    return row.on ? new Date(`${row.on}T12:00:00`).toLocaleDateString('de-DE', { day: 'numeric', month: 'long', year: 'numeric' }) : '';
}

// Mutige Bestenliste: die ersten drei mit Platz stehen auf dem Podest, der Rest
// als Zeilen darunter. Mit weniger als drei Plätzen bleibt es bei Zeilen.
const podium = computed(() => {
    const ranked = rows.value.filter((r) => r.rank);
    return ranked.length >= 3 ? ranked.slice(0, 3) : [];
});
const below = computed(() => {
    const ids = new Set(podium.value.map((r) => r.id));
    return rows.value.filter((r) => !ids.has(r.id));
});
const boardLine = computed(() => {
    const m = props.board?.month ?? '';
    if (list.value === 'adherence') return `${m} · erledigt von geplant`;
    if (list.value === 'movement') return `${m} · Zeit in Bewegung`;
    return 'Bestzeiten · über alle Zeit';
});
const boardNote = computed(() => {
    if (list.value === 'adherence') return 'Gezählt wird, wer seinen Plan einhält, ab drei Planeinheiten im Monat. Tempo und Kilometer zählen hier nicht, Pause und Krankheit zählen nicht gegen dich.';
    if (list.value === 'movement') return 'Gezählt wird die Trainingszeit, egal in welchem Sport. Gehen und kurze Wege zählen nicht.';
    return 'Von allen Freunden, die mitmachen und ihre Zahlen zeigen.';
});

const intro = computed(() => {
    const m = props.board?.month ?? '';
    if (list.value === 'adherence') return `${m} · wer seinen eigenen Plan am treuesten läuft. Tempo zählt hier nicht.`;
    if (list.value === 'movement') return `${m} · wer am längsten in Bewegung war, egal in welchem Sport. Gehen und kurze Wege zählen nicht.`;
    return 'Bestzeiten über alle Zeit, von allen, die ihre Zahlen zeigen.';
});
</script>

<template>
    <Head title="Freunde" />

    <AuthenticatedLayout :wide="desk">
        <div class="min-h-screen bg-canvas">
            <FriendsHead v-if="fresh" :active="tab" :count="count" :crew-unread="crewUnread" :class="desk ? 'bold-desk-friends-head lg:px-8 lg:pt-6' : ''" />
            <FriendsHeader v-else :active="tab" :count="count" :crew-unread="crewUnread" />

            <div class="space-y-6 px-4 pb-10 pt-4 lg:px-8"
                :class="desk ? ['bold-desk-friends', `bold-desk-friends-${tab}`] : 'mx-auto max-w-2xl'">
                <p v-if="flash.success" class="rounded-card bg-success-soft px-4 py-3 text-[15px] text-success-ink">{{ flash.success }}</p>

                <!-- ── Timeline ─────────────────────────────────────── -->
                <template v-if="tab === 'timeline'">
                    <div v-if="!count" class="space-y-4">
                        <div class="rounded-card bg-surface px-4 py-4">
                            <p class="text-[17px] font-semibold text-ink">Noch niemand hier</p>
                            <p class="mt-1 text-[15px] text-ink-2">
                                Mit Freunden siehst du, wer was vorhat, und kannst vorher anfeuern statt nachher gratulieren.
                                Was du zeigst, bestimmst du selbst. Dein Plan bleibt verborgen, bis du ihn freigibst.
                            </p>
                        </div>
                        <InviteCard :link="link" :code="code" open />
                    </div>

                    <template v-else>
                        <template v-if="news.length">
                            <NewsCard v-if="fresh" :items="news" @open="openSession" />
                            <NewsList v-else :items="news" @open="openSession" />
                        </template>

                        <section aria-label="Zusammen laufen">
                            <div v-if="fresh" class="mb-2.5 flex items-center justify-between gap-3">
                                <h2 class="text-[22px] font-black leading-none tracking-[-0.03em] text-ink">Zusammen laufen</h2>
                                <button type="button" class="flex h-11 shrink-0 items-center rounded-full bg-surface px-4 text-[14px] font-extrabold text-ink active:scale-[0.97]" @click="planning = true">Lauf planen</button>
                            </div>
                            <div v-else class="mx-1 mb-2 flex items-baseline justify-between">
                                <h2 class="text-[13px] font-semibold text-ink-3">Zusammen laufen</h2>
                                <button type="button" class="text-[15px] font-semibold text-accent" @click="planning = true">Lauf planen</button>
                            </div>
                            <div v-if="meetups.length" class="space-y-3">
                                <MeetupCard v-for="c in meetups" :key="c.id" :card="c" :wrap="fresh" />
                            </div>
                            <p v-else class="rounded-card bg-surface px-4 py-3 text-[15px] text-ink-2">
                                Lade Freunde zu einem Lauf ein: mit Treffpunkt auf der Karte und einem Tempo, das für alle locker ist.
                            </p>
                        </section>

                        <template v-if="fresh">
                            <section v-if="upcoming.length" data-testid="bold-friends-upcoming">
                                <h2 class="mb-2.5 text-[22px] font-black leading-none tracking-[-0.03em] text-ink">Steht an</h2>
                                <div class="space-y-2.5">
                                    <UpcomingRow v-for="c in upcoming" :key="`${c.user.id}-${c.date}`" :card="c" @cheer="cheering = $event" />
                                </div>
                            </section>

                            <section v-if="feed.length" data-testid="bold-friends-done">
                                <h2 class="mb-2.5 text-[22px] font-black leading-none tracking-[-0.03em] text-ink">Gelaufen</h2>
                                <div class="space-y-3">
                                    <DoneCard v-for="c in feed" :key="c.id" :card="c" @update="updated" @open="opened = $event" />
                                </div>
                            </section>
                        </template>
                        <template v-else>
                        <section v-if="upcoming.length">
                            <h2 class="mx-1 mb-2 text-[13px] font-semibold text-ink-3">Steht an</h2>
                            <div class="space-y-3">
                                <UpcomingCard v-for="c in upcoming" :key="`${c.user.id}-${c.date}`" :card="c" @cheer="cheering = $event" />
                            </div>
                        </section>

                        <section v-for="day in days" :key="day.date">
                            <h2 class="mx-1 mb-2 text-[13px] font-semibold text-ink-3">{{ dayLabel(day.date, { long: true }) }}</h2>
                            <div class="space-y-3">
                                <FeedCard v-for="c in day.cards" :key="c.id" :card="c" @update="updated" @open="opened = $event" />
                            </div>
                        </section>
                        </template>

                        <div v-if="!upcoming.length && !days.length" class="rounded-card bg-surface px-4 py-4 text-[15px] text-ink-2">
                            Hier steht, was du und deine Freunde in den letzten 30 Tagen erledigt habt. Noch ist nichts dabei.
                        </div>
                    </template>
                </template>

                <!-- ── Freunde ──────────────────────────────────────── -->
                <template v-else-if="tab === 'freunde'">
                    <template v-if="fresh">
                        <InviteCard :link="link" :code="code" open />
                        <Link :href="route('friends.settings')" class="flex min-h-[52px] items-center justify-between gap-3 rounded-[22px] bg-surface px-4 text-[16px] font-black text-ink active:opacity-70">
                            <span>Sichtbarkeit</span>
                            <span class="text-[13px] font-bold text-ink-3">Was Freunde von dir sehen</span>
                        </Link>
                    </template>
                    <nav v-if="friends.length" class="divide-y divide-line overflow-hidden rounded-card bg-surface" aria-label="Deine Freunde">
                        <Link v-for="f in friends" :key="f.id" :href="route('friends.show', f.id)"
                            class="flex min-h-[60px] items-center gap-3 px-4 py-2.5 transition-colors active:bg-surface-2">
                            <UserAvatar :user="f" />
                            <span class="min-w-0 flex-1">
                                <span class="block truncate text-[17px] text-ink">{{ f.name }}</span>
                                <span class="block truncate text-[13px] text-ink-3">
                                    Zeigt dir: {{ planLevel(f.theirs).label }} · Du zeigst: {{ planLevel(f.mine).label }}
                                </span>
                            </span>
                            <svg class="h-4 w-4 shrink-0 text-ink-3/60" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.6" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="m8.25 4.5 7.5 7.5-7.5 7.5" /></svg>
                        </Link>
                    </nav>
                    <p v-if="friends.length" class="mx-1 -mt-3 text-[13px] text-ink-3">
                        „Zeigt dir“ und „Du zeigst“ meinen den Plan. Erledigte Einheiten teilt ihr unabhängig davon.
                    </p>
                    <InviteCard v-if="!fresh" :link="link" :code="code" :open="!friends.length" />
                </template>

                <!-- ── Crew ─────────────────────────────────────────── -->
                <template v-else-if="tab === 'crew' && crews">
                    <section v-if="crews.invitations.length" aria-label="Einladungen" class="space-y-3">
                        <article v-for="c in crews.invitations" :key="c.id" class="rounded-card bg-surface px-4 py-3.5">
                            <p class="text-[13px] font-semibold text-accent">Einladung</p>
                            <p class="mt-0.5 text-[17px] font-semibold text-ink">{{ c.name }}</p>
                            <p class="text-[13px] text-ink-3">
                                <template v-if="c.by">{{ c.by }} lädt dich ein · </template>{{ memberCount(c.members) }}
                            </p>
                            <p class="mt-2 text-[13px] text-ink-3">
                                Die Crew sieht, wie viele deiner Planeinheiten der Woche erledigt sind. Mehr nicht.
                            </p>
                            <div class="mt-3 flex gap-2">
                                <AppButton variant="secondary" size="sm" class="flex-1" @click="declineCrew(c)">Ablehnen</AppButton>
                                <AppButton size="sm" class="flex-1" @click="joinCrew(c)">Beitreten</AppButton>
                            </div>
                        </article>
                    </section>

                    <section aria-label="Deine Crews">
                        <h2 class="mx-1 mb-2 text-[13px] font-semibold text-ink-3">Deine Crews</h2>
                        <div v-if="crews.mine.length" class="space-y-3">
                            <CrewCard v-for="c in crews.mine" :key="c.id" :card="c" />
                        </div>
                        <p v-else class="rounded-card bg-surface px-4 py-4 text-[15px] text-ink-2">
                            Eine Crew ist eine feste Gruppe aus {{ crews.min }} bis {{ crews.max }} Freunden mit einem gemeinsamen Wochenziel:
                            wie treu ihr zusammen euren Plänen bleibt. Tempo und Kilometer zählen nicht.
                        </p>
                    </section>

                    <section v-if="crews.others.length" aria-label="Crews deiner Freunde">
                        <h2 class="mx-1 mb-2 text-[13px] font-semibold text-ink-3">Crews deiner Freunde</h2>
                        <ul class="divide-y divide-line overflow-hidden rounded-card bg-surface">
                            <li v-for="c in crews.others" :key="c.id" class="flex min-h-[60px] items-center gap-3 px-4 py-2.5">
                                <span class="min-w-0 flex-1">
                                    <span class="block truncate text-[17px] text-ink">{{ c.name }}</span>
                                    <span class="block text-[13px] text-ink-3">
                                        {{ insideLine(c) }} ·
                                        <button type="button" class="underline decoration-ink-3/40 underline-offset-2" @click="reportCrew(c)">Melden</button>
                                    </span>
                                </span>
                                <button v-if="c.requested" type="button"
                                    class="shrink-0 rounded-full bg-surface-2 px-3.5 py-1.5 text-[15px] font-semibold text-ink-2 transition active:scale-[0.97]"
                                    :aria-label="`Anfrage an ${c.name} zurückziehen`" @click="unaskCrew(c)">
                                    Angefragt
                                </button>
                                <span v-else-if="c.full" class="shrink-0 rounded-full bg-surface-2 px-3.5 py-1.5 text-[15px] font-semibold text-ink-3">Voll</span>
                                <button v-else type="button"
                                    class="shrink-0 rounded-full bg-accent-soft px-3.5 py-1.5 text-[15px] font-semibold text-accent-ink transition active:scale-[0.97]"
                                    @click="askCrew(c)">
                                    Anfragen
                                </button>
                            </li>
                        </ul>
                        <p class="mx-1 mt-2 text-[13px] text-ink-3">
                            Wer die Crew gegründet hat, nimmt deine Anfrage an. Ein Tipp auf „Angefragt“ zieht sie zurück.
                        </p>
                    </section>

                    <AppButton v-if="crews.can_create" block size="lg" :href="route('friends.crews.create')">Crew gründen</AppButton>
                    <p v-else class="mx-1 text-[13px] text-ink-3">
                        Für eine eigene Crew brauchst du mindestens zwei Freunde in Zone3.
                    </p>
                </template>

                <!-- ── Bestenliste ──────────────────────────────────── -->
                <template v-else-if="board && fresh">
                    <div class="flex gap-2" data-testid="bold-board">
                        <button v-for="l in lists" :key="l.key" type="button"
                            class="flex h-11 items-center rounded-full px-4 text-[14px] font-extrabold transition active:scale-[0.97] max-[359px]:px-3 max-[359px]:text-[13px]"
                            :class="list === l.key ? 'bg-accent text-on-accent' : 'bg-surface text-ink'"
                            :aria-pressed="list === l.key" @click="list = l.key">
                            {{ l.label }}
                        </button>
                    </div>

                    <div v-if="list === 'bests'" class="-mt-3 flex gap-2">
                        <button v-for="(name, key) in distances" :key="key" type="button"
                            class="flex h-11 items-center rounded-full px-3.5 text-[13px] font-extrabold transition active:scale-[0.97]"
                            :class="distance === key ? 'bg-ink text-canvas' : 'bg-surface text-ink-2'"
                            :aria-pressed="distance === key" @click="distance = key">
                            {{ name }}
                        </button>
                    </div>

                    <p class="-mt-2 text-[11px] font-black uppercase tracking-[0.08em] text-ink-3">{{ boardLine }}</p>

                    <p v-if="!board.joined" class="rounded-[22px] bg-surface px-4 py-3 text-[15px] font-semibold text-ink-2">
                        Du machst bei der Bestenliste nicht mit und stehst in keiner Liste.
                        <Link :href="route('friends.settings')" class="font-black text-accent">Unter Sichtbarkeit ändern</Link>
                    </p>

                    <Podium v-if="podium.length" :rows="podium" :value="value" />

                    <ol v-if="below.length" class="space-y-2">
                        <li v-for="row in below" :key="row.id" class="flex items-center gap-3 rounded-[20px] px-3.5 py-2.5"
                            :class="row.me ? 'bg-accent text-on-accent' : 'bg-surface text-ink'">
                            <span class="w-7 shrink-0 text-center font-rounded text-[22px] font-black leading-none">{{ row.rank ?? '–' }}</span>
                            <Face :user="row" :dark="row.me" class="h-[38px] w-[38px] text-[13px]" />
                            <span class="min-w-0 flex-1">
                                <span class="block truncate text-[16px] font-black leading-tight">{{ row.me ? 'Du' : row.first }}</span>
                                <span class="block text-[12px] font-bold leading-snug" :class="row.me ? 'opacity-70' : 'text-ink-3'">{{ foot(row) }}</span>
                            </span>
                            <span class="shrink-0 font-rounded font-black leading-none tracking-[-0.02em]" :class="String(value(row)).length > 5 ? 'text-[17px]' : 'text-[24px]'">{{ value(row) }}</span>
                        </li>
                    </ol>
                    <p v-else-if="!podium.length" class="rounded-[22px] bg-surface px-4 py-4 text-[15px] font-semibold text-ink-2">
                        {{ list === 'bests' ? 'Über diese Distanz hat noch niemand eine Bestzeit.' : 'Noch nichts zu zeigen.' }}
                    </p>

                    <p class="text-[13px] font-semibold leading-snug text-ink-3">{{ boardNote }}</p>
                </template>

                <template v-else-if="board">
                    <div class="flex gap-2">
                        <button v-for="l in lists" :key="l.key" type="button"
                            class="flex h-9 items-center rounded-full px-3.5 text-[15px] font-semibold transition active:scale-[0.97]"
                            :class="list === l.key ? 'bg-ink text-canvas' : 'bg-surface text-ink-2'"
                            :aria-pressed="list === l.key" @click="list = l.key">
                            {{ l.label }}
                        </button>
                    </div>

                    <div v-if="list === 'bests'" class="-mt-3 flex gap-2">
                        <button v-for="(name, key) in distances" :key="key" type="button"
                            class="flex h-8 items-center rounded-full px-3 text-[13px] font-semibold transition active:scale-[0.97]"
                            :class="distance === key ? 'bg-accent-soft text-accent-ink' : 'bg-surface text-ink-3'"
                            :aria-pressed="distance === key" @click="distance = key">
                            {{ name }}
                        </button>
                    </div>

                    <p class="mx-1 -mt-2 text-[15px] text-ink-2">{{ intro }}</p>

                    <p v-if="!board.joined" class="rounded-card bg-surface px-4 py-3 text-[15px] text-ink-2">
                        Du machst bei der Bestenliste nicht mit und stehst in keiner Liste.
                        <Link :href="route('friends.settings')" class="text-accent">Unter Sichtbarkeit ändern</Link>
                    </p>

                    <ol v-if="rows.length" class="divide-y divide-line overflow-hidden rounded-card bg-surface">
                        <li v-for="row in rows" :key="row.id" class="flex items-center gap-3 px-4 py-3" :class="row.me ? 'bg-accent-soft/50' : null">
                            <span class="w-6 shrink-0 text-center font-rounded text-[17px] font-bold" :class="row.rank === 1 ? 'text-accent' : 'text-ink-3'">
                                {{ row.rank ?? '–' }}
                            </span>
                            <UserAvatar :user="row" />
                            <span class="min-w-0 flex-1">
                                <span class="block truncate text-[17px] text-ink">{{ row.first }}<span v-if="row.me" class="text-ink-3"> (du)</span></span>
                                <span class="block truncate text-[13px] text-ink-3">{{ foot(row) }}</span>
                            </span>
                            <span class="shrink-0 font-rounded text-[20px] font-bold text-ink">{{ value(row) }}</span>
                        </li>
                    </ol>
                    <p v-else class="rounded-card bg-surface px-4 py-4 text-[15px] text-ink-2">
                        {{ list === 'bests' ? 'Über diese Distanz hat noch niemand eine Bestzeit.' : 'Noch nichts zu zeigen.' }}
                    </p>

                    <p class="mx-1 text-[13px] text-ink-3">
                        Nur Freunde, die mitmachen. Plantreue zählt geplante Einheiten dieses Monats bis heute, ab drei Stück;
                        Ruhetage und Ausfälle in einer Pause oder wegen Krankheit zählen nicht.
                    </p>
                </template>
            </div>
        </div>

        <CheerSheet :card="cheering" @close="cheering = null" @cheered="cheered" />
        <SessionSheet :card="opened" @close="opened = null" @update="updated" />
        <MeetupSheet :show="planning" @close="planning = false" />
    </AuthenticatedLayout>
</template>
