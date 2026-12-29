<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, ref } from 'vue';
import axios from 'axios';
import AppSheet from '@/Components/UI/AppSheet.vue';
import UserAvatar from '@/Components/UserAvatar.vue';
import ChatShareCard from '@/Components/Share/ChatShareCard.vue';
import TakeSheet from '@/Components/Share/TakeSheet.vue';
import { REACTIONS, reaction, chatDay, chatTime } from '@/Composables/useFriends';
import { useBold } from '@/Composables/useBold';

/**
 * Der Chat einer Crew (Jan, 13.12.2026, Mockup „Zone3 Crew-Chat“):
 * fortlaufend, neueste unten, nur Text bis 280 Zeichen und die fünf
 * Reaktionen. Graue Zeilen schreibt Zone3. Alles kommt fertig aus
 * `CrewChat::page()`; die Seite fragt alle paar Sekunden nach und bekommt
 * dabei auch Löschungen und Reaktionen.
 */
// Im mutigen Design bleibt die schwebende Leiste bis `xl`: so lange hält die Eingabe Abstand.
const newLook = useBold();

const props = defineProps({
    crew: { type: Object, required: true },
});
const emit = defineEmits(['read']);

const MAX = 280;
const POLL_MS = 5000;

const messages = ref([]);
const more = ref(false);
const firstNew = ref(null);
const loaded = ref(false);
const failed = ref(false);
const text = ref('');
const sending = ref(false);
const notice = ref(null);
const picked = ref(null);
const end = ref(null);
let timer = null;
const taking = ref(null); // Token der Einheit, die übernommen wird

const url = (name, message) => route(name, message ? [props.crew.id, message.id] : props.crew.id);

/** Die Zeilen mit dem, was die Ansicht braucht: Tagesmarke, Kopfzeile, Avatar am Ende einer Gruppe. */
const rows = computed(() => messages.value.map((m, i, all) => {
    const prev = all[i - 1];
    const next = all[i + 1];
    const day = chatDay(m.at);
    const sameAuthor = (a, b) => a && b && a.kind === 'text' && b.kind === 'text' && a.author.id === b.author.id
        && chatDay(a.at) === chatDay(b.at) && Math.abs(new Date(b.at) - new Date(a.at)) < 10 * 60 * 1000;
    return {
        ...m,
        day: !prev || chatDay(prev.at) !== day ? day : null,
        head: m.kind === 'text' && !m.mine && !sameAuthor(prev, m),
        tail: m.kind === 'text' && !sameAuthor(m, next),
        fresh: m.id === firstNew.value,
        chips: Object.entries(m.reactions.kinds).map(([kind, n]) => ({ kind, n, emoji: reaction(kind).emoji })),
    };
}));

const nearBottom = () => window.innerHeight + window.scrollY >= document.documentElement.scrollHeight - 160;
// Die Eingabe klebt unten: ans Ende der Seite rollen, nicht nur bis zur letzten Zeile.
const toBottom = () => nextTick(() => requestAnimationFrame(() => {
    const scroller = document.scrollingElement ?? document.documentElement;
    scroller.scrollTo({ top: scroller.scrollHeight });
    end.value?.scrollIntoView({ block: 'nearest' });
}));

async function load({ older = false } = {}) {
    const oldest = messages.value[0]?.id;
    const params = older ? { before: oldest } : (oldest ? { from: oldest } : {});
    try {
        const { data } = await axios.get(url('friends.crews.chat'), { params });
        failed.value = false;
        if (older) {
            messages.value = [...data.messages, ...messages.value];
            more.value = data.more;
            return;
        }
        const stick = !loaded.value || nearBottom();
        const grew = data.messages.length && data.messages.at(-1).id !== messages.value.at(-1)?.id;
        messages.value = data.messages;
        if (!loaded.value) {
            more.value = data.more;
            firstNew.value = data.first_new;
            loaded.value = true;
        }
        emit('read');
        if (stick && (grew || !oldest)) toBottom();
    } catch {
        failed.value = true;
    }
}

async function send() {
    const body = text.value.trim();
    if (!body || sending.value) return;
    sending.value = true;
    try {
        await axios.post(url('friends.crews.chat.store'), { text: body });
        text.value = '';
        firstNew.value = null;
        await load();
        toBottom();
    } catch (e) {
        notice.value = e.response?.status === 429 ? 'Kurz warten, das waren viele Nachrichten auf einmal.' : 'Das hat nicht geklappt. Versuch es noch einmal.';
    } finally {
        sending.value = false;
    }
}

async function react(m, kind) {
    picked.value = null;
    try {
        await axios.post(url('friends.crews.chat.react', m), { kind });
        await load();
    } catch { /* die nächste Abfrage zeigt den Stand */ }
}

