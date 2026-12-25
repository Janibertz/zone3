<script setup>
/**
 * Abschnitte eines Rad-Workouts (Paket 2, Jan 08.12.2026, Mockup „Workouts
 * Paket 2: Rad“). In % FTP: eine Zone als Chip oder ein eigener Bereich,
 * Watt daneben, sobald im Profil eine FTP steht. Dauer nur in Zeit,
 * Trittfrequenz freiwillig. Gespeichert prüft `BikeWorkoutResolver` noch
 * einmal; die Rechnung für Profil, IF und TSS ist dieselbe wie dort.
 */
import { computed, ref } from 'vue';
import { usePage } from '@inertiajs/vue3';
import AppButton from '@/Components/UI/AppButton.vue';
import AppSheet from '@/Components/UI/AppSheet.vue';
import StepProfile from '@/Components/UI/StepProfile.vue';
import { fmtIf, fmtNum } from '@/Composables/useFormat';
import { unfoldSteps } from '@/Composables/useSessionTypes';

const blocks = defineModel({ type: Array, required: true });
const props = defineProps({
    ftp:        { type: Number, default: null },
    powerZones: { type: Object, default: () => ({}) },
    ftpHref:    { type: String, default: null },
});

// „Ohne ERG“ gibt es nur mit Zone3 Ride (geschlossene Beta): dort fährt man
// den Abschnitt frei, Zwift und ROUVY kennen den Schalter nicht.
const ride = computed(() => !!usePage().props.auth?.ride);

const ZONE_BG = { 1: 'bg-ink-3/70', 2: 'bg-success', 3: 'bg-brand', 4: 'bg-warn', 5: 'bg-danger' };

let idCounter = 5000;
const uid = () => ++idCounter;
const expandedId = ref(null);
const paletteOpen = ref(false);

/** Dieselbe Regel wie `BikeWorkoutResolver::zoneFor()`. */
function zoneFor(pct) {
    if (pct <= 55) return 1;
    if (pct <= 75) return 2;
    if (pct <= 87) return 3;
    if (pct <= 105) return 4;
    return 5;
}

function range(item) {
    if ((item.power_mode ?? 'zone') === 'zone' && props.powerZones[item.power_zone]) {
        const z = props.powerZones[item.power_zone];
        return [z.low, z.high];
    }
    const low = Number(item.power_low) || 65;
    return [low, Number(item.power_high) || low];
}

const pctLabel = ([lo, hi]) => (lo === hi ? `${lo} %` : `${lo}–${hi} %`);
function wattLabel([lo, hi]) {
    if (!props.ftp) return null;
    const a = Math.round(lo / 100 * props.ftp), b = Math.round(hi / 100 * props.ftp);
    return a === b ? `${a} W` : `${Math.min(a, b)}–${Math.max(a, b)} W`;
}
function zoneName(item) {
    if ((item.power_mode ?? 'zone') === 'zone' && props.powerZones[item.power_zone]) {
        const z = props.powerZones[item.power_zone];
        return z.short === z.label ? z.label : `${z.short} ${z.label}`;
    }
    return 'Eigener Bereich';
}

function stepOf(item, type, reps) {
    const r = range(item);
    return {
        type,
        duration_min: (Number(item.duration_sec) || 0) / 60,
        power_low: r[0] / 100,
        power_high: r[1] / 100,
        zone: zoneFor((r[0] + r[1]) / 2),
        repetitions: reps > 1 ? reps : null,
    };
}
const stepType = (t) => ({ warmup: 'warmup', cooldown: 'cooldown', rest: 'rest' }[t] ?? 'work');

/** Die Schritte wie der Server sie baut — fürs Profil und die Summen. */
const steps = computed(() => blocks.value.flatMap(b => b.type === 'repeat'
    ? (b.steps ?? []).map(s => stepOf(s, stepType(s.type), Number(b.repetitions) || 1))
    : [stepOf(b, stepType(b.type), 1)]));

