<script setup>
import { computed } from 'vue';
import { Link } from '@inertiajs/vue3';

/**
 * „Deine Sportarten“ (Konzept 3): Laufen, Kraft, Rad, Schwimmen als Karten.
 * Am Telefon gestapelt wie Karten in Wallet, am Desktop untereinander. Jede
 * Karte führt auf ihre Unterseite. Am Desktop lässt sich die Rad-Karte in
 * die Woche ziehen (Lieblingstag), wo die Woche danebensteht.
 */
const props = defineProps({
    sports:    { type: Object, required: true },
    /** stack = Wallet-Stapel (Telefon), list = untereinander (Desktop). */
    variant:   { type: String, default: 'stack' },
    /** Rad-Karte ziehbar (nur neben der Woche). */
    draggable: { type: Boolean, default: false },
});

const CARDS = [
    { key: 'run',      name: 'Laufen',    route: 'more.run',      bg: 'linear-gradient(135deg,#0A84FF,#0040DD)' },
    { key: 'strength', name: 'Kraft',     route: 'more.strength', bg: 'linear-gradient(135deg,#636366,#D1D1D6)' },
    { key: 'bike',     name: 'Rad',       route: 'more.bike',     bg: 'linear-gradient(135deg,#BF5AF2,#7D2BB8)' },
    { key: 'swim',     name: 'Schwimmen', route: 'more.swim',     bg: 'linear-gradient(135deg,#64D2FF,#0A84FF)' },
];

const cards = computed(() => CARDS.map(c => ({ ...c, ...(props.sports[c.key] ?? {}) })));

function onDragStart(e, card) {
    e.dataTransfer.setData('text/zone3-sport', card.key);
    e.dataTransfer.effectAllowed = 'copy';
}
</script>

<template>
    <!-- Ausgeschaltete Karten bleiben deckend (sonst scheint die Karte darunter
         durch, Kraft sah blau aus); nur ihre Schrift tritt zurück, wie im Mockup. -->
    <div v-if="variant === 'stack'" class="relative" :style="{ height: `${62 * (cards.length - 1) + 136}px` }">
        <Link v-for="(c, i) in cards" :key="c.key" :href="route(c.route)"
            class="absolute inset-x-0 h-[136px] rounded-[22px] px-[18px] py-4 shadow-[0_-6px_18px_rgba(0,0,0,.35)] transition-transform active:scale-[0.99]"
            :class="c.on ? 'text-white' : 'text-white/60'"
            :style="{ top: `${i * 62}px`, background: c.bg }">
            <span class="flex items-center gap-3">
                <span class="text-[20px] font-extrabold">{{ c.name }}</span>
                <span class="ml-auto truncate text-[15px] font-bold">{{ c.title }}</span>
            </span>
            <span class="mt-0.5 block truncate text-[13px] opacity-85">{{ c.line }}</span>
        </Link>
    </div>

    <div v-else class="space-y-3">
        <Link v-for="c in cards" :key="c.key" :href="route(c.route)"
            :draggable="draggable && c.key === 'bike'" @dragstart="onDragStart($event, c)"
            class="block rounded-[18px] px-4 py-3.5 transition hover:brightness-110 active:scale-[0.99]"
            :class="c.on ? 'text-white' : 'text-white/60'"
            :style="{ background: c.bg }">
            <span class="flex items-center gap-3">
                <span class="text-[18px] font-extrabold">{{ c.name }}</span>
                <span class="ml-auto text-[22px] font-extrabold">{{ c.short }}</span>
            </span>
            <span class="block truncate text-[13px] opacity-85">{{ c.line }}</span>
            <span v-if="draggable && c.key === 'bike'" class="mt-1 block text-[11px] opacity-80">⠿ auf einen Tag ziehen = Lieblingstag</span>
        </Link>
    </div>
</template>
