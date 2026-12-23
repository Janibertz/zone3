<script setup>
/**
 * Der Avatar als Zeichnung in Schichten (Mockup „Avatar-Baustein“, Board 6).
 * In P1 trägt jeder dieselbe Grundausstattung; mit dem Shop (P2) kommen die
 * Farben und Teile aus dem Konto.
 */
const props = defineProps({
    jersey: { type: String, default: '#FF7A1A' },
    accent: { type: String, default: '#C6F432' },
    shorts: { type: String, default: '#1C1C26' },
    shoes: { type: String, default: '#2BD67B' },
    skin: { type: String, default: '#E8B48E' },
    hair: { type: String, default: '#33241C' },
    cap: { type: String, default: '' },
    band: { type: String, default: '' },
    glasses: { type: String, default: '#0A84FF' },
    socks: { type: String, default: '' },
    watch: { type: String, default: '#0B0B12' },
    bg: { type: String, default: '#7B5CFF' },
    bib: { type: String, default: '' },
    medal: { type: Boolean, default: false },
    stage: { type: Boolean, default: true },
    // P3: Stufe des verbesserbaren Teils (Schuhe 1–4) und was mit der Stufe des Athleten dazukommt.
    tiers: { type: Object, default: () => ({}) },
    cheer: { type: Boolean, default: false },
    gold: { type: Boolean, default: false },
});
const shoeTier = () => props.tiers?.shoes ?? 1;
</script>

