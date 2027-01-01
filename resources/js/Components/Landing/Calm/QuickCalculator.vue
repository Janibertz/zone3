<script setup>
import { computed, nextTick, onMounted, ref } from 'vue';
import { clock, keepUnits, markRaceTimeAuto, raceTime, raceTimeInput, RACE_TIME_HINT } from '@/Composables/useFormat';
import { DISTANCES, vdotFromPerformance, plausible, predict } from '@/Composables/useVdot';

/**
 * Der Rechner in der Kachel „Schneller werden“ (Jan, 01.01.2027: „Rechner
 * nicht oben, sondern in der Kachel“). Aus einer Bestzeit die drei ANDEREN
 * Strecken heute (Jan, 01.01.2027: beim Halbmarathon die eigene Zeit zurück
 * macht keinen Sinn), über `useVdot.js` (dieselbe Formel wie `Vdot.php` und
 * `RacePredictionService::forVdot`). Rechnet nur im Browser, schickt nichts
 * ab, speichert nichts.
 */

// Jede Strecke beginnt mit einer ungefähren Durchschnittszeit von
// Hobbyläufern, damit sofort etwas dasteht (Jan, 01.01.2027). Der Wechsel
// der Strecke setzt ihre Zeit; eine eigene Zeit tippt man darüber.
const DEFAULT_TIMES = { '5km': '30:00', '10km': '1:02:00', half_marathon: '2:05:00', marathon: '4:20:00' };

const dist = ref('10km');
const time = ref(DEFAULT_TIMES['10km']);
const isDefault = computed(() => time.value === DEFAULT_TIMES[dist.value]);

// „über 10 km“, aber „im Halbmarathon“.
const OVER = { '5km': 'über 5\u00a0km', '10km': 'über 10\u00a0km', half_marathon: 'im Halbmarathon', marathon: 'im Marathon' };

// Die Vorgabe setzt das Programm: ihre Doppelpunkte wandern beim Tippen mit
// (Prüfer, 01.01.2027: „1:02:00“ + Ziffer wurde „1:02:005“, gelöscht „1:02“).
const field = ref(null);
onMounted(() => markRaceTimeAuto(field.value));

function pick(key) {
    dist.value = key;
    time.value = DEFAULT_TIMES[key];
    nextTick(() => markRaceTimeAuto(field.value));
}

const picked = computed(() => DISTANCES.find((d) => d.key === dist.value));

// Die Zeit, wie Zone3 sie liest: „55“ sind Minuten, nicht Sekunden (dieselbe
// Regel wie im Onboarding, `raceTime()` in useFormat.js und RaceTime in PHP).
// Vorher las der Rechner „55“ bei 10 km als 55 Sekunden.
const meant = computed(() => raceTime(time.value, dist.value));
function seconds(text) {
    return String(text).split(':').map(Number).reduce((sum, p) => sum * 60 + p, 0);
}
// Nur wenn die Eingabe anders aussieht als das, was gilt („55“ → 55:00).
const meantLine = computed(() => {
    const typed = String(time.value ?? '').trim();
    if (!typed) return '';
    if (!meant.value) return RACE_TIME_HINT;
    if (meant.value === typed) return '';
    return `Gilt als ${meant.value} ${meant.value.split(':').length === 3 ? 'Std.' : 'Min.'}`;
});

const others = computed(() => DISTANCES.filter((d) => d.key !== dist.value));

