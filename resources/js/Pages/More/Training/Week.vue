<script setup>
import BackLink from '@/Components/UI/BackLink.vue';
import { computed, onMounted, onUnmounted, ref, watch } from 'vue';
import { Head, Link, router } from '@inertiajs/vue3';
import axios from 'axios';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import AppSheet from '@/Components/UI/AppSheet.vue';
import AppButton from '@/Components/UI/AppButton.vue';
import SegmentedControl from '@/Components/UI/SegmentedControl.vue';
import WeekBars from '@/Components/Training/WeekBars.vue';
import ImpactChart from '@/Components/Training/ImpactChart.vue';
import SportCards from '@/Components/Training/SportCards.vue';
import SavedToast from '@/Components/Training/SavedToast.vue';
import WeekAvailabilitySheet from '@/Components/Plan/WeekAvailabilitySheet.vue';
import DaySliderRow from '@/Components/Training/DaySliderRow.vue';
import { longDayOf, useSliderWeek } from '@/Composables/useDaySliders';
import { useFinePointer } from '@/Composables/useFinePointer';
import { fmtNum } from '@/Composables/useFormat';
import { useNewNav } from '@/Composables/useNewNav';
import {
    DAY_KEYS, DAY_SHORT, DAY_LONG, PART_KINDS, FIXED_TYPES, STEP_MINUTES, MIN_MINUTES, MAX_MINUTES,
    minutesLabel, hoursClock, toPayload, cloneGrid, changeTitle,
} from '@/Composables/useTrainingSetup';

/**
 * „Deine Woche“ (Konzept 3, Mockups „Studio“, „Vorschau“, „Desktop“).
 *
 * Die Zeit je Tag ist die Säule; mit dem Finger drüberstreichen ändert sie.
 * Was der Plan darin setzt, rechnet der Server mit dem Gerüst des Plans
 * (`more.week.preview`, ohne KI) und kommt nach einer kurzen Pause zurück.
 * Mit Plan zeigt „Vorschau ansehen“ vorher gegen nachher bis zum Rennen,
 * erst „Übernehmen“ sichert. Ohne Plan sichert „Sichern“ direkt.
 */
// Navigation, Teil 2: die Seite heißt wie die Zeile, die sie öffnet.
const nav = useNewNav();

const props = defineProps({
    overview:  { type: Object, required: true },
    grid:      { type: Object, required: true },
    sports:    { type: Object, required: true },
    bike:      { type: Object, required: true },
    norwegian: { type: Boolean, default: false },
});

const PLAN_UPDATING = 'Dein Plan wird angepasst, das dauert ein bis zwei Minuten.';

const fine = useFinePointer();
// Regler je Tag (seit 01.01.2027, nur in der Vorschau): sieben Zeilen statt
// der Säulen. Der alte Stand (`WeekBars`) steht im anderen Zweig.
const sliders = useSliderWeek();

const grid  = ref(cloneGrid(props.grid));
const saved = ref(cloneGrid(props.grid));
const live  = ref(props.overview);
const preview = ref(null);   // { before, after } der letzten Rechnung
const loading = ref(false);

const dirty = computed(() => JSON.stringify(toPayload(grid.value)) !== JSON.stringify(toPayload(saved.value)));
const hasPlan = computed(() => props.overview.has_plan);

watch(() => props.overview, (o) => { if (!dirty.value) { live.value = o; preview.value = null; } });
watch(() => props.grid, (g) => { if (!dirty.value) { grid.value = cloneGrid(g); saved.value = cloneGrid(g); } });

const totalMin = computed(() => DAY_KEYS.reduce((s, k) => s + (grid.value[k].available ? Number(grid.value[k].duration_min) || 0 : 0), 0));

// Die Säulen zeigen die Teile nur mit Plan; ohne Plan sind sie einfarbig.
const days = computed(() => live.value.days.map((d) => ({ ...d, parts: hasPlan.value ? d.parts : null })));

const legend = computed(() => {
    const kinds = new Set(days.value.flatMap(d => (d.parts ?? []).map(p => p.kind)));
    return Object.entries(PART_KINDS).filter(([k]) => kinds.has(k)).map(([k, v]) => ({ k, ...v }));
});

const impact = computed(() => live.value.impact);
const counts = computed(() => live.value.counts);

