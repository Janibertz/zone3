<script setup>
import BackLink from '@/Components/UI/BackLink.vue';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import PageHeader from '@/Components/UI/PageHeader.vue';
import { Head, Link, router } from '@inertiajs/vue3';
import { ref, computed, onMounted, watch } from 'vue';
import axios from 'axios';
import ConfirmSheet from '@/Components/UI/ConfirmSheet.vue';
import AppSheet from '@/Components/UI/AppSheet.vue';
import AppButton from '@/Components/UI/AppButton.vue';
import ListRow from '@/Components/UI/ListRow.vue';
import StepProfile from '@/Components/UI/StepProfile.vue';
import { sessionType } from '@/Composables/useSessionTypes';
import { fmtIf, fmtNum } from '@/Composables/useFormat';
import { shareLink } from '@/Composables/useShareCard';
import WorkoutCard from '@/Components/Workouts/Bold/WorkoutCard.vue';
import { useBold } from '@/Composables/useBold';
import { useBelowLg } from '@/Composables/useBelowLg';

const props = defineProps({
    workouts:  Array,
    paceZones: Object,
});

const workouts    = ref(props.workouts ?? []);
const filterType  = ref('all');
const searchQuery = ref('');
const deleting    = ref(null);

/** Filter als wischbare Chips, wie im Mockup. */
const FILTERS = [
    { value: 'all',       label: 'Alle' },
    { value: 'interval',  label: 'Intervalle' },
    { value: 'tempo_run', label: 'Tempo' },
    { value: 'long_run',  label: 'Lang' },
    { value: 'easy_run',  label: 'Locker' },
    { value: 'bike',      label: 'Rad' },
    { value: 'strength',  label: 'Kraft' },
    { value: 'swim',      label: 'Schwimmen' },
    { value: 'public',    label: 'Geteilt' },
];

// Mutiges Design (Paket 6): in der Vorschau am Telefon Farbkarten und fünf Filter.
const newLook = useBold();
const belowLg = useBelowLg();
const bold = computed(() => newLook.value && belowLg.value);
// Runde 2: ab `lg` dieselben Bausteine in voller Breite, Karten im Raster.
const desk = computed(() => newLook.value && !belowLg.value);
const fresh = computed(() => bold.value || desk.value);
const BOLD_FILTERS = [
    { value: 'all',      label: 'Alle' },
    { value: 'run',      label: 'Laufen' },
    { value: 'bike',     label: 'Rad' },
    { value: 'strength', label: 'Kraft' },
    { value: 'swim',     label: 'Schwimmen' },
    { value: 'public',   label: 'Geteilt' },
];
const boldFilters = computed(() => BOLD_FILTERS.filter(f => f.value !== 'public' || workouts.value.some(w => w.is_public)));
/** Die Suche steht dort erst, wenn die Liste länger wird. */
const SEARCH_FROM = 7;

const STRENGTH_TYPES = ['strength', 'core', 'mobility'];
const isStrengthType = (t) => STRENGTH_TYPES.includes(t);

const typeText = (type) => sessionType(type).plain;

const filteredWorkouts = computed(() => {
    let list = workouts.value;
    if (filterType.value === 'public') list = list.filter(w => w.is_public);
    // „Kraft“ umfasst Kraft, Rumpf und Mobilität.
    else if (filterType.value === 'strength') list = list.filter(w => STRENGTH_TYPES.includes(w.type));
    else if (filterType.value === 'run') list = list.filter(w => !['bike', 'swim', ...STRENGTH_TYPES].includes(w.type));
    else if (filterType.value !== 'all') list = list.filter(w => w.type === filterType.value);
    if (searchQuery.value.trim()) {
        const q = searchQuery.value.toLowerCase();
        list = list.filter(w =>
            w.name.toLowerCase().includes(q) ||
            (w.tags ?? []).some(t => t.toLowerCase().includes(q))
        );
    }
    return list;
});

function formatDuration(min) {
    if (!min) return null;
    const h = Math.floor(min / 60), m = min % 60;
    return h > 0 ? `${h}:${String(m).padStart(2,'0')} h` : `${m} min`;
}

// ── Aktionen als Sheet: ein Tipp auf die Karte, statt vier Symbole daneben ──
const actions = ref(null);

