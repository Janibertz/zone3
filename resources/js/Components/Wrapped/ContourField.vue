<script setup>
/**
 * Der bewegte Hintergrund des Rückblicks: Höhenlinien aus `useContours.js`.
 * `scene` wechselt die Szene (die Hügel wandern weich hinüber), `pulse`
 * erhöhen lässt das Feld kurz anschwellen (Folienwechsel, Antwort im Quiz),
 * `dim` dunkelt ab (Folie mit Foto). Bei reduzierter Bewegung steht das Bild.
 */
import { onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { SCENES, drawContours } from '@/Composables/useContours';

const props = defineProps({
    scene: { type: String, default: 'globe' },
    pulse: { type: Number, default: 0 },
    burst: { type: Number, default: 0.6 },
    dim:   { type: Number, default: 1 },
});

const canvas = ref(null);
let ctx = null;
let raf = 0;
let ro = null;
let w = 0;
let h = 0;
let cur = (SCENES[props.scene] ?? SCENES.globe).map((b) => b.slice());
let burst = 0;
let dim = props.dim;
const t0 = performance.now();
const reduced = typeof matchMedia === 'function' && matchMedia('(prefers-reduced-motion: reduce)').matches;

watch(() => props.pulse, () => { burst = props.burst; if (reduced) draw(performance.now()); });
watch(() => props.scene, () => { if (reduced) { cur = target().map((b) => b.slice()); draw(performance.now()); } });
watch(() => props.dim, () => { if (reduced) { dim = props.dim; draw(performance.now()); } });

function target() {
    return SCENES[props.scene] ?? SCENES.globe;
}

function size() {
    const el = canvas.value;
    if (!el) return;
    const d = Math.min(window.devicePixelRatio || 1, 2);
    w = el.width = Math.max(1, Math.round(el.clientWidth * d));
    h = el.height = Math.max(1, Math.round(el.clientHeight * d));
    if (reduced) draw(performance.now());
}

function draw(now) {
    if (!ctx || !w) return;
    const tgt = target();
    for (let k = 0; k < 5; k++) for (let m = 0; m < 4; m++) cur[k][m] += (tgt[k][m] - cur[k][m]) * 0.035;
    burst *= 0.96;
    dim += (props.dim - dim) * 0.05;
    drawContours(ctx, w, h, cur, (now - t0) / 1000, { burst, dim });
}

function frame(now) {
    draw(now);
    raf = requestAnimationFrame(frame);
}

onMounted(() => {
    ctx = canvas.value.getContext('2d');
    ro = new ResizeObserver(size);
    ro.observe(canvas.value);
    size();
    if (reduced) {
        cur = target().map((b) => b.slice());
        draw(performance.now());
    } else {
        raf = requestAnimationFrame(frame);
    }
});

onBeforeUnmount(() => {
    cancelAnimationFrame(raf);
    ro?.disconnect();
});
</script>

<template>
    <canvas ref="canvas" class="absolute inset-0 h-full w-full" aria-hidden="true" />
</template>
