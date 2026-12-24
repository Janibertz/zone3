<script setup>
import { computed, ref } from 'vue';
import { Head, Link } from '@inertiajs/vue3';
import axios from 'axios';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import SportHero from '@/Components/Training/SportHero.vue';
import SegmentedControl from '@/Components/UI/SegmentedControl.vue';
import AppButton from '@/Components/UI/AppButton.vue';
import SavedToast from '@/Components/Training/SavedToast.vue';
import { useFieldFocus } from '@/Composables/useTrainingSetup';
import { clock } from '@/Composables/useFormat';

/**
 * „Schwimmen“ unter Ich. Schwimmen plant Zone3 nicht; hier steht nur das
 * Schwellentempo je 100 m (CSS) für eigene Schwimm-Workouts.
 */
const props = defineProps({
    swimTempo: { type: Object, default: null },
});

useFieldFocus();

const tempo = ref(props.swimTempo ?? { css: null, source: null, paces: {} });
const mode = ref('tempo');
const form = ref({
    css: tempo.value.source === 'profile' && tempo.value.css ? clock(tempo.value.css) : '',
    t400: '',
    t200: '',
});
const saving = ref(false);
const error = ref('');
const toast = ref({ show: false, text: '', note: null, undo: false, error: false });

function toSeconds(text) {
    const m = String(text ?? '').trim().match(/^(\d{1,2}):(\d{2})$/);
    return m ? Number(m[1]) * 60 + Number(m[2]) : null;
}

const sourceText = computed(() => {
    if (!tempo.value.css) return 'Noch keins. Ohne Schwellentempo zeigen Schwimm-Workouts nur Meter und eine geschätzte Dauer.';
    if (tempo.value.source === 'profile') return 'Von dir eingetragen.';
    return 'Geschätzt aus deinen letzten Schwimmeinheiten.';
});

const LEVELS = [
    ['easy', 'Locker'], ['moderate', 'Mittel'], ['threshold', 'Schwelle'], ['fast', 'Schnell'],
];

const stats = computed(() => [
    { label: 'Schwelle', value: tempo.value.css ? `${clock(tempo.value.css)} /100 m` : '–' },
    { label: 'Locker', value: tempo.value.paces?.easy ?? '–' },
    { label: 'Schnell', value: tempo.value.paces?.fast ?? '–' },
]);

async function save(clear = false) {
    error.value = '';
    const payload = clear ? { css_sec: null }
        : mode.value === 'test'
            ? { test_400: toSeconds(form.value.t400), test_200: toSeconds(form.value.t200) }
            : { css_sec: toSeconds(form.value.css) };
    if (!clear && mode.value === 'test' && (!payload.test_400 || !payload.test_200)) {
        error.value = 'Bitte beide Zeiten als M:SS eintragen, z. B. 7:20.';
        return;
    }
    if (!clear && mode.value === 'tempo' && !payload.css_sec) {
        error.value = 'Bitte das Tempo als M:SS eintragen, z. B. 1:52.';
        return;
    }
    saving.value = true;
    try {
        const { data } = await axios.post(route('profile.swim'), payload);
        tempo.value = data.swimTempo ?? { css: null, source: null, paces: {} };
        form.value = { css: tempo.value.source === 'profile' ? clock(tempo.value.css) : '', t400: '', t200: '' };
        mode.value = 'tempo';
        toast.value = {
            show: true,
            text: 'Gesichert.',
            note: data.updated ? `${data.updated === 1 ? 'Eine eingeplante Einheit hat' : `${data.updated} eingeplante Einheiten haben`} die neuen Tempi.` : null,
            undo: false,
            error: false,
        };
    } catch (e) {
        error.value = Object.values(e?.response?.data?.errors ?? {})[0]?.[0] ?? 'Speichern hat nicht geklappt.';
    } finally {
        saving.value = false;
    }
}

const input = 'w-28 rounded-xl border-0 bg-surface-2 px-3 py-2.5 text-center font-rounded text-[22px] font-bold tabular-nums focus:ring-2 focus:ring-accent';
</script>