const totalMin = computed(() => steps.value.reduce((t, s) => t + s.duration_min * (s.repetitions ?? 1), 0));

/** IF und TSS: dieselbe Rechnung wie `BikeWorkoutResolver::load()`. */
const load = computed(() => {
    let sec = 0, fourth = 0;
    for (const s of unfoldSteps(steps.value)) {
        const t = s.duration_min * 60;
        const mid = (s.power_low + s.power_high) / 2;
        sec += t; fourth += t * mid ** 4;
    }
    if (!sec) return { if: null, tss: null };
    const IF = (fourth / sec) ** 0.25;
    return { if: IF, tss: Math.round(sec / 3600 * IF * IF * 100) };
});

function fmtDur(sec) {
    sec = Math.round(sec || 0);
    const h = Math.floor(sec / 3600), m = Math.floor((sec % 3600) / 60), s = sec % 60;
    if (h) return `${h}:${String(m).padStart(2, '0')}:${String(s).padStart(2, '0')}`;
    return s ? `${m}:${String(s).padStart(2, '0')}` : `${m} min`;
}
function secToMs(sec) {
    sec = Math.round(sec || 0);
    return `${Math.floor(sec / 60)}:${String(sec % 60).padStart(2, '0')}`;
}
function msToSec(val) {
    const p = String(val).trim().split(':').map(Number);
    if (p.some(Number.isNaN)) return null;
    if (p.length === 3) return p[0] * 3600 + p[1] * 60 + p[2];
    if (p.length === 2) return p[0] * 60 + p[1];
    return p[0] * 60;
}
function setDuration(item, e) {
    const sec = msToSec(e.target.value);
    if (sec && sec > 0) item.duration_sec = sec;
    e.target.value = secToMs(item.duration_sec);
}

function rowFoot(b) {
    if (b.type === 'repeat') {
        return (b.steps ?? []).map(s => `${fmtDur(s.duration_sec)} ${pctLabel(range(s))}`).join(' + ');
    }
    const r = range(b);
    return [zoneName(b), wattLabel(r)].filter(Boolean).join(' · ');
}
function rowAmount(b) {
    return b.type === 'repeat' ? `${b.repetitions ?? 1} ×` : fmtDur(b.duration_sec);
}
function rowPct(b) {
    if (b.type === 'repeat') {
        const work = (b.steps ?? []).find(s => s.type === 'work') ?? b.steps?.[0];
        return work ? pctLabel(range(work)) : '';
    }
    return pctLabel(range(b));
}
function rowColor(b) {
    const item = b.type === 'repeat' ? ((b.steps ?? []).find(s => s.type === 'work') ?? b.steps?.[0]) : b;
    if (!item) return ZONE_BG[2];
    const r = range(item);
    return ZONE_BG[zoneFor((r[0] + r[1]) / 2)];
}

const DEFS = [
    { type: 'warmup',   label: 'Einfahren',  hint: 'Ansteigend, 50 bis 65 %', make: () => ({ duration_sec: 600, power_mode: 'custom', power_low: 50, power_high: 65 }) },
    { type: 'active',   label: 'Abschnitt',  hint: 'Gleichmäßig in einer Zone', make: () => ({ duration_sec: 1200, power_mode: 'zone', power_zone: 'z2' }) },
    { type: 'repeat',   label: 'Intervalle', hint: 'Belastung und Pause im Wechsel', make: () => ({ repetitions: 4, steps: [
        { _id: uid(), type: 'work', label: 'Belastung', duration_mode: 'time', duration_sec: 240, distance_m: null, power_mode: 'zone', power_zone: 'z5' },
        { _id: uid(), type: 'rest', label: 'Pause',     duration_mode: 'time', duration_sec: 240, distance_m: null, power_mode: 'zone', power_zone: 'z1' },
    ] }) },
    { type: 'rest',     label: 'Pause',      hint: 'Locker kurbeln', make: () => ({ duration_sec: 300, power_mode: 'zone', power_zone: 'z1' }) },
    { type: 'cooldown', label: 'Ausfahren',  hint: 'Abfallend, 65 bis 45 %', make: () => ({ duration_sec: 300, power_mode: 'custom', power_low: 65, power_high: 45 }) },
];

