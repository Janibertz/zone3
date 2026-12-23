<script setup>
/**
 * „Nächste Woche · Vorschau“ auf der Planseite (Mockup „Zone3 Wochenvorschau“,
 * von Jan abgenommen am 23.12.2026). Ab Donnerstag, aus dem Gerüst ohne
 * Modell (`WeekPreview`): je Tag Art und ungefähre Dauer, der lange Lauf in
 * km. Ein Tipp auf einen Tag öffnet ihn im Blatt, der Knopf das Blatt
 * „Deine Zeiten“ für genau diese Woche.
 */
import { computed } from 'vue';
import { sessionType } from '@/Composables/useSessionTypes';
import { weekRange } from '@/Composables/useWeekPreview';

const props = defineProps({
    preview: { type: Object, required: true },
});
const emit = defineEmits(['open', 'times']);

const range = computed(() => weekRange(props.preview.week, props.preview.until));
const phaseLine = computed(() => {
    const bits = [props.preview.phase];
    if (props.preview.recovery) bits.push('Entlastungswoche');
    if (props.preview.plan_week) bits.push(`Planwoche ${props.preview.plan_week.week} von ${props.preview.plan_week.weeks}`);
    return bits.filter(Boolean).join(' · ');
});
const dot = (row) => row.type === 'rest' ? 'wp-rest' : sessionType(row.type, row.sport).dot;
</script>

<template>
    <section data-week-preview class="wp relative mt-[22px] rounded-[26px] px-4 pb-[18px] pt-[22px]">
        <span class="absolute -top-4 right-[18px] rotate-[4deg] rounded-full bg-accent px-3 py-1.5 text-[13px] font-black text-on-accent shadow-lg">Vorschau · ab Donnerstag</span>

        <p v-if="phaseLine" class="text-[13px] font-bold text-sport-long">{{ phaseLine }}</p>
        <h2 class="mt-0.5 text-[28px] font-black leading-tight tracking-[-0.03em]">Nächste Woche</h2>
        <p class="text-[15px] text-[#b9b9c4]">{{ range }}</p>

        <div class="mt-3.5 grid grid-cols-2 gap-2.5">
            <div class="wp-tile rounded-2xl p-3">
                <p class="text-[12px] font-bold text-[#b9b9c4]">Laufen</p>
                <p class="font-rounded text-[28px] font-black tabular-nums leading-tight">ca. {{ preview.totals.run_km.toLocaleString('de-DE') }} <span class="text-[14px]">km</span></p>
            </div>
            <div class="wp-tile rounded-2xl p-3">
                <p class="text-[12px] font-bold text-[#b9b9c4]">Training</p>
                <p class="font-rounded text-[28px] font-black tabular-nums leading-tight">ca. {{ preview.totals.hours }} <span class="text-[14px]">h</span></p>
            </div>
        </div>

        <ul class="mt-3.5 flex flex-col gap-2">
            <li v-for="row in preview.rows" :key="row.date">
                <button type="button" :data-preview-day="row.date" :disabled="row.type === 'rest'"
                    class="flex w-full items-center gap-3 rounded-2xl border-2 border-dashed border-[#3a3a48] px-3 py-2.5 text-left transition-colors enabled:active:bg-white/5"
                    @click="emit('open', row)">
                    <span class="w-[30px] shrink-0 text-[13px] font-extrabold text-[#9a9aa6]">{{ row.weekday }}</span>
                    <i class="block h-3 w-3 shrink-0 rounded-full" :class="dot(row)" aria-hidden="true" />
                    <span class="min-w-0 flex-1">
                        <span class="block truncate text-[16px] font-extrabold">{{ row.title }}</span>
                        <span v-if="row.note" class="block truncate text-[12px] text-[#9a9aa6]">{{ row.note }}</span>
                    </span>
                    <span v-if="row.amount" class="shrink-0 whitespace-nowrap text-[14px] font-extrabold tabular-nums">{{ row.amount }}</span>
                </button>
            </li>
        </ul>

        <p class="mt-3.5 text-[14px] text-[#b9b9c4]">Tempi und Ablauf kommen <b class="text-[#F5F1EA]">Sonntag um 19 Uhr</b>. Bis dahin kann sich ein Tag noch verschieben, dann sagen wir dir warum.</p>

        <button type="button" data-preview-times
            class="mt-3.5 flex min-h-12 w-full items-center justify-center rounded-[14px] bg-accent px-4 text-[16px] font-[850] text-on-accent transition active:scale-[0.98]"
            @click="emit('times', preview.week)">Zeiten für diese Woche ändern</button>
    </section>
</template>

<style>
/* Bewusst dunkel in beiden Darstellungen wie im Mockup; im Dunklen eine Stufe heller als der Grund. */
.wp { background: #0b0b12; color: #f5f1ea; }
.wp-tile { background: #1c1c26; }
.wp-rest { background: #5c5c6a; }
.dark .wp { background: #1c1c26; }
.dark .wp-tile { background: #2a2a35; }
</style>
