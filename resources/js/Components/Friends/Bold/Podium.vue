<script setup>
import { computed } from 'vue';
import Face from './Face.vue';

/**
 * Die ersten drei der Bestenliste als Podest (Board „Freunde · Bestenliste“):
 * Platz 2 links, Platz 1 in der Mitte, Platz 3 rechts. Nur Zeilen mit Platz.
 */
const props = defineProps({
    rows:  { type: Array, required: true },
    value: { type: Function, required: true },
});

const STEPS = {
    1: { fill: 'bg-sport-long',  height: 'h-[150px]', tilt: '' },
    2: { fill: 'bg-sport-easy',  height: 'h-[110px]', tilt: '-rotate-[1.5deg]' },
    3: { fill: 'bg-sport-tempo', height: 'h-[86px]',  tilt: 'rotate-[1.5deg]' },
};

const places = computed(() => [2, 1, 3]
    .map((rank, i) => ({ row: props.rows[rank - 1], rank, ...STEPS[rank], i }))
    .filter((p) => p.row));
</script>

<template>
    <ol class="flex items-end gap-2.5" data-testid="bold-podium" aria-label="Die ersten drei">
        <li v-for="p in places" :key="p.row.id" class="flex min-w-0 flex-1 flex-col items-center" :class="p.tilt" :style="{ order: p.i }">
            <Face :user="p.row" class="h-12 w-12 text-[16px]" :class="p.row.me ? 'ring-[3px] ring-ink' : null" />
            <p class="mt-1.5 max-w-full truncate text-[13px] font-black text-ink">{{ p.row.me ? 'Du' : p.row.first }}</p>
            <div class="mt-1.5 flex w-full flex-col items-center justify-center rounded-b-lg rounded-t-[22px] px-1 text-[#0B0B12]" :class="[p.fill, p.height]">
                <span class="font-rounded font-black leading-none tracking-[-0.03em]" :class="String(value(p.row)).length > 5 ? 'text-[20px]' : 'text-[32px] max-[359px]:text-[26px]'">{{ value(p.row) }}</span>
                <span class="mt-1.5 text-[11px] font-black uppercase tracking-[0.06em] opacity-70">Platz {{ p.rank }}</span>
            </div>
        </li>
    </ol>
</template>
