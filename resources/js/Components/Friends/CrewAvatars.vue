<script setup>
import { computed } from 'vue';
import SportFigure from '@/Components/Points/SportFigure.vue';

/**
 * Die Crew als Avatare (Punkte P3, Board „Crew“, nur in der Vorschau): je
 * Mitglied die Läufer-Figur mit „3 von 4“, du größer in der Mitte, darunter
 * „Neu bei euch“ und was andere sehen. Nie Punkte: die Zahlen sind die
 * Planeinheiten der Woche, die die Crew ohnehin sieht.
 */
const props = defineProps({
    people:  { type: Array, required: true },
    week:    { type: Object, required: true },
    /** `{ figures: {id: figur}, news: [...], hint: {text}|null }` */
    avatars: { type: Object, required: true },
});

const row = computed(() => {
    const list = props.people.filter((p) => props.avatars.figures[p.id]);
    const me = list.find((p) => p.me);
    const others = list.filter((p) => !p.me);
    if (!me) return others;
    const half = Math.ceil(others.length / 2);
    return [...others.slice(0, half), me, ...others.slice(half)];
});

const figure = (p) => ({ ...props.avatars.figures[p.id], bg: '#5B3FD6' });
const color = (id) => props.avatars.figures[id]?.jersey ?? '#7B5CFF';
const initial = (n) => (n || '?').slice(0, 1).toUpperCase();
</script>

<template>
    <div class="space-y-3" data-crew-avatars>
        <div class="relative overflow-hidden rounded-[28px] bg-[#7B5CFF] px-3 pb-3.5 pt-4 text-white">
            <p class="px-1 text-[13px] font-extrabold uppercase">Wochenziel {{ week.target }}&nbsp;% · {{ week.done }} von {{ week.total }}</p>
            <div class="mt-2 flex items-end gap-1 overflow-x-auto" :class="row.length <= 4 ? 'justify-around' : ''">
                <div v-for="p in row" :key="p.id" class="shrink-0 text-center" :class="row.length <= 4 ? 'min-w-0 flex-1' : 'w-[100px]'" data-crew-avatar>
                    <SportFigure sport="run" :figure="figure(p)" :stage="false"
                        class="mx-auto block" :class="p.me ? 'h-[165px] w-[118px]' : 'h-[134px] w-[96px]'" />
                    <p class="truncate text-[15px] font-extrabold">{{ p.me ? 'Du' : p.first }}</p>
                    <p class="text-[13px] opacity-85">{{ p.total ? `${p.done} von ${p.total}` : 'ohne Plan' }}</p>
                </div>
            </div>
        </div>

        <template v-if="avatars.news.length || avatars.hint">
            <h2 class="px-1 pt-2 text-[22px] font-black">Neu bei euch</h2>
            <ul class="rounded-[22px] bg-surface px-4 py-1" data-crew-news>
                <li v-for="(n, i) in avatars.news" :key="i" class="flex items-center gap-3 border-b border-line py-3 last:border-0">
                    <span class="flex size-10 shrink-0 items-center justify-center rounded-full font-black text-[#0B0B12]" :style="{ background: color(n.user_id) }">{{ initial(n.first) }}</span>
                    <p class="min-w-0 flex-1 text-[15px] text-ink"><b>{{ n.first }}</b> {{ n.text }}</p>
                    <span class="text-[20px]" aria-hidden="true">{{ n.me ? '✨' : (i % 2 ? '👏' : '🔥') }}</span>
                </li>
                <li v-if="avatars.hint" class="flex items-center gap-3 py-3">
                    <span class="flex size-10 shrink-0 items-center justify-center rounded-full bg-[#C6F432] font-black text-[#0B0B12]">4×</span>
                    <p class="min-w-0 flex-1 text-[15px] text-ink">{{ avatars.hint.text }}</p>
                </li>
            </ul>
        </template>

        <div class="rounded-[22px] border-2 border-dashed border-line bg-surface px-4 py-3.5">
            <p class="text-[15px] font-extrabold text-ink">Was andere sehen</p>
            <p class="mt-1 text-[13px] text-ink-3">Deinen Avatar und neue Items. Nie deinen Punktestand, nie wofür du Punkte bekommen hast.</p>
        </div>
    </div>
</template>
