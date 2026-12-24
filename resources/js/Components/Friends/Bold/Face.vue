<script setup>
import { computed } from 'vue';

/**
 * Das runde Gesicht in den mutigen Freunde-Ansichten: auf einer Farbfläche
 * dunkel (`dark`), sonst in der Aktionsfarbe. Größe über Klassen vom Aufrufer.
 */
const props = defineProps({
    user: { type: Object, required: true },
    dark: { type: Boolean, default: false },
});

const initials = computed(() => {
    if (props.user.initials) return props.user.initials;
    const name = (props.user.name ?? props.user.first ?? '').trim();
    const parts = name.split(' ').filter(Boolean);
    if (parts.length >= 2) return (parts[0][0] + parts[parts.length - 1][0]).toUpperCase();
    return (name || 'U').slice(0, 2).toUpperCase();
});
</script>

<template>
    <span class="flex shrink-0 items-center justify-center overflow-hidden rounded-full font-black leading-none"
        :class="dark ? 'bg-[#0B0B12] text-white' : 'bg-accent text-on-accent'" aria-hidden="true">
        <img v-if="user.avatar" :src="`/storage/${user.avatar}`" alt="" class="h-full w-full object-cover" />
        <template v-else>{{ initials }}</template>
    </span>
</template>
