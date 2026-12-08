<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import PageHeader from '@/Components/UI/PageHeader.vue';
import { Head, Link, router } from '@inertiajs/vue3';
import { ref, computed } from 'vue';
import axios from 'axios';
import ConfirmSheet from '@/Components/UI/ConfirmSheet.vue';
import AppSheet from '@/Components/UI/AppSheet.vue';
import AppButton from '@/Components/UI/AppButton.vue';
import ListRow from '@/Components/UI/ListRow.vue';
import { sessionType } from '@/Composables/useSessionTypes';
import { fmtNum } from '@/Composables/useFormat';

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
    { value: 'public',    label: 'Geteilt' },
];

const TEXT = { success: 'text-success', warn: 'text-warn', danger: 'text-danger', info: 'text-info', accent: 'text-accent', neutral: 'text-ink-3' };
const typeText = (type) => TEXT[sessionType(type).accent] ?? 'text-ink-3';

/** Dieselben Zonenfarben wie die Runden einer Aktivität: Z1 grau bis Z5 rot. */
const ZONE_BAR_COLORS = ['bg-ink-3/50', 'bg-success', 'bg-accent', 'bg-warn', 'bg-danger'];

const filteredWorkouts = computed(() => {
    let list = workouts.value;
    if (filterType.value === 'public') list = list.filter(w => w.is_public);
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

// ── Pace bar visualization ────────────────────────────────────────────────────
function workoutBarSegments(workout) {
    const segments = [];
    const blocks = workout.blocks ?? [];

    function addSeg(zone, weight) {
        if (weight <= 0) return;
        const color = ZONE_BAR_COLORS[(zone ?? 1) - 1] ?? ZONE_BAR_COLORS[0];
        if (segments.length && segments[segments.length-1].color === color) {
            segments[segments.length-1].weight += weight;
        } else {
            segments.push({ color, weight });
        }
    }

    let totalWeight = 0;
    for (const b of blocks) {
        const w = blockWeight(b);
        totalWeight += w;
        if (b.type === 'repeat') {
            const reps = b.repetitions ?? 1;
            for (const sub of b.steps ?? []) {
                const sw = blockWeight(sub) * reps;
                addSeg(sub.pace_zone ?? 3, sw);
            }
        } else if (b.type === 'ramp_up' || b.type === 'ramp_down') {
            for (const step of b.steps ?? []) {
                const sw = blockWeight(step) || 180;
                addSeg(step.zone ?? 2, sw);
            }
        } else {
            addSeg(b.pace_zone ?? zoneForType(b.type), w);
        }
    }

    if (!totalWeight) return [{ color: ZONE_BAR_COLORS[1], weight: 1 }];

    return segments;
}

/**
 * Gewicht im Band in Sekunden. Strecken werden mit 5:00/km umgerechnet —
 * vorher standen Meter neben Sekunden, und 4800 m Intervalle drückten
 * zehn Minuten Einlaufen auf einen Strich.
 */
function blockWeight(b) {
    if ((b.duration_mode ?? 'time') === 'distance') return (b.distance_m ?? 0) * 0.3;
    return b.duration_sec ?? 0;
}

function zoneForType(type) {
    return { warmup: 2, cooldown: 2, recovery: 1, rest: 1, free: 2, active: 3, ramp_up: 2, ramp_down: 2 }[type] ?? 2;
}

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
        const { data } = await axios.get(route('workouts.day'), { params: { date: scheduleDate.value } });
        if (req !== dayRequest) return;
        daySessions.value = data.sessions;
        // Ein Ruhetag macht dem Workout Platz, ohne Frage; sonst gilt die
        // Vorwahl des Servers (der erste Lauf des Tages).
        const rest = data.sessions.find(s => s.type === 'rest' && s.replaceable);
        const runs = data.sessions.filter(s => s.replaceable && s.type !== 'rest');
        instead.value = runs.length ? (data.instead && runs.some(s => s.id === data.instead) ? data.instead : runs[0].id) : (rest?.id ?? null);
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
    <AuthenticatedLayout>
        <div class="min-h-screen bg-canvas">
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
                            <span class="shrink-0 text-[13px] text-ink-3">{{ w.is_public ? 'geteilt' : 'nur für dich' }}</span>
                        </div>
                        <h3 class="mt-1.5 text-[20px] font-bold leading-snug text-ink">{{ w.name }}</h3>
                        <p class="mt-2 flex gap-4 font-rounded text-[17px] font-bold tabular-nums text-ink">
                            <span v-if="w.estimated_distance_km">{{ fmtNum(w.estimated_distance_km) }} km</span>
                            <span v-if="formatDuration(w.estimated_duration_min)">{{ formatDuration(w.estimated_duration_min) }}</span>
                        </p>
                        <!-- Die Struktur als Band: Länge = Anteil, Farbe = Zone -->
                        <div class="mt-3 flex h-2.5 gap-[2px] overflow-hidden rounded-full" aria-hidden="true">
                            <i v-for="(seg, i) in workoutBarSegments(w)" :key="i" class="block h-full" :class="seg.color" :style="{ flex: seg.weight }" />
                        </div>
                        <p v-if="!w.is_public && w.unpublished_reason" class="mt-2 text-[13px] text-warn">{{ w.unpublished_reason }}</p>
                    </button>
                </div>
            </div>
        </div>

        <!-- Aktionen -->
        <AppSheet :show="!!actions" :title="actions?.name ?? ''" @close="actions = null">
            <template v-if="actions">
                <div class="divide-y divide-line overflow-hidden rounded-card bg-surface-2/60">
                    <ListRow title="Einplanen" chevron @click="openSchedule(actions)" />
                    <ListRow title="Bearbeiten" :href="route('workouts.edit', actions.id)" />
                    <ListRow title="Duplizieren" @click="duplicateWorkout(actions)" />
                    <ListRow :title="actions.is_public ? 'Freigabe zurücknehmen' : 'Für alle freigeben'"
                        :subtitle="actions.is_public ? 'Andere sehen die Struktur und rechnen ihre eigenen Paces.' : 'Geteilt wird die Struktur, nicht dein Tempo.'"
                        @click="togglePublic(actions)" />
                    <ListRow title="Löschen" danger @click="askDelete(actions)" />
                </div>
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
                    <template v-if="scheduleDone.replaced && scheduleDone.replacedRun">Statt {{ scheduleDone.replaced }}. </template>Steht jetzt im Kalender{{ scheduleDone.garmin ? ' und kommt in den nächsten Minuten auf deine Garmin-Uhr' : '' }}.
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
                        :class="scheduleDate === d.iso ? 'bg-accent text-white' : 'bg-surface-2 text-ink active:bg-line'"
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
                    <p class="z-hint mt-3">Eingeplante Workouts bleiben bei jeder Neuberechnung stehen und gehen auf die Uhr.</p>
                </div>
            </template>
            <template v-if="!scheduleDone" #footer>
                <AppButton block :loading="scheduling" :disabled="!scheduleDate || dayLoading" @click="submitSchedule">{{ scheduleLabel }}</AppButton>
            </template>
        </AppSheet>

    </AuthenticatedLayout>
</template>
