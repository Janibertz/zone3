<script setup>
/**
 * Der große Loader „Bahnrunde“ (Mockup „Zone3 Lade-Animation“, B, Jan
 * 06.12.2026): ein blauer Punkt mit Schweif läuft um ein Stadion-Oval, in
 * der Mitte steht die 3. Für Wartezeiten, die den ganzen Bildschirm
 * betreffen: Start der App, Neuladen nach der Rückkehr (`AppLoader`).
 *
 * Für Knöpfe und kleine Stellen gibt es `ZoneSpinner` (A).
 * Die Bewegung steht in `app.css` (`z3-lap`) und bleibt auch bei
 * reduzierter Bewegung: ein Ladeanzeiger, der stillsteht, sieht aus wie
 * eine eingefrorene App.
 */
defineProps({
    label: { type: String, default: 'Zone3 lädt' },
});
</script>

<template>
    <span class="relative inline-block h-[120px] w-[200px]" role="img" :aria-label="label">
        <svg class="absolute inset-0" width="200" height="120" viewBox="0 0 200 120" aria-hidden="true">
            <rect x="6" y="6" width="188" height="108" rx="54" fill="none" class="stroke-surface-2" stroke-width="6" />
            <rect x="6" y="6" width="188" height="108" rx="54" pathLength="100" fill="none"
                class="z3-lap z3-lap-trail stroke-accent" stroke-opacity=".35" stroke-width="6" stroke-linecap="round" stroke-dasharray="14 86" />
            <rect x="6" y="6" width="188" height="108" rx="54" pathLength="100" fill="none"
                class="z3-lap stroke-accent" stroke-width="6" stroke-linecap="round" stroke-dasharray="4 96" />
        </svg>
        <svg class="absolute left-[80px] top-[35px]" width="40" height="50" viewBox="25 19 50 62" aria-hidden="true">
            <g transform="translate(50 50) scale(0.88) translate(-54.5 -50.5)">
                <path d="M33 22 H48 A13.5 13.5 0 0 1 48 49 A15 15 0 0 1 48 79 H34" fill="none" class="stroke-ink"
                    stroke-width="11" stroke-linecap="round" stroke-linejoin="round" />
                <circle cx="75" cy="78" r="6.5" class="fill-accent" />
            </g>
        </svg>
    </span>
</template>
