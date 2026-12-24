<script setup>
/**
 * Ein Tag der Wochenvorschau im Blatt (Mockup „Zone3 Wochenvorschau“,
 * Bildschirm 2): Farbfläche der Art mit „noch nicht fest“, ungefähre Dauer
 * bzw. beim langen Lauf die km, Zweck, ein Platzhalter für den Ablauf. Die
 * Tempi rechnet Zone3 erst am Sonntag aus der Form von dann.
 */
import { computed } from 'vue';
import AppSheet from '@/Components/UI/AppSheet.vue';
import { sessionType } from '@/Composables/useSessionTypes';
import { longDate } from '@/Composables/useWeekPreview';

const props = defineProps({
    row: { type: Object, default: null },
});
const emit = defineEmits(['close', 'times']);

const meta = computed(() => props.row ? sessionType(props.row.type, props.row.sport) : null);
const chip = computed(() => props.row ? `${meta.value.label} · Vorschau` : '');
const stats = computed(() => {
    const r = props.row;
    if (!r) return [];
    const out = [];
    if (r.long && r.km) out.push({ label: 'Distanz', value: `ca. ${r.km.toLocaleString('de-DE')}`, unit: 'km' });
    if (r.minutes) out.push({ label: 'Dauer', value: `ca. ${Math.round(r.minutes / 5) * 5}`, unit: 'min' });
    if (r.run) out.push({ label: 'Pace', value: 'folgt', unit: '' });
    return out.slice(0, 3);
});
/** Der Hinweis zur vorderen Einheit; die weiteren stehen unten als eigene Blöcke. */
const mainNote = computed(() => props.row ? (props.row.main_note ?? props.row.note) : '');
/** Platzhalter-Balken: harte Tage mit Blöcken, sonst eine ruhige Fläche. */
const bars = computed(() => props.row?.hard
    ? [[3, 30], [1, 90], [1, 30], [1, 90], [1, 30], [1, 90], [2, 30]]
    : [[1, 30], [6, 45], [1, 30]]);
</script>

<template>
    <AppSheet :show="!!row" :title="row ? longDate(row.date) : ''" tall @close="emit('close')">
        <div v-if="row" data-preview-sheet class="flex flex-col gap-4">
            <div class="relative overflow-hidden rounded-3xl px-[18px] pb-7 pt-[18px] text-[#0B0B12]"
                :style="{ background: meta.hex, clipPath: 'polygon(0 0, 100% 0, 100% 88%, 0 100%)', color: meta.hex === '#2A2A35' ? '#fff' : '#0B0B12' }">
                <span class="inline-block rounded-full bg-[#0B0B12] px-2.5 py-1 text-[12px] font-extrabold" :style="{ color: meta.hex }">{{ chip }}</span>
                <span class="absolute right-3.5 top-3.5 rotate-6 rounded-full border-2 border-dashed border-current px-2.5 py-0.5 text-[12px] font-black">noch nicht fest</span>
                <h3 class="mt-3 text-[34px] font-black leading-[1.05] tracking-[-0.03em] hyphens-auto" lang="de">{{ row.title }}</h3>
                <div class="mt-3 flex flex-wrap gap-x-6 gap-y-2">
                    <div v-for="s in stats" :key="s.label">
                        <p class="text-[12px] font-extrabold opacity-80">{{ s.label }}</p>
                        <p class="whitespace-nowrap font-rounded text-[36px] font-black leading-none tabular-nums">{{ s.value }} <span v-if="s.unit" class="text-[15px]">{{ s.unit }}</span></p>
                    </div>
                </div>
            </div>

            <p v-if="row.purpose" class="text-[17px] text-ink">{{ row.purpose }}</p>
            <p v-if="mainNote" class="-mt-2 text-[15px] text-ink-3">{{ mainNote }}</p>

            <div v-for="(e, i) in row.extras || []" :key="i" data-preview-extra
                class="flex gap-3 rounded-[18px] bg-surface px-4 py-3.5">
                <i class="mt-1.5 block h-3 w-3 shrink-0 rounded-full" :class="sessionType(e.type, e.sport).dot" aria-hidden="true" />
                <div class="min-w-0 flex-1">
                    <p class="text-[13px] font-extrabold text-ink-2">Dazu am selben Tag</p>
                    <p class="flex items-baseline justify-between gap-3">
                        <span class="min-w-0 text-[17px] font-extrabold text-ink hyphens-auto" lang="de">{{ e.title }}</span>
                        <span v-if="e.amount" class="shrink-0 whitespace-nowrap text-[15px] font-extrabold tabular-nums text-ink">{{ e.amount }}</span>
                    </p>
                    <p v-if="e.purpose" class="mt-0.5 text-[15px] text-ink-3">{{ e.purpose }}</p>
                </div>
            </div>

            <div v-if="row.run">
                <p class="text-[13px] font-extrabold text-ink-2">Ablauf</p>
                <div class="mt-2 flex h-[54px] items-end gap-1" aria-hidden="true">
                    <i v-for="(b, i) in bars" :key="i" class="block rounded-md border-2 border-dashed border-line-strong"
                        :style="{ flex: b[0], height: b[1] + '%' }" />
                </div>
            </div>

            <div class="flex items-start gap-3 rounded-[18px] bg-[#0B0B12] px-4 py-3.5 text-[15px] text-[#F5F1EA] dark:bg-surface-2">
                <i class="mt-1.5 block h-2.5 w-2.5 shrink-0 rounded-full bg-accent" aria-hidden="true" />
                <p>Den genauen Ablauf mit deinen Tempi bekommst du <b>Sonntag um 19 Uhr</b>, gerechnet aus deiner Form von dann.</p>
            </div>

            <button type="button" class="flex min-h-12 w-full items-center justify-center rounded-[14px] bg-accent px-4 text-[16px] font-[850] text-on-accent transition active:scale-[0.98]"
                @click="emit('times')">Zeiten für diese Woche ändern</button>
        </div>
    </AppSheet>
</template>
