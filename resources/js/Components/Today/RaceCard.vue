<script setup>
/**
 * Das Rennen auf Heute, immer sichtbar: ab lg eine hohe Fotokarte neben dem
 * Aufmacher (Mockup „Zone3 mit mehr Leben“), am Telefon seit 04.12.2026 eine
 * Zeile mit kleinem Foto (`row`, Mockup „Heute im Alltag“: Name und Datum,
 * darunter Tage, Planwoche und Phase). Ohne Rennen zeigt sie den Block.
 */
import { computed } from 'vue';
import { Link } from '@inertiajs/vue3';
import { RACE_PHOTO } from '@/Composables/useMomentPhotos';

const props = defineProps({
    race: { type: Object, required: true },
    /** Die Zeile fürs Telefon statt der Fotokarte. */
    row:  { type: Boolean, default: false },
    /** Vorschau ab `lg` (Board „Desktop · Heute“): blaue, leicht gedrehte Karte mit Phasenstreifen. */
    bold: { type: Boolean, default: false },
});

/** „Woche 4 von 19 · Aufbau“ unter dem Phasenstreifen. */
const boldWeek = computed(() => {
    const p = props.race.progress;
    return [weekLine.value, p && !(p.starts_in > 0) && !props.race.open ? p.phase : null].filter(Boolean).join(' · ');
});
const boldSub = computed(() => {
    if (props.race.open) return sub.value;
    const target = props.race.target ? `Ziel ${props.race.target.replace(/\s*Std\.?$/, '')}` : null;
    return [rowDate.value, target, props.race.prediction ? `Prognose ${props.race.prediction}` : null].filter(Boolean).join(' · ');
});

const daysWord = computed(() => props.race.days === 1 ? 'Tag' : 'Tage');
const until = computed(() => props.race.open
    ? (props.race.open_test ? 'bis zum 5-km-Test' : `bis Block ${props.race.block + 1}`)
    : 'bis zum Start');
const weekLine = computed(() => {
    const p = props.race.progress;
    if (!p) return null;
    if (p.starts_in > 0) return `Plan startet in ${p.starts_in} ${p.starts_in === 1 ? 'Tag' : 'Tagen'}`;
    return props.race.open ? `Block ${props.race.block} · Woche ${p.week} von ${p.weeks}` : `Woche ${p.week} von ${p.weeks}`;
});
const sub = computed(() => props.race.open
    ? (props.race.open_test ? `5-km-Test am ${props.race.date_label}` : `Block endet am ${props.race.date_label}`)
    : [props.race.date_label, props.race.target ? `Ziel ${props.race.target.replace(/\s*Std\.?$/, '')}` : null].filter(Boolean).join(' · '));

/**
 * Zeile: „Halbmarathon · 25. April“, darunter „78 Tage · Woche 10 von 21 ·
 * Aufbau“. Das Datum steht nur da, wenn es neben den Namen passt (ein echter
 * Rennname wie „Halbmarathon Hannover 2027“ füllt die Zeile allein) — es
 * rutscht sonst in eine zweite Zeile, die die Höhe abschneidet.
 */
const rowDate = computed(() => {
    if (props.race.open) return null;
    const [y, m, d] = String(props.race.date).split('-').map(Number);
    return new Date(y, m - 1, d).toLocaleDateString('de-DE', { day: 'numeric', month: 'long' });
});
const rowSub = computed(() => {
    const p = props.race.progress;
    const days = props.race.days === 0 ? 'Heute' : `${props.race.days} ${daysWord.value}${props.race.open ? ' ' + until.value : ''}`;
    const phase = p && !(p.starts_in > 0) && !props.race.open ? p.phase : null;
    const target = !p && props.race.target ? `Ziel ${props.race.target.replace(/\s*Std\.?$/, '')}` : null;
    // Umbruch nur zwischen den Teilen, der Punkt bleibt am Zeilenende.
    return [days, weekLine.value, phase, target].filter(Boolean).map((t) => t.replaceAll(' ', '\u00A0')).join('\u00A0· ');
});
</script>

