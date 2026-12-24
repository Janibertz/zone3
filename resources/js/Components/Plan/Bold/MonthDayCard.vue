<script setup>
import { computed } from 'vue';
import { isMissed, sessionType, sportName, withDayPart, zoneSpan } from '@/Composables/useSessionTypes';
import { fmtNum } from '@/Composables/useFormat';

/**
 * Eine Einheit unter dem Monat im mutigen Design (Board „Monat“): eine Fläche
 * in der Farbe der Einheit, links „Typ · Zone“ und der Titel, rechts eine
 * große Zahl. Was nicht gelaufen wurde (ausgelassen, verpasst, Pause), ist
 * eine blasse Karte mit dem Grund statt der Zahl.
 */
const props = defineProps({
    session: { type: Object, required: true },
    /** Heute: mit Ring wie das Feld im Raster. */
    today:   { type: Boolean, default: false },
    /** Der Tag liegt in einer Trainingspause. */
    pause:   { type: Boolean, default: false },
});

const meta = computed(() => sessionType(props.session.type, props.session.sport_type));

const eyebrow = computed(() => {
    const s = props.session;
    const type = ['Brick', 'Triathlon'].includes(s.sport_type) ? sportName(s.sport_type) : meta.value.label;
    const zone = s.type !== 'rest' ? zoneSpan(s) : null;

    return withDayPart(zone ? `${type} · Z${zone}` : type, s);
});

const state = computed(() => {
    const s = props.session;
    if (s.status === 'skipped') return props.pause ? 'Pause' : 'Ausgelassen';
    if (isMissed(s)) return 'Verpasst';
    if (s.status === 'appointment') return 'Fester Termin';
    return null;
});

const off = computed(() => props.session.type === 'rest' || ['Pause', 'Ausgelassen', 'Verpasst'].includes(state.value));

const number = computed(() => {
    const s = props.session;
    if (s.type === 'rest') return null;
    if (s.duration_min) return { value: String(Math.round(s.duration_min)), unit: 'min' };
    if (s.distance_km) return { value: fmtNum(s.distance_km, 1), unit: 'km' };
    return null;
});
</script>

<template>
    <!-- Der Ring von heute liegt innen (Rahmen + Abstand): die Karte steht in
         einer Wischzeile, die alles außerhalb abschneidet. -->
    <div data-testid="bold-month-day" :class="today && !off ? 'rounded-[27px] border-2 border-ink p-[3px]' : ''">
    <div class="flex min-w-0 items-center justify-between gap-3 rounded-[22px] px-4 py-3.5"
        :class="off ? 'bg-surface text-ink-3' : `${meta.dot} ${meta.on}`">
        <div class="min-w-0">
            <p class="truncate text-[11px] font-extrabold uppercase tracking-[0.08em]">{{ eyebrow }}</p>
            <h3 lang="de" class="mt-0.5 hyphens-auto text-[19px] font-black leading-[1.15] tracking-[-0.03em] [overflow-wrap:anywhere]">{{ session.title }}</h3>
        </div>
        <div v-if="state || session.status === 'completed'" class="shrink-0 text-right">
            <p class="whitespace-nowrap text-[13px] font-extrabold">{{ state ?? 'Erledigt' }}</p>
            <p v-if="number && !off" class="whitespace-nowrap font-rounded text-[13px] font-extrabold tabular-nums">{{ number.value }} {{ number.unit }}</p>
        </div>
        <div v-else-if="number" class="shrink-0 text-right">
            <p class="font-rounded text-[26px] font-black leading-none tracking-[-0.03em] tabular-nums">{{ number.value }}</p>
            <p class="mt-0.5 text-[11px] font-extrabold">{{ number.unit }}</p>
        </div>
    </div>
    </div>
</template>
