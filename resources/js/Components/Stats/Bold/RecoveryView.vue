<script setup>
/**
 * Mutiges Design: Statistik → Erholung am Telefon.
 * Oben eine Farbfläche mit den letzten Werten der Uhr, darunter der Zeitraum
 * als Pillen und je Kennzahl eine Karte mit ihrem Verlauf. Die Zahlen rechnet
 * `useRecoveryCharts` — dieselbe Stelle wie die alte Ansicht (`GarminRecovery`).
 * Ohne Mockup gebaut (Jan, 24.12.2026: „alles neuer Look“), im Stil der
 * abgenommenen Statistik-Boards.
 */
import { computed } from 'vue';
import RecoveryChart from '@/Components/RecoveryChart.vue';
import { SLEEP_SCORE_ZONES, TONE_COLOR } from '@/Composables/useRecoveryGauges.js';
import { useRecoveryCharts } from '@/Composables/useRecoveryCharts.js';

const props = defineProps({
    metrics:    { type: Object, default: null },
    activities: { type: Array,  default: () => [] },
});

/** Eine Farbe je Kennzahl aus den Sportfarben, in Hell und Dunkel dieselbe. */
const { C, rangeDays, RANGES, fmtDM, days, daysWithData, hasData, hrvChart, rhrChart, sleepChart, bbChart, weeklyKm, rawOpen, dateSpan, nf, stat, hm }
    = useRecoveryCharts(props, { hrv: '#00B4D8', rhr: '#FF4D6D', sleep: '#7B5CFF', energy: '#2BD67B' });

/** Die letzten Werte im Zeitraum, höchstens drei, nur was die Uhr liefert. */
const latest = computed(() => {
    const out = [];
    const hrv = stat('hrv');
    const rhr = stat('resting_hr');
    const score = stat('sleep_score');
    const hours = stat('sleep_hours');
    const battery = stat('body_battery_high');

    if (hrv) out.push({ label: 'HRV', value: Math.round(hrv.last), unit: 'ms' });
    if (rhr) out.push({ label: 'Ruhepuls', value: Math.round(rhr.last), unit: 'bpm' });
    if (hours) out.push({ label: 'Schlaf', value: hm(hours.last).replace(' h', ''), unit: 'h' });
    else if (score) out.push({ label: 'Schlafwert', value: Math.round(score.last), unit: '' });
    if (out.length < 3 && battery) out.push({ label: 'Body Battery', value: Math.round(battery.last), unit: '' });

    return out.slice(0, 3);
});
</script>

