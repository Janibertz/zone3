<script setup>
import { computed } from 'vue';

/**
 * Der Balken des Wochenziels: gefüllt bis zur Plantreue der Crew, mit einer
 * Marke am Ziel. Grün, sobald das Ziel steht.
 */
const props = defineProps({
    pct:     { type: Number, default: null },
    target:  { type: Number, required: true },
    reached: { type: Boolean, default: false },
});

const width = computed(() => `${Math.max(0, Math.min(100, props.pct ?? 0))}%`);
</script>

<template>
    <div class="relative h-2.5" role="img" :aria-label="pct === null ? `Ziel ${target} %` : `${pct} % von ${target} %`">
        <div class="absolute inset-0 overflow-hidden rounded-full bg-surface-2">
            <div class="h-full rounded-full transition-[width] duration-500 ease-out-strong" :class="reached ? 'bg-success' : 'bg-accent'" :style="{ width }" />
        </div>
        <span class="absolute -bottom-1 -top-1 w-[3px] -translate-x-1/2 rounded-full bg-ink" :style="{ left: `${target}%` }" aria-hidden="true" />
    </div>
</template>
