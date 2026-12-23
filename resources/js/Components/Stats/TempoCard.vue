<script setup>
import { computed, ref } from 'vue';
import { router } from '@inertiajs/vue3';
import AppCard from '@/Components/UI/AppCard.vue';
import AppButton from '@/Components/UI/AppButton.vue';
import SectionHeader from '@/Components/UI/SectionHeader.vue';
import { zoneRangeShort } from '@/Composables/usePaceZones';

/**
 * Tempo: die geltende Schwelle mit Herkunft, die Zonen daraus, Prognosen
 * und der Verlauf der gemessenen Schwelle. Stand bis 04.12.2026 als Modul
 * auf „Heute“, jetzt in der Statistik unter „Form“. Die Daten kommen aus
 * `AthleteInsights::form()['tempo']`.
 */
const props = defineProps({
    tempo: { type: Object, required: true },
});

const open = ref(false);

/** Die Schwelle aus dem VDOT; die gemessene nur, solange es keinen gibt. */
const shown = computed(() => props.tempo.display?.pace ?? props.tempo.measured);

const ZONE_DOT = { z1: 'bg-ink-3', z2: 'bg-success', z3: 'bg-brand', z4: 'bg-warn', z5: 'bg-danger' };

const syncing = ref(false);
function sync() {
    syncing.value = true;
    router.post('/strava/sync', {}, { onFinish: () => { syncing.value = false; } });
}

/** "d.m.Y" als Zeitstempel. */
function parseDMY(text) {
    const parts = String(text ?? '').split('.');
    if (parts.length !== 3) return null;
    return new Date(parseInt(parts[2]), parseInt(parts[1]) - 1, parseInt(parts[0])).getTime();
}

/** Verlauf der gemessenen Schwelle, erst ab einer Woche Daten. */
const chart = computed(() => {
    const history = props.tempo.history;
    if (!history || history.length < 2) return null;

    const first = parseDMY(history[0]?.date);
    const last  = parseDMY(history[history.length - 1]?.date);
    if (!first || !last) return null;
    if ((last - first) / (1000 * 60 * 60 * 24) < 7) return null;

    const W = 560, H = 120, padX = 6, padY = 10;
    const plotW = W - padX * 2;
    const plotH = H - padY * 2;

    const paces = history.map(h => h.pace);
    const min   = Math.min(...paces);
    const range = Math.max(...paces) - min || 0.5;

    const points = history.map((h, i) => ({
        x: padX + (i / (history.length - 1)) * plotW,
        // Schneller steht oben.
        y: padY + ((h.pace - min) / range) * plotH,
        pace: h.pace_formatted,
        date: String(h.date ?? '').slice(0, 6),
    }));

    const pathD = points.map((p, i) => {
        if (i === 0) return `M ${p.x} ${p.y}`;
        const prev = points[i - 1];
        const cpX = (prev.x + p.x) / 2;
        return `C ${cpX} ${prev.y}, ${cpX} ${p.y}, ${p.x} ${p.y}`;
    }).join(' ');

    return {
        points, pathD, W, H,
        fillD: pathD + ` L ${points[points.length - 1].x} ${H - padY} L ${padX} ${H - padY} Z`,
        fastest: history.reduce((a, b) => (b.pace < a.pace ? b : a)).pace_formatted,
    };
});
</script>

