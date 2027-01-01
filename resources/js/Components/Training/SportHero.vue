<script setup>
import { computed } from 'vue';
import { Link } from '@inertiajs/vue3';
import BackLink from '@/Components/UI/BackLink.vue';
import { sessionType } from '@/Composables/useSessionTypes';
import { useBold } from '@/Composables/useBold';
import { useBelowLg } from '@/Composables/useBelowLg';

/**
 * Kopf einer Sportart-Seite (Mockup „Rad“): große Karte in der Farbe der
 * Sportart, oben Schließen und der Schalter, darunter die drei Werte.
 *
 * Mutiges Design (Vorschau, am Telefon): mit `sport` trägt die Karte die
 * Sportfarbe aus `sessionType()` und dunkle Schrift wie jede Sportfläche,
 * statt des alten Verlaufs.
 */
const props = defineProps({
    name:     { type: String, required: true },
    subtitle: { type: String, default: null },
    gradient: { type: String, required: true },
    /** Typ für `sessionType()`: strength, bike, swim. */
    sport:    { type: String, default: null },
    back:     { type: String, required: true },
    /** Null = kein Schalter (Laufen, Schwimmen). */
    on:       { type: Boolean, default: null },
    stats:    { type: Array, default: () => [] },
});

defineEmits(['update:on']);

const newLook = useBold();
const belowLg = useBelowLg();
const tone = computed(() => (props.sport && newLook.value && belowLg.value ? sessionType(props.sport) : null));
</script>

<template>
    <section class="p-5" :class="tone ? ['rounded-[28px]', tone.dot, tone.on] : 'rounded-[22px] text-white'"
        :style="tone ? null : { background: gradient }" :data-testid="tone ? 'bold-sport-hero' : null">
        <div class="flex items-center justify-between">
            <BackLink :href="back" label="Ich" tone="inherit" class="-ml-1">
                <Link :href="back" aria-label="Zurück zu Ich"
                    class="flex h-9 w-9 items-center justify-center rounded-full text-[18px] font-semibold active:scale-[0.95]"
                    :class="tone ? 'bg-[#0B0B12]/15' : 'bg-white/20'">✕</Link>
            </BackLink>
            <button v-if="on !== null" type="button" role="switch" :aria-checked="on" :aria-label="`${name} im Plan`"
                class="relative inline-flex h-[31px] w-[51px] shrink-0 rounded-full p-0.5 transition-colors duration-200 ease-out-strong"
                :class="tone ? (on ? 'bg-[#0B0B12]' : 'bg-[#0B0B12]/25') : (on ? 'bg-white/90' : 'bg-white/25')"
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
                <p class="mt-0.5 truncate font-rounded text-[24px] font-extrabold max-[359px]:text-[19px]">{{ s.value }}</p>
            </div>
        </div>
    </section>
</template>
