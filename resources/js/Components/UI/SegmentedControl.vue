<script setup>
/**
 * iOS-style segmented control — replaces the tab-button rows that are
 * hand-rolled on the Profile, Plan and Statistics pages.
 *
 * options: [{ value, label }]
 */
defineProps({
    modelValue: { type: [String, Number], default: null },
    options:    { type: Array, required: true },
    /** `lg`: 15 px, höher — für Auswahlen in Formularen (Onboarding, Mockup 04.12.2026). */
    size:       { type: String, default: 'md' },
});

defineEmits(['update:modelValue']);
</script>

<template>
    <!--
        whitespace-nowrap plus overflow-x-auto: bei vier Reitern („Alle,
        Laufen, Rad, Schwimmen") wird es auf einem 375-Pixel-Telefon knapp.
        Passen sie, verteilt flex-1 sie gleichmaessig; passen sie nicht,
        schiebt sich die Leiste seitlich, statt die Beschriftung umbrechen zu
        lassen.
    -->
    <div class="no-scrollbar flex overflow-x-auto bg-surface-2 p-0.5" :class="size === 'lg' ? 'gap-0.5 rounded-[10px]' : 'rounded-[9px]'" role="tablist">
        <button
            v-for="opt in options"
            :key="opt.value"
            type="button"
            role="tab"
            :aria-selected="modelValue === opt.value"
            class="flex-1 whitespace-nowrap font-semibold transition duration-200 ease-out-strong"
            :class="[size === 'lg' ? 'min-h-[36px] rounded-[9px] px-1.5 py-2 text-[15px]' : 'min-h-[32px] rounded-[7px] px-3 py-1.5 text-[13px]', modelValue === opt.value
                ? 'bg-surface text-ink shadow-[0_1px_3px_rgb(0_0_0/0.12),0_1px_1px_rgb(0_0_0/0.04)] dark:bg-surface-3'
                : 'text-ink-2 hover:text-ink']"
            @click="$emit('update:modelValue', opt.value)"
        >
            {{ opt.label }}
        </button>
    </div>
</template>
