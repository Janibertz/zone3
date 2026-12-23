<script setup>
/**
 * Abschnitte eines Schwimm-Workouts (Paket 4, Jan 08.12.2026, Mockup
 * „Workouts Paket 4: Schwimmen“). In Metern, je Abschnitt Wiederholungen,
 * Strecke in Bahnlängen, Pause, Lage, Art, Tempo-Stufe und Material. Das
 * Tempo je 100 m rechnet sich aus dem Schwellentempo im Profil (CSS).
 * Gespeichert prüft `SwimWorkoutResolver` noch einmal; die Schätzung der
 * Dauer ist dieselbe wie dort.
 */
import { computed, ref } from 'vue';
import AppButton from '@/Components/UI/AppButton.vue';
import AppSheet from '@/Components/UI/AppSheet.vue';
import StepProfile from '@/Components/UI/StepProfile.vue';
import { fmtNum } from '@/Composables/useFormat';

const blocks = defineModel({ type: Array, required: true });
const pool = defineModel('pool', { type: Number, default: 25 });
const props = defineProps({
    // { css, source, paces: { easy: '2:07', … } } aus SwimWorkoutResolver::choices().
    tempo:   { type: Object, default: () => ({}) },
    // { strokes, drills, equipment, intensities, slow, defaultCss }
    options: { type: Object, required: true },
    cssHref: { type: String, default: null },
});

const ZONE_BG = { 1: 'bg-ink-3/70', 2: 'bg-success', 3: 'bg-brand', 4: 'bg-warn', 5: 'bg-danger' };
const POOLS = [25, 50];

let idCounter = 7000;
const uid = () => ++idCounter;
const expandedId = ref(null);
const paletteOpen = ref(false);

const intensity = (b) => props.options.intensities[b.intensity] ?? props.options.intensities.easy;
const paced = (b) => ['full', 'pull'].includes(b.drill ?? 'full');

/** Sekunden je 100 m für die Schätzung — dieselbe Rechnung wie `SwimWorkoutResolver::step()`. */
function estimate100(b) {
    const css = props.tempo?.css ?? props.options.defaultCss;
    return css + intensity(b).offset + (props.options.slow[b.drill] ?? 0);
}

function pace(b) {
    return props.tempo?.css && paced(b) ? props.tempo.paces?.[b.intensity] ?? null : null;
}

/** Die Schritte wie der Server sie baut — fürs Profil und die Summen. */
const steps = computed(() => blocks.value.flatMap((b) => {
    const reps = Number(b.repetitions) || 1;
    const m = Number(b.distance_m) || 0;
    const out = [{
        type: { warmup: 'warmup', cooldown: 'cooldown' }[b.type] ?? 'work',
        distance_m: m,
        duration_min: Math.max(1, Math.round(m / 100 * estimate100(b))) / 60,
        zone: intensity(b).zone,
        repetitions: reps > 1 ? reps : null,
        swim: true,
    }];
    if (Number(b.rest_sec) > 0) {
        out.push({ type: 'rest', duration_min: Number(b.rest_sec) / 60, zone: 1, repetitions: reps > 1 ? reps : null, swim: true });
    }
    return out;
}));

const totalM = computed(() => steps.value.reduce((t, s) => t + (s.distance_m ?? 0) * (s.repetitions ?? 1), 0));
const totalMin = computed(() => steps.value.reduce((t, s) => t + s.duration_min * (s.repetitions ?? 1), 0));
const mainPace = computed(() => {
    const work = blocks.value.filter(b => b.type === 'active' && pace(b)).sort((a, b) => intensity(b).zone - intensity(a).zone)[0];
    return work ? pace(work) : null;
});

const metres = (m) => `${fmtNum(m, 0)} m`;

