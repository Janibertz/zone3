<script setup>
/**
 * Der Trainingsraum (Paket P3, Board „Raum“). Zeichnet aus den Werten von
 * `SpaceView::roomScene()` (Fach => Farbe oder Art); ohne Zahlen, ohne Modell.
 */
import { computed } from 'vue';

const props = defineProps({
    sport: { type: String, required: true },
    scene: { type: Object, required: true },
    poster: { type: Object, default: () => ({ big: 'ZIEL', small: 'DEIN RENNEN' }) },
});

const v = (slot, fallback = 'none') => props.scene[slot] ?? fallback;
const wall = computed(() => v('wall', '#3A3A46'));
const floor = computed(() => v('floor', '#22222C'));
const neon = computed(() => (v('neon') === 'none' ? '' : v('neon')));
const screen = computed(() => ({ tab: [158, 78, 44, 32, 0.42], tv: [126, 54, 108, 70, 1], wall: [96, 34, 168, 104, 1.6] })[v('screen')] ?? null);
const posterSub = computed(() => v('poster') === 'sub');
const pool = computed(() => ({ p25: ['#00B4D8', '25 M'], p50: ['#0A84FF', '50 M'], lake: ['#0A5A78', 'SEE'] })[v('pool')] ?? null);
const locker = computed(() => (v('locker').startsWith('#') ? v('locker') : null));
const rig = computed(() => v('rig'));
const frame = computed(() => (rig.value === 'aero' ? '#FF4D6D' : '#7B5CFF'));
const tread = computed(() => v('tread'));
const fan = computed(() => v('fan'));
</script>

