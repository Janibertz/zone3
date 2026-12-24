<script setup>
/**
 * Mutiges Design, Paket 6: „Form“ der Statistik am Telefon.
 * Die Form als Rechnung auf einer Farbfläche, die Schwelle mit Zonenband,
 * die Prognosen als Karten; die Distanz des Ziels ist blau.
 * Zahlen und Sätze kommen fertig aus `AthleteInsights::form()`.
 */
import { computed, ref } from 'vue';
import { router } from '@inertiajs/vue3';
import { zoneRangeShort } from '@/Composables/usePaceZones';

const props = defineProps({
    load:  { type: Object, default: null },
    tempo: { type: Object, required: true },
});

const card = computed(() => props.load?.card ?? null);
const sign = computed(() => (card.value?.form > 0 ? '+' : card.value?.form < 0 ? '−' : ''));
const ARROW = { up: '↑', down: '↓', flat: '→' };

/** So viele Tage zurück liegt der Vergleichswert der Fitness (TrainingLoadService::TREND_DAYS). */
const TREND_DAYS = 28;

/** Die Fitness als eine dunkle Linie, gestrichelt der Tag vor vier Wochen. */
const chart = computed(() => {
    const history = props.load?.history;
    if (!history || history.length < 5) return null;

    const W = 330, H = 90, pad = 6;
    const values = history.map(d => d.ctl);
    const min = Math.min(...values);
    const range = Math.max(...values) - min || 1;

    const x = (i) => pad + (i / (history.length - 1)) * (W - pad * 2);
    const y = (v) => pad + (H - pad * 2) * (1 - (v - min) / range);

    const mark = history.length - 1 - TREND_DAYS;

    return {
        W, H,
        path: history.map((d, i) => `${i ? 'L' : 'M'}${x(i).toFixed(1)},${y(d.ctl).toFixed(1)}`).join(' '),
        markX: card.value?.fitness_before != null && mark >= 0 ? x(mark) : null,
    };
});

/* ── Schwelle ───────────────────────────────────────────────────── */

const shown = computed(() => props.tempo.display?.pace ?? props.tempo.measured);

const ZONE = {
    z1: 'bg-[#8E8E93] text-[#0B0B12]', z2: 'bg-[#34C759] text-[#0B0B12]', z3: 'bg-brand text-white',
    z4: 'bg-[#FF9F0A] text-[#0B0B12]', z5: 'bg-[#FF453A] text-[#0B0B12]',
};
const pickedZone = ref(null);
const zoneText = computed(() => {
    const zone = props.tempo.zones?.[pickedZone.value];
    if (!zone) return null;

    return zone.max_pace === '∞' || zone.min_pace === '0:00' ? zoneRangeShort(zone) : `${zone.min_pace} bis ${zone.max_pace} /km`;
});

const open = ref(false);
const syncing = ref(false);
function sync() {
    syncing.value = true;
    router.post('/strava/sync', {}, { onFinish: () => { syncing.value = false; } });
}

const history = computed(() => {
    const list = props.tempo.history ?? [];
    if (list.length < 2) return null;

    return {
        first: list[0],
        last: list[list.length - 1],
        fastest: list.reduce((a, b) => (b.pace < a.pace ? b : a)),
    };
});
</script>

