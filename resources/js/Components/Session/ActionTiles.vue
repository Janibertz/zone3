<script setup>
/**
 * Die häufigsten Aktionen einer Einheit als Kacheln (Mockup „Zone3
 * Einheit-Details neu“, 20.12.2026): Anderer Tag, Zusammen laufen, Teilen.
 * Was fehlt, fällt weg; die übrigen teilen sich die Breite. Beschriftungen
 * brechen in der Kachel um, nie über ihren Rand.
 */
defineProps({
    /** [{ key, label, icon: 'calendar' | 'people' | 'share' }] */
    tiles: { type: Array, required: true },
});
defineEmits(['pick']);
</script>

<template>
    <div v-if="tiles.length" class="grid gap-2" :style="{ gridTemplateColumns: `repeat(${tiles.length}, minmax(0, 1fr))` }">
        <button v-for="t in tiles" :key="t.key" type="button"
            class="flex min-h-[92px] min-w-0 flex-col justify-between gap-2 rounded-[20px] bg-surface-2 p-2.5 min-[360px]:p-3.5 text-left transition-colors active:bg-surface-3"
            @click="$emit('pick', t.key)">
            <svg v-if="t.icon === 'calendar'" class="text-accent" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" aria-hidden="true"><rect x="3" y="5" width="18" height="16" rx="3" /><path d="M3 10h18M8 3v4M16 3v4" /></svg>
            <svg v-else-if="t.icon === 'people'" class="text-accent" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" aria-hidden="true"><circle cx="9" cy="8" r="3.5" /><circle cx="17" cy="9" r="2.5" /><path d="M3 20c0-3.3 2.7-6 6-6s6 2.7 6 6M15 14.5c3 0 6 1.8 6 5.5" /></svg>
            <svg v-else class="text-accent" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 15V3M7 8l5-5 5 5M5 13v6a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2v-6" /></svg>
            <span class="break-words text-[12px] font-extrabold leading-[1.2] text-ink min-[360px]:text-[15px]">{{ t.label }}</span>
        </button>
    </div>
</template>