// ── Actions ───────────────────────────────────────────────────────────────────
/**
 * Geloescht wird ueber das Sheet der App, nicht ueber den nativen Dialog.
 *
 * `confirm()` reisst auf dem Telefon ein Systemfenster auf, das nichts mit
 * der App zu tun hat — und blockiert nebenbei alles andere. Den Rest der
 * App fragt laengst ConfirmSheet.
 */
const pendingDelete = ref(null);

function askDelete(w) {
    actions.value = null;
    pendingDelete.value = w;
}

async function deleteWorkout() {
    const w = pendingDelete.value;
    if (!w) return;

    deleting.value = w.id;
    try {
        await axios.delete(route('workouts.destroy', w.id));
        workouts.value = workouts.value.filter(x => x.id !== w.id);
        pendingDelete.value = null;
    } finally {
        deleting.value = null;
    }
}

/**
 * Ein Workout für alle freigeben — oder die Freigabe zurücknehmen.
 *
 * Geteilt wird die STRUKTUR, nicht das Tempo: die Blöcke tragen Zonen, und
 * jeder Läufer bekommt die Sekunden aus seiner eigenen Schwellenpace
 * gerechnet. Ein „4×1000 m in Zone 5" ist damit für jeden richtig.
 *
 * Ändern kann ein freigegebenes Workout weiterhin nur sein Ersteller.
 */
const publishing = ref(null);

async function togglePublic(w) {
    publishing.value = w.id;
    try {
        const { data } = await axios.post(route('workouts.toggle-public', w.id));
        Object.assign(w, data.workout);
    } finally {
        publishing.value = null;
    }
}

// Idee G (Konzept „Einheiten teilen“): ein Link auf das Workout. Andere sehen
// den Ablauf ohne dein Tempo und übernehmen es in ihren eigenen Tempi.
const linkNote = ref(null);
watch(actions, () => { linkNote.value = null; });
async function shareWorkoutLink(w) {
    linkNote.value = null;
    try {
        const { data } = await axios.post(route('shares.workout-link', w.id));
        const how = await shareLink(data.url, { title: w.name, text: `Mein Workout: ${w.name}` });
        if (how === 'copied') linkNote.value = 'Link kopiert.';
        if (how === 'failed') linkNote.value = data.url;
    } catch {
        linkNote.value = 'Der Link konnte nicht erstellt werden.';
    }
}

async function duplicateWorkout(w) {
    const { data } = await axios.post(route('workouts.duplicate', w.id));
    workouts.value.unshift(data.workout);
    actions.value = null;
}

// ── Einplanen ─────────────────────────────────────────────────────────────────
// Ein Weg für alle: an einem Tag mit Lauf fragt das Blatt „Statt … oder
// zusätzlich?“ (Statt vorgewählt, Jan 08.12.2026), an einem freien Tag nicht.
// Die Einheit merkt sich ihr Workout; eine spätere Änderung am Workout fragt,
// ob sie mitgehen soll.
const WEEKDAYS = ['So', 'Mo', 'Di', 'Mi', 'Do', 'Fr', 'Sa'];
const WEEKDAYS_LONG = ['Sonntag', 'Montag', 'Dienstag', 'Mittwoch', 'Donnerstag', 'Freitag', 'Samstag'];

function isoOf(d) {
    return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
}
function localToday() {
    return isoOf(new Date());
}
function dateOf(iso) {
    const [y, m, d] = iso.split('-').map(Number);
    return new Date(y, m - 1, d);
}

const scheduleDays = computed(() => {
    const out = [];
    const d = new Date();
    for (let i = 0; i < 14; i++) {
        out.push({ iso: isoOf(d), wd: WEEKDAYS[d.getDay()], day: d.getDate() });
        d.setDate(d.getDate() + 1);
    }
    return out;
});

const scheduleWorkout = ref(null);
const scheduleDate    = ref(localToday());
const scheduling      = ref(false);
const scheduleError   = ref('');
const scheduleDone    = ref(null);
const daySessions     = ref([]);
const dayLoading      = ref(false);
const instead         = ref(null);   // ID der Einheit, die ersetzt wird; null = zusätzlich
let dayRequest = 0;