// ── Ändern, mit Verlauf für ⌘Z ─────────────────────────────────────────────
const history = [];
let lastPush = 0;
function remember() {
    const now = Date.now();
    if (now - lastPush > 500) history.push(cloneGrid(grid.value));
    if (history.length > 50) history.shift();
    lastPush = now;
}

function setMinutes({ key, minutes }) {
    remember();
    grid.value[key].duration_min = minutes;
}

function undoLocal() {
    const prev = history.pop();
    if (prev) grid.value = prev;
}

// ── Regler je Tag ──────────────────────────────────────────────────────────
// Ein Tag auf frei verliert Termin und Abendfenster; schiebt man ihn wieder
// hoch, kommen beide zurück (bis gesichert oder verworfen wird).
const parked = ref({});
/** Neue Zeilen (eigene Stufen weg) nach dem Sichern und Verwerfen. */
const generation = ref(0);

function slideDay(key, minutes) {
    remember();
    const d = grid.value[key];
    if (minutes <= 0) {
        if (d.available && (d.fixed || d.second_min)) {
            parked.value[key] = { fixed: d.fixed ? { ...d.fixed } : null, second_min: d.second_min || 0 };
        }
        d.available = false;
        d.duration_min = 0;
        d.fixed = null;
        d.second_min = 0;
        return;
    }
    if (!d.available && parked.value[key]) {
        d.fixed = parked.value[key].fixed;
        d.second_min = parked.value[key].second_min;
        delete parked.value[key];
    }
    d.available = true;
    d.duration_min = minutes;
}

function clearParked() {
    parked.value = {};
    generation.value++;
}

const longDay = computed(() => longDayOf(DAY_KEYS.map(k => ({ key: k, minutes: grid.value[k].duration_min, available: grid.value[k].available }))));

/** „Laufclub fällt weg“, solange ein freier Tag seinen Termin verliert. */
function dropNote(key) {
    const p = parked.value[key];
    if (!p || grid.value[key].available) return '';
    if (p.fixed) return `${p.fixed.label || 'Termin'} fällt weg`;
    return 'Abendlauf fällt weg';
}

/** Kleine Punkte je Zeile: was der Plan dort setzt. */
function dotsOf(i) {
    const kinds = [...new Set((days.value[i]?.parts ?? []).filter(p => p.minutes > 0).map(p => p.kind))];
    return kinds.map(k => PART_KINDS[k]?.bg ?? 'bg-accent');
}

// Rad am Desktop auf eine Zeile ziehen = Lieblingstag fürs Rad.
function onRowDragOver(e) {
    if (e.dataTransfer?.types?.includes('text/zone3-sport')) e.preventDefault();
}
function onRowDrop(e, key) {
    if (e.dataTransfer?.getData('text/zone3-sport') === 'bike') {
        e.preventDefault();
        dropBike(key);
    }
}

// ── Live-Rechnung ──────────────────────────────────────────────────────────
let timer = null;
let seq = 0;
watch(grid, () => {
    clearTimeout(timer);
    if (!dirty.value) { live.value = props.overview; preview.value = null; return; }
    if (!hasPlan.value) return;
    timer = setTimeout(calculate, 600);
}, { deep: true });

async function calculate() {
    const n = ++seq;
    loading.value = true;
    try {
        const { data } = await axios.post(route('more.week.preview'), { availability: toPayload(grid.value) });
        if (n !== seq) return;
        preview.value = data;
        live.value = data.after;
    } catch {
        // Die Säulen behalten den letzten Stand; Sichern geht trotzdem.
    } finally {
        if (n === seq) loading.value = false;
    }
}

// ── Tag im Blatt ───────────────────────────────────────────────────────────
const dayOpen = ref(null);
const day = computed(() => dayOpen.value === null ? null : grid.value[DAY_KEYS[dayOpen.value]]);
const dayMode = computed({
    get: () => !day.value?.available ? 'free' : (day.value.fixed ? 'fixed' : 'train'),
    set: (mode) => {
        remember();
        const d = day.value;
        if (mode === 'free') { d.available = false; d.fixed = null; d.second_min = 0; return; }
        d.available = true;
        if (!d.duration_min || d.duration_min < MIN_MINUTES) d.duration_min = 60;
        d.fixed = mode === 'fixed' ? (d.fixed ?? { type: 'interval', label: '' }) : null;
    },
});
const DAY_MODES = [{ value: 'free', label: 'Frei' }, { value: 'train', label: 'Training' }, { value: 'fixed', label: 'Termin' }];
const CHIPS = [30, 45, 60, 90, 120, 180];

