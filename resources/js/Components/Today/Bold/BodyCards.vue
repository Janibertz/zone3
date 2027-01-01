<script setup>
/**
 * Körper auf „Heute“ im mutigen Design (Telefon, Board „Heute · weiter
 * unten“, Jan 23.12.2026): vorn eine Karte mit Ring für die Readiness
 * („Bereit“), dahinter die Werte als schmale Karten zum Wischen. Dieselben
 * Kacheln und dieselben Ziele wie `BodyRow` (Tagesform öffnet den Check-in,
 * alles andere den Verlauf); gerechnet wird in useRecoveryGauges.js.
 */
import { computed } from 'vue';
import { useNewNav } from '@/Composables/useNewNav';
import { router } from '@inertiajs/vue3';
import { garminGauges, wellbeingGauges, tagesformTile } from '@/Composables/useRecoveryGauges.js';

const props = defineProps({
    /** { readiness, wellbeing, metrics } aus `AthleteInsights::body()` */
    body: { type: Object, required: true },
    /** Vorschau ab `lg` (Board „Desktop · Heute“): eine Reihe über die ganze Breite. */
    desk: { type: Boolean, default: false },
});

/** Am Desktop trägt jede Kennzahl ihre Farbe auf dem Label (Board). */
const DESK_LABELS = {
    hrv: 'text-sport-swim-ink', sleep: 'text-sport-bike-ink', resting_hr: 'text-sport-interval-ink',
    body_battery: 'text-sport-easy-ink', recovery: 'text-sport-easy-ink', vo2max: 'text-sport-race-ink', tagesform: 'text-accent',
};
const emit = defineEmits(['tagesform']);

/** Farbe je Stufe: Ring (CSS-Variable) und Schrift. */
const TONES = {
    danger:  { ring: '--z-danger', text: 'text-danger' },
    warn:    { ring: '--z-warn', text: 'text-warn' },
    sky:     { ring: '--z-race', text: 'text-sport-race-ink' },
    success: { ring: '--z-easy', text: 'text-sport-easy-ink' },
    accent:  { ring: '--z-accent', text: 'text-accent' },
};
/** Ein kurzer Satz je Stufe der Readiness (`ReadinessService::LEVELS`). */
const SENTENCES = {
    poor: 'Schlecht. Heute Ruhe.',
    low: 'Niedrig. Nur locker.',
    moderate: 'Mäßig. Wie geplant.',
    high: 'Hoch. Gib Gas.',
    prime: 'Optimal. Gib Gas.',
};

const ready = computed(() => {
    const r = props.body.readiness;
    if (!r) return null;
    const tone = TONES[r.tone] ?? TONES.success;
    return {
        score: r.score,
        text: tone.text,
        sentence: SENTENCES[r.level] ?? `${r.label}.`,
        ring: `conic-gradient(rgb(var(${tone.ring})) 0 ${r.score}%, rgb(var(--z-border)) ${r.score}% 100%)`,
    };
});

const watch = computed(() => props.body.metrics?.latest ?? null);

function card(tile, opens) {
    let value = tile.display;
    let sub = tile.status?.text ?? tile.hint ?? null;
    // Schlaf: die Dauer ist die große Zahl, der Schlafwert steht darunter.
    if (tile.key === 'sleep' && tile.hint?.endsWith(' h Schlaf')) {
        value = tile.hint.replace(' h Schlaf', '');
        sub = `Wert ${tile.display}`;
    } else if (['Ausbalanciert', 'Normal'].includes(sub)) {
        sub = 'im Bereich';
    }
    const tone = tile.status?.tone;
    return {
        key: tile.key,
        label: tile.label,
        value,
        unit: tile.unit === '%' ? '%' : (props.desk && ['ms', 'bpm'].includes(tile.unit) ? tile.unit : (props.desk && tile.key === 'sleep' && value !== tile.display ? 'h' : null)),
        sub,
        opens,
        labelClass: tone === 'success' ? TONES.success.text : tone === 'warn' ? TONES.warn.text : tone === 'danger' ? TONES.danger.text : 'text-ink-3',
        subClass: tone === 'accent' ? 'text-accent' : 'text-ink-3',
    };
}

const cards = computed(() => (watch.value
    ? [card(tagesformTile(props.body.wellbeing), 'tagesform'), ...garminGauges(props.body.metrics).map((t) => card(t, 'history'))]
    : wellbeingGauges(props.body.wellbeing).map((t) => card(t, 'tagesform'))));

const preview = useNewNav();

function open(target) {
    if (target === 'tagesform') emit('tagesform');
    // Navigation, Teil 1 (Vorschau): die Erholung gehört zu Heute (`von=heute`).
    else router.visit(route('statistics.index', preview.value ? { tab: 'erholung', von: 'heute' } : { tab: 'erholung' }));
}
</script>

