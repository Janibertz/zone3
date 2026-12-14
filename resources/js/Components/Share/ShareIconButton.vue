<script setup>
/** Das Teilen-Symbol oben in den Details einer Einheit (Mockup 1). */
defineEmits(['click']);
</script>

<template>
    <button type="button" aria-label="Teilen" data-testid="share-button"
        class="-mt-1 flex h-9 w-9 shrink-0 items-center justify-center rounded-full text-accent transition-colors hover:bg-surface-3 active:scale-95"
        @click="$emit('click')">
        <svg class="h-[22px] w-[22px]" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true">
            <path stroke-linecap="round" stroke-linejoin="round" d="M12 15V3.5M7.5 8 12 3.5 16.5 8M8 11H6.5A1.5 1.5 0 0 0 5 12.5v7A1.5 1.5 0 0 0 6.5 21h11a1.5 1.5 0 0 0 1.5-1.5v-7a1.5 1.5 0 0 0-1.5-1.5H16" />
        </svg>
    </button>
</template>
