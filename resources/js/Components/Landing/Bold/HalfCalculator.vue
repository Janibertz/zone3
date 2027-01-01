<script setup>
import { Link } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import { clock, pace } from '@/Composables/useFormat';
import { DISTANCES, vdotFromPerformance, plausible, predict, targetPace } from '@/Composables/useVdot';

/**
 * Halbmarathon-Rechner oben auf der Startseite (Jan, 31.12.2026: „Wir reden
 * dort von Halbmarathon unter 2 Std, das könnte man doch auch mit den Daten
 * aus dem Rechner anzeigen“). Mockup-Boards C1 (Desktop) und C2 (Telefon).
 *
 * Rechnet nur im Browser über `useVdot.js` (dieselbe Formel wie
 * `Vdot.php` / `RacePredictionService::forVdot`), schickt nichts ab,
 * speichert nichts und ruft kein Modell.
 */
const props = defineProps({
    // Angemeldet: der Knopf führt zum Plan, sonst zur Anmeldung.
    loggedIn: { type: Boolean, default: false },
});

// Unter 2:00 heißt höchstens 1:59:59.
const TARGET = 2 * 3600 - 1;
const HM = DISTANCES.find((d) => d.key === 'half_marathon');
const targetPaceText = `${pace(targetPace(TARGET, HM.km))} /km`;

// Vorgaben wie im Mockup: am Desktop 10 km in 56:10, am Telefon 5 km in 26:40.
const desk = typeof window !== 'undefined' && window.matchMedia?.('(min-width: 900px)').matches;
const dist = ref(desk ? '10km' : '5km');
const h = ref('0');
const m = ref(desk ? '56' : '26');
const s = ref(desk ? '10' : '40');

// Nur Ziffern, höchstens zwei je Feld.
const fields = { h, m, s };
function digits(key, event) {
    const clean = String(event.target.value).replace(/\D/g, '').slice(0, 2);
    fields[key].value = clean;
    event.target.value = clean;
}

const seconds = computed(() => (Number(h.value) || 0) * 3600 + (Number(m.value) || 0) * 60 + (Number(s.value) || 0));

const result = computed(() => {
    const d = DISTANCES.find((x) => x.key === dist.value);
    const total = seconds.value;
    if (!d || total <= 0) return { empty: true };
    const vdot = vdotFromPerformance(d.km * 1000, total);
    if (!plausible(vdot)) return { implausible: true };

    const hm = predict(vdot, 'half_marathon');
    const diff = hm.total_sec - TARGET;
    const perKm = Math.round(diff / HM.km);

    return {
        total: hm.total_sec,
        time: clock(hm.total_sec),
        pace: `${pace(hm.pace_sec)} /km`,
        diff,
        perKm,
    };
});

const verdict = computed(() => {
    const r = result.value;
    if (r.total == null) return null;
    if (r.diff <= 0) return { text: 'Unter 2:00 · passt', tone: 'long' };
    return { text: `noch ${clock(r.diff)}`, tone: r.perKm <= 15 ? 'tempo' : 'interval' };
});

// Skala von 1:40 bis 2:40 (6000 bis 9600 s): links langsam, rechts schnell, wie im Mockup.
const LO = 6000;
const HI = 9600;
const at = (t) => `${Math.min(98, Math.max(0, 100 - ((t - LO) / (HI - LO)) * 100))}%`;

const planHref = computed(() => (props.loggedIn ? route('plan.home') : `${route('login')}?ref=rechner`));
</script>

