<script setup>
/**
 * Die Woche auf „Heute“ im mutigen Design (Telefon, Board „Heute · weiter
 * unten“, Jan 23.12.2026): Säulen je Tag (voll = erledigt, Umriss = geplant,
 * gestrichelt = frei, gestreift = Pause), der Buchstabe von heute im Kreis,
 * unten das Rennen als Zeile. Zahlen und Zustände kommen wie bisher aus
 * `TrainingWeek` über `Dashboard.vue` — hier wird nur gezeichnet.
 */
import { computed } from 'vue';
import { Link } from '@inertiajs/vue3';
import { fmtNum } from '@/Composables/useFormat';

const props = defineProps({
    /** `weekColumns` aus Dashboard.vue: label, state, dot, plain, rest, size, isToday, km */
    columns:   { type: Array, required: true },
    runKm:     { type: Number, default: 0 },
    plannedKm: { type: Number, default: 0 },
    shareable: { type: Boolean, default: false },
    /** Satz zur Trainingspause (`week.pause.line`). */
    pauseLine: { type: String, default: null },
    /** { name, href, line } */
    race:      { type: Object, default: null },
});
defineEmits(['share']);

const BAR_MAX = 88;
const BAR_MIN = 26;

const bars = computed(() => {
    const max = Math.max(1, ...props.columns.map((d) => d.size || 0));
    return props.columns.map((d) => {
        const filled = d.dot && !d.rest && d.size > 0;
        const kind = d.state === 'pause' ? 'pause' : !filled ? 'free' : d.state === 'done' ? 'done' : 'open';
        return {
            ...d,
            kind,
            px: filled && kind !== 'pause' ? Math.max(BAR_MIN, Math.round((d.size / max) * BAR_MAX)) : 22,
        };
    });
});
</script>

<template>
    <section aria-label="Deine Woche" data-testid="bold-week" class="flex min-w-0 flex-col gap-3 rounded-[22px] bg-surface p-3.5">
        <div class="flex items-center justify-between gap-3">
            <Link href="/statistics" class="text-[14px] font-extrabold text-ink">Woche</Link>
            <div class="flex items-center gap-1">
                <p class="whitespace-nowrap text-[14px] font-bold tabular-nums text-ink-3">
                    <span class="font-rounded text-[24px] font-black tracking-[-0.03em] text-ink">{{ fmtNum(runKm) }}</span>
                    <template v-if="plannedKm"> von {{ fmtNum(plannedKm) }} km</template><template v-else> km</template>
                </p>
                <button v-if="shareable" type="button" aria-label="Woche teilen"
                    class="-my-1.5 -mr-2 flex h-11 w-11 items-center justify-center rounded-full text-accent transition active:scale-95" @click="$emit('share')">
                    <svg class="h-[18px] w-[18px]" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 15V3M8 7l4-4 4 4M5 12v7a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2v-7" /></svg>
                </button>
            </div>
        </div>

        <div class="flex h-[118px] gap-1.5" role="list" aria-label="Diese Woche">
            <div v-for="d in bars" :key="d.key" role="listitem" class="flex min-w-0 flex-1 flex-col items-center justify-end gap-1.5"
                :aria-label="`${d.label}: ${d.kind === 'pause' ? 'Pause' : d.km ?? 'nichts'}`">
                <div class="box-border w-full rounded-[9px]" :style="{ height: d.px + 'px' }"
                    :class="{
                        [d.dot]: d.kind === 'done',
                        ['border-[2.5px] border-current ' + d.plain]: d.kind === 'open',
                        'border-2 border-dashed border-line-strong': d.kind === 'free',
                        'bg-pause-stripes': d.kind === 'pause',
                    }" />
                <span class="flex h-6 w-6 items-center justify-center rounded-full text-[12px] font-black"
                    :class="d.isToday ? 'bg-ink text-canvas' : 'text-ink-3'">{{ d.label.charAt(0) }}</span>
            </div>
        </div>

        <p v-if="pauseLine" class="text-[13px] font-semibold leading-[1.35] text-ink-2">{{ pauseLine }}</p>

        <Link v-if="race" :href="race.href" class="flex items-center gap-2.5 border-t border-line pt-3 transition active:opacity-60">
            <span aria-hidden="true" class="h-9 w-9 shrink-0 rounded-[10px] bg-sport-race" />
            <span class="min-w-0">
                <span class="block truncate text-[15px] font-extrabold text-ink">{{ race.name }}</span>
                <span class="block text-[13px] font-semibold text-ink-3">{{ race.line }}</span>
            </span>
        </Link>
    </section>
</template>