<template>
    <div v-if="metrics" data-testid="bold-stats-recovery" class="flex flex-col gap-4">
        <section v-if="!hasData" class="rounded-[26px] bg-surface p-4">
            <h2 class="text-[18px] font-black tracking-[-0.03em] text-ink">Noch keine Werte</h2>
            <p class="mt-1.5 text-[14px] font-bold leading-[1.4] text-ink-3">
                Sie kommen von selbst, sobald deine Uhr synchronisiert.
            </p>
        </section>

        <template v-else>
            <section class="rounded-[28px] bg-sport-swim px-5 py-[18px] text-[#0B0B12]">
                <div class="flex items-center justify-between gap-3">
                    <h2 class="whitespace-nowrap text-[12px] font-extrabold uppercase tracking-[0.08em]">Deine Erholung</h2>
                    <span class="rounded-full bg-[#0B0B12] px-2.5 py-1.5 whitespace-nowrap text-[13px] font-black leading-none text-sport-swim max-[359px]:text-[11px]">{{ daysWithData }} {{ daysWithData === 1 ? 'Tag' : 'Tage' }}</span>
                </div>
                <div v-if="latest.length" class="mt-3 grid gap-3" :style="{ gridTemplateColumns: `repeat(${latest.length}, minmax(0, 1fr))` }">
                    <p v-for="v in latest" :key="v.label" class="min-w-0">
                        <span class="block whitespace-nowrap font-rounded text-[44px] font-black leading-[0.9] tracking-[-0.05em] max-[359px]:text-[32px]">{{ v.value }}<span v-if="v.unit" class="ml-1 text-[14px] tracking-normal max-[359px]:text-[11px]">{{ v.unit }}</span></span>
                        <span class="mt-1.5 block truncate text-[12px] font-extrabold">{{ v.label }}</span>
                    </p>
                </div>
                <p class="mt-3 text-[13px] font-extrabold">Letzte Werte · Zeitraum {{ dateSpan }}</p>
            </section>

            <div class="flex gap-2" role="group" aria-label="Zeitraum">
                <button v-for="r in RANGES" :key="r" type="button" :aria-pressed="rangeDays === r"
                    class="flex h-11 flex-1 items-center justify-center whitespace-nowrap rounded-full text-[14px] font-extrabold transition duration-200 ease-out-strong active:scale-[0.97]"
                    :class="rangeDays === r ? 'bg-accent text-on-accent' : 'bg-surface text-ink'"
                    @click="rangeDays = r">{{ r }} Tage</button>
            </div>

            <section v-if="hrvChart" class="rounded-[26px] bg-surface p-4">
                <h2 class="flex items-center gap-2 text-[18px] font-black tracking-[-0.03em] text-ink"><i class="h-3 w-3 rounded-[4px]" :style="{ background: C.hrv }" aria-hidden="true" />HRV</h2>
                <p class="mb-3 mt-1 text-[13px] font-bold leading-[1.4] text-ink-3">{{ hrvChart.band ? 'Das grüne Band ist dein Normalbereich. Tippe auf einen Tag für seinen Wert.' : 'Tippe auf einen Tag für seinen Wert.' }}</p>
                <RecoveryChart :points="hrvChart.points" :summary="hrvChart.summary" :band="hrvChart.band" unit="ms" :color="C.hrv" />
            </section>

            <section v-if="rhrChart" class="rounded-[26px] bg-surface p-4">
                <h2 class="flex items-center gap-2 text-[18px] font-black tracking-[-0.03em] text-ink"><i class="h-3 w-3 rounded-[4px]" :style="{ background: C.rhr }" aria-hidden="true" />Ruhepuls</h2>
                <p class="mb-3 mt-1 text-[13px] font-bold leading-[1.4] text-ink-3">Steigt er über mehrere Tage, steckt oft Belastung, zu wenig Schlaf oder ein Infekt dahinter.</p>
                <RecoveryChart :points="rhrChart.points" :summary="rhrChart.summary" unit="bpm" :color="C.rhr" />
            </section>

            <section v-if="sleepChart" class="rounded-[26px] bg-surface p-4">
                <h2 class="flex items-center gap-2 text-[18px] font-black tracking-[-0.03em] text-ink"><i class="h-3 w-3 rounded-[4px]" :style="{ background: C.sleep }" aria-hidden="true" />{{ sleepChart.score ? 'Schlafwert' : 'Schlaf' }}</h2>
                <p class="mb-3 mt-1 text-[13px] font-bold leading-[1.4] text-ink-3">{{ sleepChart.score ? 'Jede Säule in der Farbe ihrer Stufe.' : 'Rot markiert sind Nächte unter 6 Stunden.' }}</p>
                <RecoveryChart v-if="sleepChart.score" kind="bar" :points="sleepChart.points" :summary="sleepChart.summary" :min="0" :max="100" />
                <RecoveryChart v-else kind="bar" :points="sleepChart.points" :summary="sleepChart.summary" unit="h"
                    :min="0" :reference="{ value: 7, label: '7 h' }"
                    :format="v => v.toLocaleString('de-DE', { maximumFractionDigits: 1 })" />
                <div v-if="sleepChart.score" class="mt-3 flex flex-wrap gap-x-4 gap-y-1.5 text-[12px] font-extrabold text-ink-3">
                    <span v-for="z in SLEEP_SCORE_ZONES" :key="z.label" class="flex items-center gap-1.5 whitespace-nowrap">
                        <i class="inline-block h-2.5 w-2.5 rounded-[3px]" :style="{ background: TONE_COLOR[z.tone] }" />
                        {{ z.label }}{{ z.from ? ` ab ${z.from}` : ` unter ${z.to}` }}
                    </span>
                </div>
            </section>

            <section v-if="bbChart" class="rounded-[26px] bg-surface p-4">
                <h2 class="flex items-center gap-2 text-[18px] font-black tracking-[-0.03em] text-ink"><i class="h-3 w-3 rounded-[4px]" :style="{ background: C.energy }" aria-hidden="true" />Body Battery</h2>
                <p class="mb-3 mt-1 text-[13px] font-bold leading-[1.4] text-ink-3">Jede Säule reicht vom Tiefst- zum Höchstwert des Tages. Rot: nicht über 50 gekommen.</p>
                <RecoveryChart kind="range" :points="bbChart.points" :summary="bbChart.summary" :min="0" :max="100" :reference="{ value: 50 }" />
            </section>

            <section v-if="weeklyKm" class="rounded-[26px] bg-surface p-4">
                <h2 class="text-[18px] font-black tracking-[-0.03em] text-ink">Kilometer pro Woche</h2>
                <p class="mb-3 mt-1 text-[13px] font-bold leading-[1.4] text-ink-3">Die blasse Säule ist die laufende, noch unvollständige Woche.</p>
                <RecoveryChart kind="bar" :points="weeklyKm.points" :summary="weeklyKm.summary" unit="km"
                    :format="v => v.toLocaleString('de-DE', { maximumFractionDigits: 1 })" />
            </section>

            <section class="rounded-[26px] bg-surface p-4">
                <button type="button" :aria-expanded="rawOpen" class="-my-2 flex h-11 w-full items-center justify-between gap-3 text-left active:opacity-60" @click="rawOpen = !rawOpen">
                    <span class="text-[18px] font-black tracking-[-0.03em] text-ink">Rohdaten</span>
                    <svg class="h-5 w-5 shrink-0 text-ink transition-transform duration-200 ease-in-out-strong" :class="rawOpen ? 'rotate-180' : ''" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.6" aria-hidden="true">
                        <path stroke-linecap="round" stroke-linejoin="round" d="m19.5 8.25-7.5 7.5-7.5-7.5" />
                    </svg>
                </button>
                <p class="mt-1 text-[13px] font-bold text-ink-3">„–“ bedeutet keine Daten, nicht null.</p>

                <div v-if="rawOpen" class="-mx-1 mt-3 overflow-x-auto">
                    <table class="w-full min-w-[38rem] border-collapse text-[13px]">
                        <thead>
                            <tr class="text-ink-3">
                                <th class="px-2 py-2 text-left font-extrabold">Datum</th>
                                <th class="px-2 py-2 text-right font-extrabold">HRV</th>
                                <th class="px-2 py-2 text-right font-extrabold">Ruhepuls</th>
                                <th class="px-2 py-2 text-right font-extrabold">Schlaf</th>
                                <th class="px-2 py-2 text-right font-extrabold">Schlafwert</th>
                                <th class="px-2 py-2 text-right font-extrabold">Battery</th>
                                <th class="px-2 py-2 text-right font-extrabold">Stress</th>
                                <th class="px-2 py-2 text-right font-extrabold">Schritte</th>
                                <th class="px-2 py-2 text-right font-extrabold">VO2max</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-line">
                            <tr v-for="d in [...days].reverse()" :key="d.date">
                                <td class="whitespace-nowrap px-2 py-2 font-bold text-ink-3">{{ fmtDM(d.date) }}</td>
                                <td class="px-2 py-2 text-right font-bold tabular-nums text-ink">{{ nf(d.hrv) }}</td>
                                <td class="px-2 py-2 text-right font-bold tabular-nums text-ink">{{ nf(d.resting_hr) }}</td>
                                <td class="px-2 py-2 text-right font-bold tabular-nums text-ink">{{ d.sleep_hours != null ? nf(d.sleep_hours, 1) : '–' }}</td>
                                <td class="px-2 py-2 text-right font-bold tabular-nums text-ink">{{ nf(d.sleep_score) }}</td>
                                <td class="px-2 py-2 text-right font-bold tabular-nums text-ink">{{ d.body_battery_high != null ? `${d.body_battery_low ?? '?'}–${d.body_battery_high}` : '–' }}</td>
                                <td class="px-2 py-2 text-right font-bold tabular-nums text-ink">{{ nf(d.stress_avg) }}</td>
                                <td class="px-2 py-2 text-right font-bold tabular-nums text-ink">{{ nf(d.steps) }}</td>
                                <td class="px-2 py-2 text-right font-bold tabular-nums text-ink">{{ nf(d.vo2max, 1) }}</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </section>
        </template>
    </div>
</template>