function addBlock(def) {
    const id = uid();
    const extra = def.make();
    const block = def.type === 'repeat'
        ? { _id: id, type: 'repeat', label: def.label, ...extra }
        : { _id: id, type: def.type, label: def.label, duration_mode: 'time', distance_m: null, ...extra };
    blocks.value.push(block);
    expandedId.value = id;
    paletteOpen.value = false;
}
const removeBlock = (i) => blocks.value.splice(i, 1);
const moveUp = (i) => { if (i > 0) blocks.value.splice(i - 1, 0, blocks.value.splice(i, 1)[0]); };
const moveDown = (i) => { if (i < blocks.value.length - 1) blocks.value.splice(i + 1, 0, blocks.value.splice(i, 1)[0]); };
function duplicateBlock(i) {
    const c = JSON.parse(JSON.stringify(blocks.value[i]));
    c._id = uid();
    blocks.value.splice(i + 1, 0, c);
}
const toggle = (id) => { expandedId.value = expandedId.value === id ? null : id; };

function addRepeatStep(b) {
    b.steps.push({ _id: uid(), type: 'rest', label: 'Pause', duration_mode: 'time', duration_sec: 120, distance_m: null, power_mode: 'zone', power_zone: 'z1' });
}
function removeRepeatStep(b, i) { if (b.steps.length > 1) b.steps.splice(i, 1); }

/**
 * Zurück von „Eigener Bereich“ auf eine Zone: die engste Zone, die den
 * Bereich ganz enthält (88–93 % bleibt Sweet Spot), sonst die Zone der Mitte.
 */
function nearestZone([lo, hi]) {
    const a = Math.min(lo, hi), b = Math.max(lo, hi), mid = (a + b) / 2;
    const entries = Object.entries(props.powerZones);
    const inside = entries.filter(([, z]) => z.low <= a && b <= z.high).sort((x, y) => (x[1].high - x[1].low) - (y[1].high - y[1].low));
    if (inside.length) return inside[0][0];
    const dist = (z) => (mid < z.low ? z.low - mid : mid > z.high ? mid - z.high : 0);
    return entries.sort((x, y) => dist(x[1]) - dist(y[1]) || (x[1].high - x[1].low) - (y[1].high - y[1].low))[0]?.[0] ?? 'z2';
}

/** Zone wählen oder auf „Eigener Bereich“ wechseln (übernimmt den aktuellen Bereich). */
function pickZone(item, key) {
    item.power_mode = 'zone';
    item.power_zone = key;
    delete item.power_low;
    delete item.power_high;
}
function pickCustom(item) {
    const [lo, hi] = range(item);
    item.power_mode = 'custom';
    item.power_low = lo;
    item.power_high = hi;
    delete item.power_zone;
}
function setCadence(item, e) {
    const v = parseInt(e.target.value, 10);
    if (v > 0) item.cadence = Math.max(40, Math.min(140, v));
    else delete item.cadence;
}
function setFree(item, on) {
    if (on) item.free = true;
    else delete item.free;
}
</script>

