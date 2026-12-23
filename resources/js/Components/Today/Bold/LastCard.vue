<script setup>
/**
 * Eine Karte unter „Zuletzt“ im mutigen Design (Telefon, Board „Heute ·
 * weiter unten“, Jan 23.12.2026): die Strecke in der Farbe der Einheit auf
 * der Kartenfläche, oben Sport und Tag, unten die Zahlen. Ohne Strecke
 * (Laufband, Rolle, Becken, Kraft) steht der Name groß in der Mitte.
 */
import { computed } from 'vue';
import { Link } from '@inertiajs/vue3';
import { distanceOf, hours, speedOf } from '@/Composables/useFormat';
import { activityHref } from '@/Composables/useActivityLink';
import { activityType } from '@/Composables/useActivityTypes';
import { sessionType } from '@/Composables/useSessionTypes';

const props = defineProps({
    activity: { type: Object, required: true },
});

const meta = computed(() => sessionType(props.activity.photo_type, props.activity.sport_type));
const label = computed(() => activityType(props.activity.type).label);

const stats = computed(() => {
    const a = props.activity;
    const out = [];
    const dist = distanceOf(a);
    const speed = speedOf(a);
    if (dist) out.push(dist);
    if (dist && speed) out.push({ value: speed.value, unit: speed.unit });
    if (!dist && a.moving_time) out.push(hours(a.moving_time));
    if (!dist && a.sets) out.push({ value: String(a.sets), unit: a.sets === 1 ? 'Satz' : 'Sätze' });
    if (a.hr && out.length < 3) out.push({ value: String(a.hr), unit: 'bpm' });
    return out;
});
</script>

<template>
    <Link :href="activityHref(activity.id, '/dashboard')" data-testid="bold-last" class="relative flex h-[190px] flex-col justify-between overflow-hidden rounded-[24px] bg-surface px-4 py-3.5 transition active:scale-[0.99]"
        :aria-label="`Zuletzt: ${activity.name}`">
        <svg v-if="activity.path" viewBox="0 0 300 200" preserveAspectRatio="xMidYMid meet" aria-hidden="true"
            class="absolute inset-x-4 bottom-[52px] top-9 h-[calc(100%-5.5rem)] w-[calc(100%-2rem)]" :class="meta.plain">
            <path :d="activity.path" fill="none" stroke="currentColor" stroke-width="12" stroke-linecap="round" stroke-linejoin="round" opacity=".22" />
            <path :d="activity.path" fill="none" stroke="currentColor" stroke-width="4" stroke-linecap="round" stroke-linejoin="round" />
        </svg>
        <span class="relative flex items-baseline justify-between gap-2 text-[11px] font-extrabold uppercase tracking-[0.08em]">
            <span class="min-w-0 truncate" :class="meta.plain">{{ label }}</span>
            <span class="shrink-0 text-ink-3">{{ activity.day }}</span>
        </span>
        <span v-if="!activity.path" class="relative line-clamp-2 hyphens-auto text-[22px] font-black leading-[1.05] tracking-[-0.04em] text-ink" lang="de">{{ activity.name }}</span>
        <!-- Einheit unter der Zahl wie im Mockup; was nicht mehr passt, fällt weg. -->
        <span class="relative flex max-h-[44px] flex-wrap gap-x-5 overflow-hidden tabular-nums">
            <span v-for="s in stats" :key="s.unit" class="flex h-[44px] flex-col justify-between whitespace-nowrap">
                <span class="font-rounded text-[28px] font-black leading-none tracking-[-0.03em] text-ink">{{ s.value }}</span>
                <span class="text-[11px] font-extrabold leading-none text-ink-3">{{ s.unit }}</span>
            </span>
        </span>
    </Link>
</template>
