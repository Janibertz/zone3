<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import SessionCard from '@/Components/UI/SessionCard.vue';
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import { ref, computed, onBeforeUnmount } from 'vue';
import axios from 'axios';
import { isMissed, sessionType } from '@/Composables/useSessionTypes';
import { activityType } from '@/Composables/useActivityTypes';
import { clock, speedOf, distanceOf } from '@/Composables/useFormat';
import SwipeRow from '@/Components/SwipeRow.vue';
import DragGhost from '@/Components/UI/DragGhost.vue';
import SessionDetailSheet from '@/Components/Plan/SessionDetailSheet.vue';
import PlanTabHeader from '@/Components/Plan/PlanTabHeader.vue';
import WeekAvailabilitySheet from '@/Components/Plan/WeekAvailabilitySheet.vue';
import { useFinePointer } from '@/Composables/useFinePointer';
import { useDragToDay } from '@/Composables/useDragToDay';
import { useMoveSession } from '@/Composables/useRunClash';
import { activityHref, completedActivityHref } from '@/Composables/useActivityLink';
import { useBold } from '@/Composables/useBold';
import { useBelowLg } from '@/Composables/useBelowLg';
import MonthGrid from '@/Components/Plan/Bold/MonthGrid.vue';
import MonthDayCard from '@/Components/Plan/Bold/MonthDayCard.vue';

/**
 * Kalender im Story-Look (Redesign 28.10.2026).
 *
 * Großer Monatstitel, das Raster als eine Karte mit einem Punkt je Tag in
 * der Farbe der Einheit — voll, wenn erledigt, blass, wenn sie noch kommt.
 * Darunter die Phasen bis zum Rennen als dünner Streifen und der gewählte
 * Tag. Vorher stand der Tag zweimal da (Seitenleiste und eine zweite Liste
 * nur fürs Telefon), dazu eine Legendenkarte der Phasen mit Wochenangaben.
 */
const props = defineProps({
    activities:       { type: Array, default: () => [] },
    events:           { type: Array, default: () => [] },
    trainingSessions: { type: Array, default: () => [] },
    phaseSegments:    { type: Array, default: () => [] },
    /** Die Trainingspause mit ihren Tagen (`TrainingWeek::pause()`), oder null. */
    pause:            { type: Object, default: null },
    /** Nur in der Vorschau: Phasen ab Planstart mit ihrem Stand (`{ from, segments }`). */
    phaseTrack:       { type: Object, default: null },
});

/**
 * Mutiges Design, Paket 6 (Board „Monat“, Jan 24.12.2026): nur in der
 * Vorschau und nur am Telefon. Der alte Stand steht im anderen Zweig.
 */
const newLook = useBold();
const belowLg = useBelowLg();
const bold = computed(() => newLook.value && belowLg.value);
// Desktop in der Vorschau (Jan, 24.12.2026: volle Breite, aus dem Telefon-Board abgeleitet).
const desk = computed(() => newLook.value && !belowLg.value);
const fresh = computed(() => bold.value || desk.value);

/**
 * Das Ziel des aktiven Plans für den Kopf des Plan-Tabs: der Kalender ist
 * seit Dezember 2026 die Monatsansicht des Plans.
 */
const page = usePage();
/** „Spätere Wochen“ auch im Monat: derselbe Knopf im Kopf wie auf der Planseite. */
const laterWeeksOpen = ref(false);

/**
 * Stand die Woche schon im Plan, rechnet der Server sie neu (ein bis zwei
 * Minuten). Der Monat lädt danach nach, statt die alten Einheiten zu zeigen.
 */
let replanTimers = [];
function onLaterWeekSaved(e) {
    if (!e.replanning) return;
    replanTimers.forEach(clearTimeout);
    replanTimers = [45_000, 90_000, 150_000].map((ms) => setTimeout(() => {
        router.reload({ only: ['trainingSessions', 'pause'], preserveScroll: true });
    }, ms));
}
onBeforeUnmount(() => replanTimers.forEach(clearTimeout));

