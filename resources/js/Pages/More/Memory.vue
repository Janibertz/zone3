<script setup>
import { computed, ref } from 'vue';
import { Head, router, useForm } from '@inertiajs/vue3';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import PageHeader from '@/Components/UI/PageHeader.vue';
import AppButton from '@/Components/UI/AppButton.vue';
import AppSheet from '@/Components/UI/AppSheet.vue';
import ConfirmSheet from '@/Components/UI/ConfirmSheet.vue';
import SwipeRow from '@/Components/SwipeRow.vue';
import { useFinePointer } from '@/Composables/useFinePointer';

/**
 * „Was der Coach sich merkt“ (Stufe 3, Jans Go 30.11.2026): jeder Eintrag
 * sichtbar, einzeln zu löschen (Wischen oder im Sheet), und der Athlet darf
 * selbst schreiben und ändern. Gelöscht wird endgültig.
 */
const props = defineProps({
    entries:   { type: Array, default: () => [] },
    enabled:   { type: Boolean, default: true },
    kinds:     { type: Array, default: () => [] },
    coach:     { type: String, default: null },
    max:       { type: Number, default: 40 },
    maxLength: { type: Number, default: 200 },
    // Stufe 4: Wochenrückblicke [{id, week_start, week_end, content, read}]
    reviews:   { type: Array, default: () => [] },
    keepWeeks: { type: Number, default: 12 },
});

const coachName = computed(() => props.coach || 'Dein Coach');

const ORDER = ['beschwerde', 'voruebergehend', 'vorliebe', 'lebensumstand', 'motivation', 'alt'];
const fine = useFinePointer();
const HINTS = computed(() => ({
    beschwerde:     `Gilt 14 Tage, dann fragt ${props.coach || 'dein Coach'} nach.`,
    voruebergehend: 'Gilt bis zum Datum, sonst 7 Tage.',
}));

const groups = computed(() => ORDER
    .map((kind) => ({ kind, items: props.entries.filter((e) => e.kind === kind) }))
    .filter((g) => g.items.length)
    .map((g) => ({ ...g, label: g.items[0].kind_label })));

const fmt = (iso) => iso ? new Date(iso + 'T12:00:00').toLocaleDateString('de-DE', { day: 'numeric', month: 'numeric' }) : '';
const meta = (e) => [
    `seit ${fmt(e.since)}`,
    e.valid_until ? `gilt bis ${fmt(e.valid_until)}` : null,
    e.source,
].filter(Boolean).join(' · ');

/* ── Anlegen und Ändern ─────────────────────────────────────────────── */
const editing = ref(null);   // null | 'new' | Eintrag
const form = useForm({ kind: 'vorliebe', text: '', valid_until: '' });
const kindOptions = computed(() => editing.value && editing.value !== 'new' && editing.value.kind === 'alt'
    ? [...props.kinds, { value: 'alt', label: 'Übernommen' }]
    : props.kinds);
const withDate = computed(() => ['beschwerde', 'voruebergehend'].includes(form.kind));
const today = new Date().toISOString().slice(0, 10);

function openNew() {
    form.reset();
    form.clearErrors();
    editing.value = 'new';
}

function openEdit(e) {
    form.clearErrors();
    form.kind = e.kind;
    form.text = e.text;
    form.valid_until = e.valid_until ?? '';
    editing.value = e;
}

function save() {
    const opts = { preserveScroll: true, onSuccess: () => { editing.value = null; } };
    form.transform((d) => ({ ...d, valid_until: withDate.value ? (d.valid_until || null) : null }));
    if (editing.value === 'new') {
        form.post(route('more.memory.store'), opts);
    } else {
        form.patch(route('more.memory.update', editing.value.id), opts);
    }
}

/* ── Löschen ────────────────────────────────────────────────────────── */
const removing = ref(null);
function forget(e) {
    removing.value = e.id;
    router.delete(route('more.memory.destroy', e.id), {
        preserveScroll: true,
        onFinish: () => { removing.value = null; editing.value = null; },
    });
}

/* ── Wochenrückblicke ───────────────────────────────────────────────── */
const openReview = ref(null);
const weekLabel = (r) => `${fmt(r.week_start)}–${fmt(r.week_end)}`;
function forgetReview(r) {
    removing.value = `r${r.id}`;
    router.delete(route('more.memory.review.destroy', r.id), {
        preserveScroll: true,
        onFinish: () => { removing.value = null; openReview.value = null; },
    });
}

