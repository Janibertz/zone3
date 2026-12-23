<script setup>
/**
 * Übungsauswahl aus dem ganzen Katalog (RepDB): Suche ohne Umlaut-
 * Unterschied, Gruppen-Chips, „Nur mit meinem Equipment“, Tipp zeigt die
 * Ausführung. Eine Stelle für den Workout-Builder und „Sätze bearbeiten“
 * auf der Aktivitätsseite.
 *
 * Den Katalog lädt die aufrufende Seite (`workouts.exercises`) und gibt ihn
 * herein; gewählt wird mit `pick`.
 */
import { computed, ref, watch } from 'vue';
import axios from 'axios';
import AppButton from '@/Components/UI/AppButton.vue';
import AppSheet from '@/Components/UI/AppSheet.vue';
import ExerciseDetail from '@/Components/Strength/ExerciseDetail.vue';
import ZoneSpinner from '@/Components/Loader/ZoneSpinner.vue';
import { fmtNum } from '@/Composables/useFormat';

const props = defineProps({
    show:      { type: Boolean, default: false },
    title:     { type: String, default: 'Übung wählen' },
    catalog:   { type: Array, default: () => [] },
    loading:   { type: Boolean, default: false },
    equipment: { type: Array, default: () => [] },
    groups:    { type: Object, default: () => ({}) },
    // Übungen, die schon dastehen: Häkchen statt „+“, nicht noch einmal wählbar.
    taken:     { type: Array, default: () => [] },
    // Beschriftung des Knopfs in der Ausführung („Hinzufügen“, „Diese Übung nehmen“).
    action:    { type: String, default: 'Diese Übung nehmen' },
});
const emit = defineEmits(['close', 'pick']);

const EQUIPMENT = { bodyweight: 'Körpergewicht', band: 'Band', dumbbells: 'Kurzhanteln', kettlebell: 'Kettlebell', gym: 'Studio' };
const LEVEL_DOTS = { beginner: 1, intermediate: 2, advanced: 3 };
const LIMIT = 60;

const query = ref('');
const group = ref('');
const onlyMine = ref(true);
const detail = ref(null);
const detailLoading = ref(false);

watch(() => props.show, (open) => { if (open) detail.value = null; });

const byKey = computed(() => Object.fromEntries(props.catalog.map((e) => [e.key, e])));
const takenSet = computed(() => new Set(props.taken));
const have = computed(() => {
    const set = new Set(['bodyweight', ...props.equipment]);
    if (set.has('gym')) ['dumbbells', 'kettlebell', 'band'].forEach((x) => set.add(x));
    return set;
});
// Ohne Umlaut-, Bindestrich- und Reihenfolge-Unterschied: „pull apart“
// findet „Band-Pull-Apart“.
const fold = (s) => String(s ?? '').toLowerCase().normalize('NFD').replace(/[̀-ͯ]/g, '').replace(/ß/g, 'ss')
    .replace(/[-_/().,]+/g, ' ').replace(/\s+/g, ' ');
const hits = (text, words) => words.every((w) => text.includes(w));
const results = computed(() => {
    const q = fold(query.value).trim();
    const words = q ? q.split(' ') : [];
    return props.catalog.filter((e) =>
        (!group.value || e.group === group.value)
        && (!onlyMine.value || (e.equipment ?? []).some((x) => have.value.has(x)))
        && (!q || hits(fold(e.name), words) || hits(fold(props.groups[e.group]), words)));
});

function close() {
    detail.value = null;
    emit('close');
}
// `fromDetail`: aus der Ausführung gewählt — der Builder schließt dann.
function pick(e, fromDetail = false) {
    emit('pick', e, fromDetail);
}
async function showDetail(e) {
    detailLoading.value = true;
    detail.value = { key: e.key, name: e.name, image_url: e.image_url, image_end: e.image_end };
    try {
        const { data } = await axios.get(route('workouts.exercise', e.key));
        if (detail.value?.key === e.key) detail.value = data.exercise;
    } catch { /* Bild und Name reichen */ } finally {
        detailLoading.value = false;
    }
}
</script>