<template>
    <!-- Telefon: eine Zeile mit kleinem Foto -->
    <Link v-if="row" :href="race.href" class="flex items-center gap-2.5 transition active:opacity-60"
        :aria-label="`${race.name}: noch ${race.days} ${daysWord}`">
        <img :src="RACE_PHOTO.src" alt="" aria-hidden="true" class="h-10 w-10 shrink-0 rounded-[11px] object-cover" :style="{ objectPosition: RACE_PHOTO.pos }" />
        <span class="min-w-0 flex-1">
            <span class="flex max-h-[22px] flex-wrap overflow-hidden text-[17px] font-bold leading-[22px] tracking-[-0.02em] text-ink">
                <span class="max-w-full truncate">{{ race.name }}</span>
                <span v-if="rowDate" class="whitespace-pre">&nbsp;· {{ rowDate }}</span>
            </span>
            <span class="block text-[13px] leading-[18px] text-ink-3">{{ rowSub }}</span>
        </span>
        <svg class="h-4 w-4 shrink-0 text-ink-3" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.6" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="m8.25 4.5 7.5 7.5-7.5 7.5" /></svg>
    </Link>

    <Link v-else-if="bold" :href="race.href" data-testid="bold-race-desk"
        class="flex min-h-[380px] min-w-0 rotate-[1.2deg] flex-col rounded-[32px] bg-sport-race p-[26px] text-white transition active:scale-[0.99] max-xl:min-h-[340px] motion-reduce:rotate-0"
        :aria-label="`${race.name}: noch ${race.days} ${daysWord}`">
        <span class="text-[11px] font-extrabold uppercase tracking-[0.08em]">{{ race.open ? 'Dein Block' : 'Dein Rennen' }}</span>
        <p class="mt-1 font-black tabular-nums leading-[0.9] tracking-[-0.06em] text-[132px] max-xl:text-[104px]">{{ race.days }}</p>
        <p class="mt-2 line-clamp-2 hyphens-auto text-[18px] font-black leading-[22px] tracking-[-0.02em] [overflow-wrap:break-word]" lang="de">{{ daysWord }} {{ race.open ? until : `bis ${race.name}` }}</p>
        <p class="mt-1 line-clamp-2 text-[14px] font-bold leading-[19px] opacity-90">{{ race.open ? race.name + ' · ' + boldSub : boldSub }}</p>
        <span class="min-h-0 flex-1" />
        <span v-if="race.phase_track?.length" class="flex h-3 gap-1" aria-hidden="true">
            <span v-for="(seg, i) in race.phase_track" :key="i" class="rounded-md"
                :class="seg.state === 'done' ? 'bg-sport-easy' : (seg.state === 'current' ? 'bg-accent' : 'bg-white/35')"
                :style="{ flex: Math.max(seg.days, 3) }" />
        </span>
        <span v-if="boldWeek" class="mt-2.5 text-[13px] font-extrabold">{{ boldWeek }}</span>
    </Link>

    <Link v-else :href="race.href" class="relative isolate block overflow-hidden rounded-[20px] bg-black text-white transition active:scale-[0.99] lg:rounded-[28px]"
        :aria-label="`${race.name}: noch ${race.days} ${daysWord}`">
        <img :src="RACE_PHOTO.src" alt="" aria-hidden="true" class="absolute inset-0 -z-10 h-full w-full object-cover" :style="{ objectPosition: RACE_PHOTO.pos }" />
        <div class="absolute inset-0 -z-10 bg-gradient-to-b from-black/10 to-black/75" aria-hidden="true" />

        <!-- Ab lg: hohe Karte -->
        <div class="flex h-full min-h-[420px] flex-col justify-between p-7">
            <span class="text-[13px] font-bold text-white/85">{{ race.open ? 'Dein Block' : 'Dein Rennen' }}</span>
            <div>
                <p class="font-rounded text-[88px] font-black leading-[84px] tracking-[-0.05em] tabular-nums">{{ race.days }}</p>
                <p class="text-[17px] font-semibold text-white/80">{{ daysWord }} {{ until }}</p>
                <h3 class="mt-4 text-[26px] font-extrabold leading-[30px] tracking-[-0.03em] [overflow-wrap:anywhere]">{{ race.name }}</h3>
                <p class="mt-1 text-[15px] text-white/80">{{ sub }}</p>
                <template v-if="race.progress">
                    <div class="mt-4 h-1.5 overflow-hidden rounded-full bg-white/25">
                        <div class="h-full rounded-full bg-white" :style="{ width: race.progress.percent + '%' }" />
                    </div>
                    <div class="mt-2 flex justify-between gap-3 text-[13px] text-white/75">
                        <span>{{ weekLine }}</span>
                        <span v-if="race.prediction">Prognose {{ race.open ? '5 km ' : '' }}{{ race.prediction }}</span>
                    </div>
                </template>
                <p v-else-if="race.prediction" class="mt-3 text-[13px] text-white/75">Prognose {{ race.prediction }}</p>
            </div>
        </div>
    </Link>
</template>
