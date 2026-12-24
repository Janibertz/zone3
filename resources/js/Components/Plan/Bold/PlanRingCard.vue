<script setup>
/**
 * Die Karte oben im Plan-Tab im mutigen Design (Telefon, Board „Plan“, Jan
 * 23.12.2026): links der Ring mit den Laufkilometern der Woche (gelaufen von
 * geplant, aus `TrainingWeek`), rechts Phase und Planwoche, Prognose, Ziel
 * und die Phasen bis zum Rennen. Ein Tipp klappt auf, was die alte Karte
 * auch zeigte (Slot). Hier wird nur gezeichnet, die Texte kommen fertig.
 */
import { computed } from 'vue';
import { fmtNum } from '@/Composables/useFormat';

const props = defineProps({
    runKm:     { type: Number, default: 0 },
    plannedKm: { type: Number, default: 0 },
    /** „Aufbau · Woche 4 von 19“ */
    eyebrow:   { type: String, default: null },
    /** „Prognose 1:32:40“ */
    headline:  { type: String, default: null },
    /** „Ziel 1:29:59 · noch 109 Tage“ */
    line:      { type: String, default: null },
    /** `event.phase_track`: Phasen ab Planstart mit `state` done · current · next. */
    segments:  { type: Array, default: () => [] },
    phaseLabels: { type: Object, default: () => ({}) },
    open:      { type: Boolean, default: false },
    /** Ab `lg` (Board „Desktop · Plan“): eine breite Zeile, nichts zum Aufklappen. */
    desk:      { type: Boolean, default: false },
});
defineEmits(['toggle']);

const share = computed(() => props.plannedKm > 0 ? Math.min(1, props.runKm / props.plannedKm) : 0);
const ring = computed(() => `conic-gradient(rgb(var(--z-accent)) 0 ${share.value * 100}%, rgb(var(--z-surface-3)) ${share.value * 100}% 100%)`);

/** „Prognose 1:32:40“ → Label und große Zahl; ohne Prognose bleibt die Zeile ganz. */
const big = computed(() => {
    const m = /^(Prognose(?: 5 km)?) (.+)$/.exec(props.headline ?? '');
    return m ? { label: m[1], value: m[2] } : { label: null, value: props.headline };
});
/** Ein Name steht nur unter einer Phase, die breit genug dafür ist. */
const wide = computed(() => props.segments.reduce((t, p) => t + p.days, 0) * 0.14);
const phasesLabel = computed(() => 'Phasen: ' + props.segments.map(p => props.phaseLabels[p.key] + (p.state === 'done' ? ' geschafft' : p.state === 'current' ? ' läuft' : '')).join(', '));
</script>