<template>
    <div class="rechner" data-landing-calc>
        <div class="kopf">
            <span class="lbl">Rechne nach<span class="kurz"> · kein Konto nötig</span></span>
            <span class="lang">kein Konto nötig</span>
        </div>
        <p class="frage">Deine letzte Bestzeit?</p>

        <div class="seg" role="group" aria-label="Distanz">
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

        <div class="zeit">
            <label>
                <small><span class="lang-t">Stunden</span><span class="kurz-t">Std.</span></small>
                <input :value="h" inputmode="numeric" autocomplete="off" aria-label="Stunden" data-calc-h @input="digits('h', $event)" />
            </label>
            <label>
                <small><span class="lang-t">Minuten</span><span class="kurz-t">Min.</span></small>
                <input :value="m" inputmode="numeric" autocomplete="off" aria-label="Minuten" data-calc-m @input="digits('m', $event)" />
            </label>
            <label>
                <small><span class="lang-t">Sekunden</span><span class="kurz-t">Sek.</span></small>
                <input :value="s" inputmode="numeric" autocomplete="off" aria-label="Sekunden" data-calc-s @input="digits('s', $event)" />
            </label>
        </div>

        <div class="ergebnis" aria-live="polite">
            <span v-if="verdict" class="urteil" :style="{ background: `rgb(var(--z-${verdict.tone}))` }" data-calc-verdict>{{ verdict.text }}</span>
            <span class="lbl">Halbmarathon heute</span>
            <div class="gross num" data-calc-result>{{ result.time ?? '–' }}</div>
            <div class="unter num">
                <div><small>Pace</small><b>{{ result.pace ?? '–' }}</b></div>
                <div><small><span class="lang-t">Für 2:00 nötig</span><span class="kurz-t">Für 2:00</span></small><b>{{ targetPaceText }}</b></div>
            </div>
            <div v-if="result.total != null" class="skala" aria-hidden="true">
                <div class="spur" />
                <i class="mk du" :style="{ left: at(result.total) }"><span>Du</span></i>
                <i class="mk ziel" :style="{ left: at(TARGET) }"><span>2:00</span></i>
            </div>
            <p v-if="result.implausible" class="satz">Diese Zeit passt nicht zur Strecke. Prüfe Distanz und Zeit.</p>
            <p v-else-if="result.total != null && result.diff <= 0 && ['half_marathon', 'marathon'].includes(dist)" class="satz">
                Deine Bestzeit zeigt: unter 2:00 ist drin. Zone3 plant dein nächstes Rennen vom Renntag rückwärts.
            </p>
            <p v-else-if="result.total != null && result.diff <= 0" class="satz">
                Deine Form trägt das schon heute. Jetzt fehlt die Ausdauer für 21 Kilometer, dafür baut Zone3 den langen Lauf vom Renntag rückwärts auf.
            </p>
            <p v-else-if="result.total != null && result.perKm < 1" class="satz">
                Bis zum Ziel fehlen <b>nur ein paar Sekunden</b>. Ob es reicht, zeigt dir Zone3 jede Woche ehrlich.
            </p>
            <p v-else-if="result.total != null" class="satz">
                Bis zum Ziel fehlen <b>{{ result.perKm }} s pro Kilometer</b>.
                {{ result.perKm <= 15
                    ? 'Das ist nah dran. Ob es reicht, zeigt dir Zone3 jede Woche ehrlich.'
                    : 'Das ist ein großer Schritt. Zone3 schlägt dir ein Ziel vor, das zu deiner Form passt.' }}
            </p>
        </div>

        <Link :href="planHref" class="knopf" data-calc-cta>Plan für unter 2:00 bauen</Link>
        <p class="fuss">Gerechnet nach Jack Daniels (VDOT), wie in der App. Eine Bestzeit über 5 km bis Marathon reicht.</p>
    </div>
</template>

<style scoped>
/* Karte in Papier bzw. Nacht (Tokens), das Ergebnis fest dunkel wie im Mockup. */
.rechner {
    position: relative; min-width: 0; width: 100%;
    border-radius: 28px; padding: 18px;
    background: rgb(var(--z-surface)); color: rgb(var(--z-ink));
    box-shadow: 0 30px 60px rgb(0 0 0 / .35);
}
.num { font-variant-numeric: tabular-nums; font-feature-settings: "tnum"; }
.lbl { font-size: 12px; font-weight: 800; text-transform: uppercase; letter-spacing: .08em; opacity: .62; }
.kopf { display: flex; align-items: center; justify-content: space-between; gap: 10px; }
.kopf .lang { display: none; font-size: 13px; font-weight: 700; opacity: .55; }
.lang-t { display: none; }
.frage { margin-top: 4px; font-size: 21px; font-weight: 900; letter-spacing: -.02em; }