function describe(b) {
    return [
        props.options.strokes[b.stroke] ?? 'Kraul',
        (b.drill ?? 'full') !== 'full' ? props.options.drills[b.drill] : null,
        intensity(b).label,
        ...(b.equipment ?? []).map(e => props.options.equipment[e]),
    ].filter(Boolean).join(' · ');
}
function rowAmount(b) {
    const reps = Number(b.repetitions) || 1;
    return reps > 1 ? `${reps} × ${metres(b.distance_m)}` : metres(b.distance_m);
}
function rowSub(b) {
    const p = pace(b);
    const rest = Number(b.rest_sec) > 0 ? `${b.rest_sec} s Pause` : null;
    return [p ? `${p} /100 m` : null, rest].filter(Boolean).join(' · ');
}

const DEFS = [
    { type: 'warmup',   label: 'Einschwimmen', hint: 'Locker, ganze Lage', make: () => ({ distance_m: 200, intensity: 'easy' }) },
    { type: 'active',   label: 'Abschnitt',    hint: 'Wiederholungen mit Pause, Lage und Tempo', make: () => ({ repetitions: 4, distance_m: 100, rest_sec: 20, intensity: 'moderate' }) },
    { type: 'cooldown', label: 'Ausschwimmen', hint: 'Locker, auch in einer anderen Lage', make: () => ({ distance_m: 100, intensity: 'easy' }) },
];