<template>
    <section v-if="desk && (ready || cards.length)" aria-label="Körper" data-testid="bold-body-desk" class="flex min-w-0 gap-[18px]">
        <button v-if="ready" type="button" data-testid="bold-ready"
            class="flex min-w-0 flex-[1.6] items-center gap-[18px] rounded-[28px] bg-surface p-[22px] text-left transition active:scale-[0.99] xl:flex-[1.9]"
            :aria-label="`Readiness ${ready.score}: ${ready.sentence}`" @click="open('history')">
            <span class="flex h-[92px] w-[92px] shrink-0 items-center justify-center rounded-full xl:h-[100px] xl:w-[100px]" :style="{ background: ready.ring }">
                <span class="flex h-[64px] w-[64px] items-center justify-center rounded-full bg-surface text-[30px] font-black tracking-[-0.04em] text-ink xl:h-[72px] xl:w-[72px]">{{ ready.score }}</span>
            </span>
            <span class="min-w-0">
                <span class="block text-[11px] font-extrabold uppercase tracking-[0.08em]" :class="ready.text">Bereit</span>
                <span class="mt-1 block text-[24px] font-black leading-[1.1] tracking-[-0.03em] text-ink max-xl:text-[20px]">{{ ready.sentence }}</span>
                <span class="mt-1.5 block text-[13px] font-bold text-ink-3">Aus Schlaf, HRV, Ruhepuls und Belastung</span>
            </span>
        </button>
        <button v-for="(c, i) in cards" :key="c.key" type="button"
            class="min-w-0 flex-1 rounded-[28px] bg-surface p-[22px] text-left transition active:scale-[0.99]"
            :class="i >= 5 ? 'hidden 2xl:block' : (i >= 4 ? 'hidden xl:block' : (i >= 3 && ready ? 'max-[1150px]:hidden' : ''))"
            @click="open(c.opens)">
            <span class="block truncate text-[11px] font-extrabold uppercase tracking-[0.08em]" :class="DESK_LABELS[c.key] ?? 'text-ink-3'">{{ c.label }}</span>
            <span class="mt-3 block whitespace-nowrap text-[44px] font-black leading-none tracking-[-0.04em] text-ink max-xl:text-[36px]">{{ c.value }}<span v-if="c.unit" class="ml-1.5 text-[14px] font-extrabold tracking-normal text-ink-3">{{ c.unit }}</span></span>
            <span class="mt-2 block truncate text-[13px] font-bold" :class="c.subClass">{{ c.sub ?? '\u00A0' }}</span>
        </button>
    </section>

    <section v-else-if="ready || cards.length" aria-label="Körper" data-testid="bold-body" class="min-w-0">
        <div class="no-scrollbar -mx-4 flex snap-x snap-mandatory scroll-px-4 gap-2.5 overflow-x-auto px-4">
            <button v-if="ready" type="button" data-testid="bold-ready"
                class="flex w-[206px] shrink-0 snap-start items-center gap-3 rounded-[22px] bg-surface p-3.5 text-left transition active:scale-[0.98]"
                :aria-label="`Readiness ${ready.score}: ${ready.sentence}`" @click="open('history')">
                <span class="flex h-16 w-16 shrink-0 items-center justify-center rounded-full" :style="{ background: ready.ring }">
                    <span class="flex h-12 w-12 items-center justify-center rounded-full bg-surface font-rounded text-[20px] font-black tracking-[-0.03em] text-ink">{{ ready.score }}</span>
                </span>
                <span class="min-w-0">
                    <span class="block text-[11px] font-extrabold uppercase tracking-[0.08em]" :class="ready.text">Bereit</span>
                    <span class="block text-[15px] font-extrabold leading-[1.2] text-ink">{{ ready.sentence }}</span>
                </span>
            </button>
            <button v-for="c in cards" :key="c.key" type="button"
                class="w-[112px] shrink-0 snap-start rounded-[22px] bg-surface p-3.5 text-left transition active:scale-[0.98]"
                @click="open(c.opens)">
                <span class="block truncate text-[11px] font-extrabold uppercase tracking-[0.08em]" :class="c.labelClass">{{ c.label }}</span>
                <span class="mt-1.5 block whitespace-nowrap font-rounded text-[28px] font-black leading-[1.1] tracking-[-0.03em] text-ink">{{ c.value }}<span v-if="c.unit" class="ml-0.5 text-[13px] font-extrabold">{{ c.unit }}</span></span>
                <span class="mt-1 block truncate text-[12px] font-bold" :class="c.subClass">{{ c.sub ?? '\u00A0' }}</span>
            </button>
        </div>
    </section>

    <!-- Ohne Uhr und ohne Eintrag: eine Zeile, die fragt. -->
    <section v-else aria-label="Tagesform" data-testid="bold-body" class="flex items-center justify-between gap-4 rounded-[22px] bg-surface p-3.5">
        <p class="min-w-0 text-[15px] font-semibold leading-[1.3] text-ink-3">
            <span class="font-extrabold text-ink">Wie geht’s dir?</span> Tagesform, 30 s
        </p>
        <button type="button" aria-label="Tagesform eintragen" class="inline-flex h-11 shrink-0 items-center rounded-full bg-accent px-4 text-[15px] font-black text-on-accent transition active:scale-95"
            @click="emit('tagesform')">Eintragen</button>
    </section>
</template>