<template>
    <section class="min-w-0">
        <SectionHeader title="Tempo">
            <template #action>
                <AppButton v-if="tempo.can_sync" variant="plain" :loading="syncing" :disabled="tempo.calculating" @click="sync">
                    {{ syncing ? 'Sync…' : 'Sync' }}
                </AppButton>
            </template>
        </SectionHeader>

        <AppCard>
            <p class="text-[15px] font-semibold text-accent">Schwellenpace</p>
            <!--
                Die Schwelle aus dem VDOT, mit Herkunft (Befund N10, Jan
                03.11.2026): dieselbe Zahl, aus der Zonen und Tempoläufe
                rechnen. Die gemessene steht daneben, wenn sie abweicht.
            -->
            <p v-if="shown" class="mt-0.5 flex items-baseline gap-1.5">
                <span class="font-rounded text-[40px] font-bold leading-[44px] tabular-nums tracking-tight text-ink">{{ shown }}</span>
                <span class="text-[17px] font-semibold text-ink-3">/km</span>
            </p>
            <p v-else class="mt-1 text-xl font-bold text-ink-3">Noch nicht berechnet</p>
            <p class="mt-1 text-[13px] text-ink-3">
                <span v-if="tempo.calculating">Analyse läuft im Hintergrund…</span>
                <template v-else-if="tempo.display">
                    <span class="inline-block first-letter:uppercase">{{ tempo.display.label }}</span>
                    <span v-if="tempo.display.measured"> · gemessen {{ tempo.display.measured }}</span>
                </template>
                <span v-else-if="tempo.calculated_at">{{ tempo.calculated_at }} · letzte 20 Läufe</span>
                <span v-else>Wird aus deinen ersten Läufen berechnet</span>
            </p>

            <div v-if="tempo.zones" class="mt-4 grid grid-cols-5 gap-1.5">
                <div v-for="(zone, key) in tempo.zones" :key="key" class="rounded-field bg-surface-2 p-2 text-center">
                    <p class="flex items-center justify-center gap-1 text-[13px] font-semibold text-ink">
                        <span class="h-2 w-2 rounded-full" :class="ZONE_DOT[key]" />{{ key.toUpperCase() }}
                    </p>
                    <p class="mt-0.5 text-[12px] leading-tight tabular-nums text-ink-3">
                        <template v-if="zone.max_pace === '∞' || zone.min_pace === '0:00'">{{ zoneRangeShort(zone) }}</template>
                        <template v-else>{{ zone.min_pace }}<br><span class="opacity-70">{{ zone.max_pace }}</span></template>
                    </p>
                </div>
            </div>

            <button type="button" @click="open = !open"
                class="mt-4 flex items-center gap-1.5 text-[13px] font-semibold text-ink-2 transition-colors hover:text-ink active:opacity-60">
                <svg class="h-4 w-4 transition-transform duration-200 ease-in-out-strong" :class="open ? 'rotate-180' : ''" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.5" aria-hidden="true">
                    <path stroke-linecap="round" stroke-linejoin="round" d="m19.5 8.25-7.5 7.5-7.5-7.5" />
                </svg>
                {{ open ? 'Weniger' : 'Prognosen & Verlauf' }}
            </button>

            <div v-if="open">
                <!--
                    Woher die Schwelle kommt (Jan, 17.11.2026: Push „4:21",
                    hier 4:11 — ohne die Quellen nicht zu verstehen). Jede
                    Quelle mit der Schwelle, die aus ihr folgt; die schnellste gilt.
                -->
                <div v-if="tempo.display?.sources?.length" class="mt-4 rounded-field bg-surface-2 px-3 py-2.5">
                    <p class="text-[13px] font-semibold text-ink">Woher die Schwelle kommt</p>
                    <div v-for="s in tempo.display.sources" :key="s.key"
                        class="mt-2 flex items-baseline justify-between gap-3 text-[13px]">
                        <div class="min-w-0">
                            <p class="font-semibold" :class="s.used ? 'text-ink' : 'text-ink-2'">{{ s.name }}</p>
                            <p class="text-ink-3 first-letter:uppercase">{{ s.label }}</p>
                            <p v-if="s.note" class="italic text-ink-3">{{ s.note }}</p>
                        </div>
                        <p class="shrink-0 tabular-nums" :class="s.used ? 'font-semibold text-ink' : 'text-ink-3'">
                            {{ s.pace }}<span v-if="s.used" class="ml-1.5 rounded-full bg-accent px-1.5 py-0.5 text-[11px] font-semibold text-on-accent">gilt</span>
                        </p>
                    </div>
                    <p class="mt-2.5 text-[12px] leading-relaxed text-ink-3">
                        Es gilt die schnellste Schwelle aus deinen Läufen und Bestzeiten.
                        Die VO2max der Uhr zählt nur, solange es keine Messung gibt
                        und deine Läufe nicht deutlich weniger zeigen.
                        Danach richten sich Zonen, Prognosen und dein Plan.
                    </p>
                </div>

                <!--
                    Immer zwei Spalten: die Karte ist auch am Desktop oft nur
                    ~400 px breit, und vier Spalten ließen „Halbmarathon“ und
                    „1:33:22“ aus dem Kasten laufen (Jan, 03.11.2026).
                -->
                <div v-if="tempo.predictions" class="mt-4 grid grid-cols-2 gap-2">
                    <div v-for="(pred, key) in tempo.predictions" :key="key" class="min-w-0 rounded-field bg-surface-2 px-3 py-2.5">
                        <p class="truncate text-[13px] text-ink-3">{{ pred.label }}</p>
                        <p class="mt-0.5 font-rounded text-[22px] font-bold tabular-nums text-ink">{{ pred.total_time }}</p>
                        <p class="text-[13px] tabular-nums text-ink-3">{{ pred.pace }} /km</p>
                    </div>
                </div>

                <div v-if="chart" class="mt-4">
                    <div class="w-full overflow-hidden rounded-field bg-surface-2" style="aspect-ratio: 560 / 120;">
                        <svg :viewBox="`0 0 ${chart.W} ${chart.H}`" class="h-full w-full" preserveAspectRatio="none">
                            <path :d="chart.fillD" fill="rgb(var(--z-accent) / 0.12)" />
                            <path :d="chart.pathD" fill="none" stroke="rgb(var(--z-accent))" stroke-width="2" stroke-linecap="round" />
                        </svg>
                    </div>
                    <!--
                        Beschriftung als Text statt im SVG: das SVG wird gestreckt,
                        Schrift darin landete bei 6 px (Jan, 03.11.2026).
                    -->
                    <div class="mt-2 grid grid-cols-3 text-[13px] tabular-nums">
                        <p class="text-ink-3">{{ chart.points[0].date }}<br><span class="font-semibold text-ink">{{ chart.points[0].pace }}</span></p>
                        <p class="text-center text-ink-3">Schnellste<br><span class="font-semibold text-ink">{{ chart.fastest }}</span></p>
                        <p class="text-right text-ink-3">{{ chart.points[chart.points.length - 1].date }}<br><span class="font-semibold text-ink">{{ chart.points[chart.points.length - 1].pace }}</span></p>
                    </div>
                    <p class="mt-1.5 text-center text-[12px] text-ink-3">Gemessene Schwelle · oben = schneller</p>
                </div>
                <p v-else-if="tempo.measured" class="mt-3 text-[13px] text-ink-3">
                    Der Verlauf erscheint, sobald Daten über mehr als 7 Tage vorliegen.
                </p>
            </div>
        </AppCard>
    </section>
</template>