function addBlock(def) {
    const id = uid();
    blocks.value.push({ _id: id, type: def.type, label: def.type === 'active' ? '' : def.label,
        repetitions: 1, rest_sec: 0, stroke: 'free', drill: 'full', equipment: [], ...def.make() });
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

function step(b, key, delta, min, max) {
    b[key] = Math.max(min, Math.min(max, (Number(b[key]) || 0) + delta));
}
/** Strecke in Bahnlängen: mit 50-m-Bahn springt sie in 50ern. */
function stepDistance(b, dir) {
    const p = pool.value;
    const cur = Math.round((Number(b.distance_m) || p) / p) * p;
    b.distance_m = Math.max(p, Math.min(5000, cur + dir * p));
}
/** Neue Bahnlänge: jede Strecke auf ein Vielfaches runden, wie der Server. */
function pickPool(p) {
    pool.value = p;
    for (const b of blocks.value) {
        b.distance_m = Math.max(p, Math.round((Number(b.distance_m) || p) / p) * p);
    }
}
function toggleEquipment(b, key) {
    const list = b.equipment ?? (b.equipment = []);
    const i = list.indexOf(key);
    if (i >= 0) list.splice(i, 1);
    else list.push(key);
}
</script>

<template>
    <div class="space-y-6">
        <!-- Zusammenfassung: Meter, Dauer, Tempo, Bahn und das Profil -->
        <section class="rounded-card bg-surface p-5">
            <div class="flex items-center justify-between gap-3">
                <span class="flex items-center gap-1.5 text-[15px] font-semibold text-info">
                    <span class="h-2 w-2 rounded-full bg-info" />Schwimmen
                </span>
                <div class="flex rounded-[9px] bg-surface-3 p-0.5 text-[13px]" role="radiogroup" aria-label="Bahnlänge">
                    <button v-for="p in POOLS" :key="p" type="button" role="radio" :aria-checked="pool === p" class="rounded-[7px] px-3 py-1"
                        :class="pool === p ? 'bg-surface font-semibold shadow-sm' : 'text-ink-2'" @click="pickPool(p)">{{ p }} m Bahn</button>
                </div>
            </div>
            <div class="mt-3 grid grid-cols-3 gap-2">
                <div>
                    <p class="text-[13px] font-semibold text-ink-3">Strecke</p>
                    <p class="font-rounded text-[28px] font-bold leading-tight tabular-nums text-ink">{{ totalM ? fmtNum(totalM, 0) : '–' }}<span class="ml-1 text-[15px] font-semibold text-ink-3">m</span></p>
                </div>
                <div>
                    <p class="text-[13px] font-semibold text-ink-3">Dauer</p>
                    <p class="font-rounded text-[28px] font-bold leading-tight tabular-nums text-ink">{{ totalMin ? '~' + fmtNum(Math.round(totalMin), 0) : '–' }}<span class="ml-1 text-[15px] font-semibold text-ink-3">min</span></p>
                </div>
                <div>
                    <p class="text-[13px] font-semibold text-ink-3">Tempo</p>
                    <p class="font-rounded text-[28px] font-bold leading-tight tabular-nums text-ink">{{ mainPace ?? '–' }}<span v-if="mainPace" class="ml-1 text-[15px] font-semibold text-ink-3">/100</span></p>
                </div>
            </div>
            <StepProfile v-if="steps.length" :steps="steps" :height="34" class="mt-4" />
            <p v-if="!tempo?.css" class="mt-3 text-[13px] leading-5 text-ink-3">
                Ohne Schwellentempo stehen keine Tempi da, die Dauer ist geschätzt.
                <a v-if="cssHref" :href="cssHref" class="font-semibold text-accent">Schwellentempo eintragen</a>
            </p>
            <p v-else class="mt-3 text-[13px] text-ink-3">
                Tempi aus deinem Schwellentempo von {{ tempo.paces?.threshold }} /100 m{{ tempo.source === 'swims' ? ', geschätzt aus deinen Schwimmeinheiten' : '' }}.
                <a v-if="cssHref" :href="cssHref" class="font-semibold text-accent">Ändern</a>
            </p>
        </section>

        <section>
            <h2 class="mx-1 mb-2 text-[22px] font-bold text-ink">Abschnitte</h2>
            <p v-if="!blocks.length" class="rounded-card bg-surface px-5 py-8 text-center text-[15px] text-ink-3">
                Noch leer. Füg unten den ersten Abschnitt hinzu, zum Beispiel „Einschwimmen“.
            </p>

            <div v-if="blocks.length" class="divide-y divide-line overflow-hidden rounded-card bg-surface">
                <div v-for="(block, idx) in blocks" :key="block._id ?? idx">
                    <button type="button" class="grid w-full grid-cols-[4px_1fr_auto_16px] items-center gap-3 px-4 py-3 text-left active:bg-surface-2"
                        @click="toggle(block._id ?? idx)">
                        <i class="block h-10 w-1 rounded-full" :class="ZONE_BG[intensity(block).zone]" />
                        <span class="min-w-0">
                            <span class="block truncate text-[17px] text-ink">{{ block.label || describe(block) }}</span>
                            <span class="block truncate text-[13px] text-ink-3">{{ block.label ? describe(block) : rowSub(block) || ' ' }}</span>
                        </span>
                        <span class="text-right">
                            <span class="block font-rounded text-[17px] font-bold tabular-nums text-ink">{{ rowAmount(block) }}</span>
                            <span class="block text-[13px] tabular-nums text-ink-3">{{ block.label ? rowSub(block) : '' }}</span>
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
                            <span class="mb-1 block text-[13px] font-semibold text-ink-3">Bezeichnung <span class="font-normal">(freiwillig)</span></span>
                            <input v-model="block.label" type="text" maxlength="60" :placeholder="describe(block)" class="z-input" />
                        </label>

                        <div class="grid grid-cols-3 gap-2">
                            <div class="rounded-card bg-surface px-2 py-2 text-center">
                                <p class="text-[12px] font-semibold text-ink-3">Wiederholungen</p>
                                <div class="mt-1 flex items-center justify-center gap-1">
                                    <button type="button" class="h-8 w-8 rounded-full text-[17px] font-bold text-accent" aria-label="Weniger" @click="step(block, 'repetitions', -1, 1, 40)">−</button>
                                    <span class="w-8 font-rounded text-[17px] font-bold tabular-nums">{{ block.repetitions ?? 1 }}</span>
                                    <button type="button" class="h-8 w-8 rounded-full text-[17px] font-bold text-accent" aria-label="Mehr" @click="step(block, 'repetitions', 1, 1, 40)">+</button>
                                </div>
                            </div>
                            <div class="rounded-card bg-surface px-2 py-2 text-center">
                                <p class="text-[12px] font-semibold text-ink-3">Strecke</p>
                                <div class="mt-1 flex items-center justify-center gap-1">
                                    <button type="button" class="h-8 w-8 rounded-full text-[17px] font-bold text-accent" aria-label="Kürzer" @click="stepDistance(block, -1)">−</button>
                                    <span class="min-w-[3.25rem] font-rounded text-[17px] font-bold tabular-nums">{{ fmtNum(block.distance_m, 0) }}</span>
                                    <button type="button" class="h-8 w-8 rounded-full text-[17px] font-bold text-accent" aria-label="Länger" @click="stepDistance(block, 1)">+</button>
                                </div>
                            </div>
                            <div class="rounded-card bg-surface px-2 py-2 text-center">
                                <p class="text-[12px] font-semibold text-ink-3">Pause (s)</p>
                                <div class="mt-1 flex items-center justify-center gap-1">
                                    <button type="button" class="h-8 w-8 rounded-full text-[17px] font-bold text-accent" aria-label="Kürzer" @click="step(block, 'rest_sec', -5, 0, 600)">−</button>
                                    <span class="w-10 font-rounded text-[17px] font-bold tabular-nums">{{ block.rest_sec ?? 0 }}</span>
                                    <button type="button" class="h-8 w-8 rounded-full text-[17px] font-bold text-accent" aria-label="Länger" @click="step(block, 'rest_sec', 5, 0, 600)">+</button>
                                </div>
                            </div>
                        </div>

                        <div>
                            <p class="mb-1.5 text-[13px] font-semibold text-ink-3">Lage</p>
                            <div class="flex flex-wrap gap-1.5">
                                <button v-for="(label, key) in options.strokes" :key="key" type="button" class="h-9 rounded-full px-3.5 text-[15px]"
                                    :class="(block.stroke ?? 'free') === key ? 'bg-accent text-on-accent' : 'bg-surface text-ink'" @click="block.stroke = key">{{ label }}</button>
                            </div>
                        </div>

                        <div>
                            <p class="mb-1.5 text-[13px] font-semibold text-ink-3">Art</p>
                            <div class="flex flex-wrap gap-1.5">
                                <button v-for="(label, key) in options.drills" :key="key" type="button" class="h-9 rounded-full px-3.5 text-[15px]"
                                    :class="(block.drill ?? 'full') === key ? 'bg-accent text-on-accent' : 'bg-surface text-ink'" @click="block.drill = key">{{ label }}</button>
                            </div>
                        </div>

                        <div>
                            <p class="mb-1.5 text-[13px] font-semibold text-ink-3">Tempo</p>
                            <div class="grid grid-cols-4 gap-1.5">
                                <button v-for="(i, key) in options.intensities" :key="key" type="button"
                                    class="rounded-[10px] px-1 py-2 text-center text-[12px] leading-tight"
                                    :class="(block.intensity ?? 'easy') === key ? 'bg-accent-soft ring-2 ring-accent' : 'bg-surface'"
                                    @click="block.intensity = key">
                                    <b class="block text-[13px] text-ink">{{ i.label }}</b>
                                    <span class="block tabular-nums text-ink-3">{{ tempo?.css && paced(block) ? tempo.paces?.[key] : '–' }}</span>
                                </button>
                            </div>
                            <p v-if="!paced(block)" class="mt-1.5 text-[13px] text-ink-3">{{ options.drills[block.drill] }} hat kein Tempo, die Stufe sagt nur, wie hart.</p>
                        </div>

                        <div>
                            <p class="mb-1.5 text-[13px] font-semibold text-ink-3">Material <span class="font-normal">(freiwillig)</span></p>
                            <div class="flex flex-wrap gap-1.5">
                                <button v-for="(label, key) in options.equipment" :key="key" type="button" class="h-9 rounded-full px-3.5 text-[15px]"
                                    :aria-pressed="(block.equipment ?? []).includes(key)"
                                    :class="(block.equipment ?? []).includes(key) ? 'bg-accent text-on-accent' : 'bg-surface text-ink'" @click="toggleEquipment(block, key)">{{ label }}</button>
                            </div>
                        </div>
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
