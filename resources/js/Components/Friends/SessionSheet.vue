<script setup>
import { nextTick, ref, watch } from 'vue';
import AppSheet from '@/Components/UI/AppSheet.vue';
import UserAvatar from '@/Components/UserAvatar.vue';
import ZoneSpinner from '@/Components/Loader/ZoneSpinner.vue';
import { REACTIONS, reaction, whenLabel } from '@/Composables/useFriends';

/**
 * Kommentare unter einer erledigten Einheit. Kurze Texte (Jan, 09.12.2026);
 * löschen darf, wer geschrieben hat und wem die Einheit gehört, melden jeder.
 * Bei der eigenen Einheit steht hier auch der eigene Satz und das Teilen.
 */
const props = defineProps({
    /** Die Karte aus der Timeline, oder null = zu. */
    card: { type: Object, default: null },
});

const emit = defineEmits(['close', 'update']);

const loading = ref(false);
const comments = ref([]);
const max = ref(280);
const body = ref('');
const sending = ref(false);
const note = ref('');
const savingNote = ref(false);
const list = ref(null);

watch(() => props.card?.id, async (id) => {
    comments.value = [];
    body.value = '';
    if (!id) return;
    note.value = props.card.note ?? '';
    loading.value = true;
    try {
        const { data } = await axios.get(route('friends.session', id));
        comments.value = data.comments;
        max.value = data.max;
        emit('update', data.card);
    } finally {
        loading.value = false;
    }
});

function sync(data) {
    comments.value = data.comments;
    emit('update', { ...props.card, comments: data.comments.length });
}

async function send() {
    const text = body.value.trim();
    if (!text || sending.value) return;
    sending.value = true;
    try {
        const { data } = await axios.post(route('friends.comment', props.card.id), { body: text });
        body.value = '';
        sync(data);
        await nextTick();
        list.value?.lastElementChild?.scrollIntoView({ block: 'nearest' });
    } finally {
        sending.value = false;
    }
}

async function remove(c) {
    const { data } = await axios.delete(route('friends.comment.destroy', c.id));
    sync(data);
}

async function report(c) {
    const { data } = await axios.post(route('friends.comment.report', c.id));
    sync(data);
}

async function saveNote() {
    savingNote.value = true;
    try {
        const { data } = await axios.patch(route('friends.session.update', props.card.id), { note: note.value.trim() || null });
        emit('update', data.card);
    } finally {
        savingNote.value = false;
    }
}

async function setShared(shared) {
    const { data } = await axios.patch(route('friends.session.update', props.card.id), { shared });
    emit('update', data.card);
}

const kinds = (card) => Object.entries(card.reactions?.kinds ?? {});
</script>

<template>
    <AppSheet :show="!!card" tall :title="card ? (card.mine ? 'Deine Einheit' : `${card.user.first} · ${card.label}`) : ''" :subtitle="card ? `${whenLabel(card.at, card.date)}${card.title ? ' · ' + card.title : ''}` : ''" @close="$emit('close')">
        <div v-if="card" class="flex min-h-0 flex-1 flex-col px-4 pb-safe-sheet pt-1">
            <!-- Die eigene Einheit: Satz und Teilen -->
            <div v-if="card.mine" class="mb-4 space-y-3 rounded-card bg-surface-2 px-3.5 py-3">
                <div>
                    <label for="friends-note" class="mb-1 block text-[13px] text-ink-3">Dein Satz dazu (freiwillig, sehen deine Freunde)</label>
                    <div class="flex items-end gap-2">
                        <textarea id="friends-note" v-model="note" rows="2" maxlength="280" class="min-w-0 flex-1 resize-none rounded-field border-0 bg-surface px-3 py-2 text-[15px] text-ink placeholder:text-ink-3 focus:ring-2 focus:ring-accent" placeholder="Wie war’s?" />
                        <button type="button" class="h-10 shrink-0 rounded-full bg-accent px-4 text-[15px] font-semibold text-on-accent disabled:opacity-40" :disabled="savingNote || note.trim() === (card.note ?? '')" @click="saveNote">Sichern</button>
                    </div>
                </div>
                <div class="flex items-center justify-between gap-3 border-t border-line pt-3">
                    <span class="text-[15px] text-ink">{{ card.shared ? 'Deine Freunde sehen diese Einheit.' : 'Nur du siehst diese Einheit.' }}</span>
                    <button type="button" class="shrink-0 text-[15px] font-semibold text-accent active:opacity-60" @click="setShared(!card.shared)">{{ card.shared ? 'Nicht teilen' : 'Teilen' }}</button>
                </div>
            </div>

            <p v-if="kinds(card).length" class="mb-3 flex flex-wrap gap-2">
                <span v-for="[kind, n] in kinds(card)" :key="kind" class="rounded-full bg-surface-2 px-2.5 py-1 text-[15px] text-ink">
                    {{ reaction(kind).emoji }} {{ n }}
                </span>
            </p>

            <div v-if="loading" class="flex justify-center py-8"><ZoneSpinner class="h-6 w-6 text-ink-3" /></div>

            <ul v-else-if="comments.length" ref="list" class="space-y-3.5">
                <li v-for="c in comments" :key="c.id" class="flex gap-3">
                    <UserAvatar :user="c.user" size="sm" />
                    <div class="min-w-0 flex-1">
                        <p class="text-[13px] text-ink-3">
                            <span class="font-semibold text-ink">{{ c.mine ? 'Du' : c.user.first }}</span>
                            · {{ whenLabel(c.at, c.at.slice(0, 10)) }}
                        </p>
                        <p class="whitespace-pre-line break-words text-[15px] leading-snug text-ink">{{ c.body }}</p>
                        <p class="mt-0.5 flex gap-4 text-[13px]">
                            <button v-if="c.can_delete" type="button" class="text-ink-3 active:opacity-60" @click="remove(c)">Löschen</button>
                            <button v-if="!c.mine" type="button" class="text-ink-3 active:opacity-60" @click="report(c)">Melden</button>
                        </p>
                    </div>
                </li>
            </ul>

            <p v-else class="py-6 text-center text-[15px] text-ink-3">
                {{ card.shared ? 'Noch kein Kommentar.' : 'Nicht geteilt, also auch keine Kommentare.' }}
            </p>

            <form v-if="card.shared" class="sticky bottom-0 mt-4 flex items-end gap-2 bg-surface pb-1 pt-2" @submit.prevent="send">
                <textarea
                    v-model="body" rows="1" :maxlength="max" aria-label="Kommentar"
                    class="min-w-0 flex-1 resize-none rounded-[20px] border-0 bg-surface-2 px-4 py-2.5 text-[17px] text-ink placeholder:text-ink-3 focus:ring-2 focus:ring-accent"
                    placeholder="Kurzer Kommentar"
                />
                <button type="submit" class="flex h-11 w-11 shrink-0 items-center justify-center rounded-full bg-accent text-on-accent transition active:scale-95 disabled:opacity-40" :disabled="!body.trim() || sending" aria-label="Senden">
                    <svg class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.4"><path stroke-linecap="round" stroke-linejoin="round" d="M12 19V5m0 0-6 6m6-6 6 6" /></svg>
                </button>
            </form>
        </div>
    </AppSheet>
</template>
