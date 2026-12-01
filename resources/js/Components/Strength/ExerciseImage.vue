<script setup>
/**
 * Bild einer Kraftübung im RepDB-Stil: Start- und Endpose blenden
 * ineinander, so wirkt die Übung fast animiert (Mockup „Kraft neu“). Mit
 * `segment` lässt sich eine Pose festhalten. Halte- und Dehnübungen haben
 * nur ein Bild.
 *
 * Der Grund #D8F1FD ist der der Zeichnungen selbst — er bleibt auch im
 * dunklen Modus, sonst hätte jedes Bild einen Rand.
 */
import { computed, ref } from 'vue';

const props = defineProps({
    start:   { type: String, default: null },
    end:     { type: String, default: null },
    alt:     { type: String, default: '' },
    segment: { type: Boolean, default: false },
    animate: { type: Boolean, default: true },
    // Breiter Rahmen: Bildrand weich ausblenden (siehe unten).
    fade:    { type: Boolean, default: false },
});

// null = läuft von selbst, 'start' | 'end' = festgehalten
const pinned = ref(null);
const cycling = computed(() => props.animate && props.end && pinned.value === null);
</script>

<template>
    <div class="relative overflow-hidden bg-[#d8f1fd]" :class="fade ? 'z3-fade' : ''">
        <img v-if="start" :src="start" :alt="alt ? `${alt}, Startpose` : ''" loading="lazy" decoding="async"
            class="absolute inset-0 h-full w-full object-contain" />
        <img v-if="end" :src="end" :alt="alt ? `${alt}, Endpose` : ''" loading="lazy" decoding="async"
            class="absolute inset-0 h-full w-full object-contain transition-opacity duration-300 ease-out-strong"
            :class="[cycling ? 'z3-pose-swap' : '', !cycling && pinned !== 'end' ? 'opacity-0' : '']" />
        <div v-if="segment && end"
            class="absolute bottom-2.5 left-2.5 flex gap-1 rounded-full bg-white/85 p-[3px] text-[12px] font-semibold text-[#3c3c43] backdrop-blur">
            <button type="button" class="rounded-full px-2.5 py-0.5 transition"
                :class="pinned !== 'end' ? 'bg-white text-black shadow-[0_1px_3px_rgb(0_0_0/0.15)]' : ''"
                @click="pinned = pinned === 'start' ? null : 'start'">Start</button>
            <button type="button" class="rounded-full px-2.5 py-0.5 transition"
                :class="pinned === 'end' ? 'bg-white text-black shadow-[0_1px_3px_rgb(0_0_0/0.15)]' : ''"
                @click="pinned = pinned === 'end' ? null : 'end'">Ende</button>
        </div>
    </div>
</template>

<style scoped>
/* Jede Zeichnung hat einen leicht anderen Grund; im breiten Rahmen blendet der
   Rand weich aus, statt als Kante zu stehen. */
.z3-fade img {
    -webkit-mask-image: linear-gradient(to right, transparent, #000 6%, #000 94%, transparent);
    mask-image: linear-gradient(to right, transparent, #000 6%, #000 94%, transparent);
}
.z3-pose-swap { animation: z3-pose 3.2s infinite; }
@keyframes z3-pose {
    0%, 40%  { opacity: 0; }
    50%, 90% { opacity: 1; }
    100%     { opacity: 0; }
}
@media (prefers-reduced-motion: reduce) {
    .z3-pose-swap { animation: none; opacity: 0; }
}
</style>