<template>
    <div data-testid="bold-stats-form" class="flex flex-col gap-4">
        <section v-if="card" class="rounded-[28px] bg-sport-long px-5 py-[18px] text-[#0B0B12]">
            <div class="flex items-center justify-between gap-3">
                <h2 class="whitespace-nowrap text-[12px] font-extrabold uppercase tracking-[0.08em]">Deine Form</h2>
                <span class="rounded-full bg-[#0B0B12] px-2.5 py-1.5 whitespace-nowrap text-[13px] font-black leading-none text-sport-long max-[359px]:text-[11px]">{{ card.word }}</span>
            </div>

            <div v-if="card.fitness !== null && card.fitness !== undefined" class="mt-2.5 flex items-end gap-3 max-[359px]:gap-1.5">
                <p>
                    <span class="block font-rounded text-[44px] font-black leading-[0.9] tracking-[-0.05em] max-[359px]:text-[30px]">{{ card.fitness }}</span>
                    <span class="mt-1 block whitespace-nowrap text-[12px] font-extrabold">Fitness<template v-if="ARROW[card.trend]"> {{ ARROW[card.trend] }}</template></span>
                </p>
                <span class="pb-5 font-rounded text-[30px] font-black leading-none max-[359px]:text-[22px]" aria-hidden="true">−</span>
                <p>
                    <span class="block font-rounded text-[44px] font-black leading-[0.9] tracking-[-0.05em] max-[359px]:text-[30px]">{{ card.fatigue }}</span>
                    <span class="mt-1 block text-[12px] font-extrabold">Ermüdung</span>
                </p>
                <span class="pb-5 font-rounded text-[30px] font-black leading-none max-[359px]:text-[22px]" aria-hidden="true">=</span>
                <p>
                    <span class="block whitespace-nowrap font-rounded text-[72px] font-black leading-[0.9] tracking-[-0.05em] max-[359px]:text-[46px]">{{ sign }}{{ Math.abs(card.form) }}</span>
                    <span class="mt-1 block text-[12px] font-extrabold">Form</span>
                </p>
            </div>

            <p class="mt-3 text-[16px] font-extrabold leading-[1.3]">{{ card.sentence }}</p>

            <template v-if="chart">
                <svg :viewBox="`0 0 ${chart.W} ${chart.H}`" class="mt-2.5 h-20 w-full" preserveAspectRatio="none" aria-hidden="true">
                    <path :d="chart.path" fill="none" stroke="#0B0B12" stroke-width="4" stroke-linecap="round" stroke-linejoin="round" vector-effect="non-scaling-stroke" />
                    <path v-if="chart.markX !== null" :d="`M${chart.markX} 0V${chart.H}`" stroke="#0B0B12" stroke-width="2" stroke-dasharray="4 5" vector-effect="non-scaling-stroke" />
                </svg>
                <p v-if="card.fitness_before != null" class="text-[12px] font-extrabold">Vor vier Wochen: Fitness {{ card.fitness_before }}</p>
            </template>
        </section>

        <!-- „Locker und hart“ steht wie am Desktop zwischen Form und Schwelle. -->
        <slot name="intensity" />

        <section class="rounded-[26px] bg-surface p-4">
            <div class="flex items-center justify-between gap-3">
                <h2 class="text-[11px] font-extrabold uppercase tracking-[0.08em] text-ink-3">Schwelle</h2>
                <button v-if="tempo.can_sync" type="button" :disabled="syncing || tempo.calculating"
                    class="-my-2 flex h-11 items-center text-[13px] font-extrabold text-accent active:opacity-60 disabled:opacity-50" @click="sync">
                    {{ syncing ? 'Sync…' : 'Sync' }}
                </button>
            </div>
            <p v-if="shown" class="mt-1.5 flex items-end gap-2 text-ink">
                <span class="font-rounded text-[56px] font-black leading-[0.9] tracking-[-0.05em]">{{ shown }}</span>
                <span class="pb-1.5 text-[16px] font-black">/km</span>
            </p>
            <p v-else class="mt-1.5 text-[22px] font-black tracking-[-0.03em] text-ink-3">Noch nicht berechnet</p>
            <p class="mt-1 text-[13px] font-bold text-ink-3">
                <span v-if="tempo.calculating">Analyse läuft im Hintergrund…</span>
                <template v-else-if="tempo.display">
                    <span class="inline-block first-letter:uppercase">{{ tempo.display.label }}</span>
                    <span v-if="tempo.display.measured"> · gemessen {{ tempo.display.measured }}</span>
                </template>
                <span v-else-if="tempo.calculated_at">{{ tempo.calculated_at }} · letzte 20 Läufe</span>
                <span v-else>Wird aus deinen ersten Läufen berechnet</span>
            </p>

            <template v-if="tempo.zones">
                <div class="mt-3 flex h-[30px] overflow-hidden rounded-[10px] text-[11px] font-black">
                    <button v-for="(zone, key) in tempo.zones" :key="key" type="button" :aria-pressed="pickedZone === key"
                        :aria-label="`Zone ${String(key).slice(1)}`"
                        class="flex flex-1 items-center justify-center transition-opacity" :class="[ZONE[key], pickedZone && pickedZone !== key ? 'opacity-40' : '']"
                        @click="pickedZone = pickedZone === key ? null : key">{{ String(key).toUpperCase() }}</button>
                </div>
                <p v-if="zoneText" class="mt-2 text-[13px] font-extrabold text-ink" data-testid="bold-zone-range">{{ pickedZone.toUpperCase() }} · {{ zoneText }}</p>
            </template>

            <template v-if="tempo.display?.sources?.length || history">
                <button type="button" class="mt-2 flex h-11 items-center gap-1.5 text-[13px] font-extrabold text-ink-2 active:opacity-60" :aria-expanded="open" @click="open = !open">
                    <svg class="h-4 w-4 transition-transform duration-200 ease-in-out-strong" :class="open ? 'rotate-180' : ''" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="3" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M6 9l6 6 6-6" /></svg>
                    {{ open ? 'Weniger' : 'Woher die Schwelle kommt' }}
                </button>
                <div v-if="open" class="flex flex-col gap-2.5">
                    <div v-for="s in tempo.display?.sources ?? []" :key="s.key" class="flex items-baseline justify-between gap-3 text-[13px]">
                        <div class="min-w-0">
                            <p class="font-extrabold" :class="s.used ? 'text-ink' : 'text-ink-2'">{{ s.name }}</p>
                            <p class="text-ink-3 first-letter:uppercase">{{ s.label }}</p>
                            <p v-if="s.note" class="italic text-ink-3">{{ s.note }}</p>
                        </div>
                        <p class="shrink-0 whitespace-nowrap tabular-nums" :class="s.used ? 'font-extrabold text-ink' : 'text-ink-3'">
                            {{ s.pace }}<span v-if="s.used" class="ml-1.5 rounded-full bg-accent px-1.5 py-0.5 text-[11px] font-extrabold text-on-accent">gilt</span>
                        </p>
                    </div>
                    <p v-if="tempo.display?.sources?.length" class="text-[12px] leading-relaxed text-ink-3">
                        Es gilt die schnellste Schwelle aus deinen Läufen und Bestzeiten.
                        Die VO2max der Uhr zählt nur, solange es keine Messung gibt
                        und deine Läufe nicht deutlich weniger zeigen.
                    </p>
                    <div v-if="history" class="grid grid-cols-3 text-[13px] tabular-nums">
                        <p class="text-ink-3">{{ String(history.first.date ?? '').slice(0, 6) }}<br><span class="font-extrabold text-ink">{{ history.first.pace_formatted }}</span></p>
                        <p class="text-center text-ink-3">Schnellste<br><span class="font-extrabold text-ink">{{ history.fastest.pace_formatted }}</span></p>
                        <p class="text-right text-ink-3">{{ String(history.last.date ?? '').slice(0, 6) }}<br><span class="font-extrabold text-ink">{{ history.last.pace_formatted }}</span></p>
                    </div>
                </div>
            </template>
        </section>

        <template v-if="tempo.predictions">
            <h2 class="text-[22px] font-black tracking-[-0.03em] text-ink">Prognosen</h2>
            <div class="grid grid-cols-2 gap-2.5">
                <div v-for="(pred, key) in tempo.predictions" :key="key" class="min-w-0 rounded-[22px] p-3.5"
                    :class="key === tempo.goal_key ? 'bg-sport-race text-white' : 'bg-surface text-ink'">
                    <p class="text-[11px] font-extrabold uppercase leading-tight tracking-[0.06em]" :class="key === tempo.goal_key ? '' : 'text-ink-3'">
                        {{ pred.label }}<template v-if="key === tempo.goal_key"> · dein Ziel</template>
                    </p>
                    <p class="mt-1.5 whitespace-nowrap font-rounded text-[32px] font-black leading-none tracking-[-0.04em] max-[359px]:text-[26px]">{{ pred.total_time }}</p>
                </div>
            </div>
        </template>
    </div>
</template>