<template>
    <svg viewBox="0 0 200 280" role="img" aria-label="Dein Avatar">
        <template v-if="stage">
            <circle cx="100" cy="128" r="96" :fill="bg" />
            <circle v-if="gold" cx="100" cy="128" r="93" fill="none" stroke="#FFC21A" stroke-width="6" />
            <path d="M14 150c30-14 52 10 86 0s58-18 88 2" stroke="#fff" stroke-opacity=".14" stroke-width="3" fill="none" />
            <path d="M18 178c34-12 54 8 84-2s56-14 82 0" stroke="#fff" stroke-opacity=".1" stroke-width="3" fill="none" />
        </template>
        <ellipse cx="100" cy="262" rx="52" ry="7" fill="#000" opacity=".35" />
        <path v-if="gold" d="M6 262c30-6 52-2 64-2" stroke="#FFC21A" stroke-width="5" stroke-linecap="round" stroke-dasharray="2 9" fill="none" />
        <template v-if="shoeTier() >= 3">
            <path d="M22 250c12-10 20-2 32-12 3 8-1 12 6 14-10 4-26 6-38-2z" fill="#FFC21A" />
            <path d="M30 254c10-4 18-1 26-6-1 4 3 6 6 6-10 3-22 3-32 0z" fill="#FF7A1A" />
            <path d="M88 242c12-10 18-2 30-12 3 8-1 12 6 14-10 4-24 6-36-2z" fill="#FFC21A" />
        </template>
        <path d="M82 196 L70 248" :stroke="skin" stroke-width="15" stroke-linecap="round" />
        <path d="M116 196 L128 244" :stroke="skin" stroke-width="15" stroke-linecap="round" />
        <template v-if="socks">
            <path d="M72 238 L70 248" :stroke="socks" stroke-width="15.5" />
            <path d="M126 235 L128 244" :stroke="socks" stroke-width="15.5" />
        </template>
        <path d="M54 250c0-8 8-12 16-12s14 4 16 9c2 5-1 9-6 9H58c-3 0-4-2-4-6z" :fill="shoes" />
        <path d="M54 254h30" :stroke="shoeTier() >= 2 ? '#0B0B12' : '#fff'" stroke-width="3" stroke-linecap="round" />
        <path d="M118 244c0-8 6-12 13-12s14 5 16 10c1 4-1 8-6 8h-19c-3 0-4-2-4-6z" :fill="shoes" />
        <path d="M118 248h28" :stroke="shoeTier() >= 2 ? '#0B0B12' : '#fff'" stroke-width="3" stroke-linecap="round" />
        <template v-if="shoeTier() >= 4">
            <path d="M54 250c0-8 8-12 16-12s14 4 16 9c2 5-1 9-6 9H58c-3 0-4-2-4-6z" fill="none" stroke="#FFC21A" stroke-width="2.5" />
            <path d="M118 244c0-8 6-12 13-12s14 5 16 10c1 4-1 8-6 8h-19c-3 0-4-2-4-6z" fill="none" stroke="#FFC21A" stroke-width="2.5" />
        </template>
        <path d="M72 158h56l5 38h-27l-6-14-6 14H67z" :fill="shorts" />
        <template v-if="cheer">
            <path d="M70 96 L52 70 L46 42" :stroke="skin" stroke-width="13" stroke-linecap="round" stroke-linejoin="round" fill="none" />
            <path d="M130 96 L148 70 L154 42" :stroke="skin" stroke-width="13" stroke-linecap="round" stroke-linejoin="round" fill="none" />
            <rect x="145" y="54" width="13" height="9" rx="2.5" :fill="watch" transform="rotate(-80 151 58)" />
        </template>
        <template v-else>
            <path d="M68 99 L50 134 L66 156" :stroke="skin" stroke-width="13" stroke-linecap="round" stroke-linejoin="round" fill="none" />
            <path d="M132 99 L152 126 L142 150" :stroke="skin" stroke-width="13" stroke-linecap="round" stroke-linejoin="round" fill="none" />
            <rect x="138" y="134" width="13" height="9" rx="2.5" :fill="watch" transform="rotate(-70 144 138)" />
        </template>
        <path d="M92 76h16v16H92z" :fill="skin" />
        <path d="M76 90c6-3 12-4 14-4 3 6 7 9 10 9s7-3 10-9c2 0 8 1 14 4l6 6-4 66H74l-4-66z" :fill="jersey" />
        <path d="M74 132l52-22v14l-52 22z" :fill="accent" />
        <template v-if="bib">
            <rect x="88" y="128" width="26" height="20" rx="3" fill="#fff" />
            <text x="101" y="143" text-anchor="middle" font-family="Inter, sans-serif" font-weight="900" font-size="13" fill="#0B0B12">{{ bib }}</text>
        </template>
        <ellipse cx="76" cy="58" rx="5" ry="7" :fill="skin" />
        <ellipse cx="124" cy="58" rx="5" ry="7" :fill="skin" />
        <path d="M78 52c0-16 10-26 22-26s22 10 22 26v8c0 14-10 22-22 22s-22-8-22-22z" :fill="skin" />
        <path d="M77 52c-1-18 10-30 24-30 13 0 23 9 23 26-6-6-14-9-24-9-9 0-17 4-23 13z" :fill="hair" />
        <template v-if="cap">
            <path d="M76 46c1-15 11-25 25-25s24 10 24 25c-10-4-38-4-49 0z" :fill="cap" />
            <path d="M98 44c10-3 26-3 40 2-4 4-20 4-34 3z" :fill="cap" />
            <path d="M98 44c10-3 26-3 40 2" stroke="#000" stroke-opacity=".25" stroke-width="2" fill="none" />
        </template>
        <path v-else-if="band" d="M77 44c14-6 32-6 46 0v7c-14-5-32-5-46 0z" :fill="band" />
        <template v-if="glasses">
            <path d="M80 54h40c0 7-4 11-10 11-5 0-7-3-10-3s-5 3-10 3c-6 0-10-4-10-11z" :fill="glasses" />
            <path d="M84 57h12" stroke="#fff" stroke-opacity=".55" stroke-width="2" stroke-linecap="round" />
        </template>
        <template v-else>
            <circle cx="91" cy="59" r="2.6" fill="#1A1A22" />
            <circle cx="109" cy="59" r="2.6" fill="#1A1A22" />
        </template>
        <path d="M92 70c4 4 12 4 16 0" stroke="#1A1A22" stroke-width="2.4" stroke-linecap="round" fill="none" />
        <template v-if="medal">
            <path d="M90 90l10 24 10-24" stroke="#FF4D6D" stroke-width="4" fill="none" />
            <circle cx="100" cy="118" r="8" fill="#FFC21A" />
            <circle cx="100" cy="118" r="4" fill="#E0A000" />
        </template>
    </svg>
</template>
