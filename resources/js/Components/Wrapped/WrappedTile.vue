<script setup>
/**
 * Kleine Kachel auf Heute (18.12.2026, Jan): wer das Vollbild mit „Später“
 * geschlossen hat, sieht den Rückblick hier bis Ende Januar, bis er ihn
 * geöffnet hat (`users.wrapped_opened`). Im Look der Story, nur kleiner.
 */
import { Link } from '@inertiajs/vue3';
import '@/Components/Wrapped/wrapped.css';

defineProps({
    year: { type: Number, required: true },
});
</script>

<template>
    <Link
        :href="route('wrapped.index', { jahr: year })"
        class="wr wr-tile relative flex items-center gap-4 overflow-hidden rounded-card bg-black px-5 py-4 transition active:scale-[0.98]"
    >
        <div class="wr-tile-glow" aria-hidden="true" />
        <span class="iri relative text-[40px] font-extrabold leading-none tracking-[-0.05em]">{{ year }}</span>
        <span class="relative min-w-0 flex-1">
            <span class="block text-[17px] font-bold leading-6">Dein Rückblick ist da</span>
            <span class="block text-[13px] leading-5 text-white/60">Alles, was du {{ year }} bewegt hast.</span>
        </span>
        <svg class="relative shrink-0 text-white/50" viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M9 6l6 6-6 6" /></svg>
    </Link>
</template>

<style scoped>
.wr-tile-glow {
    position: absolute;
    inset: -60% -20%;
    background:
        radial-gradient(40% 60% at 15% 50%, rgba(10, 132, 255, 0.45), transparent 70%),
        radial-gradient(35% 55% at 85% 40%, rgba(191, 90, 242, 0.35), transparent 70%),
        radial-gradient(30% 50% at 55% 90%, rgba(255, 55, 95, 0.25), transparent 70%);
    animation: wr-tile-drift 9s ease-in-out infinite alternate;
    pointer-events: none;
}
@keyframes wr-tile-drift {
    to { transform: translateX(8%) rotate(6deg); }
}
@media (prefers-reduced-motion: reduce) {
    .wr-tile-glow { animation: none; }
}
</style>
