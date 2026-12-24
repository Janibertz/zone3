<script setup>
/**
 * Triathlon-Ziel wählen (Mockup T1, Bildschirm „Ziel“, von Jan am 20.12.2026
 * abgenommen): jede Distanz zeigt ihre Mischung als Farbband, die gewählte
 * Distanz kippt orange, der Volkstriathlon bekommt eigene Strecken, Mittel-
 * und Langdistanz stehen gestrichelt als „später“ da.
 *
 * Dunkel und in Sportfarben, wie das Mockup — Onboarding und Rennen-Seite
 * zeigen dieselbe Komponente.
 */
import { computed } from 'vue';
import { TRI, TRI_DISTANCES, legsLabel } from '@/Composables/useTriathlon';

const model = defineModel({ type: Object, required: true });
defineProps({
    /** Den Sticker „Dein erstes?“ zeigen (nur im Onboarding). */
    sticker: { type: Boolean, default: false },
    minDate: { type: String, default: '' },
    /** Mutiges Design (Vorschau, Telefon): Papier bzw. Nacht nach Gerät statt fest dunkel. */
    bold: { type: Boolean, default: false },
});

const chosen = computed(() => model.value.race_distance);

function pick(value) {
    const d = TRI_DISTANCES.find(x => x.value === value);
    model.value = {
        ...model.value,
        race_distance: value,
        swim_m:  d.free ? (model.value.swim_m  ?? d.swim_m)  : null,
        bike_km: d.free ? (model.value.bike_km ?? d.bike_km) : null,
        run_km:  d.free ? (model.value.run_km  ?? d.run_km)  : null,
    };
}
function setLeg(key, value) {
    model.value = { ...model.value, [key]: value === '' ? null : Number(value) };
}

const dateLabel = computed(() => {
    if (!model.value.race_date) return '';
    const d = new Date(`${model.value.race_date}T12:00:00`);
    return Number.isNaN(d.getTime()) ? '' : d.toLocaleDateString('de-DE', { weekday: 'short', day: 'numeric', month: 'long', year: 'numeric' });
});
function openPicker(event) {
    try { event.target.showPicker?.(); } catch { /* schon offen */ }
}

const LEGS = [
    { key: 'swim_m',  label: 'Swim', unit: 'm',  color: TRI.swim,      min: 100, max: 10000, step: 50 },
    { key: 'bike_km', label: 'Bike', unit: 'km', color: TRI.bikeLight, min: 2,   max: 250,   step: 1 },
    { key: 'run_km',  label: 'Run',  unit: 'km', color: TRI.run,       min: 1,   max: 50,    step: 0.5 },
];
</script>