const planEvent = computed(() => {
    const id = page.props.activePlan?.event_id;
    return id ? props.events.find((e) => e.id === id) ?? null : null;
});

const pad = (n) => String(n).padStart(2, '0');
const iso = (y, m, d) => `${y}-${pad(m + 1)}-${pad(d)}`;

const today    = new Date();
const todayKey = iso(today.getFullYear(), today.getMonth(), today.getDate());
const calYear  = ref(today.getFullYear());
const calMonth = ref(today.getMonth());
const selectedKey = ref(todayKey);

function shiftMonth(n) {
    const d = new Date(calYear.value, calMonth.value + n, 1);
    calYear.value = d.getFullYear();
    calMonth.value = d.getMonth();
    // Im heutigen Monat steht heute unten, sonst der Erste.
    selectedKey.value = calYear.value === today.getFullYear() && calMonth.value === today.getMonth()
        ? todayKey
        : iso(calYear.value, calMonth.value, 1);
}

const monthName = computed(() => new Date(calYear.value, calMonth.value, 1).toLocaleDateString('de-DE', { month: 'long' }));
const isCurrentMonth = computed(() => calYear.value === today.getFullYear() && calMonth.value === today.getMonth());

/* ── Daten je Tag ───────────────────────────────────────────────── */

function groupBy(list, keyOf) {
    const map = new Map();
    list.forEach((x) => {
        const k = keyOf(x);
        if (!map.has(k)) map.set(k, []);
        map.get(k).push(x);
    });
    return map;
}

const activitiesByDay = computed(() => groupBy(props.activities, (a) => {
    const d = new Date(a.start_date);
    return iso(d.getFullYear(), d.getMonth(), d.getDate());
}));
const sessionsByDay = computed(() => groupBy(props.trainingSessions, (s) => s.planned_date));
const eventsByDay   = computed(() => groupBy(props.events, (e) => e.event_date));

/**
 * Tage der Trainingspause: im Raster gestreift, unten „Pause“ (Jan,
 * 04.12.2026). Welche Tage das sind, sagt der Server — dieselbe Regel wie
 * die Woche auf Heute.
 */
const pauseDays = computed(() => new Set(props.pause?.days ?? []));
const pauseRange = computed(() => {
    if (!props.pause) return '';
    const f = (d) => new Date(d + 'T00:00:00').toLocaleDateString('de-DE', { day: 'numeric', month: 'numeric' });
    return props.pause.from === props.pause.until ? f(props.pause.from) : `${f(props.pause.from)} bis ${f(props.pause.until)}`;
});

/** Erste Einheit des Tages, die kein Ruhetag ist — sie gibt die Farbe. */
const mainSession = (sessions) => sessions.find((s) => s.type !== 'rest') ?? null;


/** Phase je Datum, ab heute aus den Segmenten des aktiven Plans. */
const PHASE_LABELS = { base: 'Grundlage', build: 'Aufbau', peak: 'Spitze', taper: 'Taper', race_week: 'Rennwoche' };
const PHASE_COLORS = { base: 'bg-success', build: 'bg-brand', peak: 'bg-warn', taper: 'bg-info', race_week: 'bg-danger' };

const phaseByDay = computed(() => {
    const map = new Map();
    const d = new Date(today.getFullYear(), today.getMonth(), today.getDate());
    props.phaseSegments.forEach((seg) => {
        for (let i = 0; i < seg.days; i++) {
            map.set(iso(d.getFullYear(), d.getMonth(), d.getDate()), seg.key);
            d.setDate(d.getDate() + 1);
        }
    });
    return map;
});