const replaceableSessions = computed(() => daySessions.value.filter(s => s.replaceable && s.type !== 'rest'));
const isBike = computed(() => scheduleWorkout.value?.type === 'bike');
const isSwim = computed(() => scheduleWorkout.value?.type === 'swim');
const isStrength = computed(() => isStrengthType(scheduleWorkout.value?.type));
const restOnDay           = computed(() => daySessions.value.find(s => s.type === 'rest') ?? null);
const fixedOnDay          = computed(() => daySessions.value.filter(s => !s.replaceable));
const dayName = computed(() => {
    if (!scheduleDate.value) return '';
    if (scheduleDate.value === localToday()) return 'heute';
    return `am ${WEEKDAYS_LONG[dateOf(scheduleDate.value).getDay()]}`;
});
const dayNameCap = computed(() => dayName.value.charAt(0).toUpperCase() + dayName.value.slice(1));
const scheduleLabel = computed(() => {
    if (!scheduleDate.value) return 'Einplanen';
    const d = dateOf(scheduleDate.value);
    const within = scheduleDays.value.some(x => x.iso === scheduleDate.value);
    return within && scheduleDate.value !== localToday()
        ? `Am ${WEEKDAYS_LONG[d.getDay()]} einplanen`
        : (scheduleDate.value === localToday() ? 'Heute einplanen' : `Am ${String(d.getDate()).padStart(2, '0')}.${String(d.getMonth() + 1).padStart(2, '0')}. einplanen`);
});

async function loadDay() {
    const req = ++dayRequest;
    daySessions.value = [];
    instead.value = null;
    if (!scheduleDate.value) return;
    dayLoading.value = true;
    try {
        const { data } = await axios.get(route('workouts.day'), { params: { date: scheduleDate.value, workout: scheduleWorkout.value?.id } });
        if (req !== dayRequest) return;
        daySessions.value = data.sessions;
        // Ein Ruhetag macht dem Workout Platz, ohne Frage; sonst gilt die
        // Vorwahl des Servers (der erste Lauf des Tages).
        const rest = data.sessions.find(s => s.type === 'rest' && s.replaceable);
        const runs = data.sessions.filter(s => s.replaceable && s.type !== 'rest');
        // Rad und Schwimmen kommen vorausgewählt zusätzlich (Jan): nur der Ruhetag macht Platz.
        if (data.bike) instead.value = runs.length ? null : (rest?.id ?? null);
        // Kraft (Jan): „statt“ nur für Kraft, Rumpf oder Mobilität; sonst zusätzlich, ein Ruhetag macht Platz.
        else if (data.strength) instead.value = data.instead ?? (runs.length ? null : (rest?.id ?? null));
        else instead.value = runs.length ? (data.instead && runs.some(s => s.id === data.instead) ? data.instead : runs[0].id) : (rest?.id ?? null);
    } catch {
        if (req === dayRequest) daySessions.value = [];
    } finally {
        if (req === dayRequest) dayLoading.value = false;
    }
}

function pickDay(iso) {
    scheduleDate.value = iso;
    scheduleError.value = '';
    loadDay();
}

function openSchedule(w) {
    actions.value = null;
    scheduleWorkout.value = w;
    scheduleError.value   = '';
    scheduleDone.value    = null;
    pickDay(localToday());
}

// Nach dem Anlegen im Wizard: ?einplanen=<id> öffnet das Blatt Einplanen.
onMounted(() => {
    const id = Number(new URLSearchParams(window.location.search).get('einplanen'));
    if (!id) return;
    window.history.replaceState(window.history.state, '', window.location.pathname);
    const w = workouts.value.find(x => x.id === id);
    if (w) openSchedule(w);
});

async function submitSchedule() {
    scheduling.value    = true;
    scheduleError.value = '';
    try {
        const { data } = await axios.post(route('workouts.schedule', scheduleWorkout.value.id), {
            date: scheduleDate.value,
            instead: instead.value,
        });
        scheduleDone.value = { ...data, replaced: daySessions.value.find(s => s.id === instead.value)?.title ?? null, replacedRun: daySessions.value.find(s => s.id === instead.value)?.type !== 'rest' };
        setTimeout(() => { scheduleWorkout.value = null; }, 2500);
    } catch (e) {
        scheduleError.value = e.response?.data?.message || 'Einplanen hat nicht geklappt.';
    } finally {
        scheduling.value = false;
    }
}

</script>

