<script setup>
/**
 * Der kleine Loader „Die 3 zeichnet sich“ (Mockup „Zone3 Lade-Animation“, A,
 * Jan 06.12.2026): der Strich der 3 läuft wie über eine Bahn, die Spur
 * darunter steht blass. Ersetzt die grauen Standard-Kreisel in Knöpfen und
 * an kleinen Ladestellen.
 *
 * Farbe ist `currentColor` (weiß im gefüllten Knopf, Akzent oder Grau
 * daneben). Größe über die Klasse vom Aufrufer, die Höhe zählt: `h-4`
 * ergibt eine 13 px breite 3. `dot` setzt den blauen Punkt dazu, der am
 * Ende aufspringt — nur auf ruhigem Grund, im Akzent-Knopf verschwände er.
 */
defineProps({
    dot: { type: Boolean, default: false },
});
</script>

<template>
    <svg viewBox="25 19 50 62" class="shrink-0" fill="none" aria-hidden="true">
        <g transform="translate(50 50) scale(0.88) translate(-54.5 -50.5)">
            <path d="M33 22 H48 A13.5 13.5 0 0 1 48 49 A15 15 0 0 1 48 79 H34" stroke="currentColor" stroke-opacity=".25"
                stroke-width="13" stroke-linecap="round" stroke-linejoin="round" />
            <path class="z3-draw" pathLength="100" d="M33 22 H48 A13.5 13.5 0 0 1 48 49 A15 15 0 0 1 48 79 H34"
                stroke="currentColor" stroke-width="13" stroke-linecap="round" stroke-linejoin="round" />
            <circle v-if="dot" class="z3-pop fill-accent" cx="75" cy="78" r="6.5" />
        </g>
    </svg>
</template>
