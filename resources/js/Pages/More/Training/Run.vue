<script setup>
import { computed, ref } from 'vue';
import { Head, router } from '@inertiajs/vue3';
import axios from 'axios';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import PageHeader from '@/Components/UI/PageHeader.vue';
import AppSheet from '@/Components/UI/AppSheet.vue';
import AppButton from '@/Components/UI/AppButton.vue';
import FormGroup from '@/Components/UI/FormGroup.vue';
import FormRow from '@/Components/UI/FormRow.vue';
import Toggle from '@/Components/UI/Toggle.vue';
import TrainingModelFields from '@/Components/Settings/TrainingModelFields.vue';
import SavedToast from '@/Components/Training/SavedToast.vue';
import { clockInput, paceFromMinutes } from '@/Composables/useFormat';
import { zoneRange } from '@/Composables/usePaceZones';
import { useFieldFocus } from '@/Composables/useTrainingSetup';

/**
 * „Laufen“ unter Ich (Konzept 3, Mockup „Tempo“): die Schwelle groß mit
 * Herkunft, darunter die Zonen als Bänder, Puls und Trainingsmodell.
 *
 * Die Schwelle ist eine Rechnung (VDOT aus Läufen, Bestzeiten, Uhr), kein
 * Regler: wer sie selbst einträgt, liest dazu, was dann gilt.
 */
const props = defineProps({
    runnerProfile:      { type: Object, default: null },
    vdot:               { type: Object, default: null },
    thresholdDisplay:   { type: Object, default: null },
    norwegianReadiness: { type: Object, default: null },
});

useFieldFocus();

const t = computed(() => props.thresholdDisplay);

// Oben das schnellste Band, wie im Mockup.
const BANDS = [
    { z: 4, name: 'Intervall', tone: 'bg-danger' },
    { z: 3, name: 'Schwelle',  tone: 'bg-warn' },
    { z: 2, name: 'Tempo',     tone: 'bg-accent' },
    { z: 1, name: 'Locker',    tone: 'bg-success' },
    { z: 0, name: 'Erholung',  tone: 'bg-ink-3' },
];
const zones = computed(() => Object.values(props.runnerProfile?.pace_zones ?? {}));
const bands = computed(() => BANDS.map(b => ({ ...b, range: zones.value[b.z] ? zoneRange(zones.value[b.z]) : '–' })));

// ── Schwelle und Puls ─────────────────────────────────────────────────────
const editOpen = ref(false);
const form = ref({});
const formError = ref('');
const saving = ref(false);
const toast = ref({ show: false, text: '', note: null, undo: false, error: false });

function openEdit() {
    form.value = {
        threshold_heart_rate: props.runnerProfile?.threshold_heart_rate ?? '',
        max_heart_rate:       props.runnerProfile?.max_heart_rate ?? '',
        threshold_speed:      paceFromMinutes(props.runnerProfile?.threshold_speed) ?? t.value?.pace ?? '',
    };
    formError.value = '';
    editOpen.value = true;
}

async function saveThreshold() {
    saving.value = true;
    formError.value = '';
    try {
        await axios.post(route('runner.profile.store'), form.value, { headers: { Accept: 'application/json' } });
        editOpen.value = false;
        toast.value = { show: true, text: 'Gesichert. Zonen neu berechnet.', note: null, undo: false, error: false };
        router.reload({ only: ['runnerProfile', 'vdot', 'thresholdDisplay'] });
    } catch (e) {
        formError.value = Object.values(e?.response?.data?.errors ?? {})[0]?.[0] ?? 'Speichern hat nicht geklappt.';
    } finally {
        saving.value = false;
    }
}

// ── Trainingsmodell und Hügel ──────────────────────────────────────────────
const rp = props.runnerProfile ?? {};
const model = ref({
    training_model:           rp.training_model_next ?? rp.training_model ?? 'polarized',
    running_experience_years: rp.running_experience_years ?? null,
    has_lactate_meter:        rp.has_lactate_meter ?? false,
    hills_available:          rp.hills_available ?? true,
});
const savedModel = ref(JSON.stringify(model.value));
const modelDirty = computed(() => JSON.stringify(model.value) !== savedModel.value);
const modelNextFrom = ref(rp.training_model_next ? rp.training_model_next_from : null);
const modelNextLabel = computed(() => {
    if (!modelNextFrom.value) return null;
    return new Date(`${String(modelNextFrom.value).slice(0, 10)}T00:00:00`).toLocaleDateString('de-DE', { weekday: 'long', day: 'numeric', month: 'long' });
});
const modelSaving = ref(false);

