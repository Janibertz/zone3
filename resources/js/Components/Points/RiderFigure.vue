<script setup>
/**
 * Die Radfahrerin (Mockup „Rider“, Paket P2). Farben aus dem Avatar-Studio.
 */
const props = defineProps({
    frame: { type: String, default: '#7B5CFF' },
    accent: { type: String, default: '#C6F432' },
    rims: { type: String, default: '#0B0B12' },
    deep: { type: Boolean, default: true },
    tape: { type: String, default: '#FF7A1A' },
    helmet: { type: String, default: '#FFFFFF' },
    jersey: { type: String, default: '#FF7A1A' },
    shorts: { type: String, default: '#1C1C26' },
    shoes: { type: String, default: '#FFFFFF' },
    glasses: { type: String, default: '#0A84FF' },
    skin: { type: String, default: '#E8B48E' },
    computer: { type: Boolean, default: true },
    bg: { type: String, default: '#0A84FF' },
    stage: { type: Boolean, default: true },
    // P3: Stufe des verbesserbaren Teils und was mit der Stufe des Athleten dazukommt.
    tiers: { type: Object, default: () => ({}) },
    bib: { type: String, default: '' },
    medal: { type: Boolean, default: false },
    gold: { type: Boolean, default: false },
});
const tier = () => props.tiers?.wheels ?? 1;
</script>

<template>
    <svg viewBox="0 0 300 220" role="img" aria-label="Radfahrerin">
        <template v-if="stage">
            <rect x="0" y="0" width="300" height="220" rx="34" :fill="bg" />
            <path d="M0 150c40-16 70 8 110-4s80-20 120-2 50 6 70 0" stroke="#fff" stroke-opacity=".14" stroke-width="3" fill="none" />
            <path d="M0 178c44-12 74 6 112-4s76-16 116 0 52 6 72-2" stroke="#fff" stroke-opacity=".1" stroke-width="3" fill="none" />
            <path d="M18 40h40M30 56h50M210 30h56" stroke="#fff" stroke-opacity=".25" stroke-width="4" stroke-linecap="round" />
            <rect v-if="gold" x="3" y="3" width="294" height="214" rx="31" fill="none" stroke="#FFC21A" stroke-width="6" />
        </template>
        <ellipse cx="150" cy="210" rx="120" ry="6" fill="#000" opacity=".35" />
        <circle cx="70" cy="162" r="44" fill="none" stroke="#111118" stroke-width="7" />
        <circle cx="70" cy="162" :r="deep ? 34 : 39" fill="none" :stroke="rims" :stroke-width="deep ? 14 : 4" />
        <circle cx="70" cy="162" r="5" fill="#2A2A35" />
        <circle cx="232" cy="162" r="44" fill="none" stroke="#111118" stroke-width="7" />
        <circle cx="232" cy="162" :r="deep ? 34 : 39" fill="none" :stroke="rims" :stroke-width="deep ? 14 : 4" />
        <circle cx="232" cy="162" r="5" fill="#2A2A35" />
        <template v-for="cx in [70, 232]" :key="cx">
            <circle v-if="tier() >= 3" :cx="cx" cy="162" r="44" fill="none" stroke="#C6F432" stroke-width="3" opacity=".9" />
            <circle v-if="tier() >= 2" :cx="cx" cy="162" :r="deep ? 34 : 39" fill="none" stroke="#fff" stroke-opacity=".3" :stroke-width="deep ? 14 : 4" stroke-dasharray="3 5" />
            <circle v-if="tier() >= 4" :cx="cx" cy="162" r="27" fill="none" stroke="#FFC21A" stroke-width="2.5" />
        </template>
        <path v-if="!deep" d="M70 126v72M34 162h72M45 137l50 50M95 137l-50 50M232 126v72M196 162h72M207 137l50 50M257 137l-50 50" stroke="#fff" stroke-opacity=".35" stroke-width="1.2" />
        <path d="M70 162 L140 164 L122 92 Z" fill="none" :stroke="frame" stroke-width="7" stroke-linejoin="round" />
        <path d="M140 164 L208 96 L122 92" fill="none" :stroke="frame" stroke-width="8" stroke-linejoin="round" />
        <path d="M208 96 L232 162" :stroke="frame" stroke-width="6" stroke-linecap="round" />
        <path d="M150 130 L196 108" :stroke="accent" stroke-width="4" stroke-linecap="round" />
        <circle cx="140" cy="164" r="13" fill="none" stroke="#2A2A35" stroke-width="4" />
        <path d="M140 164 L70 162" stroke="#2A2A35" stroke-width="2.5" stroke-dasharray="3 3" />
        <path d="M104 86h28" stroke="#0B0B12" stroke-width="7" stroke-linecap="round" />
        <path d="M204 92 L210 82 L232 82 C242 82 244 98 234 100" fill="none" :stroke="tape" stroke-width="6" stroke-linecap="round" stroke-linejoin="round" />
        <rect v-if="computer" x="214" y="70" width="18" height="11" rx="3" fill="#0B0B12" :stroke="accent" stroke-width="2" />
        <path d="M120 84 L158 116 L150 172" :stroke="skin" stroke-width="13" stroke-linecap="round" stroke-linejoin="round" fill="none" />
        <path d="M120 84 L144 120" :stroke="shorts" stroke-width="18" stroke-linecap="round" />
        <path d="M140 176h22" :stroke="shoes" stroke-width="9" stroke-linecap="round" />
        <path d="M120 84 L172 104 L128 150" :stroke="skin" stroke-width="13" stroke-linecap="round" stroke-linejoin="round" fill="none" opacity=".88" />
        <path d="M120 84 L160 100" :stroke="shorts" stroke-width="18" stroke-linecap="round" />
        <path d="M120 154h20" :stroke="shoes" stroke-width="9" stroke-linecap="round" />
        <path d="M112 80 C130 54 168 44 190 52 L196 66 C170 66 140 80 126 94 Z" :fill="jersey" />
        <path d="M124 78 C142 62 166 54 186 56" :stroke="accent" stroke-width="6" fill="none" stroke-linecap="round" />
        <path d="M188 58 L206 76 L222 82" :stroke="skin" stroke-width="11" stroke-linecap="round" stroke-linejoin="round" fill="none" />
        <path d="M188 58 L198 68" :stroke="jersey" stroke-width="14" stroke-linecap="round" />
        <path d="M190 52c0-12 8-20 18-20s18 8 18 18-6 18-18 18c-10 0-18-6-18-16z" :fill="skin" />
        <path d="M186 44c2-14 14-22 26-20s20 10 22 22c-10-2-36-6-48-2z" :fill="helmet" />
        <path d="M192 34h14M200 28h12" stroke="#fff" stroke-opacity=".5" stroke-width="2.5" stroke-linecap="round" />
        <path d="M210 46h18c0 6-4 9-9 9s-9-3-9-9z" :fill="glasses" />
        <template v-if="bib">
            <rect x="16" y="70" width="34" height="24" rx="4" fill="#fff" />
            <text x="33" y="87" text-anchor="middle" font-family="Inter, sans-serif" font-weight="900" font-size="14" fill="#0B0B12">{{ bib }}</text>
        </template>
        <template v-if="medal">
            <path d="M266 12l8 16 8-16" stroke="#FF4D6D" stroke-width="4" fill="none" />
            <circle cx="274" cy="34" r="9" fill="#FFC21A" />
            <circle cx="274" cy="34" r="4.5" fill="#E0A000" />
        </template>
    </svg>
</template>
