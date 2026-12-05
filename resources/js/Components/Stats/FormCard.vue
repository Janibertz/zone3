<script setup>
import { computed } from 'vue';
import AppCard from '@/Components/UI/AppCard.vue';
import SectionHeader from '@/Components/UI/SectionHeader.vue';
import { fmtNum } from '@/Composables/useFormat';

/**
 * Form (Belastung) in Worten (seit 05.12.2026, Mockup „Form-Karte in
 * Worten“): oben ein Satz, darunter die Rechnung Fitness − Ermüdung = Form
 * mit Zahlen, die aufgehen, ein Pfeil an der Fitness gegen den Wert von vor
 * vier Wochen, und der Verlauf. Satz, Wort und Zahlen kommen fertig vom
 * Server (`load.card`, TrainingLoadService::card()); hier wird nur gezeichnet.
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

const card = computed(() => props.load.card);
const sign = computed(() => (card.value.form > 0 ? '+' : card.value.form < 0 ? '−' : ''));

const ARROW = {
    up:   { glyph: '↑', tone: 'text-success', label: 'gestiegen' },
    down: { glyph: '↓', tone: 'text-warn',    label: 'gesunken' },
    flat: { glyph: '→', tone: 'text-ink-3',   label: 'unverändert' },
};
const arrow = computed(() => ARROW[card.value.trend] ?? null);

/** So viele Tage zurück liegt der Vergleichswert der Fitness (TrainingLoadService::TREND_DAYS). */
const TREND_DAYS = 28;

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

    // Marke „vor vier Wochen“: der Tag, mit dem der Pfeil vergleicht.
    const markIndex = history.length - 1 - TREND_DAYS;

    return {
        ctlPath: smooth(history.map((d, i) => ({ x: toX(i), y: toY(d.ctl) }))),
        atlPath: smooth(history.map((d, i) => ({ x: toX(i), y: toY(d.atl) }))),
        markX: card.value.fitness_before !== null && markIndex >= 0 ? toX(markIndex) : null,
        W, H,
    };
});
</script>

<template>
    <section class="min-w-0">
        <SectionHeader title="Form">
            <template #action>
                <span class="rounded-full px-3 py-1.5 text-[13px] font-semibold" :class="TONE[card.tone] ?? TONE.gray">{{ card.word }}</span>
            </template>
        </SectionHeader>

        <AppCard>
            <p class="mb-3.5 text-[20px] font-extrabold leading-[1.25] tracking-[-0.02em] text-ink">{{ card.sentence }}</p>

            <!-- Die Rechnung steht da: Fitness − Ermüdung = Form. Je Kennzahl eine Farbe, wie in Health — dieselbe Farbe trägt die Linie im Verlauf darunter. -->
            <div class="grid max-w-md grid-cols-[1.25fr_26px_1fr_26px_0.95fr] items-start">
                <div class="min-w-0">
                    <p class="text-[15px] font-semibold text-fitness">Fitness</p>
                    <p class="font-rounded text-[28px] font-bold leading-8 tabular-nums text-ink">
                        {{ fmtNum(card.fitness, 0) }}
                        <span v-if="arrow" class="text-[20px]" :class="arrow.tone" :aria-label="arrow.label">{{ arrow.glyph }}</span>
                    </p>
                    <p v-if="card.fitness_before !== null" class="mt-0.5 whitespace-nowrap text-[12px] text-ink-3">vor 4 Wochen {{ fmtNum(card.fitness_before, 0) }}</p>
                </div>
                <span class="pr-2 pt-6 text-center text-[20px] text-ink-3" aria-hidden="true">−</span>
                <div class="min-w-0">
                    <p class="text-[15px] font-semibold text-warn">Ermüdung</p>
                    <p class="font-rounded text-[28px] font-bold leading-8 tabular-nums text-ink">{{ fmtNum(card.fatigue, 0) }}</p>
                    <p class="mt-0.5 whitespace-nowrap text-[12px] text-ink-3">letzte 7 Tage</p>
                </div>
                <span class="pr-2 pt-6 text-center text-[20px] text-ink-3" aria-hidden="true">=</span>
                <div class="min-w-0">
                    <p class="text-[15px] font-semibold text-form">Form</p>
                    <p class="font-rounded text-[28px] font-bold leading-8 tabular-nums text-ink">{{ sign }}{{ fmtNum(Math.abs(card.form), 0) }}</p>
                    <p v-if="card.form_word" class="mt-0.5 whitespace-nowrap text-[12px] text-ink-3">{{ card.form_word }}</p>
                </div>
            </div>

            <div v-if="chart" class="mt-3.5 overflow-hidden">
                <svg :viewBox="`0 0 ${chart.W} ${chart.H}`" class="w-full" preserveAspectRatio="none">
                    <line v-if="chart.markX !== null" :x1="chart.markX" y1="0" :x2="chart.markX" :y2="chart.H"
                        stroke="rgb(var(--z-border-strong))" stroke-width="1" stroke-dasharray="3 3" vector-effect="non-scaling-stroke" />
                    <path :d="chart.atlPath" fill="none" stroke="rgb(var(--z-warn))" stroke-width="1.5" stroke-linecap="round" opacity="0.85" />
                    <path :d="chart.ctlPath" fill="none" stroke="rgb(var(--z-fitness))" stroke-width="2" stroke-linecap="round" />
                </svg>
                <div class="flex items-center gap-3 pt-1.5">
                    <span class="flex items-center gap-1.5 text-[12px] text-ink-3">
                        <span class="inline-block h-0.5 w-4 rounded bg-fitness" /> Fitness
                    </span>
                    <span class="flex items-center gap-1.5 text-[12px] text-ink-3">
                        <span class="inline-block h-0.5 w-4 rounded bg-warn" /> Ermüdung
                    </span>
                    <span v-if="chart.markX !== null" class="ml-auto flex items-center gap-1.5 text-[12px] text-ink-3">
                        <span class="inline-block h-2.5 border-l border-dashed border-line-strong" /> vor 4 Wochen
                    </span>
                </div>
            </div>

            <p class="mt-3 text-[13px] leading-relaxed text-ink-3">
                Fitness ist dein Training der letzten sechs Wochen, Ermüdung das der letzten sieben Tage.
                Im Plus bist du erholt, im Minus steckst du im Training.
                Gehen und kurze Wege mit dem Rad zählen nicht mit.
            </p>
        </AppCard>
    </section>
</template>