.seg { display: flex; gap: 4px; margin-top: 8px; border-radius: 999px; padding: 4px; background: rgb(var(--z-surface-2)); }
.seg button {
    flex: 1; min-width: 0; height: 44px; border-radius: 999px;
    font-size: 14px; font-weight: 800; white-space: nowrap; color: inherit;
    transition: background-color .2s cubic-bezier(0.23, 1, 0.32, 1);
}
.seg button.on { background: rgb(var(--z-accent)); color: rgb(var(--z-on-accent)); }
.seg button:focus-visible { outline: 3px solid rgb(var(--z-accent)); outline-offset: 2px; }
@media (max-width: 359px) { .seg { gap: 2px; } .seg button { font-size: 12px; letter-spacing: -0.02em; } }

.zeit { display: flex; gap: 8px; margin-top: 10px; }
.zeit label { flex: 1; min-width: 0; border-radius: 16px; padding: 8px 12px; background: rgb(var(--z-surface-2)); cursor: text; }
.zeit small { display: block; font-size: 11px; font-weight: 800; text-transform: uppercase; letter-spacing: .06em; opacity: .6; }
.zeit input {
    width: 100%; min-width: 0; padding: 0; border: 0; background: transparent; color: inherit; outline: none;
    font: inherit; font-size: 28px; font-weight: 900; letter-spacing: -.02em; font-variant-numeric: tabular-nums;
}
.zeit input:focus { box-shadow: none; }
.zeit label:focus-within { box-shadow: inset 0 0 0 2px rgb(var(--z-accent)); }

.ergebnis { position: relative; margin-top: 14px; border-radius: 22px; padding: 16px; background: rgb(11 11 18); color: white; }
.urteil {
    position: absolute; right: 12px; top: -14px; transform: rotate(4deg);
    border-radius: 12px; padding: 8px 12px; font-size: 15px; font-weight: 900; white-space: nowrap;
    color: rgb(var(--z-on-accent));
}
.gross { font-size: 48px; font-weight: 900; letter-spacing: -.045em; line-height: 1; }
.unter { display: flex; gap: 18px; margin-top: 10px; }
.unter small { display: block; font-size: 11px; font-weight: 800; text-transform: uppercase; letter-spacing: .06em; opacity: .65; }
.unter b { font-size: 22px; font-weight: 900; white-space: nowrap; }
.skala { position: relative; height: 56px; margin-top: 22px; }
.spur {
    position: absolute; left: 0; right: 0; top: 16px; height: 10px; border-radius: 999px;
    background: linear-gradient(90deg, rgb(var(--z-interval)), rgb(var(--z-tempo)) 45%, rgb(var(--z-easy)) 70%, rgb(var(--z-long)));
}
.mk { position: absolute; top: 6px; width: 4px; height: 30px; border-radius: 2px; background: currentColor; }
.mk span { position: absolute; left: -6px; font-size: 12px; font-weight: 800; font-style: normal; white-space: nowrap; }
.mk.du { color: white; }
.mk.du span { top: -16px; }
.mk.ziel { color: rgb(var(--z-accent)); }
.mk.ziel span { top: 32px; }
.satz { margin-top: 12px; font-size: 15px; line-height: 1.4; }
.satz b { font-weight: 900; white-space: nowrap; }

.knopf {
    display: flex; height: 52px; margin-top: 12px; align-items: center; justify-content: center;
    border-radius: 999px; background: rgb(var(--z-accent)); color: rgb(var(--z-on-accent));
    font-size: 17px; font-weight: 800; text-align: center;
    transition: transform .2s cubic-bezier(0.23, 1, 0.32, 1);
}
.knopf:active { transform: scale(.98); }
.fuss { display: none; margin-top: 10px; font-size: 12px; line-height: 1.4; opacity: .5; }

@media (min-width: 900px) {
    .rechner { transform: rotate(1.2deg); margin-top: 10px; }
    .kurz, .kurz-t { display: none; }
    .kopf .lang, .lang-t { display: inline; }
    .frage { margin-top: 6px; font-size: 24px; }
    .gross { font-size: 54px; }
    .knopf { margin-top: 14px; }
    .fuss { display: block; }
}
@media (prefers-reduced-motion: reduce) {
    .rechner { transform: none; }
    .seg button, .knopf { transition: none; }
}
</style>