<template>
    <div class="space-y-6">
        <!-- Zusammenfassung: Dauer, IF, TSS und das Profil -->
        <section class="rounded-card bg-surface p-5">
            <span class="flex items-center gap-1.5 text-[15px] font-semibold text-info">
                <span class="h-2 w-2 rounded-full bg-info" />Rad
            </span>
            <div class="mt-3 grid grid-cols-3 gap-2">
                <div>
                    <p class="text-[13px] font-semibold text-ink-3">Dauer</p>
                    <p class="font-rounded text-[28px] font-bold leading-tight tabular-nums text-ink">{{ totalMin ? fmtNum(Math.round(totalMin), 0) : '–' }}<span class="ml-1 text-[15px] font-semibold text-ink-3">min</span></p>
                </div>
                <div>
                    <p class="text-[13px] font-semibold text-ink-3">IF</p>
                    <p class="font-rounded text-[28px] font-bold leading-tight tabular-nums text-ink">{{ load.if ? fmtIf(load.if) : '–' }}</p>
                </div>
                <div>
                    <p class="text-[13px] font-semibold text-ink-3">TSS</p>
                    <p class="font-rounded text-[28px] font-bold leading-tight tabular-nums text-ink">{{ load.tss ?? '–' }}</p>
                </div>
            </div>
            <StepProfile v-if="steps.length" :steps="steps" :height="34" class="mt-4" />
            <p v-if="!ftp" class="mt-3 text-[13px] leading-5 text-ink-3">
                Ohne FTP im Profil stehen nur Prozente. Zwift und ROUVY rechnen mit der FTP, die dort hinterlegt ist.
                <a v-if="ftpHref" :href="ftpHref" class="font-semibold text-accent">FTP eintragen</a>
            </p>
            <p v-else class="mt-3 text-[13px] text-ink-3">Watt bei deiner FTP von {{ ftp }} W.</p>
        </section>

        <section>
            <h2 class="mx-1 mb-2 text-[22px] font-bold text-ink">Abschnitte</h2>
            <p v-if="!blocks.length" class="rounded-card bg-surface px-5 py-8 text-center text-[15px] text-ink-3">
                Noch leer. Füg unten den ersten Abschnitt hinzu, zum Beispiel „Einfahren“.
            </p>

            <div v-if="blocks.length" class="divide-y divide-line overflow-hidden rounded-card bg-surface">
                <div v-for="(block, idx) in blocks" :key="block._id ?? idx">
                    <button type="button" class="grid w-full grid-cols-[4px_1fr_auto_16px] items-center gap-3 px-4 py-3 text-left active:bg-surface-2"
                        @click="toggle(block._id ?? idx)">
                        <i class="block h-10 w-1 rounded-full" :class="rowColor(block)" />
                        <span class="min-w-0">
                            <span class="block truncate text-[17px] text-ink">{{ block.label }}</span>
                            <span class="block truncate text-[13px] text-ink-3">{{ rowFoot(block) }}</span>
                        </span>
                        <span class="text-right">
                            <span class="block font-rounded text-[17px] font-bold tabular-nums text-ink">{{ rowAmount(block) }}</span>
                            <span class="block text-[13px] tabular-nums text-ink-3">{{ rowPct(block) }}</span>
                        </span>
                        <svg class="h-4 w-4 text-ink-3/60 transition-transform duration-200 ease-in-out-strong" :class="expandedId === (block._id ?? idx) ? 'rotate-90' : ''" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.6" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="m8.25 4.5 7.5 7.5-7.5 7.5" /></svg>
                    </button>

                    <div v-if="expandedId === (block._id ?? idx)" class="space-y-4 bg-surface-2/40 px-4 py-4">
                        <div class="flex flex-wrap gap-2">
                            <button type="button" class="h-9 rounded-full bg-surface px-3.5 text-[15px] text-accent disabled:opacity-30" :disabled="idx === 0" @click="moveUp(idx)">Nach oben</button>
                            <button type="button" class="h-9 rounded-full bg-surface px-3.5 text-[15px] text-accent disabled:opacity-30" :disabled="idx === blocks.length - 1" @click="moveDown(idx)">Nach unten</button>
                            <button type="button" class="h-9 rounded-full bg-surface px-3.5 text-[15px] text-accent" @click="duplicateBlock(idx)">Duplizieren</button>
                            <button type="button" class="h-9 rounded-full bg-surface px-3.5 text-[15px] text-danger" @click="removeBlock(idx)">Löschen</button>
                        </div>

                        <label class="block">
                            <span class="mb-1 block text-[13px] font-semibold text-ink-3">Bezeichnung</span>
                            <input v-model="block.label" type="text" maxlength="60" class="z-input" />
                        </label>

                        <div v-if="block.type === 'repeat'" class="flex items-center gap-3">
                            <span class="text-[13px] font-semibold text-ink-3">Wiederholungen</span>
                            <button type="button" class="flex h-9 w-9 items-center justify-center rounded-full bg-surface text-[17px] font-bold text-accent" aria-label="Weniger" @click="block.repetitions = Math.max(1, (block.repetitions ?? 1) - 1)">−</button>
                            <span class="w-6 text-center font-rounded text-[17px] font-bold tabular-nums">{{ block.repetitions ?? 1 }}</span>
                            <button type="button" class="flex h-9 w-9 items-center justify-center rounded-full bg-surface text-[17px] font-bold text-accent" aria-label="Mehr" @click="block.repetitions = Math.min(30, (block.repetitions ?? 1) + 1)">+</button>
                        </div>

                        <template v-for="(item, si) in (block.type === 'repeat' ? block.steps : [block])" :key="item._id ?? si">
                            <div :class="block.type === 'repeat' ? 'space-y-3 rounded-card bg-surface p-3' : 'space-y-3'">
                                <div v-if="block.type === 'repeat'" class="flex items-center gap-2">
                                    <select v-model="item.type" class="z-input !h-9 !w-auto !py-0 text-[15px]" aria-label="Art">
                                        <option value="work">Belastung</option>
                                        <option value="rest">Pause</option>
                                    </select>
                                    <input v-model="item.label" type="text" maxlength="60" class="z-input !h-9 min-w-0 flex-1 !py-0 text-[15px]" aria-label="Bezeichnung" />
                                    <button type="button" class="px-2 text-[15px] text-danger disabled:opacity-30" :disabled="block.steps.length <= 1" @click="removeRepeatStep(block, si)">Entfernen</button>
                                </div>

                                <label class="flex items-center justify-between gap-3">
                                    <span class="text-[15px] text-ink-2">Dauer (MM:SS)</span>
                                    <input :value="secToMs(item.duration_sec)" type="text" inputmode="numeric" class="z-input !h-9 !w-28 !py-0 text-right text-[15px]" @change="setDuration(item, $event)" />
                                </label>

                                <div class="flex rounded-[9px] bg-surface-3 p-0.5 text-[13px]" role="radiogroup" aria-label="Vorgabe">
                                    <button type="button" role="radio" :aria-checked="(item.power_mode ?? 'zone') === 'zone'" class="flex-1 rounded-[7px] py-1.5"
                                        :class="(item.power_mode ?? 'zone') === 'zone' ? 'bg-surface font-semibold shadow-sm' : 'text-ink-2'"
                                        @click="item.power_mode !== 'zone' && pickZone(item, nearestZone(range(item)))">Zone</button>
                                    <button type="button" role="radio" :aria-checked="item.power_mode === 'custom'" class="flex-1 rounded-[7px] py-1.5"
                                        :class="item.power_mode === 'custom' ? 'bg-surface font-semibold shadow-sm' : 'text-ink-2'"
                                        @click="item.power_mode !== 'custom' && pickCustom(item)">Eigener Bereich</button>
                                </div>

                                <div v-if="(item.power_mode ?? 'zone') === 'zone'" class="grid grid-cols-3 gap-1.5">
                                    <button v-for="(z, key) in powerZones" :key="key" type="button"
                                        class="rounded-[10px] px-1 py-2 text-center text-[12px] leading-tight"
                                        :class="item.power_zone === key ? 'bg-accent-soft ring-2 ring-accent' : 'bg-surface'"
                                        @click="pickZone(item, key)">
                                        <b class="block text-[13px] text-ink">{{ z.short === z.label ? z.label : z.short }}</b>
                                        <span v-if="z.short !== z.label" class="block text-ink-3">{{ z.label }}</span>
                                        <span class="block tabular-nums text-ink-3">{{ z.low }}–{{ z.high }} %</span>
                                    </button>
                                </div>
                                <div v-else class="flex items-center gap-2 text-[15px]">
                                    <input v-model.number="item.power_low" type="number" min="30" max="200" inputmode="numeric" class="z-input !h-9 !w-20 !py-0 text-right" aria-label="Von % FTP" />
                                    <span class="text-ink-3">bis</span>
                                    <input v-model.number="item.power_high" type="number" min="30" max="200" inputmode="numeric" class="z-input !h-9 !w-20 !py-0 text-right" aria-label="Bis % FTP" />
                                    <span class="text-ink-3">% FTP</span>
                                </div>
                                <p class="text-[15px]">
                                    <b class="font-rounded tabular-nums">{{ pctLabel(range(item)) }}</b>
                                    <span v-if="wattLabel(range(item))" class="ml-2 tabular-nums text-ink-3">{{ wattLabel(range(item)) }}</span>
                                    <span v-if="block.type === 'warmup' || block.type === 'cooldown'" class="ml-2 text-[13px] text-ink-3">{{ block.type === 'warmup' ? 'ansteigend' : 'abfallend' }}</span>
                                </p>

                                <label class="flex items-center justify-between gap-3">
                                    <span class="text-[15px] text-ink-2">Trittfrequenz <span class="text-ink-3">(freiwillig)</span></span>
                                    <span class="flex items-center gap-2">
                                        <input :value="item.cadence ?? ''" type="number" min="40" max="140" inputmode="numeric" placeholder="–" class="z-input !h-9 !w-20 !py-0 text-right text-[15px]" @change="setCadence(item, $event)" />
                                        <span class="text-[13px] text-ink-3">U/min</span>
                                    </span>
                                </label>

                                <label v-if="ride && block.type !== 'warmup' && block.type !== 'cooldown'" class="flex items-center justify-between gap-3" data-bike-free>
                                    <span class="min-w-0 text-[15px] text-ink-2">
                                        Ohne ERG fahren
                                        <span class="block text-[13px] text-ink-3">In Zone3 Ride gibst du hier selbst Gas, zum Beispiel im Sprint.</span>
                                    </span>
                                    <input type="checkbox" class="h-5 w-5 shrink-0 rounded-md border-line-strong text-accent focus:ring-accent/40" :checked="!!item.free" @change="setFree(item, $event.target.checked)" />
                                </label>
                            </div>
                        </template>
                        <button v-if="block.type === 'repeat'" type="button" class="text-[15px] text-accent" @click="addRepeatStep(block)">+ Schritt hinzufügen</button>
                    </div>
                </div>
            </div>
        </section>

        <AppButton variant="secondary" block @click="paletteOpen = true">
            <svg class="h-[18px] w-[18px]" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" aria-hidden="true"><path d="M12 5v14M5 12h14" /></svg>
            Abschnitt hinzufügen
        </AppButton>

        <AppSheet :show="paletteOpen" title="Abschnitt hinzufügen" @close="paletteOpen = false">
            <div class="divide-y divide-line overflow-hidden rounded-card bg-surface-2/60">
                <button v-for="def in DEFS" :key="def.type" type="button" class="flex min-h-[52px] w-full flex-col justify-center px-4 py-2 text-left active:bg-surface-3" @click="addBlock(def)">
                    <span class="block text-[17px] text-ink">{{ def.label }}</span>
                    <span class="block text-[13px] text-ink-3">{{ def.hint }}</span>
                </button>
            </div>
        </AppSheet>
    </div>
</template>
