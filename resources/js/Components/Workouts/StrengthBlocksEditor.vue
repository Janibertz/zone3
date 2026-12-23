<script setup>
/**
 * Übungen eines Kraft-Workouts (Paket 3, Jan 08.12.2026, Mockup „Workouts
 * Paket 3: Kraft“). Eine Zeile je Übung: Sätze, Wiederholungen oder
 * Sekunden, je Seite, Gewicht (freiwillig) und die Pause danach. Ziehen am
 * Griff ändert die Reihenfolge. „Übung hinzufügen“ durchsucht den ganzen
 * Katalog (Jan: „desto mehr man suchen kann desto besser“), die für Läufer
 * ausgewählten stehen vorn. Satz für Satz, kein Zirkel.
 *
 * Gespeichert prüft `StrengthWorkoutResolver` noch einmal; die Schätzung
 * der Dauer ist dieselbe wie dort.
 */
import { computed, onMounted, ref } from 'vue';
import axios from 'axios';
import AppButton from '@/Components/UI/AppButton.vue';
import ExercisePickerSheet from '@/Components/Strength/ExercisePickerSheet.vue';
import MuscleMap from '@/Components/Strength/MuscleMap.vue';
import { fmtNum } from '@/Composables/useFormat';

const blocks = defineModel({ type: Array, required: true });
const kind = defineModel('kind', { type: String, default: 'strength' });
const props = defineProps({
    rest:      { type: Object, default: () => ({ strength: 60, core: 30, mobility: 15 }) },
    equipment: { type: Array, default: () => [] },
    labels:    { type: Object, default: () => ({}) },
    groups:    { type: Object, default: () => ({}) },
});

const KINDS = [
    { key: 'strength', label: 'Kraft' },
    { key: 'core',     label: 'Rumpf' },
    { key: 'mobility', label: 'Mobilität' },
];
// Dieselbe Schätzung wie StrengthWorkoutResolver::durationSec().
const SEC_PER_REP = 3;
const SEC_CHANGE = 20;

let idCounter = 9000;
const uid = () => ++idCounter;
const expandedId = ref(null);

// ── Katalog ────────────────────────────────────────────────────────
const catalog = ref([]);
const loading = ref(true);
const loadError = ref('');
const byKey = computed(() => Object.fromEntries(catalog.value.map((e) => [e.key, e])));

onMounted(async () => {
    blocks.value.forEach((b) => { if (!b._id) b._id = uid(); });
    try {
        const { data } = await axios.get(route('workouts.exercises'));
        catalog.value = data.exercises ?? [];
    } catch {
        loadError.value = 'Die Übungen ließen sich nicht laden. Bitte später noch einmal.';
    } finally {
        loading.value = false;
    }
});

const nameOf = (b) => byKey.value[b.key]?.name ?? (loading.value ? '…' : b.key);

// ── Zusammenfassung ────────────────────────────────────────────────
function workSec(b) {
    const w = b.mode === 'time' ? Number(b.seconds) || 0 : (Number(b.reps) || 0) * SEC_PER_REP;
    return w * (b.per_side ? 2 : 1);
}
const totalSec = computed(() => blocks.value.reduce((sum, b, i) => {
    const sets = Number(b.sets) || 1;
    const rests = i === blocks.value.length - 1 ? sets - 1 : sets;
    return sum + sets * workSec(b) + rests * (Number(b.rest) || 0) + SEC_CHANGE;
}, 0));
const totalSets = computed(() => blocks.value.reduce((s, b) => s + (Number(b.sets) || 0), 0));

/** Je Muskel: Hauptmuskel ein Satz voll, Nebenmuskel halb (wie auf der Aktivitätsseite). */
const muscleLoad = computed(() => {
    const load = {};
    for (const b of blocks.value) {
        const m = byKey.value[b.key]?.muscles;
        if (!m) continue;
        const sets = Number(b.sets) || 1;
        for (const k of m.primary ?? []) load[k] = (load[k] ?? 0) + sets;
        for (const k of m.secondary ?? []) load[k] = (load[k] ?? 0) + sets / 2;
    }
    const max = Math.max(0, ...Object.values(load));
    return max ? Object.fromEntries(Object.entries(load).map(([k, v]) => [k, v / max])) : {};
});