<template>
    <Head title="Workouts" />
    <AuthenticatedLayout :wide="desk">
        <div class="min-h-screen bg-canvas">
            <!-- Mutiges Design, Paket 6 (nur Vorschau); ab `lg` in voller Breite (Runde 2) -->
            <div v-if="fresh" class="flex flex-col gap-4 px-4 pb-8 pt-2" :class="desk ? 'lg:gap-5 lg:px-8 lg:pt-6' : ''" data-testid="bold-workouts">
                <BackLink :href="route('more')" label="Ich" tone="accent" class="-mb-2">
                    <Link :href="route('more')" aria-label="Zurück" class="-mb-3.5 -ml-2.5 flex h-11 w-11 items-center justify-center text-ink transition-transform active:scale-90">
                        <svg class="h-6 w-6" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M15 5l-7 7 7 7" /></svg>
                    </Link>
                </BackLink>
                <div class="flex items-end justify-between gap-3">
                    <h1 class="font-black leading-none text-ink" :class="desk ? 'text-[52px] tracking-[-0.05em]' : 'text-[38px] tracking-[-0.045em]'">Workouts</h1>
                    <Link :href="route('workouts.create')"
                        class="flex h-11 shrink-0 items-center rounded-full bg-accent px-4 text-[14px] font-extrabold text-on-accent transition-transform duration-150 ease-out-strong active:scale-[0.97]">
                        Neu
                    </Link>
                </div>
                <div class="no-scrollbar -mx-4 flex gap-2 overflow-x-auto px-4" role="tablist" aria-label="Sportart">
                    <button v-for="f in boldFilters" :key="f.value" type="button" role="tab" :aria-selected="filterType === f.value"
                        class="flex h-11 shrink-0 items-center rounded-full px-4 text-[14px] font-extrabold transition duration-150 ease-out-strong active:scale-[0.97]"
                        :class="filterType === f.value ? 'bg-ink text-canvas' : 'bg-surface text-ink'"
                        @click="filterType = f.value">{{ f.label }}</button>
                </div>
                <div v-if="workouts.length >= SEARCH_FROM" class="relative" :class="desk ? 'max-w-md' : ''">
                    <svg class="pointer-events-none absolute left-4 top-1/2 h-4 w-4 -translate-y-1/2 text-ink-3" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" aria-hidden="true"><circle cx="11" cy="11" r="7" /><path d="m20 20-4-4" /></svg>
                    <label for="workout-search-bold" class="sr-only">Workout suchen</label>
                    <input id="workout-search-bold" v-model="searchQuery" type="search" enterkeyhint="search" placeholder="Workout suchen"
                        class="h-11 w-full rounded-full border-0 bg-surface pl-11 pr-4 text-[16px] font-bold text-ink placeholder:text-ink-3 focus:ring-2 focus:ring-accent" />
                </div>

                <div v-if="filteredWorkouts.length === 0" class="rounded-[26px] bg-surface px-5 py-10 text-center">
                    <p class="text-[22px] font-black tracking-[-0.035em] text-ink">{{ workouts.length ? 'Nichts gefunden' : 'Noch keine Workouts' }}</p>
                    <p class="mt-1.5 text-[15px] font-semibold text-ink-3">{{ workouts.length ? 'Mit diesem Filter gibt es nichts.' : 'Bau dir dein erstes Workout, du kannst es einplanen und teilen.' }}</p>
                    <Link v-if="!workouts.length" :href="route('workouts.create')"
                        class="mt-5 inline-flex h-11 items-center rounded-full bg-accent px-5 text-[15px] font-extrabold text-on-accent transition-transform duration-150 ease-out-strong active:scale-[0.97]">Workout bauen</Link>
                </div>
                <div v-else :class="desk ? 'grid grid-cols-2 gap-4 min-[1500px]:grid-cols-3' : 'flex flex-col gap-3.5'" :data-testid="desk ? 'bold-workouts-desk' : null">
                    <WorkoutCard v-for="(w, i) in filteredWorkouts" :key="w.id" :workout="w" :index="i" @open="actions = $event" />
                </div>
            </div>

            <template v-else>
            <PageHeader width="max-w-3xl" title="Workouts" :eyebrow="workouts.length ? `${workouts.length} gespeichert` : null">
                <template #action>
                    <Link :href="route('workouts.create')" aria-label="Neues Workout"
                        class="flex h-11 w-11 items-center justify-center rounded-full text-accent transition-transform active:scale-90">
                        <svg class="h-[22px] w-[22px]" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" aria-hidden="true"><path d="M12 5v14M5 12h14" /></svg>
                    </Link>
                </template>
            </PageHeader>

            <div class="mx-auto max-w-3xl space-y-4 px-4 pb-8 pt-3 lg:px-8">
                <div class="relative">
                    <svg class="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-ink-3" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" aria-hidden="true"><circle cx="11" cy="11" r="7" /><path d="m20 20-4-4" /></svg>
                    <label for="workout-search" class="sr-only">Workout suchen</label>
                    <input id="workout-search" v-model="searchQuery" type="search" enterkeyhint="search" placeholder="Suchen"
                        class="h-10 w-full rounded-[10px] border-0 bg-surface-2 pl-9 pr-3 text-[17px] text-ink placeholder:text-ink-3 focus:ring-2 focus:ring-accent" />
                </div>

                <!-- Filter: eine Zeile, wischbar -->
                <div class="-mx-4 flex gap-2 overflow-x-auto px-4 pb-1 [scrollbar-width:none] lg:mx-0 lg:px-0">
                    <button v-for="f in FILTERS" :key="f.value" type="button"
                        class="h-9 shrink-0 rounded-full px-4 text-[15px] font-semibold transition-colors"
                        :class="filterType === f.value ? 'bg-ink text-canvas' : 'bg-surface text-ink-2 active:bg-surface-2'"
                        @click="filterType = f.value">{{ f.label }}</button>
                </div>

                <div v-if="filteredWorkouts.length === 0" class="rounded-card bg-surface px-5 py-10 text-center">
                    <p class="text-[17px] font-semibold text-ink">{{ workouts.length ? 'Nichts gefunden' : 'Noch keine Workouts' }}</p>
                    <p class="mt-1 text-[15px] text-ink-3">{{ workouts.length ? 'Mit diesem Filter gibt es nichts.' : 'Bau dir dein erstes Workout, du kannst es einplanen und teilen.' }}</p>
                    <AppButton v-if="!workouts.length" class="mt-4" :href="route('workouts.create')">Workout bauen</AppButton>
                </div>

                <div v-else class="grid gap-3 sm:grid-cols-2">
                    <button v-for="w in filteredWorkouts" :key="w.id" type="button"
                        class="block w-full rounded-card bg-surface p-5 text-left transition-transform duration-150 ease-out-strong active:scale-[0.98]"
                        @click="actions = w">
                        <div class="flex items-center justify-between gap-3">
                            <span class="flex items-center gap-1.5 text-[15px] font-semibold" :class="typeText(w.type)">
                                <span class="h-2 w-2 rounded-full" :class="sessionType(w.type).dot" />{{ sessionType(w.type).label }}
                            </span>
                            <span class="shrink-0 text-[13px] text-ink-3">{{ w.in_review ? 'wird geprüft' : (w.is_public ? 'geteilt' : 'nur für dich') }}</span>
                        </div>
                        <h3 class="mt-1.5 text-[20px] font-bold leading-snug text-ink">{{ w.name }}</h3>
                        <p class="mt-2 flex gap-4 font-rounded text-[17px] font-bold tabular-nums text-ink">
                            <span v-if="w.type !== 'bike' && w.type !== 'swim' && !isStrengthType(w.type) && w.estimated_distance_km">{{ fmtNum(w.estimated_distance_km) }} km</span>
                            <span v-if="w.type === 'swim' && w.distance_m">{{ fmtNum(w.distance_m, 0) }} m</span>
                            <span v-if="formatDuration(w.estimated_duration_min)">{{ isStrengthType(w.type) || w.type === 'swim' ? '~' : '' }}{{ formatDuration(w.estimated_duration_min) }}</span>
                            <span v-if="w.type === 'swim' && w.pace_100m">{{ w.pace_100m }} /100</span>
                            <span v-if="isStrengthType(w.type) && w.exercise_count">{{ w.exercise_count }} {{ w.exercise_count === 1 ? 'Übung' : 'Übungen' }}</span>
                            <span v-if="isStrengthType(w.type) && w.set_count">{{ w.set_count }} Sätze</span>
                            <span v-if="w.type === 'bike' && w.if">IF {{ fmtIf(w.if) }}</span>
                            <span v-if="w.type === 'bike' && w.tss">{{ w.tss }} TSS</span>
                        </p>
                        <!-- Der Ablauf als Höhenprofil: Breite = Dauer, Höhe und Farbe = Zone -->
                        <StepProfile v-if="w.steps?.length" :steps="w.steps" :height="26" class="mt-3" />
                        <p v-if="w.exercises?.length" class="mt-2 line-clamp-2 text-[13px] leading-5 text-ink-3">{{ w.exercises.map(x => x.name).join(' · ') }}</p>
                        <p v-if="!w.is_public && w.unpublished_reason" class="mt-2 text-[13px] text-warn">{{ w.unpublished_reason }}</p>
                    </button>
                </div>
            </div>
            </template>
        </div>

        <!-- Aktionen -->
        <AppSheet :show="!!actions" :title="actions?.name ?? ''" @close="actions = null">
            <template v-if="actions">
                <div class="divide-y divide-line overflow-hidden rounded-card bg-surface-2/60">
                    <ListRow title="Einplanen" chevron @click="openSchedule(actions)" />
                    <ListRow title="Bearbeiten" :href="route('workouts.edit', actions.id)" />
                    <ListRow title="Link teilen" subtitle="Andere sehen den Ablauf ohne dein Tempo." @click="shareWorkoutLink(actions)" />
                    <ListRow title="Duplizieren" @click="duplicateWorkout(actions)" />
                    <ListRow :title="actions.is_public ? 'Freigabe zurücknehmen' : 'Für alle freigeben'"
                        :subtitle="actions.in_review ? 'Andere sehen es, sobald Zone3 es geprüft hat.' : (actions.is_public ? 'Andere sehen die Struktur und rechnen ihre eigenen Paces.' : 'Geteilt wird die Struktur, nicht dein Tempo. Andere sehen es, sobald Zone3 es geprüft hat.')"
                        @click="togglePublic(actions)" />
                    <ListRow title="Löschen" danger @click="askDelete(actions)" />
                </div>
                <p v-if="linkNote" class="mt-3 break-all text-[13px] text-ink-2" data-testid="workout-link-note">{{ linkNote }}</p>
                <p v-if="actions.times_used > 0" class="mt-3 text-[13px] text-ink-3">{{ actions.times_used }}× genutzt</p>
            </template>
        </AppSheet>

        <ConfirmSheet
            :show="pendingDelete !== null"
            title="Workout löschen?"
            :message="pendingDelete ? `„${pendingDelete.name}“ wird dauerhaft entfernt.` : null"
            confirm-label="Ja, löschen"
            :loading="deleting === pendingDelete?.id"
            @confirm="deleteWorkout"
            @close="pendingDelete = null"
        />

        <!-- Einplanen -->
        <AppSheet dialog :show="!!scheduleWorkout" title="Einplanen" :subtitle="scheduleWorkout?.name" @close="scheduleWorkout = null">
            <div v-if="scheduleDone" class="rounded-card bg-success-soft p-5 text-center">
                <p class="text-sm font-semibold text-success-ink">Eingeplant</p>
                <p class="mt-1 text-xs text-success-ink/80">
                    <template v-if="scheduleDone.replaced && scheduleDone.replacedRun">Statt {{ scheduleDone.replaced }}. </template>Steht jetzt im Kalender<template v-if="scheduleDone.garmin"> und kommt in den nächsten Minuten auf deine Garmin-Uhr</template><template v-else-if="scheduleDone.indoor?.length"> und kommt in den nächsten Minuten zu {{ scheduleDone.indoor.join(' und ') }}</template>.
                </p>
            </div>
            <template v-else>
                <div v-if="scheduleError" class="mb-4 rounded-card bg-danger-soft p-3">
                    <p class="text-sm text-danger-ink">{{ scheduleError }}</p>
                </div>

                <!-- Die nächsten 14 Tage als Chips, dahinter ein Datum für später -->
                <div class="-mx-1 flex gap-1.5 overflow-x-auto px-1 pb-1 [scrollbar-width:none]" role="radiogroup" aria-label="Tag">
                    <button v-for="d in scheduleDays" :key="d.iso" type="button" role="radio" :aria-checked="scheduleDate === d.iso"
                        class="flex h-14 w-11 shrink-0 flex-col items-center justify-center rounded-xl transition-colors"
                        :class="scheduleDate === d.iso ? 'bg-accent text-on-accent' : 'bg-surface-2 text-ink active:bg-line'"
                        @click="pickDay(d.iso)">
                        <span class="text-[12px] font-semibold" :class="scheduleDate === d.iso ? 'text-white/80' : 'text-ink-3'">{{ d.wd }}</span>
                        <span class="font-rounded text-[17px] font-bold tabular-nums">{{ d.day }}</span>
                    </button>
                </div>
                <label class="mt-3 flex items-center justify-between gap-3 text-[15px] text-ink-2">
                    <span>Anderes Datum</span>
                    <input :value="scheduleDate" type="date" :min="localToday()" class="z-input !h-9 !w-auto !py-0 text-[15px]"
                        @change="e => e.target.value && pickDay(e.target.value)" />
                </label>

                <div class="mt-4 min-h-[3rem]">
                    <p v-if="dayLoading" class="text-[13px] text-ink-3">Einen Moment …</p>
                    <template v-else-if="replaceableSessions.length">
                        <p class="mb-2 text-[13px] font-semibold uppercase tracking-wide text-ink-3">{{ dayNameCap }} steht schon</p>
                        <div class="divide-y divide-line overflow-hidden rounded-card bg-surface-2/60" role="radiogroup" aria-label="Statt oder zusätzlich">
                            <button v-for="s in replaceableSessions" :key="s.id" type="button" role="radio" :aria-checked="instead === s.id"
                                class="flex w-full items-center gap-3 px-4 py-3 text-left active:bg-line/60" @click="instead = s.id">
                                <span class="flex h-[22px] w-[22px] shrink-0 items-center justify-center rounded-full border-2"
                                    :class="instead === s.id ? 'border-accent bg-accent' : 'border-line'">
                                    <span v-if="instead === s.id" class="h-2 w-2 rounded-full bg-white" />
                                </span>
                                <span class="min-w-0">
                                    <span class="block truncate text-[17px] font-semibold text-ink">Statt {{ s.title }}</span>
                                    <span class="block text-[13px] text-ink-3">{{ s.type_label }} fällt weg, der Rest der Woche bleibt</span>
                                </span>
                            </button>
                            <button type="button" role="radio" :aria-checked="instead === null"
                                class="flex w-full items-center gap-3 px-4 py-3 text-left active:bg-line/60" @click="instead = null">
                                <span class="flex h-[22px] w-[22px] shrink-0 items-center justify-center rounded-full border-2"
                                    :class="instead === null ? 'border-accent bg-accent' : 'border-line'">
                                    <span v-if="instead === null" class="h-2 w-2 rounded-full bg-white" />
                                </span>
                                <span class="min-w-0">
                                    <span class="block text-[17px] font-semibold text-ink">Zusätzlich</span>
                                    <span class="block text-[13px] text-ink-3">Dann trainierst du {{ dayName }} zweimal</span>
                                </span>
                            </button>
                        </div>
                    </template>
                    <p v-else-if="restOnDay" class="z-hint">{{ dayNameCap }} ist Ruhetag. Das Workout tritt an seine Stelle.</p>
                    <p v-else-if="!fixedOnDay.length" class="z-hint">{{ dayNameCap }} ist frei.</p>
                    <p v-if="!dayLoading && fixedOnDay.length" class="z-hint mt-2">{{ fixedOnDay.map(s => s.title).join(', ') }} bleibt stehen.</p>
                    <p v-if="isBike" class="z-hint mt-3">Eingeplante Workouts bleiben bei jeder Neuberechnung stehen. Rad-Workouts gehen zu Zwift und ROUVY, wenn du sie verbunden hast, sonst als Datei für Zwift in den Details.</p>
                    <p v-else-if="isSwim" class="z-hint mt-3">Eingeplante Workouts bleiben bei jeder Neuberechnung stehen. Mit Garmin kommt es als Beckenschwimmen von selbst auf die Uhr.</p>
                    <p v-else-if="isStrength" class="z-hint mt-3">Eingeplante Workouts bleiben bei jeder Neuberechnung stehen. Mit Garmin kommt es von selbst auf die Uhr. In der App führt „Training starten“ durch die Übungen.</p>
                    <p v-else class="z-hint mt-3">Eingeplante Workouts bleiben bei jeder Neuberechnung stehen und gehen auf die Uhr.</p>
                </div>
            </template>
            <template v-if="!scheduleDone" #footer>
                <AppButton block :loading="scheduling" :disabled="!scheduleDate || dayLoading" @click="submitSchedule">{{ scheduleLabel }}</AppButton>
            </template>
        </AppSheet>

    </AuthenticatedLayout>
</template>
