<script setup>
import { Link } from '@inertiajs/vue3';

/**
 * Kopf einer Sportart-Seite (Mockup „Rad“): große Karte in der Farbe der
 * Sportart, oben Schließen und der Schalter, darunter die drei Werte.
 */
defineProps({
    name:     { type: String, required: true },
    subtitle: { type: String, default: null },
    gradient: { type: String, required: true },
    back:     { type: String, required: true },
    /** Null = kein Schalter (Laufen, Schwimmen). */
    on:       { type: Boolean, default: null },
    stats:    { type: Array, default: () => [] },
});

defineEmits(['update:on']);
</script>

<template>
    <section class="rounded-[22px] p-5 text-white" :style="{ background: gradient }">
        <div class="flex items-center justify-between">
            <Link :href="back" aria-label="Zurück zu Ich"
                class="flex h-9 w-9 items-center justify-center rounded-full bg-white/20 text-[18px] font-semibold active:scale-[0.95]">✕</Link>
            <button v-if="on !== null" type="button" role="switch" :aria-checked="on" :aria-label="`${name} im Plan`"
                class="relative inline-flex h-[31px] w-[51px] shrink-0 rounded-full p-0.5 transition-colors duration-200 ease-out-strong"
                :class="on ? 'bg-white/90' : 'bg-white/25'"
                @click="$emit('update:on', !on)">
                <span class="h-[27px] w-[27px] rounded-full shadow-[0_2px_4px_rgb(0_0_0/0.2)] transition-transform duration-200 ease-out-strong"
                    :class="on ? 'translate-x-5 bg-success' : 'translate-x-0 bg-white'" />
            </button>
        </div>
        <h1 class="mt-5 text-[34px] font-black leading-tight tracking-[-0.035em]">{{ name }}</h1>
        <p v-if="subtitle" class="mt-0.5 text-[15px] opacity-85">{{ subtitle }}</p>
        <div v-if="stats.length" class="mt-5 grid gap-3" :style="{ gridTemplateColumns: `repeat(${stats.length}, minmax(0, 1fr))` }">
            <div v-for="s in stats" :key="s.label">
                <p class="text-[11px] font-semibold uppercase tracking-wide opacity-75">{{ s.label }}</p>
                <p class="mt-0.5 truncate font-rounded text-[24px] font-extrabold">{{ s.value }}</p>
            </div>
        </div>
    </section>
</template>