// ── Zeilen ─────────────────────────────────────────────────────────
function amount(b) {
    const a = b.mode === 'time' ? `${b.seconds} s` : `${b.reps}`;
    return a + (b.per_side ? ' je Seite' : '');
}
function rowFoot(b) {
    return [
        `${b.sets} × ${amount(b)}`,
        b.weight_kg ? `${fmtNum(Number(b.weight_kg), 1)} kg` : null,
        Number(b.rest) > 0 ? `${b.rest} s Pause` : 'ohne Pause',
    ].filter(Boolean).join(' · ');
}
function step(b, field, delta, min, max) {
    b[field] = Math.max(min, Math.min(max, (Number(b[field]) || 0) + delta));
}
function setMode(b, mode) {
    if (b.mode === mode) return;
    b.mode = mode;
    if (mode === 'time') { b.seconds = b.seconds || 30; b.reps = null; } else { b.reps = b.reps || 10; b.seconds = null; }
}
function remove(idx) { blocks.value.splice(idx, 1); expandedId.value = null; }
function toggle(id) { expandedId.value = expandedId.value === id ? null : id; }

function changeKind(next) {
    const before = props.rest[kind.value];
    // Was noch auf der alten Vorgabe steht, nimmt die neue mit.
    blocks.value.forEach((b) => { if (Number(b.rest) === before) b.rest = props.rest[next]; });
    kind.value = next;
}

// ── Ziehen am Griff ────────────────────────────────────────────────
const list = ref(null);
const dragging = ref(null);
function startDrag(e, idx) {
    e.preventDefault();
    dragging.value = idx;
    expandedId.value = null;
    const target = e.currentTarget;
    target.setPointerCapture?.(e.pointerId);
    const move = (ev) => {
        const rows = [...list.value.querySelectorAll('[data-row]')];
        const y = ev.clientY;
        let to = rows.findIndex((r) => { const rect = r.getBoundingClientRect(); return y < rect.top + rect.height / 2; });
        if (to < 0) to = rows.length - 1;
        const from = dragging.value;
        if (to !== from && to >= 0) {
            blocks.value.splice(to, 0, blocks.value.splice(from, 1)[0]);
            dragging.value = to;
        }
    };
    const end = () => {
        dragging.value = null;
        target.removeEventListener('pointermove', move);
        target.removeEventListener('pointerup', end);
        target.removeEventListener('pointercancel', end);
    };
    target.addEventListener('pointermove', move);
    target.addEventListener('pointerup', end);
    target.addEventListener('pointercancel', end);
}

// ── Übung hinzufügen / tauschen ────────────────────────────────────
const picker = ref(false);
const replaceIdx = ref(null);
const inWorkout = computed(() => blocks.value.map((b) => b.key));

function openPicker(idx = null) {
    replaceIdx.value = idx;
    picker.value = true;
}
function closePicker() {
    picker.value = false;
    replaceIdx.value = null;
}
function blockFor(e) {
    const d = e.defaults ?? {};
    return {
        _id: uid(), key: e.key,
        sets: d.sets ?? 3, mode: d.mode ?? 'reps', reps: d.reps ?? null, seconds: d.seconds ?? null,
        per_side: !!d.per_side, weight_kg: null, rest: props.rest[kind.value] ?? 60,
    };
}
function add(e, fromDetail = false) {
    if (replaceIdx.value !== null) {
        const old = blocks.value[replaceIdx.value];
        // Andere Übung: Sätze und Pause bleiben, Wiederholungen nach der neuen Übung.
        blocks.value.splice(replaceIdx.value, 1, { ...blockFor(e), _id: old._id, sets: old.sets, rest: old.rest });
        expandedId.value = old._id;
        closePicker();
        return;
    }
    blocks.value.push(blockFor(e));
    if (fromDetail) closePicker();
}
</script>