async function remove(m) {
    picked.value = null;
    try {
        await axios.delete(url('friends.crews.chat.destroy', m));
        messages.value = messages.value.filter((x) => x.id !== m.id);
    } catch { notice.value = 'Löschen hat nicht geklappt.'; }
}

async function report(m) {
    picked.value = null;
    try {
        await axios.post(url('friends.crews.chat.report', m));
        messages.value = messages.value.filter((x) => x.id !== m.id);
        notice.value = 'Danke, wir sehen uns das an. Du siehst die Nachricht nicht mehr.';
    } catch { notice.value = 'Melden hat nicht geklappt.'; }
}

async function copy(m) {
    picked.value = null;
    try { await navigator.clipboard.writeText(m.text); } catch { /* ohne Zwischenablage passiert nichts */ }
}

const tick = () => { if (document.visibilityState === 'visible') load(); };

onMounted(async () => {
    await load();
    timer = window.setInterval(tick, POLL_MS);
    document.addEventListener('visibilitychange', tick);
});
onBeforeUnmount(() => {
    window.clearInterval(timer);
    document.removeEventListener('visibilitychange', tick);
});
</script>

<template>
    <section aria-label="Chat" data-testid="crew-chat" class="flex min-h-[calc(100dvh-21rem)] flex-col">
        <div class="flex-1" />

        <p v-if="notice" class="mb-3 rounded-card bg-surface px-4 py-3 text-[15px] text-ink-2" role="status">{{ notice }}</p>

        <div v-if="more" class="mb-2 text-center">
            <button type="button" class="text-[15px] text-accent transition-opacity active:opacity-60" @click="load({ older: true })">Ältere Nachrichten</button>
        </div>

        <p v-if="loaded && !messages.length" class="px-6 pb-6 text-center text-[15px] text-ink-3">
            Noch keine Nachrichten. Schreib die erste: wer läuft wann, wer braucht einen Schubs?
        </p>
        <p v-else-if="!loaded && failed" class="px-6 pb-6 text-center text-[15px] text-ink-3">Der Chat lädt gerade nicht. Wir versuchen es weiter.</p>

        <ol class="space-y-1">
            <li v-for="m in rows" :key="m.id">
                <p v-if="m.day" class="pb-1 pt-3 text-center text-[13px] font-semibold text-ink-3">{{ m.day }}</p>
                <p v-if="m.fresh" class="pb-1 pt-2 text-center text-[13px] font-semibold text-accent">Neu</p>

                <!-- Zeile von Zone3 -->
                <div v-if="m.kind === 'system'" class="flex flex-col items-center py-1.5">
                    <button type="button" class="max-w-[85%] text-center text-[13px] text-ink-3 transition-opacity active:opacity-60" @click="picked = m">{{ m.text }}</button>
                    <div v-if="m.chips.length" class="mt-1 flex gap-1">
                        <button v-for="c in m.chips" :key="c.kind" type="button"
                            class="rounded-full px-2 py-0.5 text-[13px] font-semibold transition active:scale-[0.96]"
                            :class="m.reactions.mine === c.kind ? 'bg-accent-soft text-accent-ink' : 'bg-surface text-ink-2'"
                            @click="react(m, c.kind)">{{ c.emoji }} {{ c.n }}</button>
                    </div>
                </div>

                <!-- Nachricht eines Mitglieds -->
                <div v-else class="flex items-end gap-2" :class="[m.mine ? 'justify-end' : '', m.tail ? 'pb-1.5' : '']">
                    <div v-if="!m.mine" class="w-7 shrink-0">
                        <UserAvatar v-if="m.tail" :user="m.author" size="sm" />
                    </div>
                    <div class="flex min-w-0 max-w-[80%] flex-col" :class="m.mine ? 'items-end' : 'items-start'">
                        <p v-if="m.head" class="mb-0.5 ml-3 text-[13px] text-ink-3">{{ m.author.first }} · {{ chatTime(m.at) }}</p>
                        <ChatShareCard v-if="m.share" :share="m.share" :mine="m.mine" class="mb-1" @take="taking = m.share.token" @changed="load()" />
                        <button v-if="m.share && !m.text && (m.can_delete || m.can_report)" type="button"
                            class="mb-1 px-2 text-[13px] text-ink-3 transition-opacity active:opacity-60" @click="picked = m">Mehr</button>
                        <button v-if="m.text" type="button"
                            class="select-text whitespace-pre-wrap break-words rounded-[18px] px-3.5 py-2 text-left text-[17px] leading-[22px] transition active:opacity-80"
                            :class="m.mine ? 'bg-accent text-on-accent' : 'bg-surface text-ink'"
                            :aria-label="`Nachricht von ${m.mine ? 'dir' : m.author.first}: ${m.text}`"
                            @click="picked = m">{{ m.text }}</button>
                        <div v-if="m.chips.length" class="mt-1 flex gap-1" :class="m.mine ? 'mr-1' : 'ml-1'">
                            <button v-for="c in m.chips" :key="c.kind" type="button"
                                class="rounded-full px-2 py-0.5 text-[13px] font-semibold transition active:scale-[0.96]"
                                :class="m.reactions.mine === c.kind ? 'bg-accent-soft text-accent-ink' : 'bg-surface text-ink-2'"
                                @click="react(m, c.kind)">{{ c.emoji }} {{ c.n }}</button>
                        </div>
                    </div>
                </div>
            </li>
        </ol>

        <div ref="end" class="h-3" />

        <!-- Eingabe: bleibt über der Tab-Leiste stehen. -->
        <form class="sticky bottom-0 z-20 -mx-4 bg-canvas px-4 -mb-[calc(4rem+env(safe-area-inset-bottom))] pb-[calc(5.25rem+env(safe-area-inset-bottom))] pt-2 lg:-mx-8 lg:px-8"
            :class="newLook ? 'xl:mb-0 xl:pb-4' : 'lg:mb-0 lg:pb-4'"
            @submit.prevent="send">
            <div class="flex items-end gap-2">
                <input v-model="text" type="text" :maxlength="MAX" enterkeyhint="send" autocomplete="off"
                    placeholder="Nachricht an die Crew" aria-label="Nachricht an die Crew"
                    class="h-11 min-w-0 flex-1 rounded-full border-0 bg-surface px-4 text-[17px] text-ink placeholder:text-ink-3 focus:ring-2 focus:ring-accent" />
                <button type="submit" :disabled="!text.trim() || sending" aria-label="Senden"
                    class="flex h-11 w-11 shrink-0 items-center justify-center rounded-full bg-accent text-on-accent transition active:scale-[0.95] disabled:opacity-40">
                    <svg class="h-5 w-5" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M10 16V4.5M5 9l5-5 5 5" /></svg>
                </button>
            </div>
            <p v-if="text.length > MAX - 40" class="mt-1 px-4 text-[13px] text-ink-3">{{ MAX - text.length }} Zeichen übrig</p>
        </form>

        <TakeSheet :show="!!taking" :token="taking" @close="taking = null" @taken="load()" />

        <AppSheet :show="!!picked" dialog :title="picked?.kind === 'system' ? 'Zone3' : (picked?.mine ? 'Du' : picked?.author?.first)" @close="picked = null">
            <div v-if="picked" class="space-y-4 px-4 pb-safe-sheet pt-1">
                <p v-if="picked.text" class="whitespace-pre-wrap break-words text-[17px] text-ink">{{ picked.text }}</p>
                <p v-else-if="picked.share" class="text-[17px] text-ink">{{ picked.share.session.title }}</p>
                <div class="flex justify-between gap-2">
                    <button v-for="r in REACTIONS" :key="r.kind" type="button" :aria-label="r.label"
                        class="flex h-12 w-12 items-center justify-center rounded-full text-[24px] transition active:scale-[0.92]"
                        :class="picked.reactions.mine === r.kind ? 'bg-accent-soft' : 'bg-surface-2'"
                        @click="react(picked, r.kind)">{{ r.emoji }}</button>
                </div>
                <div v-if="picked.kind === 'text'" class="divide-y divide-line overflow-hidden rounded-card bg-surface-2">
                    <button v-if="picked.text" type="button" class="block min-h-[48px] w-full px-4 text-left text-[17px] text-ink transition-colors active:bg-surface-3" @click="copy(picked)">Kopieren</button>
                    <button v-if="picked.can_delete" type="button" class="block min-h-[48px] w-full px-4 text-left text-[17px] text-danger transition-colors active:bg-surface-3" @click="remove(picked)">Löschen</button>
                    <button v-if="picked.can_report" type="button" class="block min-h-[48px] w-full px-4 text-left text-[17px] text-danger transition-colors active:bg-surface-3" @click="report(picked)">Melden</button>
                </div>
                <p v-if="picked.kind === 'text' && picked.can_report" class="text-[13px] text-ink-3">
                    <template v-if="picked.can_delete">Als Gründer kannst du jede Nachricht deiner Crew löschen. </template>Eine gemeldete Nachricht siehst du nicht mehr, wir prüfen sie.
                </p>
            </div>
        </AppSheet>
    </section>
</template>
