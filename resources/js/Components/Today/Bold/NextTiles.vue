<script setup>
/**
 * „Als Nächstes“ im mutigen Design (Telefon, Board „Heute · weiter unten“,
 * Jan 23.12.2026): jede Einheit eine volle Fläche in ihrer Farbe mit dunkler
 * Schrift, ohne Foto. Dieselben Einträge und Ziele wie `UpcomingSessions`.
 */
import { computed } from 'vue';
import { Link } from '@inertiajs/vue3';
import { sessionType, sportName } from '@/Composables/useSessionTypes';
import { fmtNum } from '@/Composables/useFormat';

const props = defineProps({
    sessions: { type: Array, default: () => [] },
    /** Vorschau ab `lg` (Board „Desktop · Heute“): vier Kacheln nebeneinander, die die Höhe füllen. */
    desk: { type: Boolean, default: false },
});
/** Eine Einheit ohne Plan (`sheet`) öffnet das Details-Sheet auf Heute. */
const emit = defineEmits(['open']);

const RIDES = ['Ride', 'VirtualRide'];

function dayLabel(date) {
    const d = new Date(date + 'T00:00:00');
    const today = new Date(); today.setHours(0, 0, 0, 0);
    const diff = Math.round((d - today) / 86400000);
    if (diff === 0) return 'Heute';
    if (diff === 1) return 'Morgen';
    const wd = d.toLocaleDateString('de-DE', { weekday: 'short' }).replace('.', '');
    return diff < 7 ? wd : `${wd} ${d.getDate()}.${d.getMonth() + 1}.`;
}

const tiles = computed(() => props.sessions.map((s) => {
    const meta = sessionType(s.type, s.sport_type);
    const ride = RIDES.includes(s.sport_type);
    const numbers = [];
    if (s.distance_km && !ride) numbers.push({ value: fmtNum(s.distance_km), unit: 'km' });
    if (s.duration_min) numbers.push({ value: String(s.duration_min), unit: 'min' });
    if (s.exercises) numbers.push({ value: String(s.exercises), unit: s.exercises === 1 ? 'Übung' : 'Übungen' });
    return {
        ...s,
        meta,
        label: s.appointment ? 'Fester Termin' : ride ? 'Rad' : (sportName(s.sport_type) ?? meta.label),
        day: [dayLabel(s.date), s.day_part].filter(Boolean).join(' · '),
        numbers: numbers.slice(0, 2),
    };
}));
</script>

<template>
    <div v-if="desk" class="flex min-h-[150px] min-w-0 flex-1 gap-3.5" role="list" aria-label="Nächste Einheiten" data-testid="bold-next-desk">
        <component :is="t.href ? Link : 'button'" v-for="(t, i) in tiles.slice(0, 5)" :key="t.id" :href="t.href ?? undefined"
            :type="t.href ? undefined : 'button'" role="listitem" @click="!t.href && t.sheet && emit('open', t.id)"
            class="min-w-0 flex-1 flex-col rounded-[24px] p-[18px] text-left text-[#0B0B12] transition hover:brightness-105 active:scale-[0.98]"
            :class="[t.meta.dot, i >= 4 ? 'hidden 2xl:flex' : (i >= 3 ? 'hidden min-[1150px]:flex' : 'flex')]">
            <span class="block truncate text-[11px] font-extrabold uppercase tracking-[0.08em]">{{ t.day }} · {{ t.label }}</span>
            <span class="mt-2 line-clamp-3 hyphens-auto text-[19px] font-black leading-[1.08] tracking-[-0.03em] [overflow-wrap:break-word]" lang="de">{{ t.title }}</span>
            <span class="min-h-2 flex-1" />
            <span class="flex flex-wrap gap-x-3.5 gap-y-0.5 tabular-nums">
                <span v-for="n in t.numbers" :key="n.unit" class="whitespace-nowrap">
                    <span class="text-[25px] font-black leading-none tracking-[-0.04em]">{{ n.value }}</span>
                    <span class="ml-1 text-[12px] font-extrabold">{{ n.unit }}</span>
                </span>
            </span>
        </component>
    </div>

    <div v-else class="no-scrollbar -mx-4 flex snap-x snap-mandatory scroll-px-4 gap-2.5 overflow-x-auto px-4" role="list" aria-label="Nächste Einheiten" data-testid="bold-next">
        <component :is="t.href ? Link : 'button'" v-for="t in tiles" :key="t.id" :href="t.href ?? undefined"
            :type="t.href ? undefined : 'button'" role="listitem" @click="!t.href && t.sheet && emit('open', t.id)"
            class="flex h-[176px] w-[236px] shrink-0 snap-start flex-col justify-between rounded-[24px] px-4 py-3.5 text-left text-[#0B0B12] transition active:scale-[0.98]"
            :class="t.meta.dot">
            <span class="flex items-baseline justify-between gap-2 text-[11px] font-extrabold uppercase tracking-[0.08em]">
                <span class="min-w-0 truncate">{{ t.label }}</span>
                <span class="shrink-0">{{ t.day }}</span>
            </span>
            <span class="block">
                <span class="mb-2 line-clamp-2 hyphens-auto text-[22px] font-black leading-[1.05] tracking-[-0.04em]" lang="de">{{ t.title }}</span>
                <span class="flex gap-[18px] tabular-nums">
                    <span v-for="n in t.numbers" :key="n.unit" class="whitespace-nowrap">
                        <span class="font-rounded text-[30px] font-black leading-none tracking-[-0.03em]">{{ n.value }}</span>
                        <span class="ml-1 text-[12px] font-extrabold">{{ n.unit }}</span>
                    </span>
                </span>
            </span>
        </component>
    </div>
</template>
