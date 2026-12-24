<script setup>
/**
 * Mutiges Design, Paket 6 (Board „Workouts“, Jan 24.12.2026): ein eigenes
 * Workout als volle Farbfläche seiner Sportart, leicht gedreht. Oben die Art
 * und eine dunkle Marke, dann der Name, unten die Zahlen und der Ablauf als
 * dunkles Profil (Kraft: die Namen der Übungen).
 */
import { computed } from 'vue';
import StepProfile from '@/Components/UI/StepProfile.vue';
import { sessionType, zoneSpan } from '@/Composables/useSessionTypes';
import { fmtIf, fmtNum } from '@/Composables/useFormat';

const props = defineProps({
    workout: { type: Object, required: true },
    /** Stelle in der Liste: die Karten kippen abwechselnd. */
    index:   { type: Number, default: 0 },
});
defineEmits(['open']);

const STRENGTH = ['strength', 'core', 'mobility'];
const TILT = ['-rotate-1', 'rotate-[0.8deg]', '-rotate-[0.6deg]', 'rotate-[0.6deg]', '-rotate-[0.8deg]'];

const w = computed(() => props.workout);
const strength = computed(() => STRENGTH.includes(w.value.type));

const meta = computed(() => {
    if (w.value.type === 'bike') return sessionType('cross_training', 'VirtualRide');
    if (w.value.type === 'swim') return sessionType('cross_training', 'Swim');
    return sessionType(w.value.type);
});

const kind = computed(() => {
    if (w.value.type === 'bike') return 'Rad';
    if (w.value.type === 'swim') return w.value.pool_length_m ? `Schwimmen · ${w.value.pool_length_m} m` : 'Schwimmen';
    if (strength.value) return meta.value.label;
    const zone = zoneSpan(null, w.value.steps ?? []);
    return zone ? `${meta.value.label} · Z${zone}` : meta.value.label;
});

/** Die dunkle Marke oben rechts: eingeplant geht vor geteilt. */
const chip = computed(() => {
    if (w.value.scheduled_count > 0) return `${w.value.scheduled_count} × eingeplant`;
    if (w.value.in_review) return 'Geteilt · wird geprüft';
    if (w.value.is_public) return 'Geteilt';
    return null;
});

/** Unter einer Stunde Minuten, sonst Stunden wie eine Uhr. */
function duration(min) {
    if (!min) return null;
    if (min < 60) return { value: String(min), unit: 'min' };
    return { value: `${Math.floor(min / 60)}:${String(min % 60).padStart(2, '0')}`, unit: 'Std' };
}

const numbers = computed(() => {
    const x = w.value;
    const out = [];
    const time = duration(x.estimated_duration_min);
    if (x.type === 'bike') {
        if (time) out.push(time);
        if (x.if) out.push({ value: fmtIf(x.if), unit: 'IF' });
        if (x.tss) out.push({ value: String(x.tss), unit: 'TSS' });
    } else if (x.type === 'swim') {
        if (x.distance_m) out.push({ value: fmtNum(x.distance_m, 0), unit: 'm' });
        if (time) out.push(time);
    } else if (strength.value) {
        if (time) out.push(time);
        if (x.exercise_count) out.push({ value: String(x.exercise_count), unit: x.exercise_count === 1 ? 'Übung' : 'Übungen' });
        if (x.set_count) out.push({ value: String(x.set_count), unit: x.set_count === 1 ? 'Satz' : 'Sätze' });
    } else {
        if (x.estimated_distance_km) out.push({ value: fmtNum(x.estimated_distance_km), unit: 'km' });
        if (time) out.push(time);
    }
    return out;
});

const exercises = computed(() => {
    // So viele Namen, wie in drei kurze Zeilen passen; der Rest ist „…“.
    const names = (w.value.exercises ?? []).map((e) => e.name).filter(Boolean);
    const shown = [];
    for (const n of names) {
        if (shown.length && [...shown, n].join(', ').length > 38) break;
        shown.push(n);
        if (shown.length === 3) break;
    }
    return shown.join(', ') + (shown.length < names.length ? ' …' : '');
});
</script>

<template>
    <button type="button" data-testid="bold-workout"
        class="block w-full rounded-[26px] px-[18px] py-4 text-left text-[#0B0B12] transition-transform duration-150 ease-out-strong active:scale-[0.98] motion-reduce:rotate-0"
        :class="[meta.dot, TILT[index % TILT.length]]"
        @click="$emit('open', workout)">
        <span class="flex items-center justify-between gap-2">
            <span class="min-w-0 truncate text-[11px] font-extrabold uppercase tracking-[0.08em]">{{ kind }}</span>
            <span v-if="chip" class="shrink-0 whitespace-nowrap rounded-full bg-[#0B0B12] px-[9px] py-1 text-[11px] font-black text-white">{{ chip }}</span>
        </span>
        <span class="mt-1 block hyphens-auto text-[22px] font-black leading-[1.05] tracking-[-0.035em]" lang="de">{{ workout.name }}</span>
        <span class="mt-3 flex items-end justify-between gap-4">
            <span class="flex shrink-0 gap-[18px] tabular-nums max-[359px]:gap-3">
                <span v-for="n in numbers" :key="n.unit" class="whitespace-nowrap">
                    <span class="block font-rounded text-[28px] font-black leading-none tracking-[-0.03em] max-[359px]:text-[24px]">{{ n.value }}</span>
                    <span class="mt-0.5 block text-[11px] font-extrabold">{{ n.unit }}</span>
                </span>
            </span>
            <span v-if="strength && exercises" class="line-clamp-3 min-w-0 flex-1 hyphens-auto text-right text-[12px] font-extrabold leading-[1.3]" lang="de">{{ exercises }}</span>
            <span v-else-if="workout.steps?.length" class="min-w-0 max-w-[150px] flex-1">
                <StepProfile :steps="workout.steps" tone="ink" :height="34" />
            </span>
        </span>
        <span v-if="!workout.is_public && workout.unpublished_reason" class="mt-2 block text-[12px] font-bold">{{ workout.unpublished_reason }}</span>
    </button>
</template>
