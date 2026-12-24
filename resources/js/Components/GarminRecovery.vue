<script setup>
import AppCard from '@/Components/UI/AppCard.vue';
import SectionHeader from '@/Components/UI/SectionHeader.vue';
import RecoveryChart from '@/Components/RecoveryChart.vue';
import { SLEEP_SCORE_ZONES, TONE_COLOR } from '@/Composables/useRecoveryGauges.js';
import { useRecoveryCharts } from '@/Composables/useRecoveryCharts.js';

const props = defineProps({
    metrics:    { type: Object,  default: null },     // { latest, series: [...] } bis zu 60 Tage
    activities: { type: Array,   default: () => [] }, // Erholungsaktivitäten (letzte 60 Tage)
});

const { C, rangeDays, RANGES, fmtDM, days, daysWithData, hasData, hrvChart, rhrChart, sleepChart, bbChart, weeklyKm, rawOpen, dateSpan, nf }
    = useRecoveryCharts(props);
</script>

<template>
    <section v-if="metrics">
        <!-- Kein „Aktualisieren“ mehr: die Werte schickt Garmin von selbst,
             sobald die Uhr synchronisiert. Der Knopf rief den alten Login ab. -->
        <SectionHeader title="Erholung" />

        <AppCard v-if="!hasData">
            <p class="text-[15px] text-ink-3">
                Noch keine Garmin-Daten. Sie kommen von selbst, sobald deine Uhr mit Garmin Connect synchronisiert.
            </p>
        </AppCard>

        <div v-else class="space-y-4">

            <!-- Zeitraum -->
            <div class="flex items-center justify-between gap-3">
                <p class="text-[13px] text-ink-3">{{ dateSpan }} · {{ daysWithData }} Tage mit Werten</p>
                <div class="flex gap-1 rounded-full bg-surface-2 p-1">
                    <button v-for="r in RANGES" :key="r" @click="rangeDays = r"
                        class="rounded-full px-3 py-1.5 text-[13px] font-semibold transition"
                        :class="rangeDays === r ? 'bg-surface text-ink shadow-card' : 'text-ink-3 hover:text-ink-2'">
                        {{ r }} Tage
                    </button>
                </div>
            </div>

            <!-- HRV -->
            <AppCard v-if="hrvChart" title="HRV"
                :subtitle="hrvChart.band ? 'Das grüne Band ist dein Normalbereich. Tippe auf einen Tag für seinen Wert.' : 'Tippe auf einen Tag für seinen Wert.'">
                <RecoveryChart :points="hrvChart.points" :summary="hrvChart.summary" :band="hrvChart.band" unit="ms" :color="C.hrv" />
            </AppCard>

            <!-- Ruhepuls -->
            <AppCard v-if="rhrChart" title="Ruhepuls"
                subtitle="Steigt er über mehrere Tage, steckt oft Belastung, zu wenig Schlaf oder ein Infekt dahinter.">
                <RecoveryChart :points="rhrChart.points" :summary="rhrChart.summary" unit="bpm" :color="C.rhr" />
            </AppCard>

            <!-- Schlaf + Body Battery nebeneinander ab lg -->
            <div class="grid grid-cols-1 gap-4 lg:grid-cols-2">
                <AppCard v-if="sleepChart" :title="sleepChart.score ? 'Schlafwert' : 'Schlaf'"
                    :subtitle="sleepChart.score ? 'Jede Säule in der Farbe ihrer Stufe.' : 'Rot markiert sind Nächte unter 6 Stunden.'">
                    <RecoveryChart v-if="sleepChart.score" kind="bar" :points="sleepChart.points" :summary="sleepChart.summary" :min="0" :max="100" />
                    <RecoveryChart v-else kind="bar" :points="sleepChart.points" :summary="sleepChart.summary" unit="h"
                        :min="0" :reference="{ value: 7, label: '7 h' }"
                        :format="v => v.toLocaleString('de-DE', { maximumFractionDigits: 1 })" />
                    <div v-if="sleepChart.score" class="mt-3 flex flex-wrap gap-x-4 gap-y-1.5 text-[13px] text-ink-3">
                        <span v-for="z in SLEEP_SCORE_ZONES" :key="z.label" class="flex items-center gap-1.5">
                            <i class="inline-block h-2.5 w-2.5 rounded-full" :style="{ background: TONE_COLOR[z.tone] }" />
                            {{ z.label }}{{ z.from ? ` ab ${z.from}` : ` unter ${z.to}` }}
                        </span>
                    </div>
                </AppCard>

                <AppCard v-if="bbChart" title="Body Battery"
                    subtitle="Jede Säule reicht vom Tiefst- zum Höchstwert des Tages. Rot: nicht über 50 gekommen.">
                    <RecoveryChart kind="range" :points="bbChart.points" :summary="bbChart.summary" :min="0" :max="100"
                        :reference="{ value: 50 }" />
                </AppCard>
            </div>

            <!-- Kilometer pro Woche -->
            <AppCard v-if="weeklyKm" title="Kilometer pro Kalenderwoche"
                subtitle="Die blasse Säule ist die laufende, noch unvollständige Woche.">
                <RecoveryChart kind="bar" :points="weeklyKm.points" :summary="weeklyKm.summary" unit="km"
                    :format="v => v.toLocaleString('de-DE', { maximumFractionDigits: 1 })" />
            </AppCard>

            <!-- Rohdaten -->
            <AppCard>
                <button class="flex items-center gap-1.5 text-[13px] font-semibold text-ink-2 transition-colors hover:text-ink"
                    @click="rawOpen = !rawOpen">
                    <svg class="h-4 w-4 transition-transform duration-200 ease-in-out-strong" :class="rawOpen ? 'rotate-180' : ''" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.5">
                        <path stroke-linecap="round" stroke-linejoin="round" d="m19.5 8.25-7.5 7.5-7.5-7.5" />
                    </svg>
                    Rohdaten
                </button>
                <p class="mt-1 text-[13px] text-ink-3">„–" bedeutet keine Daten, nicht null.</p>

                <div v-if="rawOpen" class="-mx-1 mt-4 overflow-x-auto">
                    <table class="w-full min-w-[38rem] border-collapse text-[13px]">
                        <thead>
                            <tr class="text-ink-3">
                                <th class="px-2 py-2 text-left font-semibold">Datum</th>
                                <th class="px-2 py-2 text-right font-semibold">HRV</th>
                                <th class="px-2 py-2 text-right font-semibold">Ruhepuls</th>
                                <th class="px-2 py-2 text-right font-semibold">Schlaf</th>
                                <th class="px-2 py-2 text-right font-semibold">Schlafwert</th>
                                <th class="px-2 py-2 text-right font-semibold">Battery</th>
                                <th class="px-2 py-2 text-right font-semibold">Stress</th>
                                <th class="px-2 py-2 text-right font-semibold">Schritte</th>
                                <th class="px-2 py-2 text-right font-semibold">VO2max</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-line">
                            <tr v-for="d in [...days].reverse()" :key="d.date">
                                <td class="whitespace-nowrap px-2 py-2 text-ink-3">{{ fmtDM(d.date) }}</td>
                                <td class="px-2 py-2 text-right tabular-nums text-ink-2">{{ nf(d.hrv) }}</td>
                                <td class="px-2 py-2 text-right tabular-nums text-ink-2">{{ nf(d.resting_hr) }}</td>
                                <td class="px-2 py-2 text-right tabular-nums text-ink-2">{{ d.sleep_hours != null ? d.sleep_hours.toFixed(1) : '–' }}</td>
                                <td class="px-2 py-2 text-right tabular-nums text-ink-2">{{ nf(d.sleep_score) }}</td>
                                <td class="px-2 py-2 text-right tabular-nums text-ink-2">{{ d.body_battery_high != null ? `${d.body_battery_low ?? '?'}–${d.body_battery_high}` : '–' }}</td>
                                <td class="px-2 py-2 text-right tabular-nums text-ink-2">{{ nf(d.stress_avg) }}</td>
                                <td class="px-2 py-2 text-right tabular-nums text-ink-2">{{ nf(d.steps) }}</td>
                                <td class="px-2 py-2 text-right tabular-nums text-ink-2">{{ nf(d.vo2max, 1) }}</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </AppCard>
        </div>
    </section>
</template>