const confirmAll = ref(false);
const clearing = ref(false);
function forgetAll() {
    clearing.value = true;
    router.delete(route('more.memory.destroy-all'), {
        preserveScroll: true,
        onFinish: () => { clearing.value = false; confirmAll.value = false; },
    });
}
</script>

<template>
    <Head title="Was der Coach sich merkt" />

    <AuthenticatedLayout>
        <div class="min-h-screen bg-canvas">
            <PageHeader width="max-w-2xl" title="Gedächtnis" :back="route('more')">
                <template #action>
                    <AppButton v-if="enabled" variant="plain" @click="openNew">Neu</AppButton>
                </template>
            </PageHeader>

            <div class="mx-auto max-w-2xl space-y-6 px-4 pb-10 pt-3 lg:px-8">
                <p class="mx-1 text-[17px] leading-snug text-ink-2">
                    Was du {{ coachName }} über dich erzählst und keinen festen Platz in Zone3 hat, merkt er sich hier. Er richtet seine Antworten, deinen Plan und die Nachrichten nach Einheiten danach. Den Plan ändert ein Eintrag nie von selbst.
                </p>

                <div v-if="!enabled" class="rounded-card bg-surface px-4 py-4 text-[15px] text-ink-2">
                    Das Gedächtnis ist gerade abgeschaltet. Dein Coach nutzt so lange seine alten Notizen.
                </div>

                <div v-else-if="!entries.length" class="rounded-card bg-surface px-4 py-6 text-center">
                    <p class="text-[17px] font-semibold text-ink">Noch nichts gemerkt</p>
                    <p class="mt-1 text-[15px] text-ink-3">
                        Erzähl {{ coachName }} im Chat zum Beispiel, wann du am liebsten läufst oder was du nicht magst. Oder trag es selbst ein.
                    </p>
                    <AppButton class="mt-4" size="sm" @click="openNew">Eintrag schreiben</AppButton>
                </div>

                <section v-for="g in groups" :key="g.kind">
                    <h2 class="mx-4 mb-1.5 text-[13px] text-ink-3">{{ g.label }}</h2>
                    <div class="overflow-hidden rounded-card bg-surface">
                        <SwipeRow v-for="(e, i) in g.items" :key="e.id" :right-width="96" content-class="bg-surface">
                            <template #right="{ close }">
                                <button type="button" class="flex w-full items-center justify-center bg-danger text-[15px] font-semibold text-white"
                                    :disabled="removing === e.id" @click="forget(e); close()">Vergessen</button>
                            </template>
                            <button type="button" class="block w-full px-4 py-3 text-left transition-colors active:bg-surface-2"
                                :class="i ? 'border-t-[0.5px] border-line' : ''" @click="openEdit(e)">
                                <span class="block text-[17px] leading-snug text-ink sm:text-[15px]">{{ e.text }}</span>
                                <span class="mt-0.5 block text-[13px] text-ink-3">{{ meta(e) }}</span>
                            </button>
                        </SwipeRow>
                    </div>
                    <p v-if="HINTS[g.kind]" class="mx-4 mt-1.5 text-[13px] text-ink-3">{{ HINTS[g.kind] }}</p>
                </section>

                <section v-if="reviews.length">
                    <h2 class="mx-4 mb-1.5 text-[13px] text-ink-3">Wochenrückblicke</h2>
                    <div class="overflow-hidden rounded-card bg-surface">
                        <SwipeRow v-for="(r, i) in reviews" :key="r.id" :right-width="96" content-class="bg-surface">
                            <template #right="{ close }">
                                <button type="button" class="flex w-full items-center justify-center bg-danger text-[15px] font-semibold text-white"
                                    :disabled="removing === `r${r.id}`" @click="forgetReview(r); close()">Löschen</button>
                            </template>
                            <button type="button" class="block w-full px-4 py-3 text-left transition-colors active:bg-surface-2"
                                :class="i ? 'border-t-[0.5px] border-line' : ''" @click="openReview = r">
                                <span class="block text-[13px] text-ink-3">Woche {{ weekLabel(r) }}<template v-if="r.read"> · liest {{ coachName }} mit</template></span>
                                <span class="mt-0.5 line-clamp-2 text-[17px] leading-snug text-ink sm:text-[15px]">{{ r.content }}</span>
                            </button>
                        </SwipeRow>
                    </div>
                    <p class="mx-4 mt-1.5 text-[13px] text-ink-3">
                        Schreibt {{ coachName }} jeden Sonntagabend. Die letzten vier liest er im Chat mit, nach {{ keepWeeks }} Wochen sind sie weg.
                    </p>
                </section>

                <div v-if="enabled && (entries.length || reviews.length)" class="space-y-2">
                    <p class="mx-1 text-[13px] text-ink-3">
                        {{ fine ? 'Antippen zum Ändern und Löschen.' : 'Antippen zum Ändern, nach links wischen zum Löschen.' }} Gelöschtes ist sofort weg. {{ entries.length }} von {{ max }} Einträgen.
                    </p>
                    <button type="button" class="block w-full rounded-card bg-surface px-4 py-3 text-left text-[17px] text-danger transition-colors active:bg-surface-2 sm:text-[15px]"
                        @click="confirmAll = true">Alles vergessen</button>
                </div>
            </div>
        </div>

        <AppSheet :show="editing !== null" :title="editing === 'new' ? 'Neuer Eintrag' : 'Eintrag'" @close="editing = null">
            <div class="space-y-4">
                <div>
                    <p class="mb-1.5 text-[13px] text-ink-3">Art</p>
                    <div class="flex flex-wrap gap-2">
                        <button v-for="k in kindOptions" :key="k.value" type="button"
                            class="rounded-full px-3 py-1.5 text-[15px] font-medium transition active:scale-[0.97]"
                            :class="form.kind === k.value ? 'bg-accent text-white' : 'bg-surface-2 text-ink'"
                            @click="form.kind = k.value">{{ k.label }}</button>
                    </div>
                    <p v-if="HINTS[form.kind]" class="mt-1.5 text-[13px] text-ink-3">{{ HINTS[form.kind] }}</p>
                </div>

                <div>
                    <label for="memory-text" class="mb-1.5 block text-[13px] text-ink-3">Was soll {{ coachName }} wissen?</label>
                    <textarea id="memory-text" v-model="form.text" rows="3" :maxlength="maxLength"
                        placeholder="z. B. Ich laufe ungern vor 7 Uhr."
                        class="z-input block w-full resize-none" />
                    <div class="mt-1 flex justify-between text-[13px]">
                        <span class="text-danger-ink">{{ form.errors.text }}</span>
                        <span class="text-ink-3">{{ form.text.length }}/{{ maxLength }}</span>
                    </div>
                </div>

                <div v-if="withDate">
                    <label for="memory-until" class="mb-1.5 block text-[13px] text-ink-3">Gilt bis (optional)</label>
                    <input id="memory-until" v-model="form.valid_until" type="date" :min="today" class="z-input" />
                    <p v-if="form.errors.valid_until" class="mt-1 text-[13px] text-danger-ink">{{ form.errors.valid_until }}</p>
                </div>
            </div>

            <template #footer>
                <div class="space-y-2">
                    <AppButton block :loading="form.processing" :disabled="!form.text.trim()" @click="save">Sichern</AppButton>
                    <AppButton v-if="editing && editing !== 'new'" block variant="danger"
                        :loading="removing === editing.id" @click="forget(editing)">Vergessen</AppButton>
                </div>
            </template>
        </AppSheet>

        <AppSheet :show="openReview !== null" :title="openReview ? `Woche ${weekLabel(openReview)}` : ''" @close="openReview = null">
            <p v-if="openReview" class="whitespace-pre-line text-[17px] leading-relaxed text-ink-2">{{ openReview.content }}</p>
            <template #footer>
                <AppButton v-if="openReview" block variant="danger" :loading="removing === `r${openReview.id}`" @click="forgetReview(openReview)">Löschen</AppButton>
            </template>
        </AppSheet>

        <ConfirmSheet :show="confirmAll" title="Alles vergessen?" :loading="clearing" confirm-label="Alles vergessen"
            :message="`${coachName} vergisst alles, was hier steht, auch die Wochenrückblicke. Der Gesprächsverlauf bleibt.`"
            @confirm="forgetAll" @close="confirmAll = false" />
    </AuthenticatedLayout>
</template>