const cells = computed(() => {
    const y = calYear.value;
    const m = calMonth.value;
    const lead = (new Date(y, m, 1).getDay() + 6) % 7;
    const days = new Date(y, m + 1, 0).getDate();
    const total = Math.ceil((lead + days) / 7) * 7;

    return Array.from({ length: total }, (_, i) => {
        const date = new Date(y, m, i - lead + 1);
        const key = iso(date.getFullYear(), date.getMonth(), date.getDate());
        const inMonth = date.getMonth() === m;
        const sessions = sessionsByDay.value.get(key) ?? [];
        const acts = activitiesByDay.value.get(key) ?? [];
        const event = (eventsByDay.value.get(key) ?? [])[0] ?? null;
        const main = mainSession(sessions);
        const done = acts.length > 0 || main?.status === 'completed';

        let dot = null;
        if (event) dot = sessionType('race_prep').dot;
        else if (main) dot = sessionType(main.type, main.sport_type).dot;
        else if (acts.length) dot = 'bg-ink-3';

        return {
            key, inMonth, day: date.getDate(), sessions, acts, event, main,
            isToday: key === todayKey,
            pause: pauseDays.value.has(key),
            dot,
            drop: inMonth && key >= todayKey ? key : null,
            dotState: done || event ? 'done' : main?.status === 'skipped' ? 'skipped' : 'open',
        };
    });
});

const selected = computed(() => cells.value.find((c) => c.key === selectedKey.value) ?? null);

const selectedTitle = computed(() => {
    if (!selected.value) return '';
    // Mutig: kurz wie im Board („Do 24. Dezember“).
    if (fresh.value) {
        const d = new Date(selected.value.key + 'T00:00:00');
        return `${d.toLocaleDateString('de-DE', { weekday: 'short' }).replace('.', '')} ${d.toLocaleDateString('de-DE', { day: 'numeric', month: 'long' })}`;
    }
    return new Date(selected.value.key + 'T00:00:00').toLocaleDateString('de-DE', { weekday: 'long', day: 'numeric', month: 'long' });
});

/**
 * Was die Tagesansicht zeigt. An einem Tag mit Aktivität steht die
 * Aktivität — die erledigte Einheit dazu wäre derselbe Lauf ein zweites
 * Mal. Ruhetage zeigen wir nur, wenn sonst nichts da ist.
 */
const daySessions = computed(() => {
    const c = selected.value;
    if (!c) return [];
    const list = c.acts.length ? c.sessions.filter((s) => s.status !== 'completed') : c.sessions;
    const real = list.filter((s) => s.type !== 'rest');
    // An einem Pausentag steht „Pause“ da, kein Ruhetag daneben.
    return real.length || c.pause ? real : list;
});

const dayIsEmpty = computed(() => selected.value && !selected.value.pause && !selected.value.event && !selected.value.acts.length && !daySessions.value.length);

/* ── Phasenstreifen ─────────────────────────────────────────────── */

const monthPhases = computed(() => cells.value
    .filter((c) => c.inMonth)
    .map((c) => ({ key: c.key, phase: phaseByDay.value.get(c.key) ?? null })));

const hasPhases = computed(() => monthPhases.value.some((p) => p.phase));

const phaseLine = computed(() => {
    const seg = props.phaseSegments[0];
    if (!seg) return null;
    const next = props.phaseSegments[1];
    const weeks = Math.round(seg.days / 7);
    const left = seg.days < 14 ? `noch ${seg.days} ${seg.days === 1 ? 'Tag' : 'Tage'}` : `noch ${weeks} Wochen`;

    return next ? `${PHASE_LABELS[seg.key]} · ${left}, dann ${PHASE_LABELS[next.key]}` : `${PHASE_LABELS[seg.key]} · ${left}`;
});

/* ── Verschieben und Löschen per Geste ──────────────────────────── */
// Lange drücken auf eine Einheit in der Tagesansicht und nach oben ins
// Raster ziehen; nach links wischen löscht. Regel wie
// SessionScheduleService::canChange(): geplant, kein Ruhetag, kein Rennen.

/** Ein Tag im Raster ist ein Ziel, wenn er in diesem Monat liegt und nicht vorbei ist. */
const dropDate = (c) => (c.inMonth && c.key >= todayKey ? c.key : null);

const canChange = (s) => s.status === 'planned' && !['rest', 'race_prep'].includes(s.type) && s.planned_date >= todayKey;
// Ziehen geht auch mit einer verpassten Einheit: nachholen heißt, sie auf
// heute oder später zu legen (SessionScheduleService::canMove()). Löschen nicht.
const canMove = (s) => canChange(s) || (isMissed(s) && !['rest', 'race_prep'].includes(s.type));
const actionError = ref('');

