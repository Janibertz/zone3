<script setup>
/**
 * Zeit je Zone als ein Band (Board „Aktivität“): breite Abschnitte tragen
 * „Z2 · 29 min“, schmale nur ihre Farbe. Darunter liest ein Screenreader
 * alle Zonen.
 */
defineProps({
    // [{ key, label, pct, minutes, bg }]
    zones: { type: Array, required: true },
});
</script>

<template>
    <div data-testid="bold-zones">
        <div class="flex h-[26px] gap-[2px] overflow-hidden rounded-[10px] text-[11px] font-black" aria-hidden="true">
            <span v-for="z in zones.filter((z) => z.pct > 0)" :key="z.key" class="flex min-w-[6px] items-center justify-center overflow-hidden whitespace-nowrap"
                :class="[z.bg, z.key === 'z1' ? 'text-canvas' : 'text-[#0B0B12]']" :style="{ flex: z.pct }">
                <template v-if="z.pct >= 24">{{ z.label }} · {{ z.minutes }} min</template>
                <template v-else-if="z.pct >= 9">{{ z.label }}</template>
            </span>
        </div>
        <p class="sr-only">Zeit je Zone: {{ zones.filter((z) => z.pct > 0).map((z) => `${z.label} ${z.minutes} Minuten`).join(', ') }}</p>
    </div>
</template>