<template>
    <svg viewBox="0 0 360 300" class="block h-auto w-full" role="img" :aria-label="`Trainingsraum ${sport}`" data-room-scene>
        <polygon points="0,0 360,0 330,24 30,24" fill="#000" opacity=".6" />
        <polygon points="30,24 330,24 330,190 30,190" :fill="wall" />
        <polygon points="0,0 30,24 30,190 0,232" :fill="wall" />
        <polygon points="0,0 30,24 30,190 0,232" fill="#000" opacity=".28" />
        <polygon points="360,0 330,24 330,190 360,232" :fill="wall" />
        <polygon points="360,0 330,24 330,190 360,232" fill="#000" opacity=".2" />
        <polygon points="0,232 30,190 330,190 360,232 360,300 0,300" :fill="floor" />
        <path d="M0 252h360M0 276h360M60 190 40 300M120 190 112 300M180 190v110M240 190l8 110M300 190l20 110" stroke="#000" opacity=".18" stroke-width="2" />

        <g v-if="neon" class="room-neon">
            <polygon points="30,24 330,24 330,120 30,120" :fill="neon" opacity=".12" />
            <path d="M40 32h280" :stroke="neon" stroke-width="5" stroke-linecap="round" />
        </g>

        <!-- Fenster zum Becken (nur Schwimmen) -->
        <g v-if="sport === 'swim' && pool">
            <rect x="110" y="44" width="150" height="88" rx="6" :fill="pool[0]" stroke="#E9F4F8" stroke-width="5" />
            <path d="M110 76h150M110 104h150" stroke="#FF4D6D" stroke-width="3" stroke-dasharray="8 6" />
            <path d="M116 120c12-5 24 5 36 0s24-5 36 0 24 5 36 0 24-5 30 0" stroke="#fff" opacity=".4" stroke-width="2" fill="none" />
            <text x="185" y="62" text-anchor="middle" fill="#fff" font-size="13" font-weight="900">{{ pool[1] }}</text>
        </g>

        <!-- Poster -->
        <g v-if="v('poster') !== 'none'" transform="rotate(-4 72 76)">
            <rect x="46" y="42" width="52" height="70" rx="4" :fill="posterSub ? '#C6F432' : '#FFC21A'" />
            <text x="72" y="66" text-anchor="middle" fill="#0B0B12" font-size="15" font-weight="900">{{ posterSub ? 'SUB 90' : poster.big }}</text>
            <text x="72" y="82" text-anchor="middle" fill="#0B0B12" font-size="7" font-weight="800">{{ posterSub ? 'HANNOVER 2027' : poster.small }}</text>
            <path d="M54 98c8-6 14 4 22-2s14-4 18 0" stroke="#0B0B12" stroke-width="3" fill="none" stroke-linecap="round" />
        </g>

        <!-- Bildschirm -->
        <g v-if="screen && sport !== 'swim'">
            <rect :x="screen[0]" :y="screen[1]" :width="screen[2]" :height="screen[3]" rx="6" fill="#0B0B12" stroke="#2A2A35" stroke-width="4" />
            <g :transform="`translate(${screen[0]} ${screen[1]}) scale(${screen[4]})`">
                <rect x="10" y="44" width="14" height="10" fill="#2BD67B" />
                <rect x="26" y="30" width="10" height="24" fill="#FFC21A" />
                <rect x="38" y="44" width="10" height="10" fill="#2BD67B" />
                <rect x="50" y="22" width="8" height="32" fill="#FF4D6D" />
                <rect x="60" y="44" width="10" height="10" fill="#2BD67B" />
                <rect x="72" y="22" width="8" height="32" fill="#FF4D6D" />
                <rect x="82" y="44" width="14" height="10" fill="#2BD67B" />
                <text x="12" y="16" fill="#fff" font-size="10" font-weight="800">{{ sport === 'bike' ? '245 W · 4/6' : '4:15 · 4/6' }}</text>
            </g>
        </g>

        <!-- Regal mit Pokalen -->
        <g v-if="v('shelf') !== 'none'">
            <rect x="250" y="96" width="70" height="5" fill="#3A2A1C" />
            <g v-for="(c, i) in ['#FFC21A', '#A8A8B8', '#C8792E']" :key="i" :transform="`translate(${[256, 274, 290][i]} 70)`">
                <path d="M0 0h14c0 10-3 14-7 14S0 10 0 0z" :fill="c" />
                <rect x="5" y="14" width="4" height="6" :fill="c" />
                <rect x="1" y="20" width="12" height="6" fill="#2A2A35" />
            </g>
            <g v-if="v('shelf') === 'medals'">
                <path d="M302 74l4 7 4-7" stroke="#FF4D6D" stroke-width="3" fill="none" />
                <circle cx="306" cy="88" r="7" fill="#FFC21A" />
            </g>
        </g>
        <!-- Medaillenwand -->
        <g v-if="v('shelf') === 'medals'">
            <path d="M40 126h40" stroke="#3A2A1C" stroke-width="3" />
            <g v-for="(c, i) in ['#FFC21A', '#A8A8B8', '#C8792E']" :key="`m${i}`">
                <path :d="`M${[48, 62, 76][i]} 126v14`" :stroke="['#0A84FF', '#FF4D6D', '#2BD67B'][i]" stroke-width="3" />
                <circle :cx="[48, 62, 76][i]" cy="146" r="6" :fill="c" />
            </g>
        </g>

        <!-- Spinde (Schwimmen) -->
        <g v-if="sport === 'swim' && locker">
            <rect v-for="x in [276, 302]" :key="x" :x="x" y="96" width="24" height="94" rx="2" :fill="locker" />
            <path d="M282 106h12M282 110h12M308 106h12M308 110h12" stroke="#000" opacity=".3" stroke-width="2" />
            <circle cx="296" cy="146" r="2.5" fill="#0B0B12" />
            <circle cx="322" cy="146" r="2.5" fill="#0B0B12" />
        </g>

        <!-- Bank (Schwimmen) -->
        <g v-if="sport === 'swim' && v('bench') !== 'none'">
            <rect x="150" y="214" width="110" height="10" rx="3" fill="#C8A36B" />
            <path d="M160 224v20M250 224v20" stroke="#8A6A3E" stroke-width="5" />
            <rect x="170" y="200" width="26" height="14" rx="4" fill="#7B5CFF" />
            <ellipse cx="226" cy="208" rx="16" ry="7" fill="#FFC21A" />
        </g>

        <!-- Kraft-Ecke -->
        <g v-if="sport !== 'swim' && v('deco') !== 'none'">
            <polygon points="20,268 52,212 112,212 96,268" fill="#7B5CFF" />
            <circle cx="70" cy="228" r="9" fill="#2A2A35" />
            <path d="M64 220c0-8 12-8 12 0" stroke="#2A2A35" stroke-width="4" fill="none" />
        </g>
        <g v-if="sport !== 'swim' && v('deco') === 'both'">
            <path d="M28 214l-6-26M28 214l6-30M28 214l14-22M28 214l-16-18" stroke="#2BD67B" stroke-width="5" stroke-linecap="round" />
            <path d="M20 210h18l-3 22H23z" fill="#FF7A1A" />
        </g>

        <!-- Laufband -->
        <g v-if="sport === 'run' && tread !== 'none'">
            <polygon :points="tread === 'incline' ? '130,262 236,236 246,248 140,276' : '130,256 236,236 246,248 140,268'" fill="#16161E" />
            <path :d="tread === 'curved' ? 'M140 262 Q188 280 240 244' : tread === 'incline' ? 'M138 268 L240 240' : 'M138 262 L240 242'"
                :stroke="tread === 'curved' ? '#FFC21A' : tread === 'incline' ? '#FF7A1A' : '#A8A8B8'" stroke-width="6" fill="none" stroke-linecap="round" />
            <path d="M236 236 L250 170 L262 170" stroke="#2A2A35" stroke-width="6" fill="none" stroke-linecap="round" />
            <rect x="244" y="160" width="30" height="16" rx="3" fill="#0B0B12" />
            <text x="259" y="172" text-anchor="middle" fill="#C6F432" font-size="9" font-weight="900">{{ tread === 'incline' ? '6 %' : '4:15' }}</text>
        </g>

        <!-- Schuhregal -->
        <g v-if="sport === 'run' && v('rack') !== 'none'">
            <rect x="270" y="140" width="52" height="46" rx="3" fill="#3A2A1C" />
            <path d="M270 156h52M270 172h52" stroke="#000" opacity=".35" stroke-width="2" />
            <path d="M276 152h16l4 4h-20zM300 152h16l4 4h-20z" fill="#FF4D6D" />
            <path d="M276 168h16l4 4h-20zM300 168h16l4 4h-20z" fill="#C6F432" />
        </g>

        <!-- Rad auf der Rolle -->
        <g v-if="sport === 'bike' && rig !== 'none'" transform="translate(118 168) scale(.55)">
            <circle cx="70" cy="162" r="44" fill="none" stroke="#111118" stroke-width="7" />
            <g v-if="rig === 'roller'">
                <circle cx="232" cy="162" r="44" fill="none" stroke="#111118" stroke-width="7" />
                <rect x="200" y="200" width="70" height="10" rx="4" fill="#2A2A35" />
            </g>
            <g v-else>
                <rect x="196" y="140" width="64" height="50" rx="12" fill="#16161E" stroke="#C6F432" stroke-width="4" />
                <circle cx="228" cy="165" r="14" fill="#2A2A35" />
                <path d="M196 196h64" stroke="#2A2A35" stroke-width="10" stroke-linecap="round" />
            </g>
            <path d="M70 162 L140 164 L122 92 Z" :stroke="frame" stroke-width="8" fill="none" stroke-linejoin="round" />
            <path d="M140 164 L208 96 L122 92" :stroke="frame" stroke-width="9" fill="none" stroke-linejoin="round" />
            <path d="M208 96 L232 162" :stroke="frame" stroke-width="7" fill="none" />
            <path d="M104 86h28" stroke="#0B0B12" stroke-width="8" stroke-linecap="round" />
            <path d="M204 92 L210 82 L232 82 C242 82 244 98 234 100" stroke="#FF7A1A" stroke-width="7" fill="none" stroke-linecap="round" />
            <path d="M60 206 L70 162 L80 206" stroke="#2A2A35" stroke-width="7" fill="none" />
        </g>

        <!-- Ventilator -->
        <g v-if="sport !== 'swim' && fan !== 'none'">
            <rect x="314" y="240" width="8" height="34" fill="#2A2A35" />
            <circle cx="318" cy="228" :r="fan === 'big' ? 22 : 15" fill="#16161E" :stroke="fan === 'big' ? '#C6F432' : '#A8A8B8'" stroke-width="3" />
            <g class="room-fan">
                <path d="M318 228c-4-14 4-18 6-10zM318 228c14-4 18 4 10 6zM318 228c4 14-4 18-6 10zM318 228c-14 4-18-4-10-6z" fill="#A8A8B8" />
            </g>
        </g>
    </svg>
</template>

<style scoped>
.room-fan { transform-origin: 318px 228px; animation: room-spin 1.2s linear infinite; }
.room-neon { animation: room-glow 3s ease-in-out infinite; }
@keyframes room-spin { to { transform: rotate(360deg); } }
@keyframes room-glow { 50% { opacity: .75; } }
@media (prefers-reduced-motion: reduce) { .room-fan, .room-neon { animation: none; } }
</style>
