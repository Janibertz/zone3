<script setup>
/**
 * „Als Workout speichern“ in den Details einer Laufeinheit (Jan, 16.12.2026:
 * vorhandene Abläufe wiederverwenden, statt sie jedes Mal neu bauen zu
 * lassen). Der Server baut daraus ein eigenes Workout
 * (`WorkoutFromSession`); die Einheit bleibt, wie sie ist.
 */
import { Link } from '@inertiajs/vue3';
import axios from 'axios';
import { computed, ref, watch } from 'vue';

const props = defineProps({
    sessionId: { type: Number, required: true },
    // Die Abschnitte der Einheit: ohne Belastungsabschnitt gibt es nichts zu speichern.
    steps:     { type: Array, default: null },
});

const busy  = ref(false);
const saved = ref(null);
const error = ref('');

const savable = computed(() => (props.steps ?? []).some((s) => s?.type === 'work'));

watch(() => props.sessionId, () => { saved.value = null; error.value = ''; });

async function save() {
    if (busy.value || saved.value) return;
    busy.value = true;
    error.value = '';
    try {
        const { data } = await axios.post(route('workouts.from-session', props.sessionId), {}, { headers: { Accept: 'application/json' } });
        saved.value = data.workout;
    } catch (e) {
        error.value = e?.response?.data?.message ?? 'Hat nicht geklappt. Versuch es gleich noch einmal.';
    } finally {
        busy.value = false;
    }
}
</script>

<template>
    <div v-if="savable">
        <Link v-if="saved" :href="route('workouts.index')"
            class="flex min-h-[52px] w-full items-center justify-between gap-3 px-4 text-left text-[17px] text-ink transition-colors active:bg-surface-3">
            <span>Als Workout gespeichert <span class="block text-[13px] text-ink-3">„{{ saved.name }}“ unter Ich → Workouts</span></span>
            <svg class="h-5 w-5 shrink-0 text-success-ink" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="m4.5 12.75 6 6 9-13.5" /></svg>
        </Link>
        <button v-else type="button" :disabled="busy"
            class="flex min-h-[52px] w-full items-center justify-between gap-3 px-4 text-left text-[17px] text-ink transition-colors active:bg-surface-3 disabled:opacity-50"
            @click="save">
            <span>Als Workout speichern <span class="block text-[13px]" :class="error ? 'text-danger-ink' : 'text-ink-3'">{{ error || 'Zum Wiederverwenden unter Ich → Workouts' }}</span></span>
            <svg class="h-3.5 w-2 shrink-0 text-ink-3" viewBox="0 0 8 14" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="m1 1 6 6-6 6" /></svg>
        </button>
    </div>
</template>