function reloadSessions() {
    router.reload({ only: ['trainingSessions', 'pause'], preserveScroll: true });
}

const moveSession = useMoveSession();
const { drag, start: startDrag } = useDragToDay(async (session, date) => {
    actionError.value = '';
    try {
        if (await moveSession(session, date)) reloadSessions();
    } catch (e) {
        actionError.value = e?.response?.data?.error ?? 'Verschieben hat nicht geklappt.';
    }
});

// Am Desktop gibt es kein Wischen — dort ein Papierkorb an der Einheit.
const finePointer = useFinePointer();

async function deleteSession(session) {
    actionError.value = '';
    try {
        await axios.delete(route('training-sessions.destroy', session.id));
        reloadSessions();
    } catch (e) {
        actionError.value = e?.response?.data?.error ?? 'Löschen hat nicht geklappt.';
    }
}

function confirmDelete(session) {
    if (window.confirm(`„${session.title}“ löschen?`)) deleteSession(session);
}

// Eine Einheit ohne Plan hat keine Planseite: sie öffnet das Details-Sheet
// (Mockup „Zone3 Details auf Heute“, Jan 28.11.2026). Vorher tat der Tipp nichts.
const detailSessionId = ref(null);
// Eine verpasste Einheit öffnet es immer: dort steht „Nachholen“.
const opensSheet = (s) => s.type !== 'rest' && (isMissed(s) || (s.planless && ['planned', 'skipped'].includes(s.status)));

function openSession(s) {
    const done = completedActivityHref(s, '/calendar');
    if (done) return router.visit(done);
    if (opensSheet(s)) {
        detailSessionId.value = s.id;
        return;
    }
    if (s.event_id) router.visit(`/events/${s.event_id}/plan?open=${s.id}`);
}

/* ── Zeilen ─────────────────────────────────────────────────────── */

const actPrimary = (a) => {
    const d = distanceOf(a);
    return d ? `${d.value} ${d.unit}` : clock(a.moving_time);
};
const actSecondary = (a) => {
    if (!distanceOf(a)) return null;
    const s = speedOf(a);
    return s ? `${s.value} ${s.unit}` : clock(a.moving_time);
};
const actTime = (a) => new Date(a.start_date).toLocaleTimeString('de-DE', { hour: '2-digit', minute: '2-digit' });

const LEGEND = [
    { label: 'Locker', type: 'easy_run' },
    { label: 'Tempo', type: 'tempo_run' },
    { label: 'Intervalle', type: 'interval' },
    { label: 'Lang', type: 'long_run' },
    { label: 'Rennen', type: 'race_prep' },
];

</script>

