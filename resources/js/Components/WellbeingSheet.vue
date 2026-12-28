<script setup>
import { ref, computed, watch } from 'vue';
import axios from 'axios';
import AppSheet from '@/Components/UI/AppSheet.vue';
import AppButton from '@/Components/UI/AppButton.vue';
import { useOffline } from '@/Composables/useOffline';

const props = defineProps({
    show: Boolean,
});

const emit = defineEmits(['close', 'saved']);

const today = new Date();

const blank = () => ({
    // Ohne Vorauswahl (Befund P2-14): mit 5 auf allen Skalen stand schon
    // „Nur leichtes Training“ da, bevor jemand etwas angetippt hatte.
    energy_level:    null,
    mood:            null,
    sleep_quality:   null,
    muscle_soreness: null,
    stress_level:    null,
    notes:           '',
    is_sick:         false,
    is_injured:      false,
});

const form       = ref(blank());
const submitting = ref(false);
const loadError  = ref('');
const saveError  = ref('');

/**
 * The five sliders, so the markup stays a single loop. `low`/`high` name the
 * ends in words: a bare 1–10 says nothing about which end is good, and for
 * soreness and stress the good end is the low one.
 */
const scales = [
    { key: 'energy_level',    label: 'Energie',     low: 'leer',      high: 'voll' },
    { key: 'mood',            label: 'Stimmung',    low: 'mies',      high: 'super' },
    { key: 'sleep_quality',   label: 'Schlaf',      low: 'schlecht',  high: 'super' },
    { key: 'muscle_soreness', label: 'Muskelkater', low: 'keiner',    high: 'stark' },
    { key: 'stress_level',    label: 'Stress',      low: 'entspannt', high: 'hoch' },
];

const flags = [
    { key: 'is_sick',    label: 'Ich bin krank' },
    { key: 'is_injured', label: 'Ich bin verletzt' },
];

// Soreness and stress are inverted — high values are bad.
const INVERTED = ['muscle_soreness', 'stress_level'];
const answered = computed(() => scales.filter((s) => form.value[s.key] !== null).length);
const complete = computed(() => answered.value === scales.length);

// Der Schnitt über das, was schon angetippt ist; ohne Eingabe keiner.
const score = computed(() => {
    const vals = scales
        .filter((s) => form.value[s.key] !== null)
        .map((s) => INVERTED.includes(s.key) ? 10 - form.value[s.key] : form.value[s.key]);
    return vals.length ? vals.reduce((a, b) => a + b, 0) / vals.length : null;
});

const verdict = computed(() => {
    if (form.value.is_sick || form.value.is_injured) {
        return { text: 'Heute nicht trainieren', tone: 'text-danger' };
    }
    if (score.value === null) return { text: 'Tipp an, wie es dir geht', tone: 'text-ink-3' };
    if (score.value >= 8) return { text: 'Bereit für hartes Training', tone: 'text-success' };
    if (score.value >= 6) return { text: 'Moderates Training möglich', tone: 'text-accent' };
    if (score.value >= 4) return { text: 'Nur leichtes Training',      tone: 'text-warn' };
    return { text: 'Ruhetag empfohlen', tone: 'text-danger' };
});

const scoreLabel = computed(() => score.value === null ? '–' : score.value.toLocaleString('de-DE', {
    minimumFractionDigits: 1,
    maximumFractionDigits: 1,
}));

const formatDate = (date) => date.toLocaleDateString('de-DE', {
    weekday: 'long',
    day:     'numeric',
    month:   'long',
});

const offline = useOffline();
const queued  = ref(false);
const localDay = () => {
    const d = new Date();
    return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
};

async function submitWellbeing() {
    if (queued.value) {
        emit('saved', { queued: true });
        emit('close');
        return;
    }
    submitting.value = true;
    saveError.value  = '';
    try {
        // Ohne Netz bleibt sie auf dem Gerät und geht später raus (28.12.2026).
        const day = localDay();
        const res = await offline.submit({
            kind: 'wellbeing', method: 'post', url: '/api/wellbeing',
            data: { ...form.value, date: day }, label: 'Tagesform', dedupe: `wellbeing:${day}`,
        });
        if (res.queued) {
            queued.value = true;
            return;
        }
        emit('saved', res.data);
        emit('close');
    } catch (error) {
        saveError.value = error.response?.data?.message
            ?? 'Speichern fehlgeschlagen. Bitte noch einmal versuchen.';
    } finally {
        submitting.value = false;
    }
}

// Pull today's entry when the sheet opens so an edit continues where it left off.
watch(() => props.show, async (open) => {
    if (!open) return;

    queued.value = false;
    loadError.value = '';
    saveError.value = '';
    try {
        const { data } = await axios.get('/api/wellbeing/today');
        if (data?.id) {
            form.value = {
                energy_level:    data.energy_level    || null,
                mood:            data.mood            || null,
                sleep_quality:   data.sleep_quality   || null,
                muscle_soreness: data.muscle_soreness || null,
                stress_level:    data.stress_level    || null,
                notes:           data.notes           || '',
                is_sick:         data.is_sick         || false,
                is_injured:      data.is_injured      || false,
            };
        } else {
            form.value = blank();
        }
    } catch {
        loadError.value = offline.offline.value ? '' : 'Der heutige Eintrag konnte nicht geladen werden — du startest bei den Standardwerten.';
        form.value = blank();
    }
});
</script>

