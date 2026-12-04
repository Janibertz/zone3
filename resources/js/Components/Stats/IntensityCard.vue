<script setup>
import { computed } from 'vue';
import AppCard from '@/Components/UI/AppCard.vue';
import SectionHeader from '@/Components/UI/SectionHeader.vue';

/**
 * Locker / Hart: was in den letzten vier Wochen wirklich gelaufen wurde,
 * nach Pace (IntensityDistributionService). Stand bis 04.12.2026 als Modul
 * auf „Heute“, jetzt in der Statistik unter „Form“.
 */
const props = defineProps({
    distribution: { type: Object, required: true },
});

const tooHard = computed(() => props.distribution.hard_pct > (props.distribution.limit_pct ?? 25));
</script>

<template>
    <section class="min-w-0">
        <SectionHeader title="Locker / Hart">
            <template #action>
                <span class="rounded-full px-3 py-1.5 text-[13px] font-semibold"
                    :class="tooHard ? 'bg-warn-soft text-warn-ink' : 'bg-success-soft text-success-ink'">
                    {{ tooHard ? 'Zu viel hart' : (distribution.model === 'norwegian' ? 'Passt zum Modell' : 'Passt zu 80/20') }}
                </span>
            </template>
        </SectionHeader>

        <AppCard>
            <div class="grid grid-cols-2 gap-4">
                <div>
                    <p class="text-[15px] font-semibold text-success">Locker</p>
                    <p class="font-rounded text-[28px] font-bold leading-8 tabular-nums text-ink">
                        {{ 100 - distribution.hard_pct }}<span class="ml-0.5 text-[15px] font-semibold text-ink-3">%</span>
                    </p>
                </div>
                <div>
                    <p class="text-[15px] font-semibold text-warn">Hart</p>
                    <p class="font-rounded text-[28px] font-bold leading-8 tabular-nums text-ink">
                        {{ distribution.hard_pct }}<span class="ml-0.5 text-[15px] font-semibold text-ink-3">%</span>
                    </p>
                </div>
            </div>

            <!-- Je Woche ein Balken, der harte Anteil vorn. -->
            <div class="mt-4 space-y-2">
                <div v-for="w in distribution.weeks" :key="w.label" class="flex items-center gap-3">
                    <span class="w-12 shrink-0 text-[13px] tabular-nums text-ink-3">{{ w.label }}</span>
                    <div class="flex h-2 flex-1 overflow-hidden rounded-full bg-surface-2">
                        <template v-if="w.hard_pct !== null">
                            <div class="h-full bg-warn" :style="{ width: w.hard_pct + '%' }" />
                            <div class="h-full bg-success" :style="{ width: (100 - w.hard_pct) + '%' }" />
                        </template>
                    </div>
                    <span class="w-12 shrink-0 whitespace-nowrap text-right text-[13px] tabular-nums text-ink-3">{{ w.hard_pct !== null ? w.hard_pct + ' %' : '–' }}</span>
                </div>
            </div>

            <p class="mt-3 text-[13px] leading-relaxed text-ink-3">
                Laufzeit der letzten vier Wochen nach Pace, Runde für Runde.
                Hart ist alles ab Zone 3. Höchstens 20 % sollten es sein, sonst
                sind meist die lockeren Läufe zu schnell.
            </p>
        </AppCard>
    </section>
</template>