<template>
    <Head title="Plan · Monat – Zone3" />
    <AuthenticatedLayout :wide="desk">
        <div class="min-h-screen bg-canvas">
            <PlanTabHeader :event="planEvent" active="month">
                <template v-if="planEvent" #action>
                    <button type="button" data-later-weeks-header @click="laterWeeksOpen = true"
                        class="flex h-11 w-11 items-center justify-center rounded-full text-accent transition-[opacity,transform] duration-150 ease-out-strong hover:opacity-70 active:scale-95"
                        aria-label="Zeit für spätere Wochen eintragen" title="Zeit für spätere Wochen eintragen">
                        <svg class="h-6 w-6" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="5" width="18" height="16" rx="2" /><path d="M3 10h18M8 3v4M16 3v4M9 15.5l2 2 4-4" /></svg>
                    </button>
                </template>
            </PlanTabHeader>

            <!-- Monat und Blättern stehen unter dem Schalter: der Titel der Seite ist „Plan“. -->
            <div v-if="fresh" class="flex flex-col gap-4 px-4 pt-4 lg:px-8">
                <div class="flex items-center justify-between gap-3">
                    <h2 class="min-w-0 truncate text-[24px] font-black capitalize tracking-[-0.03em] text-ink">{{ monthName }}<span v-if="calYear !== today.getFullYear()" class="font-extrabold text-ink-3"> {{ calYear }}</span></h2>
                    <div class="flex shrink-0 items-center gap-1.5">
                        <button v-if="!isCurrentMonth" type="button" class="flex h-11 items-center rounded-full bg-surface px-4 text-[14px] font-extrabold text-ink transition-transform duration-150 ease-out-strong active:scale-[0.97]" @click="shiftMonth((today.getFullYear() - calYear) * 12 + today.getMonth() - calMonth)">Heute</button>
                        <button type="button" aria-label="Vorheriger Monat" class="flex h-11 w-11 items-center justify-center rounded-full bg-surface text-ink transition-transform duration-150 ease-out-strong active:scale-[0.94]" @click="shiftMonth(-1)">
                            <svg class="h-6 w-6" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M15 5l-7 7 7 7" /></svg>
                        </button>
                        <button type="button" aria-label="Nächster Monat" class="flex h-11 w-11 items-center justify-center rounded-full bg-surface text-ink transition-transform duration-150 ease-out-strong active:scale-[0.94]" @click="shiftMonth(1)">
                            <svg class="h-6 w-6" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M9 5l7 7-7 7" /></svg>
                        </button>
                    </div>
                </div>
                <MonthGrid v-if="bold" :cells="cells" :selected-key="selectedKey" :over-date="drag.overDate" :today-key="todayKey"
                    :phase-track="phaseTrack" :phase-labels="PHASE_LABELS" @select="selectedKey = $event" />
            </div>

            <div v-else class="flex items-center justify-between gap-3 px-5 pt-3 lg:px-9">
                <h2 class="min-w-0 truncate text-[22px] font-extrabold capitalize tracking-[-0.02em] text-ink">{{ monthName }} <span class="font-semibold text-ink-3">{{ calYear }}</span></h2>
                <div class="-mr-2 flex shrink-0 items-center">
                    <button v-if="!isCurrentMonth" type="button" class="mr-1 px-2 text-[17px] text-accent active:opacity-60" @click="shiftMonth((today.getFullYear() - calYear) * 12 + today.getMonth() - calMonth)">Heute</button>
                    <button type="button" aria-label="Vorheriger Monat" class="flex h-11 w-11 items-center justify-center rounded-full text-accent active:bg-surface-2" @click="shiftMonth(-1)">
                        <svg class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.4" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M15.75 19.5 8.25 12l7.5-7.5" /></svg>
                    </button>
                    <button type="button" aria-label="Nächster Monat" class="flex h-11 w-11 items-center justify-center rounded-full text-accent active:bg-surface-2" @click="shiftMonth(1)">
                        <svg class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.4" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="m8.25 4.5 7.5 7.5-7.5 7.5" /></svg>
                    </button>
                </div>
            </div>

            <div class="flex flex-col gap-6 px-4 pb-8 pt-1 lg:flex-row lg:items-start lg:px-8" :class="desk ? 'lg:pt-4' : ''">
                <!-- Desktop in der Vorschau: das mutige Raster breit, mit Titel im Feld. -->
                <section v-if="desk" class="min-w-0 lg:flex-1">
                    <MonthGrid desk :cells="cells" :selected-key="selectedKey" :over-date="drag.overDate" :today-key="todayKey"
                        :phase-track="phaseTrack" :phase-labels="PHASE_LABELS" :movable="canMove" :dragging-id="drag.active ? drag.item?.id : null"
                        @select="selectedKey = $event"
                        @grab="(e, s) => startDrag(e, s, s.planned_date, s.title)" />
                </section>

                <!-- ── Raster ───────────────────────────────────── -->
                <section v-if="!fresh" class="rounded-card bg-surface px-2 pb-3 pt-3.5 lg:flex-1">
                    <div class="mb-1.5 grid grid-cols-7 text-center text-[13px] font-semibold text-ink-3">
                        <span v-for="d in ['Mo', 'Di', 'Mi', 'Do', 'Fr', 'Sa', 'So']" :key="d">{{ d }}</span>
                    </div>
                    <div class="grid grid-cols-7 gap-y-1.5">
                        <button v-for="c in cells" :key="c.key" type="button"
                            :data-drop-date="dropDate(c)"
                            :disabled="!c.inMonth"
                            :aria-label="new Date(c.key + 'T00:00:00').toLocaleDateString('de-DE', { weekday: 'long', day: 'numeric', month: 'long' }) + (c.pause ? ', Pause' : '')"
                            :aria-pressed="c.key === selectedKey"
                            class="flex min-h-[48px] min-w-0 flex-col items-center gap-[5px] rounded-[12px] pt-1 transition-colors sm:min-h-[84px]"
                            :class="drag.overDate && drag.overDate === dropDate(c) ? 'bg-accent-soft ring-2 ring-inset ring-accent' : c.inMonth && c.pause ? 'bg-pause-stripes' : ''"
                            @click="selectedKey = c.key">
                            <span class="flex h-[30px] w-[30px] items-center justify-center rounded-full text-[17px] tabular-nums"
                                :class="c.key === selectedKey && !c.isToday ? 'bg-ink font-bold text-canvas'
                                    : c.isToday ? 'bg-accent font-bold text-on-accent'
                                    : c.inMonth ? 'text-ink' : 'text-ink-3/60'">
                                {{ c.day }}
                            </span>
                            <span v-if="c.inMonth && c.dot && !(c.pause && c.dotState === 'skipped')" class="h-1.5 w-1.5 rounded-full"
                                :class="[c.dotState === 'skipped' ? 'bg-ink-3/40' : c.dot, c.dotState === 'open' ? 'opacity-40' : '']" />
                            <!-- Ab sm Platz für den Titel; am Desktop zieht man ihn direkt von hier. -->
                            <span v-if="c.inMonth && c.pause && !c.event" class="hidden w-full px-1 text-center text-[11px] font-medium leading-[15px] text-ink-3 sm:block">Pause</span>
                            <span v-else-if="c.inMonth && (c.event || c.main)"
                                :title="c.event ? c.event.name : c.main.title"
                                class="hidden w-full px-1 text-[12px] font-medium leading-tight [overflow-wrap:anywhere] sm:line-clamp-2"
                                :class="[
                                    c.event ? sessionType('race_prep').text : sessionType(c.main.type, c.main.sport_type).text,
                                    c.main && canMove(c.main) ? 'cursor-grab' : '',
                                    c.main && drag.active && drag.item?.id === c.main.id ? 'opacity-40' : '',
                                ]"
                                @mousedown="!c.event && c.main && canMove(c.main) && startDrag($event, c.main, c.main.planned_date, c.main.title)">
                                {{ c.event ? c.event.name : c.main.title }}
                            </span>
                        </button>
                    </div>

                    <div v-if="hasPhases" class="mx-2 mt-3">
                        <div class="flex h-1 gap-[2px]" aria-hidden="true">
                            <i v-for="p in monthPhases" :key="p.key" class="block flex-1 rounded-full" :class="p.phase ? PHASE_COLORS[p.phase] : 'bg-surface-2'" />
                        </div>
                        <p v-if="phaseLine" class="mt-1.5 text-[13px] text-ink-3">{{ phaseLine }}</p>
                    </div>
                </section>

                <!-- ── Gewählter Tag ────────────────────────────── -->
                <section v-if="selected" class="min-w-0 lg:shrink-0" :class="desk ? 'lg:sticky lg:top-6 lg:w-[380px] xl:w-[420px]' : 'lg:w-[360px]'">
                    <div class="mb-2.5 flex items-baseline justify-between gap-3">
                        <h2 data-testid="month-day-title" :class="fresh ? 'text-[20px] font-black tracking-[-0.03em] text-ink' : 'text-[22px] font-bold leading-7 tracking-[-0.02em] text-ink'">{{ selectedTitle }}</h2>
                        <span v-if="selected.isToday" class="shrink-0 text-[13px]" :class="fresh ? 'font-extrabold text-ink-3' : 'font-semibold text-accent'">Heute</span>
                    </div>

                    <p v-if="actionError" class="mb-3 rounded-field bg-danger-soft px-3 py-2 text-[13px] text-danger-ink">{{ actionError }}</p>

                    <div class="space-y-3">
                        <!-- Rennen -->
                        <Link v-if="selected.event" :href="`/events/${selected.event.id}/plan`"
                            class="block rounded-card bg-surface p-5 transition-transform active:scale-[0.98]">
                            <p class="flex items-center gap-1.5 text-[15px] font-semibold" :class="sessionType('race_prep').text">
                                <span class="h-2 w-2 rounded-full" :class="sessionType('race_prep').dot" />Rennen · Priorität {{ selected.event.priority }}
                            </p>
                            <h3 class="mt-1.5 text-[22px] font-bold leading-7 tracking-tight text-ink">{{ selected.event.name }}</h3>
                            <div class="mt-3 flex gap-6">
                                <div>
                                    <p class="text-[13px] text-ink-3">Distanz</p>
                                    <p class="font-rounded text-[22px] font-bold tabular-nums text-ink">{{ selected.event.distance_label }}</p>
                                </div>
                                <div v-if="selected.event.target_time_formatted">
                                    <p class="text-[13px] text-ink-3">Ziel</p>
                                    <p class="font-rounded text-[22px] font-bold tabular-nums text-ink">{{ selected.event.target_time_formatted }}</p>
                                </div>
                            </div>
                        </Link>

                        <!-- Trainingspause -->
                        <div v-if="selected.pause" class="flex items-center gap-3 rounded-card bg-surface p-5">
                            <span aria-hidden="true" class="flex h-9 w-9 shrink-0 items-center justify-center gap-1 rounded-full bg-surface-2">
                                <span class="h-3.5 w-1 rounded-full bg-ink-2" /><span class="h-3.5 w-1 rounded-full bg-ink-2" />
                            </span>
                            <div class="min-w-0">
                                <h3 class="text-[17px] font-semibold leading-6 text-ink">{{ pause.label }}</h3>
                                <p class="text-[13px] text-ink-3">Trainingspause {{ pauseRange }}</p>
                            </div>
                        </div>

                        <!-- Einheiten -->
                        <SwipeRow v-for="s in daySessions" :key="s.id"
                            class="rounded-card"
                            content-class="bg-transparent"
                            :right-width="canChange(s) ? 88 : 0"
                            :disabled="!canChange(s) || drag.active">
                            <template #right="{ close }">
                                <button @click="deleteSession(s); close()"
                                    class="flex w-full flex-col items-center justify-center gap-1 bg-danger text-[11px] font-semibold text-white">
                                    <svg class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="m14.74 9-.346 9m-4.788 0L9.26 9m9.968-3.21c.342.052.682.107 1.022.166m-1.022-.165L18.16 19.673a2.25 2.25 0 0 1-2.244 2.077H8.084a2.25 2.25 0 0 1-2.244-2.077L4.772 5.79m14.456 0a48.108 48.108 0 0 0-3.478-.397m-12 .562c.34-.059.68-.114 1.022-.165m0 0a48.11 48.11 0 0 1 3.478-.397m7.5 0v-.916c0-1.18-.91-2.164-2.09-2.201a51.964 51.964 0 0 0-3.32 0c-1.18.037-2.09 1.022-2.09 2.201v.916m7.5 0a48.667 48.667 0 0 0-7.5 0" /></svg>
                                    Löschen
                                </button>
                            </template>
                            <div class="relative select-none"
                                :class="[drag.active && drag.item?.id === s.id ? 'opacity-40' : '', s.status === 'skipped' || isMissed(s) ? 'opacity-50' : '', s.event_id || opensSheet(s) ? 'cursor-pointer' : '']"
                                :style="canMove(s) ? '-webkit-touch-callout: none' : null"
                                @touchstart="canMove(s) && startDrag($event, s, s.planned_date, s.title)"
                                @mousedown="canMove(s) && startDrag($event, s, s.planned_date, s.title)"
                                @contextmenu="canMove(s) && $event.preventDefault()"
                                @click="openSession(s)">
                                <MonthDayCard v-if="fresh" :session="s" :today="selected.isToday" :pause="selected.pause" />
                                <SessionCard v-else :session="s"
                                    :badge="s.status === 'completed' ? 'Erledigt' : s.status === 'skipped' ? (selected.pause ? 'Pause' : 'Ausgelassen') : isMissed(s) ? 'Verpasst' : s.status === 'appointment' ? 'Fester Termin' : null"
                                    :badge-tone="s.status === 'completed' ? 'success' : 'neutral'" />
                                <button v-if="finePointer && canChange(s)" type="button"
                                    :aria-label="`${s.title} löschen`" title="Löschen"
                                    class="absolute rounded-full p-1.5 text-ink-3 transition hover:bg-danger-soft hover:text-danger-ink active:scale-95"
                                    :class="fresh ? '-right-2 -top-2 z-[2] bg-surface shadow-md ring-1 ring-ink/10' : 'right-3 top-3'"
                                    @click.stop="confirmDelete(s)">
                                    <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="m14.74 9-.346 9m-4.788 0L9.26 9m9.968-3.21c.342.052.682.107 1.022.166m-1.022-.165L18.16 19.673a2.25 2.25 0 0 1-2.244 2.077H8.084a2.25 2.25 0 0 1-2.244-2.077L4.772 5.79m14.456 0a48.108 48.108 0 0 0-3.478-.397m-12 .562c.34-.059.68-.114 1.022-.165m0 0a48.11 48.11 0 0 1 3.478-.397m7.5 0v-.916c0-1.18-.91-2.164-2.09-2.201a51.964 51.964 0 0 0-3.32 0c-1.18.037-2.09 1.022-2.09 2.201v.916m7.5 0a48.667 48.667 0 0 0-7.5 0" /></svg>
                                </button>
                            </div>
                        </SwipeRow>

                        <!-- Aktivitäten -->
                        <div v-if="selected.acts.length" class="divide-y divide-line overflow-hidden rounded-card bg-surface">
                            <Link v-for="a in selected.acts" :key="a.id" :href="activityHref(a.id, '/calendar')"
                                class="flex min-w-0 items-center gap-3 px-4 py-3 transition-colors active:bg-surface-2">
                                <span class="flex h-[30px] w-[30px] shrink-0 items-center justify-center rounded-[8px] bg-surface-2 text-ink-2">
                                    <svg class="h-[18px] w-[18px]" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.9" aria-hidden="true" v-html="activityType(a.type).icon" />
                                </span>
                                <span class="min-w-0 flex-1">
                                    <span class="block truncate text-[17px] text-ink">{{ a.display_name }}</span>
                                    <span class="block text-[13px] text-ink-3">{{ actTime(a) }} Uhr</span>
                                </span>
                                <span class="shrink-0 text-right">
                                    <span class="block font-rounded text-[17px] font-bold tabular-nums text-ink">{{ actPrimary(a) }}</span>
                                    <span v-if="actSecondary(a)" class="block text-[13px] tabular-nums text-ink-3">{{ actSecondary(a) }}</span>
                                </span>
                            </Link>
                        </div>

                        <p v-if="dayIsEmpty" class="rounded-card bg-surface px-4 py-6 text-center text-[15px] text-ink-3">Nichts geplant, nichts aufgezeichnet.</p>
                    </div>

                    <div v-if="!fresh" class="mt-5 flex flex-wrap gap-x-3.5 gap-y-1.5 text-[13px] text-ink-3">
                        <span v-for="l in LEGEND" :key="l.type" class="flex items-center gap-1.5">
                            <span class="h-2 w-2 rounded-full" :class="sessionType(l.type).dot" />{{ l.label }}
                        </span>
                    </div>
                </section>
            </div>
        </div>
        <DragGhost :drag="drag" />
        <SessionDetailSheet :session-id="detailSessionId" @close="detailSessionId = null" @changed="reloadSessions" />
        <WeekAvailabilitySheet v-if="planEvent" navigable :show="laterWeeksOpen" @close="laterWeeksOpen = false" @saved="onLaterWeekSaved" />
    </AuthenticatedLayout>
</template>