<template>
    <div class="relative flex flex-col gap-3.5" role="radiogroup" aria-label="Triathlon-Distanz">
        <template v-for="d in TRI_DISTANCES" :key="d.value">
            <!-- Gewählt: orange, leicht gekippt. -->
            <div v-if="chosen === d.value" role="radio" aria-checked="true"
                class="mx-0.5 my-1 flex -rotate-[1.5deg] motion-reduce:rotate-0 flex-col gap-2 rounded-[22px] px-4 py-3.5 text-[#0B0B12]"
                :style="{ background: TRI.orange }">
                <div class="flex items-center justify-between gap-2.5">
                    <span class="text-[24px] font-black tracking-[-0.03em]">{{ d.label }}</span>
                    <span class="tri-k" :class="bold ? ['whitespace-nowrap', d.free ? 'max-[359px]:hidden' : ''] : ''">{{ d.free ? 'du wählst' : 'gewählt' }}</span>
                </div>
                <div v-if="d.free" class="flex gap-1.5">
                    <label v-for="leg in LEGS" :key="leg.key" class="min-w-0 flex-1 rounded-[14px] bg-[#0B0B12] px-2.5 py-2" :class="bold ? 'max-[359px]:px-2' : ''" :style="{ color: leg.color }">
                        <span class="tri-k block !text-[10px]">{{ leg.label }}</span>
                        <span class="flex items-baseline gap-1 text-[20px] font-black" :class="bold ? 'max-[359px]:gap-0.5 max-[359px]:text-[16px]' : ''">
                            <input :value="model[leg.key]" type="number" inputmode="decimal" :min="leg.min" :max="leg.max" :step="leg.step"
                                :aria-label="`${leg.label} in ${leg.unit}`"
                                class="w-full min-w-0 border-0 bg-transparent p-0 text-[20px] font-black text-inherit focus:ring-0"
                                :class="bold ? 'max-[359px]:text-[16px] [appearance:textfield] [&::-webkit-inner-spin-button]:appearance-none' : ''"
                                @input="setLeg(leg.key, $event.target.value)" />
                            <span class="shrink-0">{{ leg.unit }}</span>
                        </span>
                    </label>
                </div>
                <div v-else class="flex h-2 gap-[3px] overflow-hidden rounded" aria-hidden="true">
                    <i class="block flex-[2] bg-[#0B0B12]/80" /><i class="block flex-[5] bg-[#0B0B12]/55" /><i class="block flex-[3] bg-[#0B0B12]/30" />
                </div>
                <span v-if="!d.free" class="text-[13px] font-bold">{{ legsLabel(d) }}</span>
            </div>

            <button v-else type="button" role="radio" aria-checked="false"
                class="flex flex-col gap-2 rounded-[22px] px-4 py-3.5 text-left transition active:scale-[0.98]"
                :class="bold ? 'bg-surface text-ink' : 'bg-[#1C1C26] text-white'"
                @click="pick(d.value)">
                <span class="flex w-full items-center justify-between gap-2.5">
                    <span class="text-[20px] font-extrabold" :class="bold ? 'min-w-0 max-[359px]:text-[18px]' : ''">{{ d.short }}</span>
                    <!-- Mutig: der Sticker liegt über der Ecke der ersten Karte, dort steht dann nichts. -->
                    <span v-if="!(bold && sticker && d.free)" class="text-[13px]"
                        :class="bold ? 'whitespace-nowrap font-bold text-ink-3 max-[359px]:text-[11px]' : 'text-[#A1A1AA]'">{{ d.free ? 'eigene Strecken' : legsLabel(d) }}</span>
                </span>
                <span class="flex h-2 w-full gap-[3px] overflow-hidden rounded" aria-hidden="true">
                    <i class="block flex-[2]" :style="{ background: TRI.swim }" />
                    <i class="block flex-[5]" :style="{ background: TRI.bike }" />
                    <i class="block flex-[3]" :style="{ background: TRI.run }" />
                </span>
            </button>
        </template>

        <div class="flex items-center justify-between gap-2.5 rounded-[22px] border-dashed px-4 py-3"
            :class="bold ? 'border-2 border-ink/20 text-ink-3' : 'border-[1.5px] border-[#3F3F4A] text-[#8B8B96]'">
            <span class="font-extrabold">Mittel- und Langdistanz</span>
            <span class="tri-k">später</span>
        </div>

        <label v-if="bold" class="relative flex min-h-[60px] items-center justify-between gap-3 rounded-[20px] bg-surface px-4">
            <span class="text-[15px] font-extrabold text-ink">Renntag</span>
            <span class="whitespace-nowrap text-[17px] font-black max-[359px]:text-[15px]" :class="dateLabel ? 'text-ink' : 'text-accent'">{{ dateLabel || 'Wählen' }}</span>
            <input v-model="model.race_date" type="date" :min="minDate" aria-label="Datum des Rennens"
                class="absolute inset-0 h-full w-full cursor-pointer text-[17px] opacity-0" @click="openPicker" />
        </label>
        <label v-else class="relative flex min-h-[44px] items-center justify-between gap-2.5 px-1">
            <span class="text-[#A1A1AA]">Renntag</span>
            <span class="font-extrabold" :style="{ color: dateLabel ? '#fff' : TRI.orange }">{{ dateLabel || 'Wählen' }}</span>
            <input v-model="model.race_date" type="date" :min="minDate" aria-label="Datum des Rennens"
                class="absolute inset-0 h-full w-full cursor-pointer opacity-0" @click="openPicker" />
        </label>

        <span v-if="sticker" class="tri-sticker pointer-events-none absolute right-1 top-[-10px] rounded-full px-3 py-[7px] text-[13px] font-black text-[#0B0B12]" :class="bold ? 'bg-sport-long' : 'bg-white'" aria-hidden="true">
            Dein erstes? 🙌
        </span>
    </div>
</template>
