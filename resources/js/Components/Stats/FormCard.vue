<script setup>
import { computed } from 'vue';
import AppCard from '@/Components/UI/AppCard.vue';
import SectionHeader from '@/Components/UI/SectionHeader.vue';
import { fmtNum } from '@/Composables/useFormat';

/**
 * Form (Belastung): Fitness, Ermüdung und ihre Differenz, mit dem Verlauf
 * der letzten Wochen. Stand bis 04.12.2026 als Modul auf „Heute“, jetzt in
 * der Statistik unter „Form“.
 */
const props = defineProps({
    load: { type: Object, required: true },
});

const TONE = {
    red:    'bg-danger-soft text-danger-ink',
    orange: 'bg-warn-soft text-warn-ink',
    green:  'bg-success-soft text-success-ink',
    blue:   'bg-info-soft text-info-ink',
    gray:   'bg-surface-2 text-ink-2',
};

const sign = computed(() => (props.load.tsb > 0 ? '+' : props.load.tsb < 0 ? '−' : ''));

/** Fitness und Ermüdung als zwei Linien über die letzten 60 Tage. */
const chart = computed(() => {
    const history = props.load?.history;
    if (!history || history.length < 5) return null;

    const W = 560, H = 80, padX = 4, padY = 6;
    const plotW = W - padX * 2;
    const plotH = H - padY * 2;

    const maxVal = Math.max(...history.map(d => Math.max(d.ctl, d.atl)), 1);

    const toX = (i) => padX + (i / (history.length - 1)) * plotW;
    const toY = (v) => padY + plotH - (v / maxVal) * plotH;

    const smooth = (pts) => pts.map((p, i) => {
        if (i === 0) return `M ${p.x} ${p.y}`;
        const prev = pts[i - 1];
        const cpX = (prev.x + p.x) / 2;
        return `C ${cpX} ${prev.y}, ${cpX} ${p.y}, ${p.x} ${p.y}`;
    }).join(' ');

    return {
        ctlPath: smooth(history.map((d, i) => ({ x: toX(i), y: toY(d.ctl) }))),
        atlPath: smooth(history.map((d, i) => ({ x: toX(i), y: toY(d.atl) }))),
        W, H,
    };
});
</script>

<template>
    <section class="min-w-0">
        <SectionHeader title="Form">
            <template #action>
                <span class="rounded-full px-3 py-1.5 text-[13px] font-semibold" :class="TONE[load.form_color] ?? TONE.gray">{{ load.form_label }}</span>
            </template>
        </SectionHeader>

        <AppCard>
            <!-- Je Kennzahl eine Farbe, wie in Health — dieselbe Farbe trägt die Linie im Verlauf darunter. -->
            <div class="grid grid-cols-3 gap-4">
                <div>
                    <p class="text-[15px] font-semibold text-fitness">Fitness</p>
                    <p class="font-rounded text-[28px] font-bold leading-8 tabular-nums text-ink">{{ fmtNum(load.ctl, 0) }}</p>
                </div>
                <div>
                    <p class="text-[15px] font-semibold text-warn">Ermüdung</p>
                    <p class="font-rounded text-[28px] font-bold leading-8 tabular-nums text-ink">{{ fmtNum(load.atl, 0) }}</p>
                </div>
                <div>
                    <p class="text-[15px] font-semibold text-form">Form</p>
                    <p class="font-rounded text-[28px] font-bold leading-8 tabular-nums text-ink">{{ sign }}{{ fmtNum(Math.abs(load.tsb), 0) }}</p>
                </div>
            </div>

            <div v-if="chart" class="mt-4 overflow-hidden">
                <svg :viewBox="`0 0 ${chart.W} ${chart.H}`" class="w-full" preserveAspectRatio="none">
                    <path :d="chart.atlPath" fill="none" stroke="rgb(var(--z-warn))" stroke-width="1.5" stroke-linecap="round" opacity="0.85" />
                    <path :d="chart.ctlPath" fill="none" stroke="rgb(var(--z-fitness))" stroke-width="2" stroke-linecap="round" />
                </svg>
                <div class="flex items-center gap-3 px-1 pb-2 pt-1.5">
                    <span class="flex items-center gap-1.5 text-[12px] text-ink-3">
                        <span class="inline-block h-0.5 w-4 rounded bg-fitness" /> Fitness
                    </span>
                    <span class="flex items-center gap-1.5 text-[12px] text-ink-3">
                        <span class="inline-block h-0.5 w-4 rounded bg-warn" /> Ermüdung
                    </span>
                </div>
            </div>

            <p v-if="load.enough_data === false" class="mt-3 text-[13px] leading-relaxed text-ink-3">
                Die Form ist ein Schnitt über sechs Wochen. Nach etwa vier Wochen mit Läufen sagt sie etwas aus.
            </p>
            <p v-else class="mt-3 text-[13px] leading-relaxed text-ink-3">
                Form ist Fitness minus Ermüdung. −10 bis +5 heißt wettkampfbereit,
                darunter steckst du in einem Trainingsblock.
            </p>
        </AppCard>
    </section>
</template>
