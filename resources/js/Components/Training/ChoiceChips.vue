<script setup>
/**
 * Auswahl als Chips (Mockup „Rad“: WOFÜR, AM LIEBSTEN, SAISON). Mit
 * `multiple` ist der Wert eine Liste.
 */
const props = defineProps({
    modelValue: { type: [String, Number, Array, Boolean], default: null },
    options:    { type: Array, required: true },   // [{ value, label }]
    multiple:   { type: Boolean, default: false },
    label:      { type: String, default: null },
});
const emit = defineEmits(['update:modelValue']);

const active = (v) => props.multiple ? (props.modelValue ?? []).includes(v) : props.modelValue === v;

function pick(v) {
    if (!props.multiple) return emit('update:modelValue', v);
    const list = [...(props.modelValue ?? [])];
    const i = list.indexOf(v);
    if (i === -1) list.push(v); else list.splice(i, 1);
    emit('update:modelValue', list);
}
</script>

<template>
    <div>
        <p v-if="label" class="mb-2 text-[12px] font-semibold uppercase tracking-wide text-ink-3">{{ label }}</p>
        <div class="flex flex-wrap gap-2">
            <button v-for="o in options" :key="String(o.value)" type="button"
                class="min-h-[40px] rounded-full px-4 text-[15px] font-semibold transition active:scale-[0.97]"
                :class="active(o.value) ? 'bg-accent text-on-accent' : 'bg-surface text-ink-2'"
                :aria-pressed="active(o.value)" @click="pick(o.value)">{{ o.label }}</button>
        </div>
    </div>
</template>