const result = computed(() => {
    const total = meant.value ? seconds(meant.value) : 0;
    const empty = others.value.map((d) => ({ ...d, text: '–' }));
    if (!picked.value || total <= 0) return { rows: empty };
    const vdot = vdotFromPerformance(picked.value.km * 1000, total);
    if (!plausible(vdot)) return { rows: empty, implausible: true };
    return { rows: others.value.map((d) => ({ ...d, text: clock(predict(vdot, d.key).total_sec) })) };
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
                @click="pick(d.key)"
            >{{ d.short }}</button>
        </div>
        <label class="eingabe">
                <small>Deine Zeit {{ OVER[dist] }}</small>
                <input
                    ref="field"
                    :value="time"
                    inputmode="decimal"
                    autocomplete="off"
                    :aria-label="`Deine Bestzeit ${OVER[dist]}`"
                    class="num"
                    data-calc-time
                    @input="time = raceTimeInput($event)"
                />
                <small v-if="meantLine" class="gilt" data-calc-meant>{{ meantLine }}</small>
        </label>
        <p class="heute">Damit ist heute drin</p>
        <div class="rechnung" aria-live="polite">
            <div v-for="r in result.rows" :key="r.key" :data-calc-row="r.key">
                <small><span class="lang">{{ keepUnits(r.label) }}</span><span class="kurz">{{ keepUnits(r.short) }}</span></small>
                <b class="num nw" data-calc-result>{{ r.text }}</b>
            </div>
        </div>
        <p v-if="result.implausible" class="klein warn">Diese Zeit passt nicht zur Strecke. Prüfe Distanz und Zeit.</p>
        <p v-if="isDefault" class="klein">Vorausgefüllt ist eine ungefähre Durchschnittszeit. Tipp deine eigene Bestzeit ein.</p>
    </div>
</template>

<style scoped>
.num { font-variant-numeric: tabular-nums; font-feature-settings: "tnum"; }
.nw { white-space: nowrap; }
.calc { min-width: 0; }
.seg { display: flex; gap: 4px; margin: 2px 0 10px; border-radius: 999px; padding: 4px; background: rgb(var(--z-surface-2)); }
.seg button {
    flex: 1 1 auto; min-width: 0; padding: 0 8px; height: 40px; border-radius: 999px;
    font-size: 14px; font-weight: 800; white-space: nowrap; color: inherit;
    transition: background-color .2s cubic-bezier(0.23, 1, 0.32, 1);
}
.seg button.on { background: rgb(var(--z-tempo)); color: rgb(var(--z-on-accent)); }
.seg button:focus-visible { outline: 3px solid rgb(var(--z-accent)); outline-offset: 2px; }
@media (max-width: 389px) { .seg button { font-size: 13px; letter-spacing: -0.02em; } }
@media (max-width: 359px) { .seg { gap: 2px; } .seg button { padding: 0 6px; font-size: 12px; letter-spacing: -0.02em; } }
.eingabe { display: block; background: rgb(var(--z-surface-2)); border-radius: 16px; padding: 12px; cursor: text; }
.eingabe:focus-within { box-shadow: inset 0 0 0 2px rgb(var(--z-accent)); }
.heute { font-size: 12px; font-weight: 800; text-transform: uppercase; letter-spacing: .06em; color: rgb(var(--z-ink-3)); margin: 14px 0 6px; }
.rechnung { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 8px; margin: 0 0 16px; }
.rechnung > * { min-width: 0; background: rgb(var(--z-surface-2)); border-radius: 16px; padding: 10px 10px 12px; }
.eingabe small, .rechnung small { display: block; font-size: 12px; font-weight: 700; line-height: 1.25; color: rgb(var(--z-ink-3)); overflow-wrap: normal; }
.rechnung b { display: block; font-size: 20px; font-weight: 900; letter-spacing: -.03em; line-height: 1.2; }
.eingabe input { display: block; font-size: 26px; font-weight: 900; letter-spacing: -.03em; line-height: 1.2; }
.rechnung .kurz { display: none; }
@media (max-width: 419px) { .rechnung .lang { display: none; } .rechnung .kurz { display: inline; } }
@media (max-width: 389px) { .rechnung b { font-size: 17px; } }
@media (max-width: 359px) { .rechnung { gap: 6px; } .rechnung > * { padding: 9px 7px 10px; } .rechnung b { font-size: 15px; } }
.eingabe input { width: 100%; min-width: 0; padding: 0; border: 0; background: transparent; color: inherit; outline: none; font-family: inherit; }
.eingabe input:focus { box-shadow: none; }
.eingabe small.gilt { margin-top: 2px; color: rgb(var(--z-ink-2)); }
.klein { font-size: 13px; color: rgb(var(--z-ink-3)); margin: -6px 0 14px; line-height: 1.4; }
.klein.warn { color: rgb(var(--z-interval)); font-weight: 700; }
@media (prefers-reduced-motion: reduce) { .seg button { transition: none; } }
</style>
