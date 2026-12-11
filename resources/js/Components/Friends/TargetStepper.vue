<script setup>
/** Das Wochenziel in Fünferschritten: − 85 % +. */
const props = defineProps({
    modelValue: { type: Number, required: true },
    min:  { type: Number, default: 50 },
    max:  { type: Number, default: 100 },
    step: { type: Number, default: 5 },
});
const emit = defineEmits(['update:modelValue']);
const move = (by) => emit('update:modelValue', Math.max(props.min, Math.min(props.max, props.modelValue + by)));
</script>

<template>
    <div class="flex shrink-0 items-center gap-2">
        <button type="button" class="flex h-9 w-9 items-center justify-center rounded-full bg-surface-2 text-[20px] font-semibold text-accent transition active:scale-[0.94] disabled:opacity-30"
            :disabled="modelValue <= min" aria-label="Ziel senken" @click="move(-step)">−</button>
        <span class="w-[58px] text-center font-rounded text-[20px] font-bold text-ink" aria-live="polite">{{ modelValue }}&nbsp;%</span>
        <button type="button" class="flex h-9 w-9 items-center justify-center rounded-full bg-surface-2 text-[20px] font-semibold text-accent transition active:scale-[0.94] disabled:opacity-30"
            :disabled="modelValue >= max" aria-label="Ziel erhöhen" @click="move(step)">+</button>
    </div>
</template>