<template>
    <Head title="Schwimmen" />

    <AuthenticatedLayout>
        <div class="min-h-screen bg-canvas pb-10">
            <div class="mx-auto max-w-2xl space-y-6 px-4 pt-3 lg:px-8 lg:pt-8">
                <SportHero name="Schwimmen" subtitle="Für deine Schwimm-Workouts · nicht im Plan"
                    gradient="linear-gradient(135deg,#64D2FF,#0A84FF)" sport="swim" :back="route('more')" :stats="stats" />

                <p class="mx-1 text-[15px] text-ink-2">
                    Zone3 plant kein Schwimmen. Das Tempo hier gilt für Schwimm-Workouts, die du dir unter
                    <Link :href="route('workouts.index')" class="font-semibold text-accent">Workouts</Link> baust und einplanst.
                </p>

                <section data-feld="schwimmtempo" class="rounded-card bg-surface p-4">
                    <p class="text-[13px] font-semibold uppercase tracking-wide text-ink-3">Schwellentempo je 100 m</p>
                    <p class="mt-1 font-rounded text-[40px] font-extrabold tabular-nums leading-none">
                        {{ tempo.css ? clock(tempo.css) : '–:––' }}<span class="ml-1 text-[17px] font-semibold text-ink-3">/100 m</span>
                    </p>
                    <p class="mt-1 text-[15px] text-ink-2">{{ sourceText }}</p>

                    <div v-if="tempo.css" class="mt-4 grid grid-cols-4 gap-2 text-center">
                        <div v-for="[key, label] in LEVELS" :key="key" class="rounded-xl bg-surface-2 py-2">
                            <p class="text-[12px] text-ink-3">{{ label }}</p>
                            <p class="font-rounded text-[17px] font-bold tabular-nums">{{ tempo.paces?.[key] ?? '–' }}</p>
                        </div>
                    </div>
                </section>

                <section class="space-y-4 rounded-card bg-surface p-4">
                    <SegmentedControl v-model="mode" :options="[{ value: 'tempo', label: 'Tempo eintragen' }, { value: 'test', label: 'Aus einem Test' }]" />

                    <div v-if="mode === 'tempo'" class="flex items-center gap-3">
                        <input v-model="form.css" inputmode="numeric" placeholder="1:52" :class="input" aria-label="Tempo je 100 m" />
                        <span class="text-[15px] text-ink-3">je 100 m, als M:SS</span>
                    </div>
                    <div v-else class="space-y-3">
                        <p class="text-[15px] text-ink-2">Schwimm 400 m und 200 m so schnell du gleichmäßig kannst, mit Pause dazwischen. Zone3 rechnet (400 m − 200 m) ÷ 2.</p>
                        <div class="flex flex-wrap items-center gap-3">
                            <label class="flex items-center gap-2"><span class="text-[15px] text-ink-3">400 m</span>
                                <input v-model="form.t400" inputmode="numeric" placeholder="7:20" :class="input" /></label>
                            <label class="flex items-center gap-2"><span class="text-[15px] text-ink-3">200 m</span>
                                <input v-model="form.t200" inputmode="numeric" placeholder="3:30" :class="input" /></label>
                        </div>
                    </div>

                    <p v-if="error" class="z-error">{{ error }}</p>
                    <AppButton block :loading="saving" @click="save()">Sichern</AppButton>
                    <button v-if="tempo.source === 'profile'" type="button" :disabled="saving"
                        class="w-full text-center text-[15px] font-semibold text-accent active:opacity-60 disabled:opacity-50"
                        @click="save(true)">Aus meinen Schwimmeinheiten schätzen</button>
                </section>
            </div>
        </div>

        <SavedToast :show="toast.show" :text="toast.text" :note="toast.note" :undo="false" :error="toast.error"
            @hide="toast.show = false" />
    </AuthenticatedLayout>
</template>
