<script setup>
/**
 * Kraftsätze einer Aktivität von Hand korrigieren (Jan, 09.12.2026, nach
 * Garmins Satz-Editor): je Satz die Übung aus dem Katalog, Wiederholungen,
 * Zeit, Gewicht, Löschen. Garmin schreibt Änderungen aus Garmin Connect
 * nicht in die FIT-Datei, und die Uhr rät bei Übungen ohne Garmin-Gegenstück.
 *
 * Gespeichert wird die ganze Liste (`activities.strength-sets`); danach
 * überschreibt kein Import der Uhr die Sätze mehr.
 */
import { computed, ref, watch } from 'vue';
import { router } from '@inertiajs/vue3';
import axios from 'axios';
import AppButton from '@/Components/UI/AppButton.vue';
import AppSheet from '@/Components/UI/AppSheet.vue';
import ExercisePickerSheet from '@/Components/Strength/ExercisePickerSheet.vue';

const props = defineProps({
    show:       { type: Boolean, default: false },
    activityId: { type: Number, required: true },
    sets:       { type: Array, default: () => [] },
    equipment:  { type: Array, default: () => [] },
    groups:     { type: Object, default: () => ({}) },
});
const emit = defineEmits(['close']);

const rows = ref([]);
const saving = ref(false);
const error = ref('');

watch(() => props.show, (open) => {
    if (!open) return;
    error.value = '';
    rows.value = props.sets.map((s) => ({
        index: s.index, key: s.key, label: s.label, exercise: null,
        reps: s.reps ?? null, duration_s: s.duration_s ?? null, weight_kg: s.weight_kg ?? null,
    }));
    loadCatalog();
}, { immediate: true });

// ── Katalog für die Auswahl ────────────────────────────────────────
const catalog = ref([]);
const loading = ref(false);
async function loadCatalog() {
    if (catalog.value.length || loading.value) return;
    loading.value = true;
    try {
        const { data } = await axios.get(route('workouts.exercises'));
        catalog.value = data.exercises ?? [];
    } catch {
        error.value = 'Die Übungen ließen sich nicht laden. Bitte später noch einmal.';
    } finally {
        loading.value = false;
    }
}

const pickFor = ref(null);
function choose(e) {
    const row = rows.value[pickFor.value];
    if (row) {
        row.key = e.key;
        row.exercise = e.key;
        row.label = e.name;
    }
    pickFor.value = null;
}

function remove(i) { rows.value.splice(i, 1); }

// Zahlenfelder: leer = nichts, sonst ganze Zahl bzw. eine Nachkommastelle.
const num = (v, digits = 0) => {
    if (v === '' || v === null || v === undefined) return null;
    const n = Number(String(v).replace(',', '.'));
    if (!Number.isFinite(n) || n < 0) return null;
    return digits ? Math.round(n * 10 ** digits) / 10 ** digits : Math.round(n);
};

// Dieselbe Übung direkt hintereinander zählt als Satz 1, 2, 3 …
const setNumbers = computed(() => {
    let last = null; let n = 0;
    return rows.value.map((r) => {
        const id = r.key ?? `?${r.label}`;
        n = id === last ? n + 1 : 1;
        last = id;
        return n;
    });
});

function save() {
    if (!rows.value.length) {
        error.value = 'Mindestens ein Satz muss bleiben.';
        return;
    }
    saving.value = true;
    error.value = '';
    router.put(route('activities.strength-sets', props.activityId), {
        sets: rows.value.map((r) => ({
            index: r.index,
            exercise: r.exercise,
            reps: num(r.reps),
            duration_s: num(r.duration_s),
            weight_kg: num(r.weight_kg, 1),
        })),
    }, {
        preserveScroll: true,
        onSuccess: () => emit('close'),
        onError: () => { error.value = 'Speichern hat nicht geklappt. Bitte die Zahlen prüfen.'; },
        onFinish: () => { saving.value = false; },
    });
}
</script>

<template>
    <AppSheet :show="show && pickFor === null" tall title="Sätze bearbeiten" @close="emit('close')">
        <p class="mb-3 text-[15px] text-ink-3">Tipp auf die Übung, um eine andere zu wählen. Deine Änderungen überschreibt die Uhr danach nicht mehr.</p>
        <ul class="divide-y divide-line overflow-hidden rounded-card bg-surface-2/60">
            <li v-for="(row, i) in rows" :key="row.index" class="px-3 py-3" data-set-row>
                <div class="flex items-center gap-2">
                    <button type="button" class="min-w-0 flex-1 text-left active:opacity-60" @click="pickFor = i">
                        <span class="block truncate text-[17px]" :class="row.key ? 'text-ink' : 'text-ink-3'">{{ row.label }}</span>
                        <span class="block text-[13px] text-accent">Satz {{ setNumbers[i] }} · Übung ändern</span>
                    </button>
                    <button type="button" class="flex h-10 w-10 shrink-0 items-center justify-center rounded-full text-danger active:bg-danger/10" :aria-label="`Satz ${i + 1} löschen`" @click="remove(i)">
                        <svg class="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 7h16M10 11v6M14 11v6M6 7l1 12a2 2 0 0 0 2 2h6a2 2 0 0 0 2-2l1-12M9 7V4h6v3" /></svg>
                    </button>
                </div>
                <div class="mt-2 grid grid-cols-3 gap-2">
                    <label class="block">
                        <span class="block text-[13px] text-ink-3">Wdh.</span>
                        <input v-model="row.reps" type="number" inputmode="numeric" min="0" max="999" placeholder="–"
                            class="mt-0.5 h-10 w-full rounded-[10px] border-0 bg-surface px-3 text-[17px] tabular-nums text-ink focus:ring-2 focus:ring-accent" />
                    </label>
                    <label class="block">
                        <span class="block text-[13px] text-ink-3">Zeit (s)</span>
                        <input v-model="row.duration_s" type="number" inputmode="numeric" min="0" max="36000" placeholder="–"
                            class="mt-0.5 h-10 w-full rounded-[10px] border-0 bg-surface px-3 text-[17px] tabular-nums text-ink focus:ring-2 focus:ring-accent" />
                    </label>
                    <label class="block">
                        <span class="block text-[13px] text-ink-3">Gewicht (kg)</span>
                        <input v-model="row.weight_kg" type="text" inputmode="decimal" placeholder="–"
                            class="mt-0.5 h-10 w-full rounded-[10px] border-0 bg-surface px-3 text-[17px] tabular-nums text-ink focus:ring-2 focus:ring-accent" />
                    </label>
                </div>
            </li>
        </ul>
        <p v-if="!rows.length" class="mt-4 text-center text-[15px] text-ink-3">Alle Sätze gelöscht. Mindestens einer muss bleiben.</p>
        <p v-if="error" class="mt-3 text-[15px] text-danger">{{ error }}</p>

        <template #footer>
            <AppButton block :disabled="saving || !rows.length" @click="save">{{ saving ? 'Speichert …' : 'Sichern' }}</AppButton>
        </template>
    </AppSheet>

    <ExercisePickerSheet :show="show && pickFor !== null" title="Übung wählen" :catalog="catalog" :loading="loading"
        :equipment="equipment" :groups="groups" @close="pickFor = null" @pick="choose" />
</template>