function step(delta) {
    remember();
    const d = day.value;
    d.duration_min = Math.min(MAX_MINUTES, Math.max(MIN_MINUTES, (Number(d.duration_min) || 0) + delta));
}

function tapDay(i) {
    selected.value = i;
    dayOpen.value = i;
}

// ── Sichern ────────────────────────────────────────────────────────────────
const showPreview = ref(false);
const saving = ref(false);
const toast = ref({ show: false, text: '', note: null, undo: true, error: false });
let undoGrid = null;

async function openPreview() {
    if (!hasPlan.value) return save();
    showPreview.value = true;
    if (!preview.value || loading.value) await calculate();
}

async function save() {
    saving.value = true;
    const before = cloneGrid(saved.value);
    try {
        const { data } = await axios.post(route('onboarding.availability'), { availability: toPayload(grid.value) });
        undoGrid = before;
        saved.value = cloneGrid(grid.value);
        history.length = 0;
        clearParked();
        showPreview.value = false;
        toast.value = { show: true, text: hasPlan.value ? 'Übernommen. Gilt ab morgen.' : 'Gesichert.', note: data?.plan_updating ? PLAN_UPDATING : null, undo: true, error: false };
        router.reload({ only: ['overview', 'sports'] });
    } catch {
        toast.value = { show: true, text: 'Das hat nicht geklappt. Bitte noch einmal.', note: null, undo: false, error: true };
    } finally {
        saving.value = false;
    }
}

async function undoSave() {
    toast.value.show = false;
    if (undoBike) return undoBikeDrop();
    if (!undoGrid) return;
    const back = undoGrid;
    undoGrid = null;
    try {
        const { data } = await axios.post(route('onboarding.availability'), { availability: toPayload(back) });
        grid.value = cloneGrid(back);
        saved.value = cloneGrid(back);
        toast.value = { show: true, text: 'Zurückgenommen.', note: data?.plan_updating ? PLAN_UPDATING : null, undo: false, error: false };
        router.reload({ only: ['overview', 'sports'] });
    } catch {
        toast.value = { show: true, text: 'Zurücknehmen hat nicht geklappt.', note: null, undo: false, error: true };
    }
}

function discard() {
    grid.value = cloneGrid(saved.value);
    history.length = 0;
    clearParked();
}

// ── Rad am Desktop auf einen Tag ziehen ────────────────────────────────────
let undoBike = null;
async function dropBike(dayKey) {
    const was = { ...props.bike, bike_preferred_days: [...(props.bike.bike_preferred_days ?? [])] };
    if (was.bike_enabled && was.bike_preferred_days.includes(dayKey)) return;
    const next = { ...was, bike_enabled: true, bike_preferred_days: [...new Set([...was.bike_preferred_days, dayKey])] };
    try {
        const { data } = await axios.post(route('onboarding.bike'), { ...next, ftp: next.ftp || null });
        undoBike = was;
        undoGrid = null;
        const name = DAY_LONG[DAY_KEYS.indexOf(dayKey)];
        toast.value = { show: true, text: `Rad am liebsten am ${name}.`, note: data?.plan_updating ? PLAN_UPDATING : null, undo: true, error: false };
        router.reload({ only: ['overview', 'sports', 'bike'] });
    } catch {
        toast.value = { show: true, text: 'Das hat nicht geklappt. Bitte noch einmal.', note: null, undo: false, error: true };
    }
}
async function undoBikeDrop() {
    const back = undoBike;
    undoBike = null;
    try {
        await axios.post(route('onboarding.bike'), { ...back, ftp: back.ftp || null });
        router.reload({ only: ['overview', 'sports', 'bike'] });
    } catch {
        toast.value = { show: true, text: 'Zurücknehmen hat nicht geklappt.', note: null, undo: false, error: true };
    }
}

