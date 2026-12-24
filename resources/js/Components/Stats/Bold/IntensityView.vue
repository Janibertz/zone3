<script setup>
/**
 * Mutiges Design: „Locker und hart“ unter Statistik → Form am Telefon.
 * Was in den letzten vier Wochen wirklich gelaufen wurde, nach Pace
 * (`IntensityDistributionService`): oben der Anteil als ein Band, darunter
 * je Woche ein Balken. Locker ist grün, hart rot wie die Intervalle.
 * Ohne Mockup gebaut (Jan, 24.12.2026: „alles neuer Look“), im Stil der
 * abgenommenen Statistik-Boards.
 */
import { computed } from 'vue';

const props = defineProps({
    distribution: { type: Object, required: true },
});

const easy = computed(() => 100 - props.distribution.hard_pct);
const tooHard = computed(() => props.distribution.hard_pct > (props.distribution.limit_pct ?? 25));
const verdict = computed(() => {
    if (tooHard.value) return 'Zu viel hart';

    return props.distribution.model === 'norwegian' ? 'Passt zum Modell' : 'Passt zu 80/20';
});
</script>

<template>
    <section data-testid="bold-stats-intensity" class="rounded-[26px] bg-surface p-4">
        <div class="flex items-center justify-between gap-3">
            <h2 class="min-w-0 text-[18px] font-black tracking-[-0.03em] text-ink">Locker und hart</h2>
            <span class="shrink-0 whitespace-nowrap rounded-full px-2.5 py-1.5 text-[13px] font-black leading-none text-[#0B0B12] max-[359px]:text-[11px]"
                :class="tooHard ? 'bg-sport-interval' : 'bg-sport-easy'">{{ verdict }}</span>
        </div>

        <div class="mt-3 flex items-end gap-5">
            <p>
                <span class="block whitespace-nowrap font-rounded text-[56px] font-black leading-[0.9] tracking-[-0.05em] text-ink max-[359px]:text-[44px]">{{ easy }}<span class="ml-0.5 text-[20px] tracking-normal">%</span></span>
                <span class="mt-1.5 flex items-center gap-1.5 text-[12px] font-extrabold text-ink"><i class="h-2.5 w-2.5 rounded-[3px] bg-sport-easy" aria-hidden="true" />Locker</span>
            </p>
            <p>
                <span class="block whitespace-nowrap font-rounded text-[34px] font-black leading-[0.9] tracking-[-0.05em] text-ink max-[359px]:text-[28px]">{{ distribution.hard_pct }}<span class="ml-0.5 text-[15px] tracking-normal">%</span></span>
                <span class="mt-1.5 flex items-center gap-1.5 text-[12px] font-extrabold text-ink"><i class="h-2.5 w-2.5 rounded-[3px] bg-sport-interval" aria-hidden="true" />Hart</span>
            </p>
        </div>

        <div class="mt-3.5 flex h-[38px] gap-[3px]" role="img" :aria-label="`${easy} Prozent locker, ${distribution.hard_pct} Prozent hart`">
            <span class="rounded-[10px] bg-sport-easy" :style="{ flex: Math.max(easy, 1) }" />
            <span v-if="distribution.hard_pct > 0" class="min-w-[10px] rounded-[10px] bg-sport-interval" :style="{ flex: distribution.hard_pct }" />
        </div>

        <!-- Je Woche ein Balken, der harte Anteil hinten wie im Band darüber. -->
        <ul v-if="distribution.weeks?.length" class="mt-4 flex flex-col gap-2">
            <li v-for="w in distribution.weeks" :key="w.label" class="grid grid-cols-[3rem_minmax(0,1fr)_2.75rem] items-center gap-2.5">
                <span class="whitespace-nowrap text-[12px] font-extrabold tabular-nums text-ink-3">{{ w.label }}</span>
                <span v-if="w.hard_pct !== null" class="flex h-[18px] gap-[2px]">
                    <span class="rounded-[6px] bg-sport-easy" :style="{ flex: Math.max(100 - w.hard_pct, 1) }" />
                    <span v-if="w.hard_pct > 0" class="min-w-[6px] rounded-[6px] bg-sport-interval" :style="{ flex: w.hard_pct }" />
                </span>
                <span v-else class="h-[18px] rounded-[6px] border-2 border-dashed border-line" />
                <span class="whitespace-nowrap text-right text-[13px] font-black tabular-nums text-ink">{{ w.hard_pct !== null ? w.hard_pct + ' %' : '–' }}</span>
            </li>
        </ul>

        <p class="mt-3.5 text-[13px] font-bold leading-[1.4] text-ink-3">
            Laufzeit der letzten vier Wochen nach Pace, Runde für Runde. Hart ist
            alles ab Zone 3. Höchstens 20 % sollten es sein, sonst sind meist die
            lockeren Läufe zu schnell.
        </p>
    </section>
</template>
