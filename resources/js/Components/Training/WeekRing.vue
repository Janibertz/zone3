<script setup>
import { computed } from 'vue';
import { Link } from '@inertiajs/vue3';
import { DAY_SHORT, PART_KINDS, hoursClock } from '@/Composables/useTrainingSetup';

/**
 * Die Woche als Ring auf „Ich“ (Konzept 3, Mockup „Ich“). Sieben Bögen ab
 * oben im Uhrzeigersinn, Montag zuerst; wie weit ein Bogen gefüllt ist,
 * sagt die Zeit des Tages (der längste Tag ist voll), die Farben, was der
 * Plan dort setzt. Ein Tipp führt in die Woche.
 */
const props = defineProps({
    overview: { type: Object, required: true },
});

const R = 104;
const C = 120;
const SECTOR = 360 / 7;
// Runde Enden ragen um die halbe Strichbreite (12 px ≈ 6,6°) über den Bogen hinaus.
const CAP = (12 / (2 * Math.PI * R)) * 360;
const GAP = 3;

function point(deg, r = R) {
    const a = (deg - 90) * (Math.PI / 180);
    return [C + r * Math.cos(a), C + r * Math.sin(a)];
}

function arc(from, to) {
    if (to - from < 0.01) to = from + 0.01;
    const [x1, y1] = point(from);
    const [x2, y2] = point(to);
    const large = to - from > 180 ? 1 : 0;
    return `M${x1.toFixed(1)},${y1.toFixed(1)} A${R},${R} 0 ${large} 1 ${x2.toFixed(1)},${y2.toFixed(1)}`;
}

const maxMin = computed(() => Math.max(60, ...props.overview.days.map(d => d.minutes || 0)));

const sectors = computed(() => props.overview.days.map((d, i) => {
    const from = i * SECTOR + GAP + CAP;
    const to = (i + 1) * SECTOR - GAP - CAP;
    const span = to - from;
    const filled = d.available ? span * Math.min(1, (d.minutes || 0) / maxMin.value) : 0;

    let parts = [];
    if (filled > 0) {
        const list = d.parts === null ? [{ kind: null, minutes: 1 }] : d.parts.filter(p => p.minutes > 0);
        const total = list.reduce((s, p) => s + p.minutes, 0);
        let at = from;
        parts = list.map((p) => {
            const len = total ? filled * (p.minutes / total) : 0;
            const seg = { d: arc(at, at + len), color: p.kind ? (PART_KINDS[p.kind]?.stroke ?? 'rgb(var(--z-accent))') : 'rgb(var(--z-accent))' };
            at += len;
            return seg;
        });
    }

    const [lx, ly] = point(i * SECTOR + SECTOR / 2, 70);
    return { track: arc(from, to), parts, label: DAY_SHORT[i], lx, ly: ly + 4, free: !d.available };
}));
</script>

<template>
    <Link :href="route('more.week')" class="flex flex-col items-center" aria-label="Deine Woche gestalten">
        <div class="relative h-[240px] w-[240px]">
            <svg width="240" height="240" viewBox="0 0 240 240" aria-hidden="true">
                <g v-for="(s, i) in sectors" :key="i">
                    <path :d="s.track" stroke="rgb(var(--z-surface-2))" stroke-width="24" fill="none" stroke-linecap="round" />
                    <path v-for="(p, n) in s.parts" :key="n" :d="p.d" :stroke="p.color" stroke-width="24" fill="none" stroke-linecap="round" />
                    <text :x="s.lx" :y="s.ly" text-anchor="middle" font-size="12" font-weight="700"
                        fill="rgb(var(--z-ink))" :opacity="s.free ? 0.35 : 1">{{ s.label }}</text>
                </g>
            </svg>
            <div class="absolute inset-0 flex flex-col items-center justify-center">
                <span class="mt-3.5 text-[12px] font-semibold text-ink-3">Deine Woche</span>
                <span class="font-rounded text-[42px] font-extrabold leading-none tracking-[-0.02em] text-ink">
                    {{ hoursClock(overview.total_min) }}<span class="text-[17px] font-semibold text-ink-3"> h</span>
                </span>
                <span class="mt-1.5 text-[13px] font-semibold text-accent">Gestalten ›</span>
            </div>
        </div>
        <span class="mt-0.5 px-4 text-center text-[13px] text-ink-3">{{ overview.summary }}</span>
    </Link>
</template>