<template>
    <AppSheet :show="show" tall :title="detail ? detail.name : title" @close="close">
        <!-- Ausführung einer Übung -->
        <div v-if="detail">
            <button type="button" class="mb-3 text-[17px] text-accent active:opacity-60" @click="detail = null">‹ Alle Übungen</button>
            <ExerciseDetail :exercise="detail" />
            <ZoneSpinner v-if="detailLoading" class="mx-auto mt-4 h-6 w-6 text-ink-3" />
            <AppButton block class="mt-5" :disabled="takenSet.has(detail.key)" @click="pick(byKey[detail.key] ?? detail, true)">
                {{ takenSet.has(detail.key) ? 'Schon dabei' : action }}
            </AppButton>
        </div>

        <template v-else>
            <input v-model="query" type="search" placeholder="Suchen" aria-label="Übung suchen"
                class="h-10 w-full rounded-[10px] border-0 bg-surface-2 px-3 text-[17px] text-ink placeholder:text-ink-3 focus:ring-2 focus:ring-accent" />
            <div class="-mx-4 mt-3 flex gap-2 overflow-x-auto px-4 pb-1">
                <button type="button" class="h-8 shrink-0 rounded-full px-3.5 text-[15px] font-semibold" :class="!group ? 'bg-accent text-on-accent' : 'bg-surface-2 text-ink-2'" @click="group = ''">Alle</button>
                <button v-for="(label, key) in groups" :key="key" type="button" class="h-8 shrink-0 rounded-full px-3.5 text-[15px] font-semibold"
                    :class="group === key ? 'bg-accent text-on-accent' : 'bg-surface-2 text-ink-2'" @click="group = key">{{ label }}</button>
            </div>
            <label class="mt-3 flex items-center justify-between rounded-card bg-surface-2/60 px-4 py-3">
                <span class="text-[15px] text-ink">Nur mit meinem Equipment</span>
                <input v-model="onlyMine" type="checkbox" class="h-6 w-6 rounded-md border-line text-accent focus:ring-accent" />
            </label>

            <ZoneSpinner v-if="loading" class="mx-auto mt-6 h-6 w-6 text-ink-3" />
            <p v-else-if="!results.length" class="mt-6 text-center text-[15px] text-ink-3">Keine Übung gefunden.{{ onlyMine ? ' Vielleicht ohne Equipment-Filter?' : '' }}</p>
            <div v-else class="mt-3 divide-y divide-line overflow-hidden rounded-card bg-surface-2/60">
                <div v-for="e in results.slice(0, LIMIT)" :key="e.key" class="flex items-center gap-3 pl-3">
                    <button type="button" class="flex min-w-0 flex-1 items-center gap-3 py-2 text-left active:opacity-70" @click="showDetail(e)">
                        <span class="h-11 w-11 shrink-0 overflow-hidden rounded-lg bg-[#d8f1fd]">
                            <img v-if="e.image_url" :src="e.image_url" alt="" loading="lazy" class="h-full w-full object-cover" />
                        </span>
                        <span class="min-w-0">
                            <span class="block truncate text-[17px] text-ink">{{ e.name }}</span>
                            <span class="flex items-center gap-1.5 truncate text-[13px] text-ink-3">
                                <span class="flex gap-0.5" :aria-label="`Stufe ${LEVEL_DOTS[e.level] ?? 1} von 3`">
                                    <i v-for="n in 3" :key="n" class="block h-1.5 w-1.5 rounded-full" :class="n <= (LEVEL_DOTS[e.level] ?? 1) ? 'bg-ink-3' : 'bg-line'" />
                                </span>
                                {{ (e.equipment ?? []).map((x) => EQUIPMENT[x] ?? x).join(', ') }}
                            </span>
                        </span>
                    </button>
                    <span v-if="takenSet.has(e.key)" class="flex h-11 w-12 items-center justify-center text-success" aria-label="Schon dabei">
                        <svg class="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 12.5l4.5 4L19 7" /></svg>
                    </span>
                    <button v-else type="button" class="flex h-11 w-12 items-center justify-center text-[26px] text-accent active:opacity-60" :aria-label="`${e.name} wählen`" @click="pick(e)">+</button>
                </div>
            </div>
            <p v-if="results.length > LIMIT" class="mt-3 text-center text-[13px] text-ink-3">Noch {{ fmtNum(results.length - LIMIT, 0) }} weitere. Such genauer oder wähl eine Gruppe.</p>
            <p v-if="!loading" class="mt-3 text-center text-[13px] text-ink-3">Tipp auf eine Zeile zeigt die Ausführung.</p>
        </template>
    </AppSheet>
</template>