async function saveModel() {
    modelSaving.value = true;
    try {
        const { data } = await axios.post(route('onboarding.training-model'), { ...model.value });
        modelNextFrom.value = data?.next ? data.next_from : null;
        savedModel.value = JSON.stringify(model.value);
        toast.value = { show: true, text: 'Gesichert.', note: data?.next ? 'Der Wechsel gilt ab dem nächsten Montag.' : null, undo: false, error: false };
    } catch (e) {
        toast.value = { show: true, text: Object.values(e?.response?.data?.errors ?? {})[0]?.[0] ?? 'Das hat nicht geklappt.', note: null, undo: false, error: true };
    } finally {
        modelSaving.value = false;
    }
}
</script>

<template>
    <Head title="Laufen" />

    <AuthenticatedLayout>
        <div class="min-h-screen bg-canvas" :class="modelDirty ? 'pb-36' : 'pb-10'">
            <PageHeader width="max-w-2xl" title="Laufen" :back="route('more')" />

            <div class="mx-auto max-w-2xl space-y-6 px-4 pt-2 lg:px-8">
                <!-- Schwelle -->
                <section data-feld="schwelle" class="rounded-card bg-surface p-5">
                    <p class="text-[12px] font-semibold uppercase tracking-wide text-ink-3">Deine Schwelle</p>
                    <template v-if="t">
                        <p class="mt-1 flex items-baseline gap-2">
                            <span class="font-rounded text-[56px] font-extrabold leading-none tracking-[-0.035em] text-ink">{{ t.pace }}</span>
                            <span class="text-[17px] text-ink-3">pro km</span>
                        </p>
                        <p class="mt-1.5 text-[15px] text-ink-2">{{ t.label }}</p>
                    </template>
                    <template v-else>
                        <p class="mt-2 text-[17px] text-ink">Noch keine Schwelle.</p>
                        <p class="mt-1 text-[15px] text-ink-3">Nach ein paar Läufen rechnet Zone3 sie selbst aus. Du kannst sie auch eintragen.</p>
                    </template>

                    <!-- Zonen als Bänder -->
                    <div v-if="zones.length" class="mt-5 overflow-hidden rounded-[14px]">
                        <div v-for="b in bands" :key="b.z" class="relative flex items-center justify-between px-4 py-3 text-white" :class="b.tone">
                            <span class="text-[15px] font-bold">{{ b.name }}</span>
                            <span class="text-[15px] font-semibold tabular-nums">{{ b.range }}</span>
                            <span v-if="b.z === 3" class="pointer-events-none absolute inset-x-0 bottom-0 h-[3px] bg-white" aria-hidden="true" />
                        </div>
                    </div>
                    <p v-if="vdot" class="mt-2 text-[13px] text-ink-3">Pace in min/km, nach Daniels aus VDOT {{ vdot.value.toFixed(1).replace('.', ',') }}.</p>

                    <AppButton class="mt-4" variant="secondary" block @click="openEdit">Selbst eintragen</AppButton>
                </section>

                <!-- Woher die Schwelle kommt -->
                <FormGroup v-if="t?.sources?.length" title="Woher die Schwelle kommt"
                    footer="Es gilt die schnellste Quelle, die zählt. Zone3 rechnet die Schwelle aus deinen Läufen etwa einmal pro Woche neu.">
                    <div v-for="s in t.sources" :key="s.key" class="flex min-h-[48px] items-center gap-3 px-4 py-2">
                        <div class="min-w-0 flex-1">
                            <p class="text-[17px]" :class="s.used ? 'font-semibold text-ink' : 'text-ink-2'">{{ s.name }}<span v-if="s.used" class="ml-1.5 text-[13px] font-semibold text-success">gilt</span></p>
                            <p class="truncate text-[13px] text-ink-3">{{ s.note ?? s.label }}</p>
                        </div>
                        <span class="shrink-0 text-[17px] tabular-nums text-ink-3">{{ s.pace }}</span>
                    </div>
                </FormGroup>

                <!-- Puls -->
                <section data-feld="puls" class="grid grid-cols-3 gap-3">
                    <button type="button" class="min-w-0 rounded-card bg-surface p-3 text-left min-[400px]:p-4 active:scale-[0.98]" @click="openEdit">
                        <p class="text-[11px] font-semibold uppercase tracking-wide text-ink-3">Puls Schwelle</p>
                        <p class="mt-1 whitespace-nowrap font-rounded text-[20px] font-extrabold min-[400px]:text-[24px] text-ink">{{ runnerProfile?.threshold_heart_rate ?? '–' }}</p>
                        <p class="text-[13px] text-ink-3">bpm</p>
                    </button>
                    <button type="button" class="min-w-0 rounded-card bg-surface p-3 text-left min-[400px]:p-4 active:scale-[0.98]" @click="openEdit">
                        <p class="text-[11px] font-semibold uppercase tracking-wide text-ink-3">Max. Puls</p>
                        <p class="mt-1 whitespace-nowrap font-rounded text-[20px] font-extrabold min-[400px]:text-[24px] text-ink">{{ runnerProfile?.max_heart_rate ?? '–' }}</p>
                        <p class="text-[13px] text-ink-3">bpm</p>
                    </button>
                    <a href="#modell" class="min-w-0 rounded-card bg-surface p-3 text-left min-[400px]:p-4 active:scale-[0.98]">
                        <p class="text-[11px] font-semibold uppercase tracking-wide text-ink-3">Modell</p>
                        <p class="mt-1 whitespace-nowrap font-rounded text-[20px] font-extrabold min-[400px]:text-[24px] text-ink">{{ model.training_model === 'norwegian' ? 'Norw.' : '80/20' }}</p>
                        <p class="text-[13px] text-ink-3">ändern ↓</p>
                    </a>
                </section>

                <!-- Trainingsmodell -->
                <section id="modell" data-feld="modell" class="scroll-mt-[calc(4.5rem+env(safe-area-inset-top))] space-y-3">
                    <h2 class="mx-1 text-[22px] font-extrabold text-ink">Trainingsmodell</h2>
                    <TrainingModelFields v-model="model" :readiness="norwegianReadiness" />
                    <p v-if="modelNextLabel" class="rounded-card bg-accent-soft px-4 py-3 text-[15px] leading-snug text-accent-ink">
                        Der Wechsel gilt ab {{ modelNextLabel }}. Bis dahin plant Zone3 die laufende Woche mit dem bisherigen Modell weiter.
                    </p>
                </section>
            </div>

            <div v-if="modelDirty" class="fixed inset-x-0 z-30 bottom-[calc(env(safe-area-inset-bottom)+88px)] px-4 lg:bottom-6">
                <div class="mx-auto max-w-md rounded-[18px] bg-surface p-2 shadow-sheet">
                    <AppButton block size="lg" :loading="modelSaving" @click="saveModel">Trainingsmodell sichern</AppButton>
                </div>
            </div>
        </div>

        <AppSheet :show="editOpen" dialog max-width="sm" title="Schwelle und Puls" @close="editOpen = false">
            <div class="space-y-4 px-4 pb-4">
                <FormGroup>
                    <FormRow as="label" label="Schwellenpace">
                        <input :value="form.threshold_speed" @input="form.threshold_speed = clockInput($event)" type="text" inputmode="numeric" autocomplete="off" placeholder="5:30" class="z-inline w-16" />
                        <span class="text-[17px] text-ink-3">/km</span>
                    </FormRow>
                    <FormRow as="label" label="Puls an der Schwelle">
                        <input v-model="form.threshold_heart_rate" type="number" inputmode="numeric" min="100" max="220" placeholder="165" class="z-inline w-16" />
                        <span class="text-[17px] text-ink-3">bpm</span>
                    </FormRow>
                    <FormRow as="label" label="Maximaler Puls">
                        <input v-model="form.max_heart_rate" type="number" inputmode="numeric" min="100" max="220" placeholder="195" class="z-inline w-16" />
                        <span class="text-[17px] text-ink-3">bpm</span>
                    </FormRow>
                </FormGroup>
                <p class="text-[13px] leading-snug text-ink-3">
                    Schwellenpace: das Tempo, das du etwa 60 Minuten halten kannst. Ist eine Bestzeit schneller, gilt die Bestzeit.
                    Nach deinen nächsten Läufen rechnet Zone3 die Schwelle neu.
                </p>
                <p v-if="formError" class="z-error">{{ formError }}</p>
                <AppButton block size="lg" :loading="saving" @click="saveThreshold">Sichern</AppButton>
            </div>
        </AppSheet>

        <SavedToast :show="toast.show" :text="toast.text" :note="toast.note" :undo="toast.undo" :error="toast.error" @hide="toast.show = false" />
    </AuthenticatedLayout>
</template>