// ── Tastatur am Desktop ────────────────────────────────────────────────────
const selected = ref(null);
function onKey(e) {
    if (!fine.value || dayOpen.value !== null || showPreview.value || showRepeat.value || showWeeks.value) return;
    if (['INPUT', 'TEXTAREA', 'SELECT'].includes(document.activeElement?.tagName)) return;
    if ((e.metaKey || e.ctrlKey) && e.key.toLowerCase() === 'z') { e.preventDefault(); undoLocal(); return; }
    // Mit Reglern gehören die Pfeile dem Regler.
    if (sliders.value) return;
    if (e.metaKey || e.ctrlKey || e.altKey) return;
    const i = selected.value ?? 0;
    const d = grid.value[DAY_KEYS[i]];
    switch (e.key) {
        case 'ArrowLeft':  e.preventDefault(); selected.value = (i + 6) % 7; break;
        case 'ArrowRight': e.preventDefault(); selected.value = (i + 1) % 7; break;
        case 'ArrowUp':
        case 'ArrowDown':
            e.preventDefault();
            selected.value = i;
            if (d.available) setMinutes({ key: DAY_KEYS[i], minutes: Math.min(MAX_MINUTES, Math.max(MIN_MINUTES, d.duration_min + (e.key === 'ArrowUp' ? STEP_MINUTES : -STEP_MINUTES))) });
            break;
        case 'f':
        case 'F':
            selected.value = i;
            remember();
            if (d.available) { d.available = false; d.fixed = null; d.second_min = 0; }
            else { d.available = true; d.duration_min = d.duration_min >= MIN_MINUTES ? d.duration_min : 60; }
            break;
        case 'Enter': selected.value = i; dayOpen.value = i; break;
    }
}
onMounted(() => window.addEventListener('keydown', onKey));
onUnmounted(() => { window.removeEventListener('keydown', onKey); clearTimeout(timer); });

// ── Sonstiges ──────────────────────────────────────────────────────────────
const showRepeat = ref(false);
const showWeeks  = ref(false);

const title = computed(() => changeTitle(saved.value, grid.value));
const dateLabel = (iso) => iso ? new Date(`${iso}T12:00:00`).toLocaleDateString('de-DE', { day: 'numeric', month: 'long' }) : '';

const goalLine = computed(() => {
    const p = preview.value;
    if (!p?.after?.impact || !p.before?.impact) return null;
    const a = p.after.impact, b = p.before.impact;
    const target = live.value.event?.target;
    if (a.reachable === b.reachable) return { value: a.reachable === false ? 'knapp' : 'unverändert', line: a.reachable === false ? 'Die Ausdauer reicht nicht ganz bis zum Rennen' : 'Die Ausdauer reicht wie vorher', target };
    return a.reachable === false
        ? { value: 'knapper', line: 'Ausdauer fehlt am Ende', target, bad: true }
        : { value: 'besser', line: 'Der lange Lauf wächst bis zum Rennen', target, good: true };
});
</script>

