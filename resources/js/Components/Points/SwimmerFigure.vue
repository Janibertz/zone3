<script setup>
/**
 * Der Schwimmer (Mockup „Swimmer“, Paket P2). Leer heißt: Teil weg.
 */
const props = defineProps({
    cap: { type: String, default: '#FF4D6D' },
    goggles: { type: String, default: '#FFC21A' },
    suit: { type: String, default: '#0B0B12' },
    accent: { type: String, default: '#C6F432' },
    skin: { type: String, default: '#E8B48E' },
    paddles: { type: String, default: '' },
    buoy: { type: String, default: '' },
    fins: { type: String, default: '#7B5CFF' },
    lane: { type: Boolean, default: true },
    bg: { type: String, default: '#00B4D8' },
    // P3: Stufe des verbesserbaren Teils und was mit der Stufe des Athleten dazukommt.
    tiers: { type: Object, default: () => ({}) },
    bib: { type: String, default: '' },
    medal: { type: Boolean, default: false },
    gold: { type: Boolean, default: false },
});
const tier = () => props.tiers?.suit ?? 1;
</script>

<template>
    <svg viewBox="0 0 300 200" role="img" aria-label="Schwimmer">
        <rect x="0" y="0" width="300" height="200" rx="34" :fill="bg" />
        <rect v-if="gold" x="3" y="3" width="294" height="194" rx="31" fill="none" stroke="#FFC21A" stroke-width="6" />
        <rect x="0" y="104" width="300" height="96" fill="#000" opacity=".18" />
        <path d="M0 30h300M0 70h300" stroke="#fff" stroke-opacity=".12" stroke-width="2" stroke-dasharray="10 8" />
        <template v-if="lane">
            <path d="M0 186h300" stroke="#FFC21A" stroke-width="6" stroke-dasharray="14 10" />
            <path d="M0 186h300" stroke="#FF4D6D" stroke-width="6" stroke-dasharray="14 10" stroke-dashoffset="12" />
        </template>
        <path d="M140 120 L92 150" :stroke="skin" stroke-width="12" stroke-linecap="round" opacity=".7" />
        <rect v-if="paddles" x="78" y="144" width="22" height="14" rx="4" :fill="paddles" transform="rotate(-30 89 151)" />
        <path d="M30 112 L64 108" :stroke="skin" stroke-width="12" stroke-linecap="round" />
        <path d="M30 122 L64 118" :stroke="skin" stroke-width="12" stroke-linecap="round" opacity=".8" />
        <template v-if="fins">
            <path d="M32 104 L6 92 L4 108 Z" :fill="fins" />
            <path d="M32 118 L8 126 L12 138 Z" :fill="fins" opacity=".85" />
        </template>
        <path d="M60 102 C100 96 170 96 214 102 L214 124 C170 130 100 130 60 124 Z" :fill="skin" />
        <path d="M60 102 C80 99 110 98 126 98 L126 128 C110 128 80 127 60 124 Z" :fill="suit" />
        <path v-if="tier() >= 2" d="M74 101 L74 126M90 99.5 L90 127.5" :stroke="accent" stroke-width="3" opacity=".8" />
        <path v-if="tier() >= 3" d="M60 113 C90 111 110 111 126 113" stroke="#C6F432" stroke-width="3" />
        <path d="M126 98 L126 128" :stroke="tier() >= 4 ? '#FFC21A' : accent" stroke-width="5" />
        <rect v-if="buoy" x="82" y="100" width="26" height="22" rx="9" :fill="buoy" />
        <path d="M200 104 C206 72 226 52 252 64 L270 96" :stroke="skin" stroke-width="12" stroke-linecap="round" stroke-linejoin="round" fill="none" />
        <rect v-if="paddles" x="262" y="90" width="22" height="14" rx="4" :fill="paddles" transform="rotate(50 273 97)" />
        <path d="M214 100c0-14 10-22 22-22s20 8 20 20-8 22-20 22c-12 0-22-8-22-20z" :fill="skin" />
        <path d="M214 100c-2-16 10-26 24-24s20 12 18 22c-12-4-28-4-42 2z" :fill="cap" />
        <path d="M222 84h14" stroke="#fff" stroke-opacity=".55" stroke-width="3" stroke-linecap="round" />
        <rect x="236" y="98" width="16" height="9" rx="4.5" :fill="goggles" />
        <path d="M214 103h22" stroke="#0B0B12" stroke-width="2" />
        <path d="M236 112c4 3 8 3 12 0" stroke="#1A1A22" stroke-width="2.4" stroke-linecap="round" fill="none" />
        <path d="M0 108c20-6 30 6 50 0s30-6 50 0 30 6 50 0 30-6 50 0 30 6 50 0 30-6 50 0" stroke="#fff" stroke-opacity=".7" stroke-width="3" fill="none" />
        <circle cx="276" cy="78" r="5" fill="#fff" opacity=".7" />
        <circle cx="286" cy="66" r="3" fill="#fff" opacity=".6" />
        <circle cx="264" cy="70" r="3" fill="#fff" opacity=".5" />
        <circle cx="12" cy="98" r="4" fill="#fff" opacity=".6" />
        <circle cx="22" cy="90" r="3" fill="#fff" opacity=".5" />
        <template v-if="bib">
            <rect x="16" y="14" width="34" height="24" rx="4" fill="#fff" />
            <text x="33" y="31" text-anchor="middle" font-family="Inter, sans-serif" font-weight="900" font-size="14" fill="#0B0B12">{{ bib }}</text>
        </template>
        <template v-if="medal">
            <path d="M266 12l8 16 8-16" stroke="#FF4D6D" stroke-width="4" fill="none" />
            <circle cx="274" cy="34" r="9" fill="#FFC21A" />
            <circle cx="274" cy="34" r="4.5" fill="#E0A000" />
        </template>
    </svg>
</template>
