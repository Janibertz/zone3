<script setup>
/**
 * Das verbesserbare Teil groß (Mockup „Upgrade“, Paket P3): Schuh, Laufrad
 * oder Anzug, je Stufe (1 Einsteiger … 4 Profi) mit mehr Details.
 */
defineProps({
    part: { type: String, required: true },
    color: { type: String, default: '#2BD67B' },
    tier: { type: Number, default: 1 },
    name: { type: String, default: '' },
});
</script>

<template>
    <svg viewBox="0 0 300 160" role="img" :aria-label="name">
        <template v-if="part === 'shoes'">
            <template v-if="tier >= 3">
                <path d="M10 122c20-14 30-4 46-18 4 10-2 16 8 18-14 6-34 8-54 0z" fill="#FFC21A" />
                <path d="M20 128c14-6 24-2 36-8-2 6 4 8 8 8-14 4-30 4-44 0z" fill="#FF7A1A" />
            </template>
            <path d="M58 124c0-24 16-50 40-58 20 16 50 22 84 20 30-2 56 8 66 26 6 10 2 20-10 20H70c-8 0-12-2-12-8z" :fill="color" />
            <path d="M118 70l12 10M130 64l12 10M142 60l12 10" stroke="#fff" stroke-width="4" stroke-linecap="round" />
            <path d="M120 112c20-16 48-20 84-12-30 0-54 6-74 18z" fill="#fff" opacity=".85" />
            <path d="M56 130h196c8 0 12 4 10 10-2 6-8 8-14 8H66c-8 0-12-4-12-10 0-4 0-8 2-8z" fill="#F5F1EA" />
            <template v-if="tier >= 2">
                <path d="M70 136c40 4 110 4 176-2" stroke="#0B0B12" stroke-width="4" fill="none" />
                <text x="160" y="146" text-anchor="middle" font-family="Inter, sans-serif" font-weight="900" font-size="9" fill="#0B0B12">CARBON</text>
            </template>
            <path v-if="tier >= 3" d="M58 150h200" stroke="#FFC21A" stroke-width="3" />
            <template v-if="tier >= 4">
                <path d="M58 124c0-24 16-50 40-58" stroke="#FFC21A" stroke-width="5" fill="none" stroke-linecap="round" />
                <text x="76" y="112" font-family="Inter, sans-serif" font-weight="900" font-size="12" fill="#0B0B12">{{ name.slice(0, 10) }}</text>
            </template>
        </template>

        <template v-else-if="part === 'wheels'">
            <circle cx="150" cy="80" r="70" fill="none" stroke="#111118" stroke-width="12" />
            <circle cx="150" cy="80" r="56" fill="none" :stroke="color" stroke-width="22" />
            <circle v-if="tier >= 2" cx="150" cy="80" r="56" fill="none" stroke="#fff" stroke-opacity=".3" stroke-width="22" stroke-dasharray="4 7" />
            <circle v-if="tier >= 3" cx="150" cy="80" r="76" fill="none" stroke="#C6F432" stroke-width="4" />
            <circle v-if="tier >= 4" cx="150" cy="80" r="44" fill="none" stroke="#FFC21A" stroke-width="4" />
            <circle cx="150" cy="80" r="10" fill="#2A2A35" />
            <text v-if="tier >= 4" x="150" y="40" text-anchor="middle" font-family="Inter, sans-serif" font-weight="900" font-size="11" fill="#0B0B12">{{ name.slice(0, 12) }}</text>
        </template>

        <template v-else>
            <path d="M104 24h92l14 34-16 76h-88L90 58z" :fill="color" />
            <path d="M104 24c10 14 30 20 46 20s36-6 46-20" stroke="#fff" stroke-opacity=".3" stroke-width="3" fill="none" />
            <path v-if="tier >= 2" d="M120 40v90M180 40v90" stroke="#C6F432" stroke-width="5" opacity=".8" />
            <path v-if="tier >= 3" d="M98 80h104" stroke="#C6F432" stroke-width="5" />
            <path d="M150 44v90" :stroke="tier >= 4 ? '#FFC21A' : '#fff'" :stroke-opacity="tier >= 4 ? 1 : .35" stroke-width="5" />
            <text v-if="tier >= 4" x="150" y="118" text-anchor="middle" font-family="Inter, sans-serif" font-weight="900" font-size="11" fill="#FFC21A">{{ name.slice(0, 12) }}</text>
        </template>
    </svg>
</template>