<template>
    <Head title="Deine Woche" />

    <AuthenticatedLayout>
        <div class="min-h-screen bg-canvas pb-32 lg:pb-10">
            <div class="mx-auto max-w-md px-4 pt-3 lg:max-w-6xl lg:px-8 lg:pt-8">
                <!-- Kopf -->
                <div class="flex items-center justify-between">
                    <BackLink :href="route('more')" label="Ich" tone="accent">
                        <Link :href="route('more')" class="-ml-1 inline-flex items-center gap-0.5 rounded-field px-1 py-1 text-[17px] text-accent active:scale-[0.97]">
                            <svg class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.4"><path stroke-linecap="round" stroke-linejoin="round" d="M15.75 19.5 8.25 12l7.5-7.5" /></svg>
                            Ich<span class="hidden text-ink-3 lg:inline">&nbsp;›&nbsp;<span class="text-ink">Dein Training</span></span>
                        </Link>
                    </BackLink>
                    <button type="button" class="rounded-full bg-surface-2 px-3 py-1.5 text-[13px] font-semibold text-ink-2 active:scale-[0.97]" @click="showRepeat = true">
                        Gilt jede Woche ⓘ
                    </button>
                </div>

                <h1 v-if="nav" class="mt-3 text-[34px] font-black leading-[1.05] tracking-[-0.035em] text-ink">Deine Woche</h1>
                <div class="mt-3 lg:flex lg:items-end lg:justify-between">
                    <p class="flex items-baseline gap-2">
                        <span class="font-rounded text-[64px] font-extrabold leading-none tracking-[-0.035em] text-ink">{{ hoursClock(totalMin) }}</span>
                        <span class="text-[20px] text-ink-3">h pro Woche</span>
                    </p>
                    <div v-if="fine" class="mt-3 hidden flex-wrap gap-1.5 lg:flex">
                        <span v-for="k in (sliders ? ['⌘Z'] : ['↑ ↓ Zeit', '← → Tag', 'F frei', 'Enter Tag', '⌘Z'])" :key="k"
                            class="rounded-[8px] bg-surface-2 px-2 py-1 text-[12px] font-semibold text-ink-2">{{ k }}</span>
                    </div>
                </div>
                <p class="mt-2 text-[15px] text-ink-3">
                    <template v-if="sliders">Zieh je Tag. Ganz links heißt frei. Ein Tipp auf den Tag öffnet ihn.</template>
                    <template v-else-if="fine">Ziehen mit der Maus, ein Klick öffnet den Tag. Oben = mehr Zeit.</template>
                    <template v-else>Streich mit dem Finger über die Woche. Oben = mehr Zeit.</template>
                </p>

                <div class="mt-5 lg:grid lg:grid-cols-[1fr_320px] lg:gap-6">
                    <div>
                        <div data-feld="woche" class="lg:rounded-card lg:bg-surface lg:p-6">
                            <div v-if="sliders" class="rounded-[24px] bg-surface px-4 lg:bg-transparent lg:px-0" data-week-sliders>
                                <DaySliderRow v-for="(k, i) in DAY_KEYS" :key="`${k}-${generation}`" :day-key="k"
                                    :name="DAY_LONG[i]" :short="DAY_SHORT[i]"
                                    :minutes="Number(grid[k].duration_min) || 0" :available="grid[k].available"
                                    :long="longDay === k" :fixed="!!grid[k].fixed" :note="dropNote(k)"
                                    :dots="hasPlan ? dotsOf(i) : []" tappable
                                    @update:minutes="slideDay(k, $event)" @open="tapDay(i)"
                                    @dragover="onRowDragOver" @drop="onRowDrop($event, k)" />
                            </div>
                            <WeekBars v-else :grid="grid" :days="days" :has-plan="hasPlan" :selected="fine ? selected : null"
                                @change="setMinutes" @tap="tapDay" @open="tapDay" @select="selected = $event" @drop-bike="dropBike" />

                            <div class="mt-4 flex min-h-[20px] flex-wrap items-center gap-x-4 gap-y-1.5 text-[13px] text-ink-2">
                                <span v-for="l in legend" :key="l.k" class="inline-flex items-center gap-1.5">
                                    <span class="h-2.5 w-2.5 rounded-[3px]" :class="l.bg" />{{ l.label }}
                                </span>
                                <span v-if="loading" class="text-ink-3">rechnet …</span>
                            </div>
                            <p v-if="hasPlan && live.week_label" class="mt-1 text-[12px] text-ink-3">Farben: was dein Plan setzt, {{ live.week_label }}.</p>
                        </div>

                        <!-- Wirkung -->
                        <div class="mt-5 rounded-card bg-surface p-4">
                            <div class="grid gap-3" :class="sports.run.pace && fine ? 'grid-cols-4' : 'grid-cols-3'">
                                <div v-if="hasPlan && impact">
                                    <p class="text-[11px] font-semibold uppercase tracking-wide text-ink-3">{{ impact.race ? 'Langer Lauf vor dem Rennen' : 'Längster Lauf' }}</p>
                                    <p class="mt-1 whitespace-nowrap font-rounded text-[22px] font-extrabold text-ink">{{ fmtNum(impact.longest_km) }}<span class="ml-0.5 text-[14px] font-semibold text-ink-3">km</span></p>
                                </div>
                                <div v-if="hasPlan && counts">
                                    <p class="text-[11px] font-semibold uppercase tracking-wide text-ink-3">Harte Einheiten</p>
                                    <p class="mt-1 font-rounded text-[22px] font-extrabold text-ink">{{ counts.hard }}<span class="ml-0.5 whitespace-nowrap text-[14px] font-semibold text-ink-3 max-[359px]:ml-0 max-[359px]:block max-[359px]:text-[13px]">pro Woche</span></p>
                                </div>
                                <div v-if="hasPlan && counts">
                                    <p class="text-[11px] font-semibold uppercase tracking-wide text-ink-3">Läufe</p>
                                    <p class="mt-1 font-rounded text-[22px] font-extrabold text-ink">{{ counts.runs }}<span class="ml-0.5 whitespace-nowrap text-[14px] font-semibold text-ink-3 max-[359px]:ml-0 max-[359px]:block max-[359px]:text-[13px]">pro Woche</span></p>
                                </div>
                                <div v-if="!hasPlan" class="col-span-3">
                                    <p class="text-[15px] text-ink-2">{{ live.summary }}</p>
                                    <p class="mt-1 text-[13px] text-ink-3">Mit einem Plan siehst du hier, was er an jedem Tag daraus macht.</p>
                                </div>
                                <div v-if="sports.run.pace && fine">
                                    <p class="text-[11px] font-semibold uppercase tracking-wide text-ink-3">Schwelle</p>
                                    <Link :href="route('more.run')" class="mt-1 block font-rounded text-[22px] font-extrabold text-ink hover:text-accent">{{ sports.run.pace }}<span class="ml-0.5 text-[14px] font-semibold text-ink-3">/km</span></Link>
                                </div>
                            </div>
                            <p class="mt-3 border-t border-line pt-3 text-[13px] text-ink-3">
                                <template v-if="sliders">Tipp auf den Tag: frei · Training · 📌 Termin, auf die Minute genau</template>
                                <template v-else-if="fine">Doppelklick oder Enter öffnet den Tag: frei · Training · 📌 Termin</template>
                                <template v-else>Tipp auf eine Säule: frei · Training · 📌 Termin</template>
                            </p>
                        </div>

                        <button v-if="hasPlan" data-feld="einmal" type="button" class="mt-4 w-full rounded-card bg-surface px-4 py-3.5 text-left text-[15px] text-accent active:scale-[0.99]" @click="showWeeks = true">
                            Nur eine Woche anders? Urlaub, Feiertage …
                        </button>
                    </div>

                    <!-- Desktop: Sportarten -->
                    <aside class="mt-6 hidden lg:mt-0 lg:block">
                        <p class="mb-3 text-[12px] font-semibold uppercase tracking-wide text-ink-3">Sportarten</p>
                        <SportCards :sports="sports" variant="list" draggable />
                        <p class="mt-3 text-[13px] text-ink-3">Rad auf einen Tag ziehen = dort am liebsten.</p>
                    </aside>
                </div>
            </div>

            <!-- Aktionen, solange etwas geändert ist -->
            <Transition enter-from-class="translate-y-full" leave-to-class="translate-y-full"
                enter-active-class="transition duration-200 ease-out-strong" leave-active-class="transition duration-150 ease-out-strong">
                <div v-if="dirty" class="fixed inset-x-0 z-30 bottom-[calc(env(safe-area-inset-bottom)+88px)] px-4 lg:bottom-6">
                    <div class="mx-auto flex max-w-md items-center gap-2 rounded-[18px] bg-surface p-2 shadow-sheet lg:max-w-lg">
                        <button type="button" class="px-3 py-2.5 text-[15px] font-semibold text-ink-2 active:scale-[0.97]" @click="discard">Verwerfen</button>
                        <AppButton class="flex-1" size="lg" :loading="saving" @click="openPreview">
                            {{ hasPlan ? 'Vorschau ansehen' : 'Sichern' }}
                        </AppButton>
                    </div>
                </div>
            </Transition>
        </div>

        <!-- Ein Tag -->
        <AppSheet :show="dayOpen !== null" dialog max-width="sm" :title="dayOpen !== null ? DAY_LONG[dayOpen] : ''" @close="dayOpen = null">
            <div v-if="day" class="space-y-5 px-4 pb-4">
                <SegmentedControl v-model="dayMode" :options="DAY_MODES" size="lg" />

                <p v-if="dayMode === 'free'" class="text-[15px] text-ink-3">An diesem Tag plant Zone3 nichts.</p>

                <template v-else>
                    <div>
                        <p class="mb-2 text-[13px] font-semibold text-ink-3">{{ dayMode === 'fixed' ? 'So lange dauert der Termin' : 'So viel Zeit hast du' }}</p>
                        <div class="flex items-center justify-between rounded-card bg-surface-2 px-2 py-2">
                            <button type="button" class="h-10 w-10 rounded-full text-[22px] font-semibold text-accent active:scale-[0.95]" aria-label="15 Minuten weniger" @click="step(-STEP_MINUTES)">−</button>
                            <span class="font-rounded text-[28px] font-extrabold text-ink">{{ minutesLabel(day.duration_min) }}</span>
                            <button type="button" class="h-10 w-10 rounded-full text-[22px] font-semibold text-accent active:scale-[0.95]" aria-label="15 Minuten mehr" @click="step(STEP_MINUTES)">+</button>
                        </div>
                        <div class="mt-2 flex flex-wrap gap-1.5">
                            <button v-for="m in CHIPS" :key="m" type="button"
                                class="rounded-full px-3 py-1.5 text-[14px] font-semibold active:scale-[0.97]"
                                :class="day.duration_min === m ? 'bg-accent text-on-accent' : 'bg-surface-2 text-ink-2'"
                                @click="remember(); day.duration_min = m">{{ minutesLabel(m) }}</button>
                        </div>
                    </div>

                    <div v-if="dayMode === 'fixed'" class="space-y-3">
                        <div>
                            <p class="mb-2 text-[13px] font-semibold text-ink-3">Was dort gelaufen wird</p>
                            <div class="flex flex-wrap gap-1.5">
                                <button v-for="t in FIXED_TYPES" :key="t.value" type="button"
                                    class="rounded-full px-3 py-1.5 text-[14px] font-semibold active:scale-[0.97]"
                                    :class="day.fixed.type === t.value ? 'bg-accent text-on-accent' : 'bg-surface-2 text-ink-2'"
                                    @click="remember(); day.fixed.type = t.value">{{ t.label }}</button>
                            </div>
                        </div>
                        <label class="block">
                            <span class="mb-2 block text-[13px] font-semibold text-ink-3">Name (freiwillig)</span>
                            <input v-model="day.fixed.label" type="text" maxlength="40" placeholder="z. B. Laufclub"
                                class="w-full rounded-field border-0 bg-surface-2 px-3 py-2.5 text-[16px] text-ink placeholder:text-ink-3 focus:ring-2 focus:ring-accent" />
                        </label>
                        <p class="text-[13px] text-ink-3">Den Ablauf gibt dein Termin vor. Zone3 plant drumherum.</p>
                    </div>

                    <div v-if="norwegian && dayMode === 'train'">
                        <p class="mb-2 text-[13px] font-semibold text-ink-3">Abends noch einmal (Doppel-Schwelle)</p>
                        <div class="flex flex-wrap gap-1.5">
                            <button v-for="m in [0, 30, 45, 60]" :key="m" type="button"
                                class="rounded-full px-3 py-1.5 text-[14px] font-semibold active:scale-[0.97]"
                                :class="(day.second_min || 0) === m ? 'bg-accent text-on-accent' : 'bg-surface-2 text-ink-2'"
                                @click="remember(); day.second_min = m">{{ m ? minutesLabel(m) : 'Nein' }}</button>
                        </div>
                    </div>
                </template>

                <AppButton block size="lg" @click="dayOpen = null">Fertig</AppButton>
            </div>
        </AppSheet>

        <!-- Vorschau -->
        <AppSheet :show="showPreview" tall max-width="lg" @close="showPreview = false">
            <div class="px-4 pb-4">
                <h2 class="text-[30px] font-black leading-tight tracking-[-0.02em] text-ink">{{ title }}</h2>
                <p class="mt-1 text-[17px] font-semibold text-warn">So ändert sich dein Weg {{ live.event?.open ? 'im Block' : 'zum Rennen' }}.</p>

                <div v-if="!preview" class="py-16 text-center text-[15px] text-ink-3">rechnet …</div>
                <template v-else>
                    <div class="mt-5 rounded-card bg-surface-2 p-4">
                        <div class="mb-3 flex items-baseline justify-between">
                            <p class="text-[15px] font-bold text-ink">Kilometer pro Woche</p>
                            <p class="text-[13px] text-ink-3">bis {{ dateLabel(live.event?.date) }}</p>
                        </div>
                        <ImpactChart :before="preview.before.impact?.series ?? []" :after="preview.after.impact?.series ?? []" />
                        <p class="mt-3 flex flex-wrap gap-x-3 gap-y-1 text-[12px] text-ink-3">
                            <span class="inline-flex items-center gap-1"><span class="h-2.5 w-2.5 rounded-[2px] border border-dashed border-ink-3" />vorher</span>
                            <span class="inline-flex items-center gap-1"><span class="h-2.5 w-2.5 rounded-[2px] bg-success" />Woche</span>
                            <span class="inline-flex items-center gap-1"><span class="h-2.5 w-2.5 rounded-[2px] bg-accent" />Entlastung</span>
                            <span class="inline-flex items-center gap-1"><span class="h-2.5 w-2.5 rounded-[2px] bg-warn" />Taper</span>
                        </p>
                    </div>

                    <div class="mt-3 grid grid-cols-2 gap-3">
                        <div class="rounded-card bg-surface-2 p-4">
                            <p class="text-[11px] font-semibold uppercase tracking-wide text-ink-3">Längster Lauf</p>
                            <p class="mt-1 font-rounded text-[26px] font-extrabold text-ink">{{ fmtNum(preview.after.impact?.longest_km ?? 0) }}<span class="ml-0.5 text-[15px] text-ink-3">km</span></p>
                            <p class="text-[13px] text-ink-3">vorher {{ fmtNum(preview.before.impact?.longest_km ?? 0) }} km</p>
                        </div>
                        <div v-if="goalLine" class="rounded-card bg-surface-2 p-4">
                            <p class="text-[11px] font-semibold uppercase tracking-wide text-ink-3">Ziel {{ goalLine.target ?? '' }}</p>
                            <p class="mt-1 font-rounded text-[26px] font-extrabold" :class="goalLine.bad ? 'text-warn' : (goalLine.good ? 'text-success' : 'text-ink')">{{ goalLine.value }}</p>
                            <p class="text-[13px] text-ink-3">{{ goalLine.line }}</p>
                        </div>
                    </div>

                    <p class="mt-4 text-[13px] text-ink-3">Gerechnet mit demselben Gerüst wie dein Plan, ohne KI. Heute bleibt, es gilt ab morgen.</p>
                </template>

                <div class="mt-5 flex gap-3">
                    <AppButton variant="secondary" size="lg" class="flex-1" @click="showPreview = false">Zurück</AppButton>
                    <AppButton size="lg" class="flex-[2]" :loading="saving" :disabled="!preview" @click="save">Übernehmen</AppButton>
                </div>
            </div>
        </AppSheet>

        <!-- Gilt jede Woche -->
        <AppSheet :show="showRepeat" dialog max-width="sm" title="Gilt jede Woche" @close="showRepeat = false">
            <div class="space-y-3 px-4 pb-4 text-[15px] text-ink-2">
                <p>Das ist deine normale Woche. Zone3 plant jede Woche danach.</p>
                <p v-if="hasPlan">Ist eine einzelne Woche anders, etwa Urlaub oder Feiertage, trag sie extra ein. Deine normale Woche bleibt dabei, wie sie ist.</p>
                <p v-else>Sobald du einen Plan hast, kannst du einzelne Wochen extra eintragen, etwa Urlaub oder Feiertage.</p>
                <AppButton v-if="hasPlan" block size="lg" @click="showRepeat = false; showWeeks = true">Eine Woche anpassen</AppButton>
                <AppButton block variant="secondary" size="lg" @click="showRepeat = false">Verstanden</AppButton>
            </div>
        </AppSheet>

        <WeekAvailabilitySheet v-if="hasPlan" navigable :show="showWeeks" @close="showWeeks = false" @saved="router.reload({ only: ['overview'] })" />

        <SavedToast :show="toast.show" :text="toast.text" :note="toast.note" :undo="toast.undo" :error="toast.error"
            @undo="undoSave" @hide="toast.show = false" />
    </AuthenticatedLayout>
</template>
