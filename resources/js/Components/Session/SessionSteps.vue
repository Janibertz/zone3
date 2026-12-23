<script setup>
/**
 * Der Ablauf einer Einheit als Abschnitte (Mockup „Zone3 Einheit-Details
 * neu“, 20.12.2026): links ein Feld in der Farbe der Zone („Z2“), in der
 * Mitte Name und Art, rechts Menge und Tempo. Wiederholungen tragen „× 5“,
 * auch die Pause dazwischen. Planseite und Blatt zeigen dasselbe.
 *
 * Lange Namen brechen um (höchstens zwei Zeilen), Menge und Tempo stehen
 * nie über den Rand: die Spalte rechts ist so breit wie ihr Inhalt.
 */
import { computed } from 'vue';
import { paceValue, stepAmount } from '@/Composables/useSessionTypes';

const props = defineProps({
    steps: { type: Array, required: true },
});

const ZONE_FIELD = { 1: '#8E8E93', 2: '#30A14E', 3: '#0071E3', 4: '#E07800', 5: '#E0182D' };
const STEP_NAME = { warmup: 'Einlaufen', work: 'Hauptteil', rest: 'Pause', cooldown: 'Auslaufen' };
const SWIM_STEP_NAME = { warmup: 'Einschwimmen', work: 'Hauptteil', rest: 'Pause', cooldown: 'Ausschwimmen' };

// Ohne FTP trägt ein Triathlon-Radabschnitt einen Pulsbereich (hr_low/hr_high).
const power = (s) => s.watts
    ? `${s.watts}${String(s.watts).includes('W') ? '' : ' W'}`
    : s.hr_low ? (s.hr_low === s.hr_high ? `Puls ${s.hr_low}` : `Puls ${s.hr_low}–${s.hr_high}`)
    : (s.power_low != null ? `${Math.round(s.power_low * 100)}–${Math.round(s.power_high * 100)} % FTP` : null);

// Ein Radabschnitt ohne Zone (Rampe beim Ein-/Ausfahren) bekommt sie aus
// der Mitte seines Leistungsbereichs, wie BikeWorkoutResolver::zoneFor().
const powerZone = (s) => {
    if (s.power_low == null) return null;
    const mid = (Number(s.power_low) + Number(s.power_high ?? s.power_low)) / 2;
    const pct = mid * 100;
    return pct <= 55 ? 1 : pct <= 75 ? 2 : pct <= 87 ? 3 : pct <= 105 ? 4 : 5;
};

const rows = computed(() => (props.steps ?? []).map((s) => {
    const zone = Number(s.zone) || powerZone(s) || (s.type === 'rest' ? 1 : null);
    const kind = (s.swim ? SWIM_STEP_NAME : STEP_NAME)[s.type] ?? null;
    const name = s.label || kind || 'Abschnitt';
    const sub = s.swim
        ? (s.detail && s.detail !== s.label ? s.detail : null)
        : (s.label && kind && s.label !== kind ? kind : null);
    const reps = Number(s.repetitions) > 1 ? Number(s.repetitions) : null;
    const pace = s.pace_100m ? `${s.pace_100m} /100 m`
        : (paceValue(s.pace_target) ? `${paceValue(s.pace_target)} /km` : power(s));

    return {
        zone,
        field: zone ? ZONE_FIELD[zone] ?? ZONE_FIELD[2] : '#8E8E93',
        name,
        sub,
        reps,
        amount: stepAmount(s),
        pace: s.type === 'rest' && !s.pace_100m && !paceValue(s.pace_target) ? null : pace,
    };
}));
</script>

<template>
    <div class="flex flex-col gap-1.5">
        <div v-for="(r, i) in rows" :key="i"
            class="grid min-h-[64px] grid-cols-[44px_minmax(0,1fr)_auto] min-[360px]:grid-cols-[52px_minmax(0,1fr)_auto] items-center overflow-hidden rounded-[20px] bg-surface-2">
            <div class="grid self-stretch place-items-center text-[15px] font-black text-white" :style="{ background: r.field }">
                {{ r.zone ? `Z${r.zone}` : '–' }}
            </div>
            <div class="min-w-0 py-2.5 pl-2.5 pr-1 min-[360px]:px-3">
                <p class="flex flex-wrap items-center gap-x-1.5 gap-y-0.5 font-bold leading-tight text-ink">
                    <span class="line-clamp-2 min-w-0 hyphens-auto break-words" lang="de">{{ r.name }}</span>
                    <span v-if="r.reps" class="shrink-0 rounded-lg bg-surface-3 px-1.5 text-[13px] tabular-nums">× {{ r.reps }}</span>
                </p>
                <p v-if="r.sub" class="mt-0.5 truncate text-[13px] text-ink-3">{{ r.sub }}</p>
            </div>
            <div class="py-2.5 pl-1 pr-3 text-right min-[360px]:pr-3.5">
                <p v-if="r.amount" class="whitespace-nowrap font-extrabold tabular-nums text-ink">{{ r.amount }}</p>
                <p v-if="r.pace" class="whitespace-nowrap text-[13px] tabular-nums text-ink-3">{{ r.pace }}</p>
            </div>
        </div>
    </div>
</template>
