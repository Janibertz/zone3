<script setup>
import { computed, ref } from 'vue';
import { clock, clockInput } from '@/Composables/useFormat';
import { DISTANCES, vdotFromPerformance, plausible, predict } from '@/Composables/useVdot';

/**
 * Der Rechner in der Kachel „Schneller werden“ (Jan, 01.01.2027: „Rechner
 * nicht oben, sondern in der Kachel“). Aus einer Bestzeit der Halbmarathon
 * heute, über `useVdot.js` (dieselbe Formel wie `Vdot.php` und
 * `RacePredictionService::forVdot`). Rechnet nur im Browser, schickt nichts
 * ab, speichert nichts.
 */

// Vorgabe wie im Mockup: 10 km in 56:10.
const dist = ref('10km');
const time = ref('56:10');

const picked = computed(() => DISTANCES.find((d) => d.key === dist.value));

function seconds(text) {
    const parts = String(text).split(':').map((p) => Number(p) || 0);
    return parts.reduce((sum, p) => sum * 60 + p, 0);
}

const result = computed(() => {
    const total = seconds(time.value);
    if (!picked.value || total <= 0) return { text: '–' };
    const vdot = vdotFromPerformance(picked.value.km * 1000, total);
    if (!plausible(vdot)) return { text: '–', implausible: true };
    return { text: clock(predict(vdot, 'half_marathon').total_sec) };
});
</script>

<template>
    <div class="calc" data-landing-calc>
        <div class="seg" role="group" aria-label="Distanz deiner Bestzeit">
            <button
                v-for="d in DISTANCES"
                :key="d.key"
                type="button"
                :class="{ on: dist === d.key }"
                :aria-pressed="dist === d.key"
                :data-calc-distance="d.key"
                @click="dist = d.key"
            >{{ d.short }}</button>
        </div>
        <div class="rechnung">
            <label>
                <small>Deine {{ picked.label }}</small>
                <input
                    :value="time"
                    inputmode="numeric"
                    autocomplete="off"
                    :aria-label="`Deine Bestzeit über ${picked.label}`"
                    class="num"
                    data-calc-time
                    @input="time = clockInput($event, 3)"
                />
            </label>
            <div aria-live="polite">
                <small>Halbmarathon heute</small>
                <b class="num nw" data-calc-result>{{ result.text }}</b>
            </div>
        </div>
        <p v-if="result.implausible" class="klein warn">Diese Zeit passt nicht zur Strecke. Prüfe Distanz und Zeit.</p>
        <p class="klein">Beispiel: so rechnet Zone3 aus einer Bestzeit. Deine eigene trägst du beim Start ein.</p>
    </div>
</template>

<style scoped>
.num { font-variant-numeric: tabular-nums; font-feature-settings: "tnum"; }
.nw { white-space: nowrap; }
.calc { min-width: 0; }
.seg { display: flex; gap: 4px; margin: 2px 0 10px; border-radius: 999px; padding: 4px; background: rgb(var(--z-surface-2)); }
.seg button {
    flex: 1; min-width: 0; height: 40px; border-radius: 999px;
    font-size: 14px; font-weight: 800; white-space: nowrap; color: inherit;
    transition: background-color .2s cubic-bezier(0.23, 1, 0.32, 1);
}
.seg button.on { background: rgb(var(--z-tempo)); color: rgb(var(--z-on-accent)); }
.seg button:focus-visible { outline: 3px solid rgb(var(--z-accent)); outline-offset: 2px; }
@media (max-width: 359px) { .seg { gap: 2px; } .seg button { font-size: 12px; letter-spacing: -0.02em; } }
.rechnung { display: flex; gap: 10px; margin: 2px 0 16px; }
.rechnung > * { flex: 1; min-width: 0; background: rgb(var(--z-surface-2)); border-radius: 16px; padding: 12px; }
.rechnung label { cursor: text; }
.rechnung label:focus-within { box-shadow: inset 0 0 0 2px rgb(var(--z-accent)); }
.rechnung small { display: block; font-size: 12px; font-weight: 700; color: rgb(var(--z-ink-3)); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.rechnung b, .rechnung input { display: block; font-size: 26px; font-weight: 900; letter-spacing: -.03em; line-height: 1.2; }
.rechnung input { width: 100%; min-width: 0; padding: 0; border: 0; background: transparent; color: inherit; outline: none; font-family: inherit; }
.rechnung input:focus { box-shadow: none; }
.klein { font-size: 13px; color: rgb(var(--z-ink-3)); margin: -6px 0 14px; line-height: 1.4; }
.klein.warn { color: rgb(var(--z-interval)); font-weight: 700; }
@media (prefers-reduced-motion: reduce) { .seg button { transition: none; } }
</style>
