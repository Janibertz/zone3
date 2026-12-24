<script setup>
/**
 * Der Trainingsplatz (Paket P3, Board „Trainingsplatz“): Szene hinter dem
 * Avatar. Die Figur legt die Seite als HTML darüber.
 */
defineProps({ scene: { type: String, required: true } });

const SKY = { track: '#7EC8F0', forest: '#C6F432', city: '#1B2A5A', pool: '#E9F4F8', lake: '#FFC9A8', road: '#FF9E6B' };
const WINDOWS = [[46, 100], [100, 80], [100, 110], [146, 70], [146, 120], [200, 100], [250, 70], [250, 110], [290, 120], [330, 110], [56, 130], [210, 140]];
</script>

<template>
    <svg viewBox="0 0 360 260" preserveAspectRatio="xMidYMid slice" class="absolute inset-0 block h-full w-full" :data-place-scene="scene">
        <rect width="360" height="260" :fill="SKY[scene] ?? '#7EC8F0'" />
        <g v-if="scene === 'track'">
            <circle cx="290" cy="56" r="26" fill="#FFC21A" />
            <path d="M0 150h360v110H0z" fill="#2BD67B" />
            <ellipse cx="180" cy="210" rx="190" ry="54" fill="#B8452E" />
            <ellipse cx="180" cy="210" rx="150" ry="34" fill="#2BD67B" />
            <path d="M-10 200 Q180 150 370 200M-10 222 Q180 270 370 222" stroke="#fff" opacity=".6" stroke-width="2" fill="none" />
            <path d="M20 150V96h4v54M336 150V96h4v54" fill="#A8A8B8" />
            <rect x="14" y="88" width="16" height="10" fill="#fff" />
            <rect x="330" y="88" width="16" height="10" fill="#fff" />
        </g>
        <g v-else-if="scene === 'forest'">
            <path d="M0 140 60 70l40 50 50-80 60 90 40-50 60 70 50-40v90H0z" fill="#1E4A36" />
            <path d="M0 260V170c80-20 140 10 180 0s120-30 180 0v90z" fill="#2E6B47" />
            <path d="M150 260c10-40 30-70 60-90" stroke="#C8A36B" stroke-width="22" stroke-linecap="round" fill="none" />
            <path v-for="d in ['M30 180l20-60 20 60z', 'M70 176l16-50 16 50z', 'M260 176l18-56 18 56z', 'M300 182l20-60 20 60z', 'M330 170l14-44 14 44z']" :key="d" :d="d" fill="#0F2E20" />
        </g>
        <g v-else-if="scene === 'city'">
            <circle cx="70" cy="50" r="18" fill="#F5F1EA" />
            <path d="M0 170V90h40v-20h30v100h20V60h40v110h30V80h50v90h30V50h40v120h40V100h40v70z" fill="#16161E" />
            <rect v-for="([x, y], i) in WINDOWS" :key="i" :x="x" :y="y" width="6" height="8" :fill="i % 3 ? '#FFC21A' : '#2A2A35'" />
            <path d="M0 170h360v90H0z" fill="#22222C" />
            <path d="M0 214h360" stroke="#FFC21A" stroke-width="4" stroke-dasharray="24 18" />
            <path d="M40 170v-40M200 170v-40M320 170v-40" stroke="#2A2A35" stroke-width="4" />
            <circle v-for="x in [40, 200, 320]" :key="x" :cx="x" cy="128" r="6" fill="#FFC21A" />
        </g>
        <g v-else-if="scene === 'pool'">
            <path d="M0 0h360v90H0z" fill="#E9F4F8" />
            <path d="M30 20h300v50H30z" fill="#fff" />
            <text x="180" y="54" text-anchor="middle" fill="#00B4D8" font-size="22" font-weight="900">50 M</text>
            <path d="M0 90h360v170H0z" fill="#00B4D8" />
            <path v-for="d in ['M0 150h360', 'M0 190h360', 'M0 230h360']" :key="d" :d="d" stroke="#FF4D6D" stroke-width="5" stroke-dasharray="10 8" />
            <path d="M0 110c30-8 60 8 90 0s60-8 90 0 60 8 90 0 60-8 90 0" stroke="#fff" opacity=".4" stroke-width="3" fill="none" />
        </g>
        <g v-else-if="scene === 'lake'">
            <circle cx="80" cy="70" r="30" fill="#FF7A1A" />
            <path d="M0 120 80 70l60 40 70-60 80 70 70-30v30H0z" fill="#3A2E5A" />
            <path d="M0 130h360v130H0z" fill="#0A5A78" />
            <path d="M0 150h360M0 180h360M0 214h360" stroke="#fff" opacity=".18" stroke-width="2" />
            <path d="M250 168v-18" stroke="#fff" stroke-width="2" />
            <circle cx="250" cy="168" r="10" fill="#FFC21A" />
        </g>
        <g v-else-if="scene === 'road'">
            <path d="M0 150 70 80l50 40 70-70 80 60 90-40v80H0z" fill="#7B5CFF" opacity=".6" />
            <path d="M0 260V160c90-30 170-10 360-20v120z" fill="#3A5A2A" />
            <path d="M120 260c30-50 80-90 240-110v20c-140 14-180 50-200 90z" fill="#2A2A35" />
            <path d="M150 254c30-50 80-80 200-94" stroke="#fff" stroke-width="2" stroke-dasharray="14 12" fill="none" />
        </g>
    </svg>
</template>