<template>
    <div class="space-y-6">
        <!-- Zusammenfassung: Art, drei Zahlen, was trainiert wird -->
        <section class="rounded-card bg-surface p-5">
            <div class="grid grid-cols-3 gap-1 rounded-[10px] bg-surface-2 p-0.5" role="radiogroup" aria-label="Art">
                <button v-for="k in KINDS" :key="k.key" type="button" role="radio" :aria-checked="kind === k.key"
                    class="h-8 rounded-[8px] text-[15px] font-semibold transition"
                    :class="kind === k.key ? 'bg-surface text-ink shadow-sm' : 'text-ink-3'"
                    @click="changeKind(k.key)">{{ k.label }}</button>
            </div>
            <div class="mt-4 grid grid-cols-3 gap-2">
                <div>
                    <p class="text-[13px] font-semibold text-ink-3">Dauer</p>
                    <p class="font-rounded text-[28px] font-bold leading-tight tabular-nums text-ink">{{ totalSec ? '~' + Math.ceil(totalSec / 60) : '–' }}<span class="ml-1 text-[15px] font-semibold text-ink-3">min</span></p>
                </div>
                <div>
                    <p class="text-[13px] font-semibold text-ink-3">Übungen</p>
                    <p class="font-rounded text-[28px] font-bold leading-tight tabular-nums text-ink">{{ blocks.length }}</p>
                </div>
                <div>
                    <p class="text-[13px] font-semibold text-ink-3">Sätze</p>
                    <p class="font-rounded text-[28px] font-bold leading-tight tabular-nums text-ink">{{ totalSets }}</p>
                </div>
            </div>
            <template v-if="Object.keys(muscleLoad).length">
                <p class="mb-1 mt-4 text-[13px] text-ink-3">Was trainiert wird, aus den Übungen</p>
                <MuscleMap :load="muscleLoad" :labels="labels" />
            </template>
            <p class="mt-3 text-[13px] leading-5 text-ink-3">Die Dauer ist geschätzt: Wiederholungen, Sekunden und Pausen, Satz für Satz.</p>
        </section>

        <section>
            <h2 class="mx-1 mb-2 text-[22px] font-bold text-ink">Übungen</h2>
            <p v-if="loadError" class="mb-2 rounded-card bg-danger-soft px-4 py-3 text-[15px] text-danger-ink">{{ loadError }}</p>
            <p v-if="!blocks.length" class="rounded-card bg-surface px-5 py-8 text-center text-[15px] text-ink-3">
                Noch leer. Füg unten die erste Übung hinzu.
            </p>

            <div v-else ref="list" class="divide-y divide-line overflow-hidden rounded-card bg-surface">
                <div v-for="(b, idx) in blocks" :key="b._id" data-row :class="dragging === idx ? 'bg-surface-2' : ''">
                    <div class="flex items-center gap-3 pl-4">
                        <button type="button" class="flex min-w-0 flex-1 items-center gap-3 py-2.5 text-left active:opacity-70" @click="toggle(b._id)">
                            <span class="h-11 w-11 shrink-0 overflow-hidden rounded-lg bg-[#d8f1fd]">
                                <img v-if="byKey[b.key]?.image_url" :src="byKey[b.key].image_url" alt="" loading="lazy" class="h-full w-full object-cover" />
                            </span>
                            <span class="min-w-0">
                                <span class="block truncate text-[17px] text-ink">{{ nameOf(b) }}</span>
                                <span class="block truncate text-[13px] text-ink-3">{{ rowFoot(b) }}</span>
                            </span>
                        </button>
                        <button type="button" class="flex h-[52px] w-11 shrink-0 cursor-grab touch-none items-center justify-center text-ink-3 active:cursor-grabbing"
                            :aria-label="`${nameOf(b)} verschieben`" @pointerdown="startDrag($event, idx)">
                            <svg class="h-5 w-5" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><circle cx="9" cy="6" r="1.6"/><circle cx="15" cy="6" r="1.6"/><circle cx="9" cy="12" r="1.6"/><circle cx="15" cy="12" r="1.6"/><circle cx="9" cy="18" r="1.6"/><circle cx="15" cy="18" r="1.6"/></svg>
                        </button>
                    </div>

                    <!-- Aufgeklappt: Sätze, Wdh./Sekunden, je Seite, Gewicht, Pause -->
                    <div v-if="expandedId === b._id" class="space-y-3 bg-surface-2/40 px-4 py-4">
                        <div class="flex items-center justify-between">
                            <span class="text-[15px] text-ink">Sätze</span>
                            <span class="flex items-center gap-1">
                                <button type="button" class="h-9 w-9 rounded-full bg-surface text-[20px] text-accent active:opacity-60" aria-label="Ein Satz weniger" @click="step(b, 'sets', -1, 1, 10)">−</button>
                                <span class="w-10 text-center font-rounded text-[20px] font-bold tabular-nums text-ink">{{ b.sets }}</span>
                                <button type="button" class="h-9 w-9 rounded-full bg-surface text-[20px] text-accent active:opacity-60" aria-label="Ein Satz mehr" @click="step(b, 'sets', 1, 1, 10)">+</button>
                            </span>
                        </div>

                        <div class="flex items-center justify-between gap-3">
                            <span class="text-[15px] text-ink">Je Satz</span>
                            <span class="grid grid-cols-2 gap-1 rounded-[10px] bg-surface p-0.5">
                                <button type="button" class="h-8 rounded-[8px] px-3 text-[15px] font-semibold" :class="b.mode !== 'time' ? 'bg-accent text-on-accent' : 'text-ink-3'" @click="setMode(b, 'reps')">Wdh.</button>
                                <button type="button" class="h-8 rounded-[8px] px-3 text-[15px] font-semibold" :class="b.mode === 'time' ? 'bg-accent text-on-accent' : 'text-ink-3'" @click="setMode(b, 'time')">Sekunden</button>
                            </span>
                        </div>

                        <div class="flex items-center justify-between">
                            <span class="text-[15px] text-ink">{{ b.mode === 'time' ? 'Sekunden' : 'Wiederholungen' }}</span>
                            <span v-if="b.mode === 'time'" class="flex items-center gap-1">
                                <button type="button" class="h-9 w-9 rounded-full bg-surface text-[20px] text-accent active:opacity-60" aria-label="5 Sekunden weniger" @click="step(b, 'seconds', -5, 5, 600)">−</button>
                                <span class="w-14 text-center font-rounded text-[20px] font-bold tabular-nums text-ink">{{ b.seconds }} s</span>
                                <button type="button" class="h-9 w-9 rounded-full bg-surface text-[20px] text-accent active:opacity-60" aria-label="5 Sekunden mehr" @click="step(b, 'seconds', 5, 5, 600)">+</button>
                            </span>
                            <span v-else class="flex items-center gap-1">
                                <button type="button" class="h-9 w-9 rounded-full bg-surface text-[20px] text-accent active:opacity-60" aria-label="Eine Wiederholung weniger" @click="step(b, 'reps', -1, 1, 100)">−</button>
                                <span class="w-14 text-center font-rounded text-[20px] font-bold tabular-nums text-ink">{{ b.reps }}</span>
                                <button type="button" class="h-9 w-9 rounded-full bg-surface text-[20px] text-accent active:opacity-60" aria-label="Eine Wiederholung mehr" @click="step(b, 'reps', 1, 1, 100)">+</button>
                            </span>
                        </div>

                        <label class="flex items-center justify-between">
                            <span class="text-[15px] text-ink">Je Seite</span>
                            <input v-model="b.per_side" type="checkbox" class="h-6 w-6 rounded-md border-line text-accent focus:ring-accent" />
                        </label>

                        <div class="flex items-center justify-between gap-3">
                            <span class="text-[15px] text-ink">Gewicht <span class="text-[13px] text-ink-3">freiwillig</span></span>
                            <span class="flex items-center gap-2">
                                <input v-model="b.weight_kg" type="text" inputmode="decimal" placeholder="—" aria-label="Gewicht in kg"
                                    class="h-9 w-20 rounded-field border-0 bg-surface px-3 text-right text-[17px] text-ink placeholder:text-ink-3 focus:ring-2 focus:ring-accent" />
                                <span class="text-[15px] text-ink-3">kg</span>
                            </span>
                        </div>

                        <div class="flex items-center justify-between">
                            <span class="text-[15px] text-ink">Pause danach</span>
                            <span class="flex items-center gap-1">
                                <button type="button" class="h-9 w-9 rounded-full bg-surface text-[20px] text-accent active:opacity-60" aria-label="15 Sekunden weniger Pause" @click="step(b, 'rest', -15, 0, 600)">−</button>
                                <span class="w-14 text-center font-rounded text-[20px] font-bold tabular-nums text-ink">{{ b.rest }} s</span>
                                <button type="button" class="h-9 w-9 rounded-full bg-surface text-[20px] text-accent active:opacity-60" aria-label="15 Sekunden mehr Pause" @click="step(b, 'rest', 15, 0, 600)">+</button>
                            </span>
                        </div>

                        <div class="flex flex-wrap gap-2 pt-1">
                            <button type="button" class="h-9 rounded-full bg-surface px-3.5 text-[15px] text-accent" @click="openPicker(idx)">Andere Übung wählen</button>
                            <button type="button" class="h-9 rounded-full bg-surface px-3.5 text-[15px] text-danger" @click="remove(idx)">Entfernen</button>
                        </div>
                    </div>
                </div>
            </div>
        </section>

        <AppButton variant="secondary" block :disabled="loading && !catalog.length" @click="openPicker()">
            <svg class="h-[18px] w-[18px]" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" aria-hidden="true"><path d="M12 5v14M5 12h14" /></svg>
            Übung hinzufügen
        </AppButton>

        <ExercisePickerSheet :show="picker" :title="replaceIdx !== null ? 'Andere Übung' : 'Übung hinzufügen'"
            :catalog="catalog" :loading="loading" :equipment="equipment" :groups="groups"
            :taken="replaceIdx === null ? inWorkout : []" :action="replaceIdx !== null ? 'Diese Übung nehmen' : 'Hinzufügen'"
            @close="closePicker" @pick="add" />
    </div>
</template>