<template>
    <section v-if="desk" data-testid="bold-plan-card-desk" class="flex items-center gap-7 rounded-[32px] bg-surface px-8 py-7 max-xl:flex-wrap max-xl:gap-x-6 max-xl:gap-y-5 max-xl:px-6">
        <div class="flex shrink-0 items-center gap-5">
            <span class="flex h-[132px] w-[132px] shrink-0 items-center justify-center rounded-full" :style="{ background: ring }"
                role="img" :aria-label="plannedKm ? `Diese Woche ${fmtNum(runKm)} von ${fmtNum(plannedKm)} Kilometern gelaufen` : `Diese Woche ${fmtNum(runKm)} Kilometer gelaufen`">
                <span class="flex h-[104px] w-[104px] items-center justify-center rounded-full bg-surface">
                    <span class="font-rounded text-[36px] font-black leading-none tracking-[-0.05em] text-ink">{{ fmtNum(runKm) }}</span>
                </span>
            </span>
            <div class="flex flex-col items-start gap-3">
                <span class="whitespace-nowrap text-[15px] font-bold text-ink-3">{{ plannedKm ? `von ${fmtNum(plannedKm)} km diese Woche` : 'km diese Woche' }}</span>
                <span v-if="eyebrow" class="inline-block max-w-[240px] -rotate-2 rounded-[10px] bg-accent px-3 py-1.5 text-[13px] font-black leading-tight tracking-[-0.01em] text-on-accent motion-reduce:rotate-0">{{ eyebrow }}</span>
            </div>
        </div>
        <div v-if="big.value" class="flex shrink-0 flex-col xl:pl-3">
            <span v-if="big.label" class="text-[11px] font-extrabold uppercase tracking-[0.08em] text-ink-3">{{ big.label }}</span>
            <span class="font-rounded text-[46px] font-black leading-[1.05] tracking-[-0.045em] text-ink max-xl:text-[38px]">{{ big.value }}</span>
            <span v-if="line" class="mt-1 whitespace-nowrap text-[14px] font-semibold text-ink-3">{{ line }}</span>
        </div>
        <div v-if="segments.length" class="min-w-[220px] flex-1" role="img" :aria-label="phasesLabel">
            <div class="flex gap-1">
                <div v-for="(seg, i) in segments" :key="i" class="min-w-0" :style="{ flex: Math.max(seg.days, 3) }">
                    <i class="block h-2.5 rounded-[5px]" :data-phase="seg.state"
                        :class="seg.state === 'done' ? 'bg-sport-easy' : seg.state === 'current' ? 'bg-accent' : 'bg-surface-3'" />
                    <span v-if="seg.days >= wide" class="mt-2 block truncate text-[12px] font-bold" :class="seg.state === 'current' ? 'text-ink' : 'text-ink-3'">{{ phaseLabels[seg.key] }}</span>
                </div>
            </div>
        </div>
        <div v-else class="flex-1" />
        <div class="shrink-0"><slot name="action" /></div>
    </section>
    <section v-else data-testid="bold-plan-card" class="overflow-hidden rounded-[26px] bg-surface">
        <button type="button" class="flex w-full items-center gap-4 p-[18px] text-left transition-colors active:bg-surface-2"
            :aria-expanded="open" aria-controls="plan-summary-more" @click="$emit('toggle')">
            <span class="flex h-[108px] w-[108px] shrink-0 items-center justify-center rounded-full" :style="{ background: ring }"
                role="img" :aria-label="plannedKm ? `Diese Woche ${fmtNum(runKm)} von ${fmtNum(plannedKm)} Kilometern gelaufen` : `Diese Woche ${fmtNum(runKm)} Kilometer gelaufen`">
                <span class="flex h-[84px] w-[84px] flex-col items-center justify-center rounded-full bg-surface">
                    <span class="font-rounded text-[28px] font-black leading-none tracking-[-0.05em] text-ink">{{ fmtNum(runKm) }}</span>
                    <span class="mt-0.5 whitespace-nowrap text-[12px] font-bold text-ink-3">{{ plannedKm ? `von ${fmtNum(plannedKm)} km` : 'km' }}</span>
                </span>
            </span>
            <span class="flex min-w-0 flex-1 flex-col gap-1.5">
                <span v-if="eyebrow" class="text-[11px] font-extrabold uppercase leading-[1.25] tracking-[0.08em] text-accent">{{ eyebrow }}</span>
                <span v-if="headline" class="text-[20px] font-black leading-[1.1] tracking-[-0.03em] text-ink">{{ headline }}</span>
                <span v-if="line" class="text-[14px] font-semibold leading-[1.3] text-ink-3">{{ line }}</span>
                <span v-if="segments.length" class="mt-1.5 flex gap-[3px]" role="img"
                    :aria-label="'Phasen: ' + segments.map(p => phaseLabels[p.key] + (p.state === 'done' ? ' geschafft' : p.state === 'current' ? ' läuft' : '')).join(', ')">
                    <i v-for="(seg, i) in segments" :key="i" class="block h-1.5 rounded-[3px]" :data-phase="seg.state"
                        :class="seg.state === 'done' ? 'bg-sport-easy' : seg.state === 'current' ? 'bg-accent' : 'bg-surface-3'" :style="{ flex: Math.max(seg.days, 3) }" />
                </span>
            </span>
        </button>
        <div v-if="open" id="plan-summary-more" class="border-t border-line px-[18px] pb-4 pt-3">
            <slot />
        </div>
    </section>
</template>