<template>
    <AppSheet
        dialog
        :show="show"
        title="Wie geht's dir heute?"
        :subtitle="`Tagesform · ${formatDate(today)}`"
        max-width="lg"
        @close="$emit('close')"
    >
        <p v-if="loadError" class="mb-4 rounded-card bg-warn-soft p-3 text-[13px] text-warn-ink">{{ loadError }}</p>

        <div class="space-y-6 pt-1">
            <!-- Ergebnis zuerst: es antwortet live auf jede Skala -->
            <div class="flex items-baseline justify-between rounded-card bg-surface-2 px-4 py-3" aria-live="polite">
                <p class="text-[15px] font-semibold" :class="verdict.tone">{{ verdict.text }}</p>
                <p class="font-rounded text-[28px] font-bold leading-none tabular-nums text-ink">
                    {{ scoreLabel }}<span class="ml-1 text-[15px] font-semibold text-ink-3">/ 10</span>
                </p>
            </div>

            <!--
                Skalen als Segmente statt Schieberegler (Redesign Paket 3,
                28.10.2026): ein Tipp statt Ziehen, und der Wert steht da,
                wo der Finger war. Die Skala bleibt 1 bis 10 — sie ist so
                gespeichert und so in den Prompts beschrieben.
            -->
            <div v-for="s in scales" :key="s.key" role="radiogroup" :aria-label="s.label">
                <div class="mb-2 flex items-baseline justify-between px-1">
                    <span class="text-[17px] font-semibold text-ink">{{ s.label }}</span>
                    <span class="text-[13px] text-ink-3">1 {{ s.low }} · 10 {{ s.high }}</span>
                </div>
                <div class="grid grid-cols-10 gap-[3px] rounded-[10px] bg-surface-2 p-[3px]">
                    <button v-for="n in 10" :key="n" type="button" role="radio" :aria-checked="form[s.key] === n"
                        class="h-9 rounded-[7px] text-[15px] font-semibold tabular-nums transition-colors duration-150"
                        :class="form[s.key] === n ? 'bg-accent text-on-accent' : 'text-ink-2 active:bg-surface-3'"
                        @click="form[s.key] = n">{{ n }}</button>
                </div>
            </div>

            <!-- Krank / verletzt als Schalter -->
            <div class="divide-y divide-line rounded-card bg-surface-2">
                <div v-for="f in flags" :key="f.key" class="flex min-h-[52px] items-center justify-between gap-4 px-4">
                    <span class="text-[17px] text-ink">{{ f.label }}</span>
                    <button
                        type="button"
                        role="switch"
                        :aria-checked="form[f.key]"
                        :aria-label="f.label"
                        class="relative inline-flex h-[31px] w-[51px] shrink-0 rounded-full p-0.5 transition-colors duration-200 ease-out-strong"
                        :class="form[f.key] ? 'bg-danger' : 'bg-surface-3'"
                        @click="form[f.key] = !form[f.key]"
                    >
                        <span
                            class="h-[27px] w-[27px] rounded-full bg-white shadow-[0_2px_4px_rgb(0_0_0/0.2)] transition-transform duration-200 ease-out-strong"
                            :class="form[f.key] ? 'translate-x-5' : 'translate-x-0'"
                        />
                    </button>
                </div>
            </div>

            <!-- Notiz -->
            <div>
                <label for="wellbeing-notes" class="mb-2 block px-1 text-[13px] text-ink-3">Notiz für den Coach (optional)</label>
                <textarea
                    id="wellbeing-notes"
                    v-model="form.notes"
                    rows="3"
                    class="z-input resize-none"
                    placeholder="z. B. Knie zwickt, wenig geschlafen, Zahn-OP …"
                />
                <p class="mt-1.5 px-1 text-[13px] text-ink-3">Der Coach liest sie mit und richtet die Empfehlung danach.</p>
            </div>
        </div>

        <template #footer>
            <p v-if="saveError" class="mb-3 text-[13px] text-danger">{{ saveError }}</p>
            <!-- Ohne Netz gespeichert (Mockup „Wartung und Offline“, Board E) -->
            <div v-if="queued" class="mb-4 -rotate-1 rounded-[20px] bg-[#0B0B12] px-4 py-3.5 text-[#F5F1EA]" role="status" data-wellbeing-queued>
                <div class="flex items-center gap-2.5 text-[15px] font-black">
                    <svg class="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="#2BD67B" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 12l5 5L20 7" /></svg>
                    Auf dem Handy gespeichert
                </div>
                <p class="mt-1 text-[14px] leading-snug text-[#B9B6C6]">Sobald du wieder Netz hast, schicken wir sie ab. Der Coach prüft dann deine Einheit.</p>
            </div>
            <AppButton block :loading="submitting" :disabled="!complete" @click="submitWellbeing">
                {{ queued ? 'Fertig' : submitting ? 'Speichert…' : complete ? 'Speichern' : `Noch ${scales.length - answered} von ${scales.length}` }}
            </AppButton>
        </template>
    </AppSheet>
</template>
