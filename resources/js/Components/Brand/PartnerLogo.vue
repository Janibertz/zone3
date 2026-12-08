<script setup>
/**
 * Offizielles Logo eines angebundenen Dienstes (seit 04.12.2026, Jan: „Logos
 * bei allen, damit es einheitlich ist“; Suunto verlangt es vertraglich).
 * Dateien in public/images/brands/, je eine helle und eine dunkle Fassung —
 * die dunkle ist dieselbe Datei mit weißer Schrift, die Markenfarben bleiben.
 *
 * Bewusst OHNE Logo: Strava (wird nicht beworben), Telegram und FIT-Datei
 * (Funktionen, keine Geräte), Apple Watch (Apple erlaubt nur das Abzeichen
 * „Works with Apple Health“). Polar und WHOOP: Logo in der App ja, in der
 * Werbung (Startseite) nur mit schriftlicher Zustimmung (Polar §7.3, WHOOP §5.2).
 * Health Connect: Googles Zeichen auf hellem Grund (Health-Connect-UI-Richtlinien).
 */
import { computed } from 'vue';

const BRANDS = {
    garmin:        { name: 'Garmin',        dark: true },
    coros:         { name: 'COROS',         dark: true },
    suunto:        { name: 'Suunto',        dark: true },
    polar:         { name: 'Polar',         dark: true },
    whoop:         { name: 'WHOOP',         dark: true },
    rouvy:         { name: 'ROUVY',         dark: true },
    zwift:         { name: 'Zwift',         dark: true },
    intervals:     { name: 'intervals.icu', dark: false },
    'apple-health': { name: 'Works with Apple Health', dark: false },
    mywhoosh:      { name: 'MyWhoosh',      dark: true, ext: 'png' },
    // Nur das Zeichen (Googles Download, 192 px), Name daneben wie bei
    // intervals.icu; dunkel die weiße Fassung von Google.
    'health-connect': { name: 'Health Connect', dark: true, ext: 'png' },
};

const props = defineProps({
    brand:  { type: String, required: true },
    height: { type: Number, required: true },   // Pixel; die Breite folgt dem Seitenverhältnis
    alt:    { type: String, default: null },    // leer = dekorativ, wenn der Name daneben steht
});

const info = computed(() => BRANDS[props.brand] ?? { name: props.brand, dark: false });
const file = (dark) => `/images/brands/${props.brand}${dark ? '-dark' : ''}.${info.value.ext ?? 'svg'}`;
const label = computed(() => props.alt ?? info.value.name);
const style = computed(() => ({ height: `${props.height}px` }));
</script>

<template>
    <span class="inline-flex shrink-0 items-center align-middle">
        <img :src="file(false)" :alt="label" :style="style" class="block w-auto max-w-full object-contain object-left" :class="info.dark ? 'dark:hidden' : ''" draggable="false" />
        <img v-if="info.dark" :src="file(true)" :alt="label" :style="style" class="hidden w-auto max-w-full object-contain object-left dark:block" draggable="false" />
    </span>
</template>
