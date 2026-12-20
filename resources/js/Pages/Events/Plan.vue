<script setup>
import StrengthSession from '@/Components/Strength/StrengthSession.vue';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import AppSheet from '@/Components/UI/AppSheet.vue';
import PlanBuildSteps from '@/Components/Plan/PlanBuildSteps.vue';
import { drawStory, shareStory } from '@/Composables/useStoryImage';
import SaveAsWorkoutRow from '@/Components/Workouts/SaveAsWorkoutRow.vue';
import { isMissed, isRunSession, paceValue, paceWithUnit, plannedRunKm, sessionType, stepAmount, stepRows, swimSummary, unfoldSteps, withDayPart, zoneSpan, ZONE_BAR } from '@/Composables/useSessionTypes';
import AppButton from '@/Components/UI/AppButton.vue';
import WatchButton from '@/Components/Native/WatchButton.vue';
import ConfirmSheet from '@/Components/UI/ConfirmSheet.vue';
import EmptyState from '@/Components/UI/EmptyState.vue';
import AppCard from '@/Components/UI/AppCard.vue';
import PageHeader from '@/Components/UI/PageHeader.vue';
import SectionHeader from '@/Components/UI/SectionHeader.vue';
import PlanDesktopOverview from '@/Components/Plan/PlanDesktopOverview.vue';
import PlanTabHeader from '@/Components/Plan/PlanTabHeader.vue';
import TriWeek from '@/Components/Triathlon/TriWeek.vue';
import SessionDetailSheet from '@/Components/Plan/SessionDetailSheet.vue';
import MeetupSheet from '@/Components/Friends/MeetupSheet.vue';
import ShareSessionSheet from '@/Components/Share/ShareSessionSheet.vue';
import ShareIconButton from '@/Components/Share/ShareIconButton.vue';
import WeekAvailabilitySheet from '@/Components/Plan/WeekAvailabilitySheet.vue';
import StepProfile from '@/Components/UI/StepProfile.vue';
import GarminSendSheet from '@/Components/UI/GarminSendSheet.vue';
import SwipeRow from '@/Components/SwipeRow.vue';
import DragGhost from '@/Components/UI/DragGhost.vue';
import { useFinePointer } from '@/Composables/useFinePointer';
import { useDragToDay } from '@/Composables/useDragToDay';
import { completedActivityHref } from '@/Composables/useActivityLink';
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import { ref, computed, onMounted, onBeforeUnmount } from 'vue';
import { clock, fmtNum, pace as paceOf } from '@/Composables/useFormat';

import axios from 'axios';
import ZoneSpinner from '@/Components/Loader/ZoneSpinner.vue';
import FuelingCard from '@/Components/Nutrition/FuelingCard.vue';
import CoachThinking from '@/Components/Loader/CoachThinking.vue';

const coach   = computed(() => usePage().props.coach ?? null);
const flash   = computed(() => usePage().props.flash ?? {});
// Die Validator-Korrekturen sind Werkzeug für die Prompt-Arbeit, keine
// Information für den Athleten („tempo_run aus dem Gerüst fehlte“).
const isAdmin = computed(() => !!usePage().props.auth?.isAdmin);
// Freunde, Paket B: aus einer geplanten Laufeinheit einen gemeinsamen Lauf machen.
const friendsOn = computed(() => !!usePage().props.auth?.friends);
const meetupFor = ref(null);
/** Einheit teilen (Freunde, Crews, Story, Link) — jede außer Ruhetagen und Ausgelassenem. */
const shareFor = ref(null);
const shareable = (s) => s && s.id && s.type !== 'rest' && ['planned', 'completed', 'missed'].includes(s.status);
const coachName = computed(() => coach.value?.name ?? 'Dein Coach');


const props = defineProps({
    event:        Object,
    plan:         Object,   // { id, is_active, generated_at, context, actual_time_hours, ... }
    sessions:     Array,    // TrainingSession records from DB
    /** Eingeplante Einheiten ohne Plan, nur für die Wochenübersicht (`TrainingWeek`). */
    planlessSessions: { type: Array, default: () => [] },
    /** Summen der laufenden Woche aus `TrainingWeek` (nur beim aktiven Plan). */
    week:         { type: Object, default: null },
    /** Die Trainingspause mit ihren Tagen (`TrainingWeek::pause()`), oder null. */
    pause:        { type: Object, default: null },
    backyard:     { type: Object, default: null }, // { readiness, rhythm } for Backyard Ultra events
    planIsRolling: { type: Boolean, default: false }, // race beyond the rolling window → plan extends over time
    isPastEvent:  { type: Boolean, default: false },
    // Aenderungsverlauf: was jede Neuberechnung am Plan geaendert hat.
    revisions:    { type: Array, default: () => [] },
    // Gesetzt, wenn die Rennzeit soeben aus Strava uebernommen wurde.
    resultSource: { type: Object, default: null },
    /** Triathlon (T1): die laufende Woche in Stunden (`TriathlonWeek`). */
    triWeek:      { type: Object, default: null },
});

/** Ein Balken der Triathlon-Woche öffnet die Einheit wie die Liste. */
function openTriItem(id) {
    const s = overviewSessions.value.find(x => x.id === id);
    if (s) openDetail(s);
}

const revisionsOpen = ref(false);

const revisionTone = {
    added:   { dot: 'bg-success' },
    removed: { dot: 'bg-ink-3' },
    changed: { dot: 'bg-info' },
};

// ── State ─────────────────────────────────────────────────────────────────────
const currentPlan     = ref(props.plan);
const currentSessions = ref(props.sessions ?? []);
/** Für „Diese Woche“ und die Wochenbalken: Plan plus eingeplante Einheiten ohne Plan. */
const overviewSessions = computed(() => [...currentSessions.value, ...(props.planlessSessions ?? [])]
    .sort((a, b) => a.planned_date.localeCompare(b.planned_date) || (a.sort_order ?? 0) - (b.sort_order ?? 0)));
/** Eine Einheit ohne Plan öffnet ihr eigenes Sheet wie auf Heute. */
const planlessDetailId = ref(null);
function reloadAfterSheet() {
    router.reload({ only: ['sessions', 'planlessSessions', 'week', 'pause'], preserveScroll: true,
        onSuccess: (page) => { currentSessions.value = page.props.sessions ?? []; } });
}
const generating      = ref(props.event.plan_generating ?? false);
const buildProgress   = ref(null);
const errorMsg        = ref(props.event.plan_error ?? '');
const todayWellbeing  = ref(null);
const wellbeingLoaded = ref(false);

// Cancel plan modal
const cancelModal   = ref(false);
const cancelLoading = ref(false);

async function cancelPlan() {
    cancelLoading.value = true;
    try {
        await axios.post(route('events.plan.cancel', props.event.id));
        currentPlan.value = { ...currentPlan.value, is_active: false };
        cancelModal.value = false;
    } catch {
        errorMsg.value = 'Fehler beim Abbrechen des Plans.';
    } finally {
        cancelLoading.value = false;
    }
}

// Skip modal
const skipModal   = ref(false);
const skipSession = ref(null);
const skipReason  = ref('');
const skipLoading = ref(false);

// Der Tag am Gerät, nicht in UTC: zwischen Mitternacht und ein Uhr stand
// sonst der gestrige Tag als „Heute“ in der Liste.
const today = (() => { const d = new Date(); return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`; })();

// ── Load today's wellbeing ────────────────────────────────────────────────────
onMounted(async () => {
    try {
        const res = await axios.get(route('wellbeing.today'));
        todayWellbeing.value = res.data?.id ? res.data : null;
    } catch { /* no wellbeing today — that's fine */ }
    finally { wellbeingLoaded.value = true; }

    // Auto-open session detail modal when linked from dashboard (?open=SESSION_ID)
    const params = new URLSearchParams(window.location.search);
    const openId = params.get('open');
    if (openId) {
        const target = currentSessions.value.find(s => String(s.id) === openId);
        if (target && target.type !== 'rest') {
            openDetail(target);
        }
        // Clean up URL without triggering navigation
        const url = new URL(window.location.href);
        url.searchParams.delete('open');
        window.history.replaceState({}, '', url.toString());
    }
});

// ── Wellbeing banner for today's session ─────────────────────────────────────
const todaySession = computed(() =>
    currentSessions.value.find(s => s.planned_date === today && s.status === 'planned')
);

const wellbeingBanner = computed(() => {
    const w = todayWellbeing.value;
    if (!w || !todaySession.value) return null;

    if (w.is_sick || w.is_injured) {
        return {
            level: 'danger',
            icon: `<path stroke-linecap="round" stroke-linejoin="round" d="M12 9v3.75m0 3.75h.008v.008H12v-.008ZM11.03 3.3a1.12 1.12 0 0 1 1.94 0l8.26 14.3a1.12 1.12 0 0 1-.97 1.69H3.74a1.12 1.12 0 0 1-.97-1.69Z" />`,
            text: w.is_sick ? 'Du bist krank. Kein Training heute!' : 'Du bist verletzt. Kein Training heute!',
            tip: 'Überspringen und erholen ist jetzt das Wichtigste.',
            canAdjust: false,
        };
    }
    const energy   = w.energy_level ?? 10;
    const soreness = w.muscle_soreness ?? 0;
    const stress   = w.stress_level ?? 0;

    if (energy <= 3 || soreness >= 8) {
        return {
            level: 'warning',
            icon: `<path stroke-linecap="round" stroke-linejoin="round" d="M12 9v3.75m0 3.75h.008v.008H12v-.008ZM11.03 3.3a1.12 1.12 0 0 1 1.94 0l8.26 14.3a1.12 1.12 0 0 1-.97 1.69H3.74a1.12 1.12 0 0 1-.97-1.69Z" />`,
            text: energy <= 3 ? 'Sehr wenig Energie heute.' : 'Starker Muskelkater.',
            tip: `${coachName.value} kann die Einheit an deinen Zustand anpassen.`,
            canAdjust: true,
        };
    }
    if (stress >= 8) {
        return {
            level: 'warning',
            icon: `<path stroke-linecap="round" stroke-linejoin="round" d="M12 9v3.75m0 3.75h.008v.008H12v-.008ZM11.03 3.3a1.12 1.12 0 0 1 1.94 0l8.26 14.3a1.12 1.12 0 0 1-.97 1.69H3.74a1.12 1.12 0 0 1-.97-1.69Z" />`,
            text: 'Hoher Stress heute.',
            tip: 'Eine kürzere, ruhigere Einheit könnte helfen.',
            canAdjust: true,
        };
    }
    if (energy >= 8 && soreness <= 2) {
        return {
            level: 'good',
            icon: `<path stroke-linecap="round" stroke-linejoin="round" d="m4.5 12.75 6 6 9-13.5" />`,
            text: 'Top-Zustand! Perfekt für heute.',
            tip: null,
            canAdjust: false,
        };
    }
    return null;
});

// ── Generate plan ─────────────────────────────────────────────────────────────
let pollTimer = null;

/*
 * Ein NEUER Plan beginnt mit dem Interview — jedes Mal, samt der Frage nach
 * dem Startdatum. Das Interview schickt danach mit `?generate=1` hierher
 * zurück, und der Bau startet von selbst. „Plan aktualisieren" bei einem
 * laufenden Plan bleibt ein direkter Neubau.
 */
// ── Plan als Story teilen (Idee F, 10.11.2026) ───────────────────────────
// Dasselbe Story-Bild wie nach einer Bestzeit: im Browser gezeichnet, ohne Server.
const sharingPlan   = ref(false);
const sharePlanNote = ref(null);

async function sharePlan() {
    sharingPlan.value = true;
    sharePlanNote.value = null;
    try {
        const e = props.event;
        const target = e.target_time_formatted?.replace(/\s*Std\.?$/, '');
        const stats = [{ value: String(e.days_until), label: e.days_until === 1 ? 'Tag bis zum Start' : 'Tage bis zum Start' }];
        if (e.progress && !(e.progress.starts_in > 0)) stats.push({ value: `${e.progress.week}/${e.progress.weeks}`, label: 'Planwoche' });
        else if (e.progress?.weeks) stats.push({ value: String(e.progress.weeks), label: 'Wochen Plan' });
        if (prediction.value?.time && !props.backyard) stats.push({ value: prediction.value.time, label: 'Prognose' });

        const blob = await drawStory({
            photo: '/images/moments/rennen.jpg', focusX: 0.4,
            eyebrow: isOpenGoal.value ? `Block ${props.event.block_number ?? 1}` : 'Mein Weg zum Rennen',
            label: e.name,
            value: target || `${e.days_until} Tage`,
            stats: stats.slice(0, 3),
        });
        const how = await shareStory(blob, `zone3-plan-${e.event_date}.png`);
        if (how === 'downloaded') sharePlanNote.value = 'Bild gespeichert. Du findest es in deinen Downloads.';
    } catch {
        sharePlanNote.value = 'Das Bild konnte nicht erstellt werden.';
    } finally {
        sharingPlan.value = false;
    }
}

function startNewPlan() {
    router.visit(route('plan-interview.show', { event: props.event.id }));
}

/**
 * „Plan aktualisieren“ bei laufendem Plan schreibt nur die Tage neu, die
 * nicht mehr passen, und zeigt den Plan dabei weiter (`refreshing`). Passt
 * alles, sagt die Seite das, statt neu zu laden. Höchstens dreimal am Tag
 * mit Modellaufruf (`manual_left`, Server: ManualReplan).
 */
const refreshing = ref(false);
const infoMsg    = ref('');
const manualLeft = computed(() => currentPlan.value?.manual_left ?? null);
const refreshBlocked = computed(() => manualLeft.value === 0);

async function generatePlan() {
    if (currentPlan.value?.is_active && refreshBlocked.value) {
        errorMsg.value = 'Du hast deinen Plan heute schon dreimal neu berechnen lassen. Morgen wieder möglich.';
        return;
    }
    const refresh = !!currentPlan.value?.is_active;
    if (refresh) refreshing.value = true; else generating.value = true;
    buildProgress.value = null;
    errorMsg.value   = '';
    infoMsg.value    = '';
    try {
        await axios.post(route('events.plan.generate', props.event.id));
        pollGenerateStatus();
    } catch (e) {
        generating.value = false;
        refreshing.value = false;
        if (e?.response?.data?.limit && currentPlan.value) {
            currentPlan.value = { ...currentPlan.value, manual_left: 0 };
        }
        errorMsg.value = e?.response?.data?.error ?? 'Fehler beim Starten der Plan-Erstellung.';
    }
}

// Plan generation runs asynchronously in a queue job (so it never blocks the
// single-threaded web server). Poll the status until it's ready or fails.
function pollGenerateStatus() {
    const startedAt = Date.now();
    clearInterval(pollTimer);
    pollTimer = setInterval(async () => {
        // Hard stop after 6 minutes so the spinner never hangs forever
        if (Date.now() - startedAt > 6 * 60 * 1000) {
            clearInterval(pollTimer);
            generating.value = false;
            refreshing.value = false;
            errorMsg.value = 'Zeitüberschreitung bei der Plan-Erstellung. Bitte versuche es erneut.';
            return;
        }
        try {
            const { data } = await axios.get(route('events.plan.generate-status', props.event.id));
            if (data.progress) buildProgress.value = data.progress;
            if (data.status === 'ready') {
                clearInterval(pollTimer);
                if (data.outcome === 'unchanged') {
                    refreshing.value = false;
                    generating.value = false;
                    infoMsg.value = 'Dein Plan passt schon. Es musste nichts neu berechnet werden.';
                    return;
                }
                // Reload so the new plan, sessions and readiness card render fresh
                window.location.reload();
            } else if (data.status === 'failed') {
                clearInterval(pollTimer);
                generating.value = false;
                refreshing.value = false;
                errorMsg.value = data.error ?? 'Plan konnte nicht erstellt werden. Bitte versuche es erneut.';
            }
            // status === 'generating' → keep polling
        } catch (e) {
            // transient network error → keep polling until the timeout guard fires
        }
    }, 2500);
}

// ── Complete session ──────────────────────────────────────────────────────────
const completingId = ref(null);
async function completeSession(session) {
    completingId.value = session.id;
    try {
        const res = await axios.patch(route('training-sessions.complete', session.id));
        updateSessionInList(res.data.session);
        // Reflect in the open detail modal (manual completion from there)
        if (detailSession.value?.id === session.id) detailSession.value = res.data.session;
    } catch (e) {
        errorMsg.value = 'Fehler beim Speichern.';
    } finally {
        completingId.value = null;
    }
}

// ── Skip session ──────────────────────────────────────────────────────────────
function openSkipModal(session, preReason = '') {
    skipSession.value = session;
    skipReason.value  = preReason;
    skipModal.value   = true;
}

async function confirmSkip() {
    if (!skipSession.value) return;
    skipLoading.value = true;
    try {
        const res = await axios.patch(route('training-sessions.skip', skipSession.value.id), {
            reason: skipReason.value,
        });
        updateSessionInList(res.data.session);
        skipModal.value = false;
    } catch {
        errorMsg.value = 'Fehler beim Überspringen.';
    } finally {
        skipLoading.value = false;
    }
}

// ── AI adjust session ─────────────────────────────────────────────────────────
function updateSessionInList(updated) {
    const idx = currentSessions.value.findIndex(s => s.id === updated.id);
    if (idx !== -1) currentSessions.value[idx] = updated;
}

// ── Type config ───────────────────────────────────────────────────────────────
// Typ-Tabelle liegt in useSessionTypes — Dashboard und Plan teilen sie sich.
const typeOf = (t) => sessionType(t);

/** Die drei großen Zahlen der Karte — dieselbe Auswahl wie SessionCard. */
function cardMetrics(s) {
    const out = [];
    if (s.distance_km)  out.push({ label: 'Distanz', value: String(s.distance_km).replace('.', ','), unit: 'km' });
    if (s.duration_min) out.push({ label: 'Dauer',   value: String(s.duration_min), unit: 'min' });
    const pace = paceValue(s.pace_target);
    if (pace)           out.push({ label: 'Pace',    value: pace, unit: '/km' });
    if (s.zone && out.length < 3) out.push({ label: 'Zone', value: String(s.zone), unit: null });
    return out.slice(0, 3);
}

// ── Tage und Wochen der Liste ─────────────────────────────────────────────────
const PHASE_LABELS = { base: 'Grundlage', build: 'Aufbau', peak: 'Spitze', taper: 'Taper', race_week: 'Rennwoche', past: 'Vorbei' };
const PHASE_COLORS = { base: 'bg-success', build: 'bg-accent', peak: 'bg-warn', taper: 'bg-info', race_week: 'bg-danger' };

const dayShort = (d) => new Date(d + 'T00:00:00').toLocaleDateString('de-DE', { weekday: 'short' }).replace('.', '');
const dayNum   = (d) => new Date(d + 'T00:00:00').getDate();

/** Rechts in der Zeile: die Strecke, sonst die Dauer. */
function rowPrimary(s) {
    const swim = swimSummary(s.steps);
    if (swim?.meters) return `${fmtNum(swim.meters, 0)} m`;
    if (s.distance_km) return `${fmtNum(s.distance_km)} km`;
    if (s.duration_min) return `${s.duration_min} min`;
    return '';
}
function rowSecondary(s) {
    if (swimSummary(s.steps)?.meters) return s.duration_min ? `${s.duration_min} min` : '';
    if (s.distance_km && s.duration_min) {
        return s.duration_min >= 90 ? `${Math.floor(s.duration_min / 60)}:${String(s.duration_min % 60).padStart(2, '0')} h` : `${s.duration_min} min`;
    }
    return paceValue(s.pace_target) ?? '';
}

/** Montag der Woche als YYYY-MM-DD. */
function mondayOf(d) {
    const x = new Date(d + 'T00:00:00');
    x.setDate(x.getDate() - ((x.getDay() + 6) % 7));
    return `${x.getFullYear()}-${String(x.getMonth() + 1).padStart(2, '0')}-${String(x.getDate()).padStart(2, '0')}`;
}

/**
 * Die Einheiten nach Wochen, mit Wochensumme. Die Summe zählt die ganze
 * Woche des Plans (auch die schon vergangenen Tage), die Liste zeigt wie
 * bisher ab heute.
 */
const sessionWeeks = computed(() => {
    const thisMonday = mondayOf(today);
    const weeks = new Map();

    visibleSessions.value.forEach((s) => {
        const key = mondayOf(s.planned_date);
        if (!weeks.has(key)) weeks.set(key, []);
        weeks.get(key).push(s);
    });

    return [...weeks.entries()].map(([key, sessions]) => {
        // Geplant ist der Sollwert, über dieselben Einheiten wie die
        // Wochenbalken (Plan und eingeplante ohne Plan). Die laufende Woche
        // kommt fertig vom Server — dieselben Zahlen wie auf Heute.
        const all = overviewSessions.value.filter((s) => mondayOf(s.planned_date) === key && s.status !== 'skipped' && isRunSession(s));
        const current = props.week?.monday === key ? props.week : null;
        const planned = current ? current.planned_km : plannedRunKm(all);
        const done = current ? current.run_km : all.filter((s) => s.status === 'completed').reduce((t, s) => t + (s.distance_km || 0), 0);
        const from = new Date(key + 'T00:00:00');
        const title = props.isPastEvent
            ? `Woche ab ${from.toLocaleDateString('de-DE', { day: 'numeric', month: 'short' })}`
            : key === thisMonday ? 'Diese Woche'
            : `Ab ${dayShort(key)}, ${from.toLocaleDateString('de-DE', { day: 'numeric', month: 'short' })}`;

        return {
            key,
            title,
            // In der laufenden Woche immer „gelaufen von geplant“, auch bei null.
            summary: !planned ? '' : (current || done > 0) ? `${fmtNum(done)} von ${fmtNum(planned)} km` : `${fmtNum(planned)} km`,
            beforeStart: beforeStartLine(key),
            sessions,
        };
    });
});

/**
 * „Mo bis Do: vor dem Planstart“ — in der Woche, in der der Plan beginnt,
 * für die Tage davor. Nur solange der Planstart nicht vorbei ist: danach
 * zeigt die Liste ohnehin erst ab heute.
 */
function beforeStartLine(monday) {
    const began = props.event.plan_began;
    if (!began || props.isPastEvent || began < today || mondayOf(began) !== monday || began === monday) return null;
    const last = new Date(began + 'T00:00:00');
    last.setDate(last.getDate() - 1);
    const lastKey = `${last.getFullYear()}-${String(last.getMonth() + 1).padStart(2, '0')}-${String(last.getDate()).padStart(2, '0')}`;
    return lastKey === monday ? 'Mo: vor dem Planstart' : `Mo bis ${dayShort(lastKey)}: vor dem Planstart`;
}

const headerEyebrow = computed(() => {
    const parts = [props.event.distance_label,
        new Date(props.event.event_date + 'T00:00:00').toLocaleDateString('de-DE', { day: 'numeric', month: 'long', year: 'numeric' })];
    if (props.event.plan_start_label) parts.push(`Plan ab ${props.event.plan_start_label}`);
    return parts.filter(Boolean).join(' · ');
});

/** Aus den Details in ein anderes Sheet: zwei offene Sheets übereinander gehen nicht. */
function switchFromDetail(action) {
    const s = detailSession.value;
    detailSession.value = null;
    if (s) action(s);
}

/**
 * Der geplante Zustand einer Einheit — er steht im Schnappschuss, weil der
 * Strava-Import distance_km, duration_min und pace_target mit den echten
 * Werten ueberschreibt.
 */
function plannedSummary(session) {
    const p = session.planned_snapshot;
    if (!p) return '';

    const bits = [];
    if (p.distance_km)  bits.push(`${p.distance_km} km`);
    if (p.duration_min) bits.push(`${p.duration_min} min`);
    const pace = paceWithUnit(p.pace_target);
    if (pace) bits.push(pace);

    return bits.join(' · ');
}

/** Nur zeigen, wenn der Plan tatsaechlich etwas anderes sagte. */
function plannedDiffers(session) {
    const p = session.planned_snapshot;
    if (!p || session.was_unplanned || session.status !== 'completed') return false;

    return (p.distance_km  && p.distance_km  !== session.distance_km)
        || (p.duration_min && p.duration_min !== session.duration_min);
}

// Strength / core / mobility sessions carry an "exercises" list instead of a run
// structure — they get a different detail view (no run steps, no Garmin export).
const STRENGTH_TYPES = ['strength', 'core', 'mobility'];
const isStrengthType = (t) => STRENGTH_TYPES.includes(t);

// Kraft: Übungen getauscht oder geführtes Training fertig (01.12.2026).
const strengthRef = ref(null);
function onStrengthUpdated(updated) {
    updateSessionInList(updated);
    if (detailSession.value?.id === updated.id) detailSession.value = { ...detailSession.value, ...updated };
}


function formatDate(dateStr) {
    const d = new Date(dateStr + 'T00:00:00');
    return d.toLocaleDateString('de-DE', { weekday: 'long', day: '2-digit', month: 'short' });
}
const isToday  = (d) => d === today;

// A session can be skipped (swipe → "Kein Training") only while planned and not the race day.
const canSkip = (s) => !s.planless && s.status === 'planned' && s.planned_date !== props.event.event_date;

// Verschieben (lange druecken + ziehen) und Loeschen (wischen) — dieselbe
// Regel wie SessionScheduleService::canChange(): geplant, kein Ruhetag, kein Rennen.
const canChange = (s) => !s.planless && s.status === 'planned' && !['rest', 'race_prep'].includes(s.type) && s.planned_date >= today;

function reloadSessions() {
    router.reload({
        only: ['sessions'],
        preserveScroll: true,
        onSuccess: (page) => { currentSessions.value = page.props.sessions ?? []; },
    });
}

const { drag, start: startDrag } = useDragToDay(async (session, date) => {
    try {
        await axios.patch(route('training-sessions.move', session.id), { date });
        reloadSessions();
    } catch (e) {
        errorMsg.value = e?.response?.data?.error ?? 'Verschieben hat nicht geklappt.';
    }
});

// Am Desktop gibt es kein Wischen; dort steht „Löschen“ als Knopf in der
// Karte, und ein Klick allein soll keine Einheit kosten.
const finePointer = useFinePointer();

async function deleteSession(session, ask = false) {
    if (ask && !window.confirm(`„${session.title}“ löschen?`)) return;
    try {
        await axios.delete(route('training-sessions.destroy', session.id));
        reloadSessions();
    } catch (e) {
        errorMsg.value = e?.response?.data?.error ?? 'Löschen hat nicht geklappt.';
    }
}

// Past events: show all sessions as history; future: only today + forward
/** Liegt die Einheit an einem Tag der Trainingspause? Dann heißt sie „Pause“, nicht „Ausgelassen“ oder „Ruhetag“. */
const pauseDays = computed(() => new Set(props.pause?.days ?? []));
const inPause = (s) => pauseDays.value.has(s.planned_date) && (s.status === 'skipped' || s.type === 'rest');
const pauseLabel = computed(() => props.pause?.label ?? 'Pause');

// Seit Dezember 2026 stehen auch die eingeplanten Einheiten ohne Plan in der
// Liste: am Telefon gibt es die Kacheln „Diese Woche“ nicht mehr, in denen
// sie vorher allein standen. Sie öffnen ihr eigenes Sheet; Wischen und
// Ziehen gibt es für sie hier nicht (`canSkip`, `canChange`).
const visibleSessions = computed(() =>
    props.isPastEvent
        ? currentSessions.value
        : overviewSessions.value.filter(s => s.planned_date >= today)
);

/** Der aktive Plan ist die Wurzel des Plan-Tabs: Kopf mit „Woche | Monat“. */
const isPlanTab = computed(() => !!currentPlan.value?.is_active && !props.isPastEvent);

// „Spätere Wochen“: Urlaub oder volle Wochen vorab eintragen (seit 08.12.2026).
const laterWeeksOpen = ref(false);
const adjustedWeeks  = ref(props.plan?.adjusted_weeks ?? []);
const laterWeeksHint = computed(() => {
    const n = adjustedWeeks.value.length;
    if (!n) return null;
    return n === 1 ? '1 Woche schon angepasst' : `${n} Wochen schon angepasst`;
});
/** Welche Woche das Blatt zeigt (null = die nächste). */
const laterWeeksStart = ref(null);
function openLaterWeeks(week = null) {
    laterWeeksStart.value = week;
    laterWeeksOpen.value  = true;
}
/**
 * Die erste Woche, die der Plan noch nicht kennt: der Montag nach der
 * letzten Planeinheit, frühestens der nächste Montag. Liegt sie hinter dem
 * Rennen, gibt es nichts mehr einzutragen (null). Jan, 08.12.2026: die Zeile
 * ganz unten ging unter, also steht der Hinweis dort, wo der Plan aufhört.
 */
const laterFrom = computed(() => {
    if (!isPlanTab.value) return null;
    const plus7 = (d) => { const x = new Date(d + 'T12:00:00'); x.setDate(x.getDate() + 7);
        return `${x.getFullYear()}-${String(x.getMonth() + 1).padStart(2, '0')}-${String(x.getDate()).padStart(2, '0')}`; };
    const last = currentSessions.value.reduce((m, s) => (s.planned_date > m ? s.planned_date : m), today);
    const afterPlan  = plus7(mondayOf(last));
    const nextMonday = plus7(mondayOf(today));
    const from = afterPlan > nextMonday ? afterPlan : nextMonday;
    if (props.event.goal_type !== 'open' && props.event.event_date && from > props.event.event_date) return null;
    return from;
});
const laterFromLabel = computed(() => laterFrom.value
    ? new Date(laterFrom.value + 'T12:00:00').toLocaleDateString('de-DE', { weekday: 'short', day: 'numeric', month: 'short' }).replace(/^(\p{L}+)\./u, '$1')
    : null);

/** Die Karte unter dem Schalter klappt auf: Countdown, Prognosetext, Teilen. */
const summaryOpen = ref(false);
const targetShort = computed(() => props.event.target_time_formatted?.replace(/\s*Std\.?$/, '') ?? null);

// ── Race result state ─────────────────────────────────────────────────────────
const resultHours   = ref(props.plan?.actual_time_hours   ?? null);
const resultMinutes = ref(props.plan?.actual_time_minutes ?? null);
const resultRating  = ref(props.plan?.overall_rating      ?? 0);
const resultNotes   = ref(props.plan?.result_notes        ?? '');
const resultSaving  = ref(false);
const resultSaved   = ref(false);

// Compare target vs actual (both in total minutes)
const goalAchieved = computed(() => {
    if (resultHours.value === null && resultMinutes.value === null) return null;
    const targetMin = (props.event.target_time_hours ?? 0) * 60 + (props.event.target_time_minutes ?? 0);
    const actualMin = (resultHours.value ?? 0) * 60 + (resultMinutes.value ?? 0);
    if (!targetMin || !actualMin) return null;
    return actualMin <= targetMin;
});

const goalDeltaText = computed(() => {
    if (goalAchieved.value === null) return null;
    const targetMin = (props.event.target_time_hours ?? 0) * 60 + (props.event.target_time_minutes ?? 0);
    const actualMin = (resultHours.value ?? 0) * 60 + (resultMinutes.value ?? 0);
    const delta = Math.abs(actualMin - targetMin);
    const h = Math.floor(delta / 60), m = delta % 60;
    const fmt = h > 0 ? `${h}:${String(m).padStart(2,'0')} Std` : `${m} Min`;
    return goalAchieved.value ? `${fmt} schneller als Ziel` : `${fmt} langsamer als Ziel`;
});

async function saveResult() {
    resultSaving.value = true;
    resultSaved.value  = false;
    try {
        await axios.patch(route('events.plan.result', props.event.id), {
            actual_time_hours:   resultHours.value,
            actual_time_minutes: resultMinutes.value,
            overall_rating:      resultRating.value || null,
            result_notes:        resultNotes.value  || null,
        });
        resultSaved.value = true;
        setTimeout(() => resultSaved.value = false, 3000);
    } finally {
        resultSaving.value = false;
    }
}

// ── Renntag-Strategie + Post-Race-Analyse ─────────────────────────────────────
const raceStrategy        = ref(null);   // { pace, splits[], strategy_text }
const raceStrategyLoading = ref(false);
// „Dein Plan wird angepasst“: solange der Server neu rechnet, fragt die Seite
// alle 10 s nach und zeigt danach den neuen Plan. Höchstens 20 Minuten, so
// lange hält der Server die Anzeige auch selbst (RegeneratePlanJob::isUpdating()).
let updatingTimer = null;
let updatingPolls = 0;
function pollPlanUpdate() {
    clearTimeout(updatingTimer);
    if (!currentPlan.value?.updating || updatingPolls >= 120) return;
    updatingTimer = setTimeout(() => {
        updatingPolls++;
        router.reload({
            only: ['plan', 'sessions', 'planlessSessions', 'week', 'pause'],
            preserveScroll: true,
            onSuccess: (page) => {
                currentPlan.value = page.props.plan;
                currentSessions.value = page.props.sessions ?? [];
                pollPlanUpdate();
            },
        });
    }, 10_000);
}
onBeforeUnmount(() => clearTimeout(updatingTimer));

/**
 * Eine Woche, die schon im Plan stand, rechnet der Server sofort neu: dann
 * zeigt die Seite „Dein Plan wird angepasst“ und lädt nach, bis er fertig ist.
 */
function onLaterWeekSaved(e) {
    adjustedWeeks.value = e.adjusted;
    if (!e.replanning || !currentPlan.value) return;
    currentPlan.value = { ...currentPlan.value, updating: true };
    updatingPolls = 0;
    pollPlanUpdate();
}

const raceAnalysis        = ref(null);   // { found, analysis_text, actual_time }
const raceAnalysisLoading = ref(false);

onMounted(() => {
    pollPlanUpdate();
    // Resume polling if a plan generation is already running (e.g. started on another device).
    if (props.event.plan_generating) {
        pollGenerateStatus();
    } else if (new URLSearchParams(window.location.search).get('generate') === '1') {
        // Aus dem Interview: den Parameter sofort entfernen, sonst baute ein
        // Neuladen der Seite den Plan ein zweites Mal.
        window.history.replaceState({}, '', window.location.pathname);
        if (!currentPlan.value?.is_active && !props.isPastEvent) generatePlan();
    }
    // Race-day strategy: auto-loaded in the race week (next ~10 days).
    if (!props.isPastEvent && props.event.days_until >= 0 && props.event.days_until <= 10) {
        raceStrategyLoading.value = true;
        // GET liest (Pacing, gespeicherter Text); fehlt der Text, schreibt ihn der POST.
        axios.get(route('events.plan.strategy', props.event.id))
            .then(({ data }) => data.pending ? axios.post(route('events.plan.strategy.generate', props.event.id)).then((r) => r.data) : data)
            .then((data) => { if (data.available) raceStrategy.value = data; })
            .catch(() => {})
            .finally(() => { raceStrategyLoading.value = false; });
    }
    // Post-race analysis: auto-loaded once the event is in the past.
    if (props.isPastEvent && props.plan) {
        raceAnalysisLoading.value = true;
        axios.get(route('events.plan.analysis', props.event.id))
            .then(({ data }) => data.pending ? axios.post(route('events.plan.analysis.generate', props.event.id)).then((r) => r.data) : data)
            .then((data) => { raceAnalysis.value = data; })
            .catch(() => {})
            .finally(() => { raceAnalysisLoading.value = false; });
    }
});


const skipReasons = ['Keine Zeit', 'Krank', 'Verletzt', 'Erschöpft', 'Sonstiges'];

// ── Session detail modal ──────────────────────────────────────────────────────
const detailSession      = ref(null);

// Radeinheit: Watt, wenn die FTP bekannt ist, sonst der Anteil der FTP.
// Schwimmen: das Tempo je 100 m steht an derselben Stelle wie Watt und Pace.
const stepPower = (step) => (step.pace_100m ? `${step.pace_100m} /100 m` : null) ?? step.watts
    ?? (step.power_low != null ? `${Math.round(step.power_low * 100)}–${Math.round(step.power_high * 100)} % FTP` : null);

const aiSteps        = ref(null);
const stepsLoading   = ref(false);
const stepsError     = ref('');
// Fester Termin: den Ablauf gibt der Laufclub vor, Zone3 baut keinen.
const stepsNote      = ref('');
const stepsCache     = {};

// ── Rating ───────────────────────────────────────────────────────────────────
const ratingValue  = ref(0);
const effortValue  = ref(0);
const feelingNotes = ref('');
const ratingSaving = ref(false);
const ratingSaved  = ref(false);

// ── Coach review feedback ─────────────────────────────────────────────────────
const reviewFeedbackText   = ref('');
const reviewFeedbackSaving = ref(false);

async function submitReviewFeedback(answer) {
    if (!detailSession.value || reviewFeedbackSaving.value) return;
    const value = (answer ?? reviewFeedbackText.value ?? '').trim();
    if (!value) return;
    reviewFeedbackSaving.value = true;
    try {
        const { data } = await axios.patch(
            route('training-sessions.review-feedback', detailSession.value.id),
            { feedback: value },
        );
        updateSessionInList(data.session);
        detailSession.value = data.session;
        reviewFeedbackText.value = '';
    } catch {
        errorMsg.value = 'Antwort konnte nicht gespeichert werden.';
    } finally {
        reviewFeedbackSaving.value = false;
    }
}

// Garmin Connect sheet
const garminModal    = ref(false);
const garminSending  = ref(false);
const garminSuccess  = ref(false);
const garminError    = ref('');

const garminConnected = computed(() => !!usePage().props.auth.garminConnected);
const garminSync = computed(() => !!usePage().props.auth.garminSync);
// COROS: nur heute und morgen (CorosWorkoutSync::DAYS_AHEAD).
const corosSync = computed(() => !!usePage().props.auth.corosSync);
// Der Abgleich hält heute und die sechs Tage danach auf der Uhr (GarminWorkoutSync::DAYS_AHEAD).
const detailOnCorosSoon = computed(() => {
    const d = detailSession.value?.planned_date;
    if (!d) return false;
    const limit = new Date();
    limit.setDate(limit.getDate() + 1);
    return d >= today && d <= limit.toISOString().slice(0, 10);
});
const detailOnWatchSoon = computed(() => {
    const d = detailSession.value?.planned_date;
    if (!d) return false;
    const limit = new Date();
    limit.setDate(limit.getDate() + 6);
    return d >= today && d <= limit.toISOString().slice(0, 10);
});

function openGarminModal() {
    garminModal.value    = true;
    garminError.value    = '';
    garminSuccess.value  = false;
}

async function sendToGarminConnect() {
    if (!detailSession.value) return;
    garminSending.value = true;
    garminError.value   = '';
    garminSuccess.value = false;
    try {
        await axios.post(route('training-sessions.send-to-garmin', detailSession.value.id));
        garminSuccess.value = true;
        setTimeout(() => { garminModal.value = false; garminSuccess.value = false; }, 2500);
    } catch (e) {
        garminError.value = e.response?.data?.error || 'Verbindung fehlgeschlagen';
    } finally {
        garminSending.value = false;
    }
}

async function saveRating() {
    if (!detailSession.value) return;
    ratingSaving.value = true;
    ratingSaved.value  = false;
    try {
        const { data } = await axios.patch(route('training-sessions.rate', detailSession.value.id), {
            rating:           ratingValue.value  || null,
            effort_perceived: effortValue.value  || null,
            feeling_notes:    feelingNotes.value || null,
        });
        updateSessionInList(data.session);
        detailSession.value = data.session;
        ratingSaved.value = true;
        setTimeout(() => ratingSaved.value = false, 2500);
    } finally {
        ratingSaving.value = false;
    }
}

const isRaceSession = computed(() => {
    const s = detailSession.value;
    if (!s) return false;
    return s.type === 'race' || s.planned_date === props.event.event_date;
});

const detailIsStrength = computed(() => isStrengthType(detailSession.value?.type));
// Schwimmen (Paket 4): Meter und Tempo je 100 m aus den Abschnitten, nur geplant.
// Schwimmen geht nur als eigenes Workout und nur auf Garmin (Paket 4).
const detailIsSwim = computed(() => detailSession.value?.sport_type === 'Swim');
const detailSwim = computed(() => (detailSession.value?.status !== 'completed' ? swimSummary(aiSteps.value) : null));

/** Oben groß: die Pace des Hauptteils, sonst die schnellste aus pace_target. */
const detailPace = computed(() => {
    const s = detailSession.value;
    if (!s) return null;
    if (s.status !== 'completed') {
        // Der Abschnitt mit der höchsten Zone: beim langen Lauf mit Renntempo
        // ist das das Renntempo, nicht der lockere Anfang.
        const work = (aiSteps.value ?? [])
            .filter((x) => x.type === 'work' && paceValue(x.pace_target))
            .sort((a, b) => (Number(b.zone) || 0) - (Number(a.zone) || 0))[0];
        if (work) return paceValue(work.pace_target);
    }
    return paceValue(s.pace_target);
});

async function openDetail(session) {
    // Der Laufclub vor dem Planstart hat keine Details: den Ablauf gibt der Termin vor.
    if (session.type === 'rest' || session.status === 'appointment') return;
    // Auch eine verpasste Planeinheit: das Sheet kennt „Nachholen“.
    if ((session.planless && session.status !== 'completed') || isMissed(session)) {
        planlessDetailId.value = session.id;
        return;
    }

    // Erledigt mit Aktivität: eine Detailseite für alles, die der Aktivität.
    const done = completedActivityHref(session, `/events/${props.event.id}/plan`);
    if (done) {
        router.visit(done);
        return;
    }
    detailSession.value   = session;
    aiSteps.value         = null;
    stepsError.value      = '';
    stepsNote.value       = '';
    ratingValue.value     = session.rating          || 0;
    effortValue.value     = session.effort_perceived || 0;
    feelingNotes.value    = session.feeling_notes    || '';
    ratingSaved.value     = false;
    reviewFeedbackText.value = '';

    // Completed sessions show the real Strava splits instead of the planned
    // structure — skip all AI generation for them.
    if (session.status === 'completed') return;

    // Load workout steps (not for race_prep or strength/core/mobility — those
    // have their own exercise list, not a run structure).
    if (session.type !== 'race_prep' && !isStrengthType(session.type)) {
        if (stepsCache[session.id]) {
            applySteps(session, stepsCache[session.id]);
        } else {
            stepsLoading.value = true;
            try {
                const { data } = await axios.get(route('training-sessions.steps', session.id));
                stepsCache[session.id] = data;
                applySteps(session, data);
            } catch {
                stepsError.value = '';
            } finally {
                stepsLoading.value = false;
            }
        }
    }
}

/**
 * Die Struktur und was der Server daraus abgeleitet hat. Distanz und Dauer
 * kommen mit, damit Liste und Details dieselbe Zahl zeigen — vorher rechnete
 * nur die Detailansicht aus den Abschnitten nach (10,7 km in der Liste,
 * 12 km im Detail).
 */
function applySteps(session, data) {
    aiSteps.value = 'steps' in data ? data.steps : data;
    stepsNote.value = data.note ?? '';

    const fields = {};
    // Ein früher gebauter Ablauf am festen Termin verschwindet auch von der Karte.
    if (data.note) fields.steps = null;
    for (const key of ['description', 'distance_km', 'duration_min']) {
        if (data[key] != null) fields[key] = data[key];
    }

    if (detailSession.value?.id === session.id) Object.assign(detailSession.value, fields);
    const s = currentSessions.value?.find(x => x.id === session.id);
    if (s) Object.assign(s, fields);
}

// ── Workout Picker ────────────────────────────────────────────────────────────
const workoutPickerModal    = ref(false);
const workoutPickerSession  = ref(null);
const workoutLibrary        = ref([]);
const workoutLibraryLoaded  = ref(false);
const workoutLibraryLoading = ref(false);
const workoutPickerSelected = ref(null);
const workoutApplying       = ref(false);
const workoutPickerError    = ref('');

async function openWorkoutPicker(session) {
    workoutPickerSession.value  = session;
    workoutPickerSelected.value = null;
    workoutPickerError.value    = '';
    workoutPickerModal.value    = true;

    if (!workoutLibraryLoaded.value) {
        workoutLibraryLoading.value = true;
        try {
            const { data } = await axios.get(route('workouts.list'));
            workoutLibrary.value       = data.workouts ?? [];
            workoutLibraryLoaded.value = true;
        } catch {
            workoutPickerError.value = 'Workouts konnten nicht geladen werden.';
        } finally {
            workoutLibraryLoading.value = false;
        }
    }
}

async function applyWorkout() {
    if (!workoutPickerSession.value || !workoutPickerSelected.value) return;
    workoutApplying.value    = true;
    workoutPickerError.value = '';
    try {
        // Die Liste merkt sich die ID, nicht das Workout. Hier stand
        // `.value.id` — das war undefined, der Server lehnte jede Anfrage
        // mit 422 ab, und kein eigenes Workout liess sich je einsetzen.
        await axios.patch(
            route('training-sessions.apply-workout', workoutPickerSession.value.id),
            { workout_id: workoutPickerSelected.value }
        );
        // Neu laden statt die Antwort einsetzen: die Planseite braucht Felder
        // (Abschnitte, Apple-Watch-Link, Schloss), die die Antwort nicht hat,
        // und die alten Abschnitte im Cache gehoeren zur alten Einheit.
        delete stepsCache[workoutPickerSession.value.id];
        reloadSessions();
        workoutPickerModal.value = false;
    } catch (e) {
        workoutPickerError.value = e?.response?.data?.error ?? e?.response?.data?.message ?? 'Fehler beim Anwenden.';
    } finally {
        workoutApplying.value = false;
    }
}

const workoutTypeLabel = {
    easy_run:          'Lockerer Lauf',
    tempo_run:         'Tempolauf',
    interval:          'Intervall',
    long_run:          'Langer Lauf',
    progressive_run:   'Progressiver Lauf',
    test_run:          'Testlauf',
    back_to_back_long: 'Back-to-Back',
    time_on_feet:      'Time on Feet',
    yard_simulation:   'Yard-Simulation',
    night_run:         'Nachtlauf',
    strength:          'Kraft',
    core:              'Core',
    mobility:          'Mobility',
};

// ── Race Prediction ───────────────────────────────────────────────────────────
// Plan ohne Rennen (10.11.2026): Block statt Renntag, Prognose für den Test.
const isOpenGoal = computed(() => props.event?.goal_type === 'open');

const prediction = computed(() => {
    const p = currentPlan.value;
    if (!p || !p.predicted_finish_time) return null;
    return {
        time:   p.predicted_finish_time,
        pace:   p.predicted_pace,
        delta:  p.prediction_target_delta_sec,
        text:   p.prediction_text,
        source: p.prediction_source ?? 'threshold',
    };
});

const predictionDeltaText = computed(() => {
    if (!prediction.value || prediction.value.delta === null || prediction.value.delta === undefined) return null;
    const abs = Math.abs(prediction.value.delta);
    const h = Math.floor(abs / 3600);
    const m = Math.floor((abs % 3600) / 60);
    const s = abs % 60;
    const fmt = h > 0
        ? `${h}:${String(m).padStart(2,'0')}:${String(s).padStart(2,'0')}`
        : `${m}:${String(s).padStart(2,'0')}`;
    return prediction.value.delta >= 0
        ? { label: `Prognose ${fmt} schneller`, positive: true }
        : { label: `Prognose ${fmt} langsamer`, positive: false };
});

const secToPaceStr = (sec) => paceOf(sec) ?? '–';

// Abschnittsfarben wie auf der Karte: Ein- und Auslaufen grün, Pause grau,
// die Belastung in der Farbe ihrer Zone (wie bei den Runden einer Aktivität),
// sonst in der Farbe der Einheit.
const stepBarColor = computed(() => ({
    warmup:   'bg-success',
    work:     detailSession.value ? typeOf(detailSession.value.type).dot : 'bg-accent',
    rest:     'bg-ink-3',
    cooldown: 'bg-success',
}));
const stepLabel = { warmup: 'Aufwärmen', work: 'Hauptteil', rest: 'Pause', cooldown: 'Auslaufen' };
const stepColor = (s) => (s.type === 'work' && ZONE_BAR[Number(s.zone)]) || stepBarColor.value[s.type] || 'bg-accent';

// Bar height % by step type (bars grow from bottom)

// Expand steps for bar chart — work+rest pairs are interleaved per repetition
const stepsWithReps = computed(() => unfoldSteps(aiSteps.value ?? []));

const totalStepDuration = computed(() =>
    stepsWithReps.value.reduce((sum, s) => sum + (s.duration_min || 0), 0)
);

/**
 * Balkenbreite in Prozent. Ohne Schwellenpace tragen Streckenabschnitte
 * keine geschaetzte Dauer — dann waere die Summe 0 und jede Breite NaN.
 * In dem Fall bekommt jeder Abschnitt denselben Anteil.
 */
function stepWidthPct(step) {
    if (!totalStepDuration.value) {
        return (100 / stepsWithReps.value.length).toFixed(1);
    }

    return ((step.duration_min || 0) / totalStepDuration.value * 100).toFixed(1);
}

// Grouped steps for list display (collapse repetitions)
const groupedSteps = computed(() => {
    if (!aiSteps.value) return [];
    const result = [];
    let i = 0;
    while (i < aiSteps.value.length) {
        const s = aiSteps.value[i];
        if (s.type === 'work' && s.repetitions && s.repetitions > 1) {
            // Look ahead for matching rest step
            const rest = aiSteps.value[i + 1]?.type === 'rest' ? aiSteps.value[i + 1] : null;
            result.push({ ...s, pairedRest: rest, isGroup: true });
            if (rest) i += 2;
            else i++;
        } else {
            result.push({ ...s, isGroup: false });
            i++;
        }
    }
    return result;
});

// ── Splits (real laps from the matched Strava activity, completed sessions) ─────
const isCompletedSession = computed(() => detailSession.value?.status === 'completed');

const detailLaps = computed(() => {
    const laps = detailSession.value?.laps;
    return Array.isArray(laps) && laps.length > 1 ? laps : [];
});

const totalLapTime = computed(() =>
    detailLaps.value.reduce((s, l) => s + (l.moving_time || l.elapsed_time || 0), 0)
);

function lapPace(lap) {
    if (!lap.average_speed || lap.average_speed <= 0) return '–';
    return secToPaceStr(1000 / lap.average_speed);
}
function lapDist(lap) {
    return ((lap.distance || 0) / 1000).toFixed(2);
}
const lapTime = (sec) => clock(sec || 0);

// Lap bar height as % of container: faster lap = taller bar (40%–100%).
const lapHeightPct = computed(() => {
    const laps = detailLaps.value;
    if (!laps.length) return [];
    const speeds = laps.map(l => l.average_speed || 0).filter(s => s > 0);
    if (!speeds.length) return laps.map(() => 70);
    const min = Math.min(...speeds), max = Math.max(...speeds);
    return laps.map(l => {
        if (!l.average_speed || max === min) return 70;
        return 40 + ((l.average_speed - min) / (max - min)) * 60;
    });
});

</script>

<template>
    <Head :title="`Plan – ${event.name}`" />

    <AuthenticatedLayout>
        <div class="min-h-screen bg-canvas">
            <div class="space-y-5 px-4 py-4 lg:px-8 lg:py-6">

                <!--
                    Die Quittung. Wer gerade fünf Fragen beantwortet hat, soll
                    sehen, was davon übernommen wurde — sonst war das Gespräch
                    aus seiner Sicht folgenlos.
                -->
                <div v-if="flash.success"
                    class="rounded-field bg-success-soft px-4 py-3 text-[14px] text-success-ink">
                    {{ flash.success }}
                </div>
                <div v-if="flash.error"
                    class="rounded-field bg-danger-soft px-4 py-3 text-[14px] text-danger-ink">
                    {{ flash.error }}
                </div>

                <!-- ══ KOPF ══════════════════════════════════════════ -->
                <!--
                    Der aktive Plan ist die Wurzel des Plan-Tabs (Mockup „Plan
                    Woche und Monat“, Dezember 2026): Titel „Plan“, das Ziel in
                    der Zeile darüber, rechts „Rennen“, darunter „Woche |
                    Monat“. Ein Plan, den man über die Rennen öffnet (vorbei
                    oder abgeschaltet), behält den Namen als Titel und den Weg
                    zurück. „Plan aktualisieren“ steht am Telefon unten bei
                    Verlauf, am Desktop bleibt das Symbol.
                -->
                <div class="-mx-4 -mt-4 lg:-mx-8 lg:-mt-6">
                    <PlanTabHeader v-if="isPlanTab" :event="event" active="week">
                        <template #action>
                            <button type="button" data-later-weeks-header @click="openLaterWeeks()"
                                class="flex h-11 w-11 items-center justify-center rounded-full text-accent transition-[opacity,transform] duration-150 ease-out-strong hover:opacity-70 active:scale-95"
                                aria-label="Zeit für spätere Wochen eintragen" title="Zeit für spätere Wochen eintragen">
                                <svg class="h-6 w-6" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="5" width="18" height="16" rx="2" /><path d="M3 10h18M8 3v4M16 3v4M9 15.5l2 2 4-4" /></svg>
                            </button>
                            <button type="button" :disabled="generating || refreshing || (currentPlan?.is_active && refreshBlocked)" @click="generatePlan()"
                                class="hidden h-11 w-11 items-center justify-center rounded-full text-accent transition-[opacity,transform] duration-150 ease-out-strong active:scale-95 disabled:opacity-50 lg:flex"
                                aria-label="Plan aktualisieren" :title="currentPlan?.is_active && refreshBlocked ? 'Plan aktualisieren: morgen wieder möglich' : 'Plan aktualisieren'">
                                <svg class="h-6 w-6" :class="generating || refreshing ? 'animate-spin' : ''" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20 12a8 8 0 1 1-2.3-5.7M20 4v5h-5" /></svg>
                            </button>
                        </template>
                    </PlanTabHeader>
                    <PageHeader v-else :back="currentPlan?.is_active ? null : route('events.index')" :eyebrow="headerEyebrow" :title="event.name" />
                </div>

                <!-- ══ HINWEISE ══════════════════════════════════════ -->
                <Transition enter-active-class="transition duration-300" enter-from-class="opacity-0 -translate-y-2" leave-to-class="opacity-0">
                    <!--
                        flex-wrap statt starrer Zeile: die Schaltflaeche rutscht
                        auf dem Telefon unter den Text und nimmt dort die volle
                        Breite ein, statt ihn auf 200 Pixel zusammenzudruecken.
                    -->
                    <div v-if="wellbeingBanner && todaySession"
                        class="flex flex-wrap items-start gap-3 rounded-card p-4 shadow-card"
                        :class="{
                            'bg-danger-soft':  wellbeingBanner.level === 'danger',
                            'bg-warn-soft':    wellbeingBanner.level === 'warning',
                            'bg-success-soft': wellbeingBanner.level === 'good',
                        }"
                    >
                        <svg class="mt-0.5 h-5 w-5 shrink-0 text-warn" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M16.023 9.348h4.992V4.356m-4.993 4.992-3.181-3.183a8.25 8.25 0 0 0-13.803 3.7M4.031 9.865H.038v4.992m3.993-4.992 3.181 3.183a8.25 8.25 0 0 0 13.803-3.7" /></svg>
                        <div class="min-w-0 flex-1">
                            <p class="text-sm font-semibold"
                                :class="{
                                    'text-danger-ink':  wellbeingBanner.level === 'danger',
                                    'text-warn-ink':    wellbeingBanner.level === 'warning',
                                    'text-success-ink': wellbeingBanner.level === 'good',
                                }">
                                {{ wellbeingBanner.text }}
                            </p>
                            <p v-if="wellbeingBanner.tip" class="mt-0.5 text-[13px] text-ink-2">{{ wellbeingBanner.tip }}</p>
                        </div>
                        <AppButton v-if="wellbeingBanner.level === 'danger'" variant="danger" size="md"
                            class="w-full sm:w-auto sm:shrink-0"
                            @click="openSkipModal(todaySession, 'Krank')">
                            Kein Training
                        </AppButton>
                    </div>
                </Transition>

                <!-- Nur solange der Server wirklich neu rechnet. Eine bloße
                     Vormerkung (z. B. aus „Deine Woche“, abgearbeitet am
                     Sonntag) zeigt nichts mehr (Jan, 06.12.2026). -->
                <div v-if="(currentPlan?.updating || refreshing) && !generating && !isPastEvent"
                    class="flex items-center gap-3 rounded-card bg-surface p-4 shadow-card" role="status">
                    <svg class="h-5 w-5 shrink-0 animate-spin text-accent" viewBox="0 0 24 24" fill="none" aria-hidden="true">
                        <circle cx="12" cy="12" r="9" stroke="currentColor" stroke-opacity="0.25" stroke-width="3" />
                        <path d="M21 12a9 9 0 0 0-9-9" stroke="currentColor" stroke-width="3" stroke-linecap="round" />
                    </svg>
                    <div class="min-w-0 flex-1">
                        <p class="text-[15px] font-semibold text-ink">Dein Plan wird angepasst</p>
                        <p class="mt-0.5 text-[13px] text-ink-2">Das dauert ein bis zwei Minuten.</p>
                    </div>
                </div>

                <div v-if="errorMsg" class="rounded-card bg-danger-soft p-4 text-sm text-danger-ink shadow-card">
                    {{ errorMsg }}
                </div>

                <div v-if="infoMsg" class="rounded-card bg-success-soft p-4 text-sm text-success-ink shadow-card" role="status">
                    {{ infoMsg }}
                </div>

                <!-- ══ GENERIERUNG LÄUFT ═════════════════════════════ -->
                <AppCard v-if="generating" flush>
                    <PlanBuildSteps :progress="buildProgress" :coach-name="coachName" />
                </AppCard>

                <!-- ══ NOCH KEIN PLAN ════════════════════════════════ -->
                <AppCard v-else-if="!currentPlan || visibleSessions.length === 0">
                    <EmptyState
                        :title="isPastEvent ? 'Kein Trainingsplan vorhanden' : 'Noch kein Trainingsplan'"
                        :description="isPastEvent
                            ? 'Für dieses Event wurde kein Plan erstellt.'
                            : `${coachName} baut aus Aktivitäten, Tagesform und Athletenprofil einen Plan bis zum Renntag.`"
                    >
                        <template #icon>
                            <svg class="h-6 w-6" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.6">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M9.813 15.904 9 18.75l-.813-2.846a4.5 4.5 0 0 0-3.09-3.09L2.25 12l2.846-.813a4.5 4.5 0 0 0 3.09-3.09L9 5.25l.813 2.846a4.5 4.5 0 0 0 3.09 3.09L15.75 12l-2.846.813a4.5 4.5 0 0 0-3.09 3.09Z" />
                            </svg>
                        </template>
                        <AppButton v-if="!isPastEvent" :loading="generating" @click="startNewPlan">Plan erstellen</AppButton>
                    </EmptyState>
                </AppCard>

                <!-- ══ PLAN ══════════════════════════════════════════ -->
                <template v-else>
                    <!--
                        Phase und Prognose oben statt ganz unten in der
                        Seitenspalte: wo man im Block steht und wohin er führt,
                        ist die erste Frage auf dieser Seite. Die vier
                        Zählkacheln (Kilometer, Einheiten, Erledigt,
                        Ausgelassen) sind weg — die Wochen sagen das genauer.
                    -->
                    <!--
                        Am Desktop steht Phase und Prognose rechts neben den
                        Wochen statt als volle Breite darüber — sonst war die
                        Seitenspalte bei einem gewöhnlichen Plan leer, und die
                        Karte oben lief über eine Breite, an der die Liste
                        darunter nicht ankam (29.10.2026).
                    -->
                    <!-- Am Desktop: Fotoband, diese Woche, nächste Wochen (Mockup „mehr Leben“, 10.11.2026). -->
                    <TriWeek v-if="triWeek" :week="triWeek" class="mb-6 lg:max-w-xl" @open="openTriItem" />
                    <PlanDesktopOverview v-if="!isPastEvent && !triWeek" :event="event" :sessions="overviewSessions" :week="week" :pause="pause"
                        :prediction="backyard ? null : prediction" :is-open-goal="isOpenGoal" :sharing="sharingPlan"
                        :later-from="laterFrom" :later-hint="laterWeeksHint"
                        class="mb-8" @open="openDetail" @share="sharePlan" @later="openLaterWeeks" />
                    <h2 v-if="!isPastEvent" class="mb-3 hidden text-[22px] font-extrabold tracking-[-0.02em] text-ink lg:block">Alle Einheiten</h2>
                    <div class="grid grid-cols-1 gap-5">
                    <!--
                        Am Telefon eine schmale Karte (Mockup „Plan Woche und
                        Monat“): Phase und Planwoche links, Prognose und Ziel
                        rechts, darunter die Phasen. Die Fotokarte mit dem
                        Countdown steht auf Heute und unter Rennen; hier war
                        sie die dritte. Ein Tipp klappt auf, was vorher immer
                        dastand: Countdown, Prognosetext, Teilen. Die Kacheln
                        „Diese Woche“ und die Wochenbalken gibt es nur noch am
                        Desktop (`PlanDesktopOverview`).
                    -->
                    <section v-if="!isPastEvent && !triWeek && (event.phase_segments?.length || prediction || event.progress)" class="overflow-hidden rounded-card bg-surface lg:hidden">
                        <button type="button" class="block w-full px-4 pb-2.5 pt-3 text-left transition-colors active:bg-surface-2"
                            :aria-expanded="summaryOpen" aria-controls="plan-summary-more" @click="summaryOpen = !summaryOpen">
                            <span class="flex flex-wrap items-baseline justify-between gap-x-3 gap-y-0.5 text-[13px] text-ink-3">
                                <span v-if="event.progress?.starts_in > 0">
                                    <b class="font-semibold text-ink">Start in {{ event.progress.starts_in }} {{ event.progress.starts_in === 1 ? 'Tag' : 'Tagen' }}</b> · {{ event.progress.weeks }} Wochen
                                </span>
                                <span v-else>
                                    <b class="font-semibold text-ink">{{ isOpenGoal ? (event.progress?.phase ?? 'Plan') : (PHASE_LABELS[event.phase] ?? 'Plan') }}</b><template v-if="event.progress"> · Woche {{ event.progress.week }} von {{ event.progress.weeks }}</template>
                                </span>
                                <span v-if="prediction && !backyard">
                                    {{ isOpenGoal ? 'Prognose 5 km' : 'Prognose' }} <b class="font-semibold tabular-nums text-ink">{{ prediction.time }}</b><template v-if="targetShort"> · Ziel {{ targetShort }}</template>
                                </span>
                            </span>
                            <span v-if="event.phase_segments?.length" class="mt-2 flex gap-[3px]" role="img" :aria-label="'Phasen bis zum Rennen: ' + event.phase_segments.map(p => PHASE_LABELS[p.key]).join(', ')">
                                <i v-for="(seg, i) in event.phase_segments" :key="seg.key"
                                    class="block h-1.5 rounded-full"
                                    :class="i === 0 ? PHASE_COLORS[seg.key] : 'bg-surface-3'"
                                    :style="{ flex: Math.max(seg.days, 3) }" />
                            </span>
                            <span class="mt-1 flex items-center gap-[3px] text-[11px] text-ink-3">
                                <span class="flex min-w-0 flex-1 gap-[3px]">
                                    <span v-for="seg in event.phase_segments ?? []" :key="seg.key" class="min-w-0 truncate"
                                        :style="{ flex: Math.max(seg.days, 3) }">{{ seg.days >= 14 ? PHASE_LABELS[seg.key] : '' }}</span>
                                </span>
                                <svg class="h-3 w-3 shrink-0 transition-transform duration-200 ease-in-out-strong" :class="summaryOpen ? 'rotate-180' : ''" viewBox="0 0 14 8" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="m1 1 6 6 6-6" /></svg>
                            </span>
                        </button>

                        <div v-if="summaryOpen" id="plan-summary-more" class="border-t border-line px-4 pb-4 pt-3">
                            <p class="flex items-baseline gap-2">
                                <span class="font-rounded text-[30px] font-extrabold leading-9 tracking-tight tabular-nums text-ink">{{ event.days_until }}</span>
                                <span class="text-[15px] text-ink-2">{{ event.days_until === 1 ? 'Tag' : 'Tage' }} {{ isOpenGoal ? (event.open_test ? 'bis zum 5-km-Test' : `bis Block ${(event.block_number ?? 1) + 1}`) : 'bis zum Rennen' }}</span>
                            </p>
                            <!-- Ruhig formuliert (Befund P2-10/N11): „+10:07 über Zielzeit“ in Rot las sich wie ein Fehler. -->
                            <p v-if="predictionDeltaText && !backyard" class="mt-1 text-[13px] font-medium"
                                :class="predictionDeltaText.positive ? 'text-success-ink' : 'text-ink-3'">
                                {{ predictionDeltaText.label }} als das Ziel
                            </p>
                            <p v-if="prediction?.text && !backyard" class="mt-2 text-[15px] leading-snug text-ink-2">{{ prediction.text }}</p>
                            <!-- Plan als Story teilen (Idee F, 10.11.2026). -->
                            <AppButton variant="plain" class="-ml-3 mt-1" :loading="sharingPlan" @click="sharePlan">Als Story teilen</AppButton>
                            <p v-if="sharePlanNote" class="mt-1 text-[13px] text-ink-3">{{ sharePlanNote }}</p>
                        </div>
                    </section>

                        <!-- ── Einheiten ───────────────────────────── -->
                        <section class="min-w-0 lg:col-start-1 lg:row-span-2 lg:row-start-1">
                            <SectionHeader v-if="isPastEvent" title="Trainings-Auswertung" />
                            <div class="space-y-6">
                              <div v-for="week in sessionWeeks" :key="week.key">
                                <div class="mb-2.5 flex items-baseline justify-between gap-3 px-1">
                                    <h2 class="text-[22px] font-extrabold tracking-[-0.02em] text-ink lg:text-[17px] lg:font-bold lg:tracking-normal">{{ week.title }}</h2>
                                    <span class="text-[15px] tabular-nums text-ink-3 lg:text-[13px]">{{ week.summary }}</span>
                                </div>
                                <div class="space-y-2">
                                <p v-if="week.beforeStart" class="flex items-center gap-2.5 px-4 py-1 text-[15px] text-ink-3">
                                    <i class="block h-px w-[30px] bg-line" aria-hidden="true" />{{ week.beforeStart }}
                                </p>
                                <template v-for="session in week.sessions" :key="session.id">
                                <!--
                                    Ein Ruhetag ist eine dünne Zeile, keine Karte (Mockup
                                    „Plan Woche und Monat“): „Mo Ruhetag“. Er bleibt ein
                                    Ziel beim Ziehen. In einer Pause steht dort die Pause.
                                -->
                                <p v-if="session.type === 'rest'"
                                    :data-drop-date="session.planned_date >= today ? session.planned_date : null"
                                    class="flex items-center gap-2.5 rounded-card px-4 py-1 text-[15px] transition"
                                    :class="[
                                        drag.overDate && drag.overDate === session.planned_date ? 'bg-accent-soft ring-2 ring-accent' : '',
                                        isToday(session.planned_date) ? 'text-ink-2' : 'text-ink-3',
                                    ]">
                                    <i class="block h-px w-[30px] bg-line" aria-hidden="true" />
                                    <span><span :class="isToday(session.planned_date) ? 'font-semibold text-accent' : ''">{{ isToday(session.planned_date) ? 'Heute' : dayShort(session.planned_date) }}</span> {{ inPause(session) ? pauseLabel : 'Ruhetag' }}</span>
                                </p>
                                <SwipeRow
                                    v-else
                                    content-class="bg-surface-2 rounded-card"
                                    :right-width="(canSkip(session) ? 88 : 0) + (canChange(session) ? 88 : 0)"
                                    :disabled="!canSkip(session) || drag.active"
                                    class="rounded-card"
                                >
                                    <template #right="{ close }">
                                        <button v-if="canSkip(session)"
                                            @click="openSkipModal(session); close()"
                                            class="flex w-full flex-col items-center justify-center gap-1 bg-ink-3 text-[11px] font-semibold text-canvas"
                                        >
                                            <svg class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                                                <path stroke-linecap="round" stroke-linejoin="round" d="M6 18 18 6M6 6l12 12" />
                                            </svg>
                                            Kein Training
                                        </button>
                                        <button v-if="canChange(session)"
                                            @click="deleteSession(session); close()"
                                            class="flex w-full flex-col items-center justify-center gap-1 bg-danger text-[11px] font-semibold text-white"
                                        >
                                            <svg class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                                                <path stroke-linecap="round" stroke-linejoin="round" d="m14.74 9-.346 9m-4.788 0L9.26 9m9.968-3.21c.342.052.682.107 1.022.166m-1.022-.165L18.16 19.673a2.25 2.25 0 0 1-2.244 2.077H8.084a2.25 2.25 0 0 1-2.244-2.077L4.772 5.79m14.456 0a48.108 48.108 0 0 0-3.478-.397m-12 .562c.34-.059.68-.114 1.022-.165m0 0a48.11 48.11 0 0 1 3.478-.397m7.5 0v-.916c0-1.18-.91-2.164-2.09-2.201a51.964 51.964 0 0 0-3.32 0c-1.18.037-2.09 1.022-2.09 2.201v.916m7.5 0a48.667 48.667 0 0 0-7.5 0" />
                                            </svg>
                                            Löschen
                                        </button>
                                    </template>

                                    <article
                                        :data-drop-date="session.planned_date >= today ? session.planned_date : null"
                                        class="overflow-hidden rounded-card bg-surface shadow-card transition"
                                        :style="canChange(session) ? '-webkit-touch-callout: none' : null"
                                        :title="canChange(session) && finePointer ? 'Auf einen anderen Tag ziehen' : null"
                                        @touchstart="canChange(session) && startDrag($event, session, session.planned_date, session.title)"
                                        @mousedown="canChange(session) && startDrag($event, session, session.planned_date, session.title)"
                                        @contextmenu="canChange(session) && $event.preventDefault()"
                                        :class="[
                                            drag.overDate && drag.overDate === session.planned_date ? 'ring-2 ring-accent bg-accent-soft' : '',
                                            drag.active && drag.item?.id === session.id ? 'opacity-40' : '',
                                            canChange(session) && finePointer ? 'cursor-grab' : '',
                                            session.status === 'completed' ? 'opacity-75' : '',
                                            session.status === 'skipped'   ? 'opacity-50' : '',
                                            isToday(session.planned_date) && session.status === 'planned'
                                                ? 'ring-2 ring-accent' : '',
                                        ]"
                                    >
                                        <!--
                                            Ein Tag als kompakte Zeile (Mockup vom 28.10.2026):
                                            links das Datum, in der Mitte Typ und Titel, rechts
                                            die eine Zahl. Abschnitte, Beschreibung und alle
                                            Aktionen stehen in den Details — die Zeile öffnet sie.
                                        -->
                                        <!-- Ruhetage als schmale Zeile (Befund P2-10): in der ersten Woche waren sie 4 von 7 vollen Karten. -->
                                        <div class="grid items-center gap-3 px-4"
                                            :class="[
                                                session.type === 'rest' ? 'py-1.5' : session.status === 'appointment' ? 'py-3.5' : 'cursor-pointer py-3.5',
                                                session.steps?.length && session.type !== 'rest' ? 'grid-cols-[44px_minmax(0,1fr)_auto] lg:grid-cols-[44px_minmax(0,1fr)_minmax(140px,240px)_110px] lg:gap-4' : 'grid-cols-[44px_minmax(0,1fr)_auto]',
                                            ]"
                                            @click="session.type !== 'rest' && openDetail(session)">
                                            <div class="text-center">
                                                <p class="text-[12px] font-semibold leading-4"
                                                    :class="isToday(session.planned_date) ? 'text-accent' : 'text-ink-3'">{{ isToday(session.planned_date) ? 'Heute' : dayShort(session.planned_date) }}</p>
                                                <p class="font-rounded font-extrabold tracking-tight tabular-nums"
                                                    :class="session.type === 'rest' ? 'text-[15px] leading-5 text-ink-3' : 'text-[22px] leading-7 text-ink'">{{ dayNum(session.planned_date) }}</p>
                                            </div>

                                            <div class="min-w-0">
                                                <p v-if="session.type !== 'rest'" class="flex items-center gap-1 text-[13px] font-semibold"
                                                    :class="session.status === 'skipped' ? 'text-ink-3' : typeOf(session.type).text">
                                                    <svg v-if="session.status === 'completed'" class="h-3.5 w-3.5 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="3" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="m4.5 12.75 6 6 9-13.5" /></svg>
                                                    <svg v-if="session.pinned && session.status === 'planned'" class="h-3.5 w-3.5 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.2" aria-label="Von dir gesetzt"><path stroke-linecap="round" stroke-linejoin="round" d="M16.5 10.5V6.75a4.5 4.5 0 1 0-9 0v3.75m-.75 11.25h10.5a2.25 2.25 0 0 0 2.25-2.25v-6.75a2.25 2.25 0 0 0-2.25-2.25H6.75a2.25 2.25 0 0 0-2.25 2.25v6.75a2.25 2.25 0 0 0 2.25 2.25Z" /></svg>
                                                    <span class="truncate">{{ withDayPart(session.sport_label || typeOf(session.type).label, session) }}</span>
                                                </p>
                                                <h3 class="truncate"
                                                    :class="session.type === 'rest' ? 'text-[15px] leading-5 text-ink-3'
                                                        : session.status === 'skipped' ? 'text-[17px] leading-6 text-ink-2' : 'text-[17px] leading-6 font-semibold text-ink'">{{ session.type === 'rest' && inPause(session) ? pauseLabel : session.title }}</h3>
                                                <p v-if="session.type !== 'rest' && inPause(session)" class="text-[13px] text-ink-3">{{ pauseLabel }}</p>
                                                <p v-else-if="session.status === 'skipped'" class="text-[13px] text-ink-3">
                                                    Ausgelassen<template v-if="session.skip_reason"> · {{ session.skip_reason }}</template>
                                                </p>
                                                <p v-else-if="session.status === 'appointment'" class="text-[13px] text-ink-3">Fester Termin · Ablauf gibt der Termin vor</p>
                                                <p v-else-if="session.was_unplanned" class="text-[13px] text-warn-ink">Nicht im Plan<template v-if="session.activity_source"> · aus {{ session.activity_source }}</template></p>
                                                <p v-else-if="plannedDiffers(session)" class="truncate text-[13px] text-ink-3">Geplant: {{ plannedSummary(session) }}</p>
                                                <!-- Ablauf als Höhenprofil (Mockup 25.11.2026); am Desktop eine eigene Spalte. -->
                                                <StepProfile v-if="session.steps?.length && session.type !== 'rest'" :steps="session.steps" :height="14"
                                                    class="mt-1.5 max-w-[150px] lg:hidden" :gap="1.5" />
                                            </div>
                                            <StepProfile v-if="session.steps?.length && session.type !== 'rest'" :steps="session.steps" :height="20"
                                                class="hidden lg:flex" />

                                            <div v-if="session.type !== 'rest' && session.status !== 'skipped'" class="text-right">
                                                <p class="whitespace-nowrap font-rounded text-[17px] font-bold tabular-nums text-ink">{{ rowPrimary(session) }}</p>
                                                <p class="whitespace-nowrap text-[13px] tabular-nums"
                                                    :class="session.status === 'completed' ? 'font-semibold text-success-ink' : 'text-ink-3'">{{ session.status === 'completed' ? 'erledigt' : rowSecondary(session) }}</p>
                                            </div>
                                        </div>
                                    </article>
                                </SwipeRow>
                                </template>
                                </div>
                              </div>
                            </div>

                            <!--
                                Wo der Plan aufhört, steht die Frage nach den
                                Wochen danach (Jan, 08.12.2026: die Zeile ganz
                                unten ging unter). Am Desktop dieselbe Zeile
                                unter „Die nächsten Wochen“.
                            -->
                            <button v-if="laterFrom" type="button" data-later-weeks @click="openLaterWeeks(laterFrom)"
                                class="mt-4 flex w-full items-center gap-3 rounded-card border border-dashed border-line bg-surface px-4 py-3.5 text-left transition-colors active:bg-surface-2">
                                <span class="flex h-10 w-10 shrink-0 items-center justify-center rounded-full bg-accent/10 text-accent" aria-hidden="true">
                                    <svg class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="5" width="18" height="16" rx="2" /><path d="M3 10h18M8 3v4M16 3v4" /></svg>
                                </span>
                                <span class="min-w-0 flex-1">
                                    <span class="block text-[15px] font-semibold text-ink">Ab {{ laterFromLabel }} noch offen</span>
                                    <span class="block text-[13px] text-ink-3">{{ 'Urlaub oder volle Woche? Trag deine Zeit schon jetzt ein.' + (laterWeeksHint ? ` ${laterWeeksHint}.` : '') }}</span>
                                </span>
                                <span class="hidden shrink-0 text-[15px] font-semibold text-accent lg:inline">Eintragen</span>
                                <svg class="h-3.5 w-2 shrink-0 text-ink-3 lg:hidden" viewBox="0 0 8 14" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="m1 1 6 6-6 6" /></svg>
                            </button>

                            <div v-if="currentPlan" class="mt-6 divide-y divide-line overflow-hidden rounded-card bg-surface">
                                <button v-if="revisions.length" type="button" @click="revisionsOpen = true"
                                    class="flex min-h-[52px] w-full items-center gap-3 px-4 py-2.5 text-left transition-colors active:bg-surface-2">
                                    <span class="min-w-0 flex-1">
                                        <span class="block text-[17px] text-ink">Verlauf</span>
                                        <span class="block text-[13px] text-ink-3">Zuletzt berechnet {{ currentPlan.generated_at }}</span>
                                    </span>
                                    <svg class="h-3.5 w-2 shrink-0 text-ink-3" viewBox="0 0 8 14" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="m1 1 6 6-6 6" /></svg>
                                </button>
                                <button v-if="isPlanTab" type="button" :disabled="generating || refreshing || refreshBlocked" @click="generatePlan()"
                                    class="flex min-h-[52px] w-full items-center gap-3 px-4 py-2.5 text-left transition-colors active:bg-surface-2 disabled:opacity-50 lg:hidden">
                                    <span class="min-w-0 flex-1">
                                        <span class="block text-[17px] text-accent">Plan aktualisieren</span>
                                        <span class="block text-[13px] text-ink-3">{{ refreshBlocked ? 'Morgen wieder möglich' : 'Rechnet nur neu, was nicht mehr passt' }}</span>
                                    </span>
                                </button>
                                <button v-if="currentPlan.is_active && !isPastEvent" type="button" @click="cancelModal = true"
                                    class="flex min-h-[52px] w-full items-center px-4 text-left text-[17px] text-danger transition-colors active:bg-surface-2">
                                    Plan abbrechen
                                </button>
                            </div>
                        </section>

                        <!-- ── Seitenspalte ────────────────────────── -->
                        <aside class="min-w-0 space-y-4 lg:sticky lg:top-4 lg:col-start-2 lg:self-start">

                            <!-- Backyard: Yard-Readiness -->
                            <AppCard v-if="backyard && !isPastEvent" title="Yard-Readiness">
                                <p v-if="!backyard.readiness.has_data" class="text-[15px] leading-relaxed text-ink-2">
                                    {{ backyard.readiness.advice }}
                                </p>

                                <template v-else>
                                    <div class="flex items-baseline gap-2">
                                        <span class="text-3xl font-bold tabular-nums tracking-tight text-ink">{{ backyard.readiness.estimated_yards }}</span>
                                        <span class="text-[13px] tabular-nums text-ink-3">({{ backyard.readiness.range_low }}–{{ backyard.readiness.range_high }})</span>
                                    </div>
                                    <p class="mt-0.5 text-[13px] text-ink-3">Ziel: {{ backyard.readiness.target_yards }} Yards</p>

                                    <div class="mt-4 grid grid-cols-2 gap-4 border-t border-line pt-3.5">
                                        <div>
                                            <p class="text-[13px] text-ink-3">Längster Lauf</p>
                                            <p class="mt-0.5 text-[15px] font-semibold tabular-nums text-ink">{{ backyard.readiness.longest_run_km }} km</p>
                                        </div>
                                        <div>
                                            <p class="text-[13px] text-ink-3">Peak-Woche</p>
                                            <p class="mt-0.5 text-[15px] font-semibold tabular-nums text-ink">{{ backyard.readiness.peak_weekly_km }} km</p>
                                        </div>
                                    </div>

                                    <p class="mt-3 text-[13px] leading-relaxed text-ink-2">{{ backyard.readiness.advice }}</p>
                                </template>
                            </AppCard>

                            <!-- Backyard: Rundenrhythmus -->
                            <AppCard v-if="backyard && !isPastEvent" flush title="Runden-Rhythmus" subtitle="6,706 km pro Stunde">
                                <div class="overflow-x-auto px-5 pb-5">
                                    <table class="w-full text-[13px]">
                                        <thead>
                                            <tr class="text-left text-[13px] text-ink-3">
                                                <th class="pb-2 pr-3 font-medium">Pace</th>
                                                <th class="pb-2 pr-3 font-medium">Rundenzeit</th>
                                                <th class="pb-2 font-medium">Pause</th>
                                            </tr>
                                        </thead>
                                        <tbody class="divide-y divide-line">
                                            <tr v-for="(r, i) in backyard.rhythm" :key="i">
                                                <td class="py-2 pr-3 tabular-nums text-ink-2">{{ r.pace }}</td>
                                                <td class="py-2 pr-3 tabular-nums text-ink-2">{{ r.lap_time }}</td>
                                                <td class="py-2 font-semibold tabular-nums text-accent-ink">{{ r.rest_min }} min</td>
                                            </tr>
                                        </tbody>
                                    </table>
                                    <p class="mt-3 text-[12px] leading-relaxed text-ink-3">
                                        Langsamer laufen heißt mehr Pause. Konstanz schlägt Tempo — jede gesparte Minute ist Erholung.
                                    </p>
                                </div>
                            </AppCard>

                            <!-- Renntag-Strategie -->
                            <AppCard v-if="!isPastEvent && (raceStrategyLoading || raceStrategy)"
                                title="Renntag-Strategie"
                                :subtitle="`Pacing für ${event.target_time_formatted || 'dein Ziel'}`">

                                <CoachThinking v-if="raceStrategyLoading" class="py-2" :coach="coach"
                                    :text="coach ? `${coach.name} plant dein Rennen` : 'Strategie wird erstellt'" />

                                <template v-else-if="raceStrategy">
                                    <div class="flex items-baseline gap-2">
                                        <span class="text-3xl font-bold tabular-nums tracking-tight text-ink">{{ raceStrategy.pace }}</span>
                                        <span class="text-[13px] text-ink-3">/km Zielpace</span>
                                    </div>

                                    <div class="mt-4 divide-y divide-line border-t border-line">
                                        <div v-for="(s, i) in raceStrategy.splits" :key="i"
                                            class="flex items-center justify-between py-2 text-[13px]"
                                            :class="s.is_finish ? 'font-bold text-ink' : 'text-ink-2'">
                                            <span class="flex items-center gap-1.5">
                                                <svg v-if="s.is_finish" class="h-3.5 w-3.5 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M3 3v18M3 4.5h13.5l-2.25 4.5 2.25 4.5H3" /></svg>
                                                {{ s.label }}
                                            </span>
                                            <span class="tabular-nums">{{ s.cumulative_time }}</span>
                                        </div>
                                    </div>

                                    <p v-if="raceStrategy.strategy_text"
                                        class="mt-4 whitespace-pre-line rounded-field bg-surface-2 p-3.5 text-[13px] leading-relaxed text-ink-2">
                                        {{ raceStrategy.strategy_text }}
                                    </p>
                                </template>
                            </AppCard>

                            <!-- Ergebnis eintragen -->
                            <AppCard v-if="isPastEvent && plan" title="Rennergebnis"
                                :subtitle="`Hilft ${coachName} beim nächsten Plan`">

                                <div class="grid grid-cols-2 gap-3">
                                    <div class="rounded-field bg-surface-2 p-3.5">
                                        <p class="text-[13px] text-ink-3">Zielzeit</p>
                                        <p class="mt-1 text-xl font-bold tabular-nums text-ink-2">{{ event.target_time_formatted || '—' }}</p>
                                    </div>
                                    <div class="rounded-field p-3.5 transition-colors"
                                        :class="goalAchieved === true ? 'bg-success-soft'
                                              : goalAchieved === false ? 'bg-danger-soft'
                                              : 'bg-surface-2'">
                                        <p class="text-[13px] font-medium"
                                            :class="goalAchieved === true ? 'text-success-ink' : goalAchieved === false ? 'text-danger-ink' : 'text-ink-3'">
                                            Dein Ergebnis
                                        </p>
                                        <div class="mt-1 flex items-baseline gap-1">
                                            <input v-model.number="resultHours" type="number" min="0" max="23" placeholder="0"
                                                class="w-9 border-none bg-transparent p-0 text-xl font-bold tabular-nums text-ink outline-none placeholder-ink-3" />
                                            <span class="text-lg font-bold text-ink-3">:</span>
                                            <input v-model.number="resultMinutes" type="number" min="0" max="59" placeholder="00"
                                                class="w-9 border-none bg-transparent p-0 text-xl font-bold tabular-nums text-ink outline-none placeholder-ink-3" />
                                        </div>
                                    </div>
                                </div>

                                <!-- Die Zeit stand vorher leer, bis jemand sie abtippte. -->
                                <p v-if="resultSource" class="mt-2 flex items-center gap-1.5 text-[12px] text-ink-3">
                                    <svg class="h-3.5 w-3.5 shrink-0 text-success" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.5">
                                        <path stroke-linecap="round" stroke-linejoin="round" d="m4.5 12.75 6 6 9-13.5" />
                                    </svg>
                                    <span class="truncate">{{ resultSource.time }} aus {{ resultSource.source }} übernommen — „{{ resultSource.activity }}“</span>
                                </p>

                                <Transition enter-active-class="transition duration-300 ease-out-strong" enter-from-class="opacity-0 scale-95">
                                    <div v-if="goalAchieved !== null"
                                        class="mt-3 flex items-center gap-2.5 rounded-field px-3.5 py-2.5"
                                        :class="goalAchieved ? 'bg-success-soft' : 'bg-danger-soft'">
                                        <svg class="h-5 w-5 shrink-0" :class="goalAchieved ? 'text-success' : 'text-danger'" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path v-if="goalAchieved" stroke-linecap="round" stroke-linejoin="round" d="m4.5 12.75 6 6 9-13.5" /><path v-else stroke-linecap="round" stroke-linejoin="round" d="M12 9v3.75m0 3.75h.008v.008H12v-.008ZM11.03 3.3a1.12 1.12 0 0 1 1.94 0l8.26 14.3a1.12 1.12 0 0 1-.97 1.69H3.74a1.12 1.12 0 0 1-.97-1.69Z" /></svg>
                                        <div class="min-w-0">
                                            <p class="text-[13px] font-semibold"
                                                :class="goalAchieved ? 'text-success-ink' : 'text-danger-ink'">
                                                {{ goalAchieved ? 'Ziel erreicht!' : 'Ziel knapp verfehlt' }}
                                            </p>
                                            <p class="text-[12px] text-ink-2">{{ goalDeltaText }}</p>
                                        </div>
                                    </div>
                                </Transition>

                                <p class="z-label mt-4">Wie gut hat der Plan funktioniert?</p>
                                <div class="flex items-center gap-2">
                                    <button v-for="n in 5" :key="n" @click="resultRating = n"
                                        class="flex h-9 w-9 items-center justify-center rounded-field text-lg transition"
                                        :class="n <= resultRating ? 'scale-110 bg-warn-soft' : 'bg-surface-2 opacity-40 hover:opacity-70'">⭐</button>
                                    <button v-if="resultRating" class="ml-1 text-[12px] text-ink-3 hover:text-ink-2"
                                        @click="resultRating = 0">zurücksetzen</button>
                                </div>

                                <textarea v-model="resultNotes" rows="2"
                                    placeholder="Was hat gut geklappt? Was sollte anders sein?"
                                    class="z-input mt-4 resize-none" />

                                <AppButton block class="mt-3" :loading="resultSaving" @click="saveResult">
                                    {{ resultSaved ? 'Gespeichert' : 'Ergebnis speichern' }}
                                </AppButton>
                            </AppCard>

                            <!-- Renn-Analyse -->
                            <AppCard v-if="isPastEvent && plan && (raceAnalysisLoading || raceAnalysis)"
                                :title="`Analyse von ${coachName}`"
                                :subtitle="raceAnalysis?.found ? `${raceAnalysis.source}-Lauf · ${raceAnalysis.actual_time}` : null">

                                <CoachThinking v-if="raceAnalysisLoading" class="py-2" :coach="coach"
                                    :text="coach ? `${coach.name} schaut sich dein Rennen an` : 'Analyse wird erstellt'" />
                                <p v-else-if="raceAnalysis?.found && raceAnalysis.analysis_text"
                                    class="whitespace-pre-line text-[13px] leading-relaxed text-ink-2">
                                    {{ raceAnalysis.analysis_text }}
                                </p>
                                <p v-else class="text-[13px] text-ink-3">
                                    Kein Renn-Lauf gefunden. Sobald die Aktivität da ist, erstellt
                                    {{ coachName }} hier die Auswertung.
                                </p>
                            </AppCard>
                        </aside>
                    </div>
                </template>
            </div>
        </div>

        <!-- ══════════════════════════════════════════════════════
             ÄNDERUNGSVERLAUF
             ══════════════════════════════════════════════════════ -->
        <AppSheet :show="revisionsOpen" tall title="Änderungsverlauf" subtitle="Was sich am Plan geändert hat" @close="revisionsOpen = false">
            <div class="space-y-5">
                <article v-for="rev in revisions" :key="rev.id" class="rounded-card bg-surface-2 p-4">
                    <header class="mb-3 flex items-baseline justify-between gap-3">
                        <span class="text-[13px] font-semibold text-ink">{{ rev.label }}</span>
                        <span class="shrink-0 text-[12px] text-ink-3">{{ rev.at }}</span>
                    </header>

                    <ul v-if="rev.changes.length" class="space-y-2.5">
                        <li v-for="(c, i) in rev.changes" :key="i" class="flex gap-2.5">
                            <span class="mt-[7px] h-1.5 w-1.5 shrink-0 rounded-full"
                                  :class="(revisionTone[c.kind] || revisionTone.changed).dot" />
                            <div class="min-w-0 text-[13px] leading-relaxed">
                                <span class="font-medium text-ink">{{ c.label }}</span>
                                <span class="mx-1.5 text-ink-3">·</span>
                                <template v-if="c.kind === 'added'">
                                    <span class="text-ink-2">neu: {{ c.to }}</span>
                                </template>
                                <template v-else-if="c.kind === 'removed'">
                                    <span class="text-ink-3 line-through">{{ c.from }}</span>
                                </template>
                                <template v-else>
                                    <span class="text-ink-3 line-through">{{ c.from }}</span>
                                    <span class="mx-1.5 text-ink-3">→</span>
                                    <span class="text-ink-2">{{ c.to }}</span>
                                </template>
                            </div>
                        </li>
                    </ul>
                    <p v-else class="text-[13px] text-ink-3">Keine Änderungen an den geplanten Einheiten.</p>

                    <!-- Was der Prüfer an der Antwort des Modells korrigieren musste.
                         Stand bisher nur im Log. -->
                    <div v-if="isAdmin && rev.corrections.length" class="mt-3.5 border-t border-line pt-3">
                        <p class="mb-1.5 text-[13px] font-semibold text-ink-3">Automatisch korrigiert</p>
                        <ul class="space-y-1">
                            <li v-for="(corr, i) in rev.corrections" :key="i" class="text-[12px] leading-relaxed text-ink-3">
                                {{ corr }}
                            </li>
                        </ul>
                    </div>
                </article>
            </div>
        </AppSheet>

        <!-- ══════════════════════════════════════════════════════
             KEIN TRAINING
             ══════════════════════════════════════════════════════ -->
        <AppSheet dialog :show="skipModal" title="Kein Training" :subtitle="skipSession?.title" @close="skipModal = false">
            <p class="z-label">Grund (optional)</p>
            <div class="flex flex-wrap gap-2">
                <button v-for="r in skipReasons" :key="r" @click="skipReason = r"
                    class="rounded-full px-3.5 py-2 text-[13px] font-medium transition-colors active:scale-95"
                    :class="skipReason === r ? 'bg-accent text-white' : 'bg-surface-2 text-ink-2 hover:bg-surface-3'">
                    {{ r }}
                </button>
            </div>
            <p class="z-hint">Der Grund fließt in die nächste Planberechnung ein.</p>

            <template #footer>
                <AppButton block :loading="skipLoading" @click="confirmSkip">Einheit auslassen</AppButton>
            </template>
        </AppSheet>

        <!-- ══════════════════════════════════════════════════════
             EIGENES WORKOUT
             ══════════════════════════════════════════════════════ -->
        <AppSheet
            :show="workoutPickerModal"
            title="Eigenes Workout"
            :subtitle="workoutPickerSession?.title"
            @close="workoutPickerModal = false"
        >
            <div v-if="workoutLibraryLoading" class="flex items-center gap-2 py-6 text-sm text-ink-3">
                <ZoneSpinner class="h-4 w-4" />
                Workouts werden geladen…
            </div>

            <EmptyState
                v-else-if="!workoutLibrary.length"
                title="Noch keine Workouts"
                description="Lege dir im Workout-Builder eigene Einheiten an, dann kannst du sie hier einsetzen."
            />

            <div v-else class="space-y-2">
                <button
                    v-for="w in workoutLibrary"
                    :key="w.id"
                    @click="workoutPickerSelected = w.id"
                    class="flex w-full items-center gap-3 rounded-card p-3.5 text-left transition-colors"
                    :class="workoutPickerSelected === w.id ? 'bg-accent-soft' : 'bg-surface-2 hover:bg-surface-3'"
                >
                    <span class="flex h-5 w-5 shrink-0 items-center justify-center rounded-full border-2 transition-colors"
                        :class="workoutPickerSelected === w.id ? 'border-accent bg-accent' : 'border-line-strong'">
                        <span v-if="workoutPickerSelected === w.id" class="h-1.5 w-1.5 rounded-full bg-white" />
                    </span>
                    <span class="min-w-0 flex-1">
                        <span class="block truncate text-[15px] font-semibold text-ink">{{ w.name }}</span>
                        <span class="mt-0.5 block text-[13px] text-ink-3">
                            {{ workoutTypeLabel[w.type] ?? w.type }}
                            <template v-if="w.total_duration_min"> · {{ w.total_duration_min }} min</template>
                        </span>
                    </span>
                </button>
            </div>

            <p v-if="workoutPickerError" class="z-error">{{ workoutPickerError }}</p>

            <template #footer>
                <AppButton block :disabled="!workoutPickerSelected" :loading="workoutApplying" @click="applyWorkout">
                    Workout übernehmen
                </AppButton>
            </template>
        </AppSheet>

        <!-- ══════════════════════════════════════════════════════
             EINHEIT IM DETAIL
             ══════════════════════════════════════════════════════ -->
        <AppSheet :show="!!detailSession" tall max-width="4xl" @close="detailSession = null">
            <template #actions>
                <ShareIconButton v-if="shareable(detailSession)" @click="switchFromDetail((s) => { shareFor = s.id; })" />
            </template>
            <template #header>
                <!-- Wie die Karte: Typ farbig, großer Titel, Datum. Keine Pillen. -->
                <div v-if="detailSession">
                    <p class="text-[13px] text-ink-3">{{ formatDate(detailSession.planned_date) }}</p>
                    <p class="mt-1 flex items-center gap-1.5 text-[15px] font-semibold" :class="typeOf(detailSession.type).text">
                        <span class="h-2 w-2 rounded-full" :class="typeOf(detailSession.type).dot" />
                        <!-- Bei Fremdsport die Sportart statt "Alternativtraining". -->
                        {{ withDayPart(detailSession.sport_label || typeOf(detailSession.type).label, detailSession) }}<template v-if="zoneSpan(detailSession, aiSteps)"> · Zone {{ zoneSpan(detailSession, aiSteps) }}</template>
                    </p>
                    <h2 class="mt-1 text-[28px] font-extrabold leading-[34px] tracking-[-0.03em] text-ink">{{ detailSession.title }}</h2>
                </div>
            </template>

            <div v-if="detailSession" class="space-y-6">

                <!--
                    Eckdaten: drei große Zahlen wie im Mockup. Die Pace ist
                    EINE Zahl — die des Hauptteils (paceValue); welche Pace
                    für Ein- und Auslaufen gilt, steht im Ablauf. Vorher
                    stand hier der ganze Text („E 4:59–5:58 min/km; T 4:20")
                    und lief am iPhone aus dem Bild.
                -->
                <div v-if="detailIsStrength && detailSession.exercises?.length" class="grid grid-cols-3 gap-3 sm:max-w-lg">
                    <div v-if="detailSession.duration_min" class="min-w-0">
                        <p class="text-[13px] text-ink-3">Dauer</p>
                        <p class="truncate"><span class="font-rounded text-[30px] font-bold leading-9 tracking-tight tabular-nums text-ink">{{ detailSession.duration_min }}</span><span class="ml-1 text-[15px] font-semibold text-ink-3">min</span></p>
                    </div>
                    <div class="min-w-0">
                        <p class="text-[13px] text-ink-3">Übungen</p>
                        <p class="font-rounded text-[30px] font-bold leading-9 tracking-tight tabular-nums text-ink">{{ detailSession.exercises.length }}</p>
                    </div>
                    <div class="min-w-0">
                        <p class="text-[13px] text-ink-3">Sätze</p>
                        <p class="font-rounded text-[30px] font-bold leading-9 tracking-tight tabular-nums text-ink">{{ detailSession.exercises.reduce((n, e) => n + (Number(e.sets) || 0), 0) }}</p>
                    </div>
                </div>
                <div v-else-if="detailSwim" class="flex flex-wrap gap-x-7 gap-y-2">
                    <div>
                        <p class="text-[13px] text-ink-3">Strecke</p>
                        <p class="whitespace-nowrap"><span class="font-rounded text-[30px] font-bold leading-9 tracking-tight tabular-nums text-ink">{{ fmtNum(detailSwim.meters, 0) }}</span><span class="ml-1 text-[15px] font-semibold text-ink-3">m</span></p>
                    </div>
                    <div v-if="detailSession.duration_min">
                        <p class="text-[13px] text-ink-3">Dauer</p>
                        <p class="whitespace-nowrap"><span class="font-rounded text-[30px] font-bold leading-9 tracking-tight tabular-nums text-ink">~{{ detailSession.duration_min }}</span><span class="ml-1 text-[15px] font-semibold text-ink-3">min</span></p>
                    </div>
                    <div v-if="detailSwim.pace">
                        <p class="text-[13px] text-ink-3">Tempo</p>
                        <p class="whitespace-nowrap"><span class="font-rounded text-[30px] font-bold leading-9 tracking-tight tabular-nums text-ink">{{ detailSwim.pace }}</span><span class="ml-1 text-[13px] font-semibold text-ink-3">/100 m</span></p>
                    </div>
                </div>
                <div v-else class="grid grid-cols-[1fr_1fr_1.5fr] gap-3 sm:max-w-lg">
                    <div v-if="detailSession.distance_km" class="min-w-0">
                        <p class="text-[13px] text-ink-3">Distanz</p>
                        <p class="truncate"><span class="font-rounded text-[30px] font-bold leading-9 tracking-tight tabular-nums text-ink">{{ fmtNum(detailSession.distance_km) }}</span><span class="ml-1 text-[15px] font-semibold text-ink-3">km</span></p>
                    </div>
                    <div v-if="detailSession.duration_min" class="min-w-0">
                        <p class="text-[13px] text-ink-3">Dauer</p>
                        <p class="truncate"><span class="font-rounded text-[30px] font-bold leading-9 tracking-tight tabular-nums text-ink">{{ detailSession.duration_min }}</span><span class="ml-1 text-[15px] font-semibold text-ink-3">min</span></p>
                    </div>
                    <div v-if="detailPace" class="min-w-0">
                        <p class="text-[13px] text-ink-3">Pace</p>
                        <p class="whitespace-nowrap"><span class="font-rounded font-bold tracking-tight tabular-nums text-ink"
                            :class="detailPace.length > 5 ? 'text-[20px] leading-9' : 'text-[30px] leading-9'">{{ detailPace }}</span><span class="ml-1 text-[13px] font-semibold text-ink-3">/km</span></p>
                    </div>
                </div>

                <!--
                    Verpflegung aus festen Regeln (seit 20.12.2026, Mockup
                    „Zone3 Verpflegung“): unter den Zahlen, vor dem Ablauf.
                    Unter 75 Minuten steht nichts, außer an heißen Tagen.
                -->
                <FuelingCard v-if="!isCompletedSession && !isRaceSession && !detailIsStrength" :session-id="detailSession.id" />

                <!--
                    Ab lg zweispaltig: links der Text des Coaches, rechts der
                    Ablauf.
                -->
                <div class="grid grid-cols-1 gap-6 lg:grid-cols-2 lg:gap-8">

                    <p v-if="detailSession.description" class="text-[17px] leading-[25px] text-ink-2"
                        :class="{ 'lg:col-span-2': isCompletedSession || isRaceSession || detailIsStrength }">
                        {{ detailSession.description }}
                    </p>

                    <!-- Übungen: Liste mit Bild, am Desktop Übung rechts (Mockup „Kraft neu“) -->
                    <section v-if="detailIsStrength && detailSession.exercises && detailSession.exercises.length" class="lg:col-span-2">
                        <h3 class="mb-3 text-[22px] font-bold tracking-tight text-ink">Übungen</h3>
                        <StrengthSession ref="strengthRef" :session="detailSession" @updated="onStrengthUpdated" />
                    </section>

                    <!-- Trainingsstruktur -->
                    <section v-if="!isRaceSession && !isCompletedSession && !detailIsStrength"
                        :class="{ 'lg:col-span-2': !detailSession.description }">
                        <h3 class="mb-3 text-[22px] font-bold tracking-tight text-ink">Ablauf</h3>

                        <div v-if="stepsLoading" class="flex items-center gap-2 py-4 text-[13px] text-ink-3">
                            <ZoneSpinner class="h-4 w-4 shrink-0 text-accent" />
                            Struktur wird geladen…
                        </div>

                        <p v-else-if="stepsError" class="text-[13px] text-danger">{{ stepsError }}</p>

                        <p v-else-if="stepsNote" class="text-[15px] text-ink-3">{{ stepsNote }}</p>

                        <div v-else-if="aiSteps && aiSteps.length">
                            <!-- Verlaufsbalken: Breite = Zeitanteil, Höhe = Intensität -->
                            <div class="mb-4 flex h-2.5 gap-0.5 overflow-hidden rounded-full">
                                <div
                                    v-for="(s, i) in stepsWithReps"
                                    :key="i"
                                    :style="{ width: stepWidthPct(s) + '%' }"
                                    :class="stepColor(s)"
                                    :title="`${s.label}: ${stepAmount(s) ?? ''}`"
                                />
                            </div>

                            <div class="divide-y divide-line overflow-hidden rounded-card bg-surface-2">
                                <div v-for="(step, idx) in groupedSteps" :key="idx" class="px-4 py-3">
                                    <template v-if="step.isGroup">
                                        <div class="mb-2.5 flex items-center gap-2">
                                            <span class="font-rounded text-[17px] font-bold tabular-nums text-ink">{{ step.repetitions }} ×</span>
                                            <span class="text-[15px] font-semibold text-ink">{{ step.group_label || 'Intervall' }}</span>
                                        </div>
                                        <div class="space-y-2 pl-1">
                                            <div class="flex items-center gap-2.5">
                                                <span class="h-2 w-2 shrink-0 rounded-full" :class="stepColor(step)" />
                                                <span class="min-w-0 truncate text-[13px] font-medium text-ink-2">{{ step.label }}</span>
                                                <span class="ml-auto shrink-0 whitespace-nowrap text-[13px] tabular-nums text-ink-3">{{ stepAmount(step) }}</span>
                                                <span v-if="step.pace_target || stepPower(step)" class="min-w-16 whitespace-nowrap text-right text-[13px] font-semibold tabular-nums text-ink">
                                                    {{ paceValue(step.pace_target) || stepPower(step) }}
                                                </span>
                                            </div>
                                            <div v-if="step.pairedRest" class="flex items-center gap-2.5">
                                                <span class="h-2 w-2 shrink-0 rounded-full bg-surface-3" />
                                                <span class="min-w-0 truncate text-[13px] text-ink-3">{{ step.pairedRest.label }}</span>
                                                <span class="ml-auto shrink-0 whitespace-nowrap text-[13px] tabular-nums text-ink-3">{{ stepAmount(step.pairedRest) }}</span>
                                                <span class="w-16" />
                                            </div>
                                        </div>
                                    </template>

                                    <template v-else>
                                        <div class="flex items-center gap-2.5">
                                            <span class="h-2.5 w-2.5 shrink-0 rounded-full" :class="stepColor(step)" />
                                            <div class="min-w-0 flex-1">
                                                <p class="text-[13px] text-ink-3">
                                                    {{ stepLabel[step.type] ?? step.type }}<template v-if="step.swim && step.detail && step.detail !== step.label"> · {{ step.detail }}</template><template v-else-if="step.type === 'work' && step.zone && !step.swim"> · Zone {{ step.zone }}</template>
                                                </p>
                                                <p class="text-[13px] font-medium text-ink">{{ step.label }}</p>
                                            </div>
                                            <span class="shrink-0 whitespace-nowrap text-[13px] tabular-nums text-ink-3">{{ stepAmount(step) }}</span>
                                            <span v-if="step.pace_target || stepPower(step)" class="min-w-16 shrink-0 whitespace-nowrap text-right text-[13px] font-semibold tabular-nums text-ink">
                                                {{ paceValue(step.pace_target) || stepPower(step) }}
                                            </span>
                                        </div>
                                    </template>
                                </div>
                            </div>
                        </div>
                    </section>

                    <!-- Coach-Review -->
                    <section v-if="isCompletedSession && detailSession.coach_review" class="lg:col-span-2">
                        <h3 class="mb-3 text-[15px] font-semibold text-ink">{{ coachName }} über diese Einheit</h3>

                        <div class="rounded-card bg-accent-soft p-4">
                            <p class="whitespace-pre-line text-[15px] leading-relaxed text-accent-ink">{{ detailSession.coach_review }}</p>

                            <div v-if="detailSession.review_question && !detailSession.review_feedback" class="mt-4 border-t border-accent/20 pt-3.5">
                                <p class="mb-2.5 text-[15px] font-semibold text-accent-ink">{{ detailSession.review_question }}</p>
                                <div v-if="detailSession.review_options && detailSession.review_options.length" class="mb-2.5 flex flex-wrap gap-2">
                                    <button v-for="opt in detailSession.review_options" :key="opt"
                                        :disabled="reviewFeedbackSaving"
                                        class="rounded-full bg-surface px-3.5 py-2 text-[13px] font-semibold text-accent-ink transition-opacity hover:opacity-90 disabled:opacity-50"
                                        @click="submitReviewFeedback(opt)">
                                        {{ opt }}
                                    </button>
                                </div>
                                <div class="flex items-center gap-2">
                                    <input v-model="reviewFeedbackText" type="text" maxlength="300"
                                        placeholder="…oder eigene Antwort" class="z-input"
                                        @keyup.enter="submitReviewFeedback()" />
                                    <AppButton size="sm" :loading="reviewFeedbackSaving"
                                        :disabled="!reviewFeedbackText.trim()" @click="submitReviewFeedback()">
                                        Senden
                                    </AppButton>
                                </div>
                            </div>

                            <div v-else-if="detailSession.review_feedback" class="mt-4 border-t border-accent/20 pt-3.5">
                                <p v-if="detailSession.review_question" class="text-[15px] font-semibold text-accent-ink">
                                    {{ detailSession.review_question }}
                                </p>
                                <p class="mt-1 flex items-center gap-1.5 text-[13px] text-accent-ink">
                                    <svg class="h-4 w-4 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.5">
                                        <path stroke-linecap="round" stroke-linejoin="round" d="m4.5 12.75 6 6 9-13.5" />
                                    </svg>
                                    Deine Antwort: <span class="font-semibold">{{ detailSession.review_feedback }}</span>
                                </p>
                            </div>
                        </div>
                    </section>

                    <!-- Splits -->
                    <section v-if="isCompletedSession && detailLaps.length" class="lg:col-span-2">
                        <h3 class="mb-3 text-[15px] font-semibold text-ink">
                            Splits <span class="font-normal text-ink-3">· {{ detailLaps.length }} Runden</span>
                        </h3>

                        <div class="mb-4 flex h-14 items-end gap-0.5">
                            <div
                                v-for="(lap, i) in detailLaps"
                                :key="i"
                                :style="{
                                    width:  ((lap.moving_time || lap.elapsed_time || 0) / totalLapTime * 100).toFixed(2) + '%',
                                    height: lapHeightPct[i] + '%',
                                }"
                                class="rounded-t bg-warn"
                                :title="`Runde ${lap.index ?? i + 1}: ${lapDist(lap)} km · ${lapPace(lap)} min/km`"
                            />
                        </div>

                        <div class="overflow-x-auto">
                            <table class="w-full text-[13px]">
                                <thead>
                                    <tr class="text-left text-[13px] text-ink-3">
                                        <th class="pb-2 pr-3 font-medium">#</th>
                                        <th class="pb-2 pr-3 font-medium">Zeit</th>
                                        <th class="pb-2 pr-3 font-medium">Distanz</th>
                                        <th class="pb-2 pr-3 text-right font-medium">Pace</th>
                                        <th class="pb-2 text-right font-medium">Puls</th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y divide-line">
                                    <tr v-for="(lap, i) in detailLaps" :key="i">
                                        <td class="py-2 pr-3 font-semibold text-ink-3">{{ lap.index ?? i + 1 }}</td>
                                        <td class="py-2 pr-3 tabular-nums text-ink-2">{{ lapTime(lap.moving_time || lap.elapsed_time || 0) }}</td>
                                        <td class="py-2 pr-3 tabular-nums text-ink-2">{{ lapDist(lap) }} km</td>
                                        <td class="py-2 pr-3 text-right font-semibold tabular-nums text-ink">{{ lapPace(lap) }}</td>
                                        <td class="py-2 text-right tabular-nums text-ink-3">
                                            {{ lap.average_heartrate ? Math.round(lap.average_heartrate) + ' bpm' : '–' }}
                                        </td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                    </section>
                </div>

                <!-- Bewertung -->
                <section v-if="detailSession.status === 'completed'" class="border-t border-line pt-5">
                    <h3 class="mb-4 text-[15px] font-semibold text-ink">Einheit bewerten</h3>

                    <p class="z-label">Wie gut ist die Einheit gelaufen?</p>
                    <div class="flex gap-2">
                        <button v-for="n in 5" :key="n" @click="ratingValue = ratingValue === n ? 0 : n"
                            class="flex h-10 w-10 items-center justify-center rounded-field text-xl transition"
                            :class="n <= ratingValue ? 'scale-110 bg-warn-soft' : 'bg-surface-2 opacity-40 hover:opacity-70'">
                            ⭐
                        </button>
                    </div>

                    <p class="z-label mt-5">
                        Empfundene Anstrengung
                        <span class="font-normal text-ink-3">RPE {{ effortValue || '–' }}/10</span>
                    </p>
                    <input type="range" min="0" max="10" step="1" v-model.number="effortValue" class="z-range w-full" />
                    <div class="mt-1 flex justify-between text-[12px] text-ink-3">
                        <span>Sehr leicht</span><span>Maximal</span>
                    </div>

                    <p class="z-label mt-5">Notiz</p>
                    <textarea v-model="feelingNotes" rows="2" maxlength="300"
                        placeholder="Wie hat sich die Einheit angefühlt?" class="z-input resize-none" />

                    <AppButton block class="mt-4" :loading="ratingSaving"
                        :disabled="!ratingValue && !effortValue && !feelingNotes" @click="saveRating">
                        {{ ratingSaved ? 'Gespeichert' : 'Bewertung speichern' }}
                    </AppButton>
                </section>

                <!--
                    Was vorher als Knopfreihe unter jeder Karte stand. „Kein
                    Training" und „Löschen" gehen in der Liste auch per Wischen.
                -->
                <!--
                    Aktionen als gruppierte Liste (Mockup vom 28.10.2026) statt
                    einer Reihe blauer Wörter. Löschen steht für sich, in Rot.
                -->
                <div v-if="detailSession.type !== 'rest'" class="mt-2 space-y-3">
                    <div class="divide-y divide-line overflow-hidden rounded-card bg-surface-2">
                        <button v-if="detailSession.status === 'planned' && !isPastEvent && !detailIsStrength" type="button"
                            class="flex min-h-[52px] w-full items-center justify-between px-4 text-left text-[17px] text-ink transition-colors active:bg-surface-3"
                            @click="switchFromDetail(openWorkoutPicker)">
                            Eigenes Workout einsetzen
                            <svg class="h-3.5 w-2 shrink-0 text-ink-3" viewBox="0 0 8 14" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="m1 1 6 6-6 6" /></svg>
                        </button>
                        <button v-if="friendsOn && detailSession.status === 'planned' && !isPastEvent && isRunSession(detailSession) && detailSession.type !== 'race_prep'" type="button"
                            class="flex min-h-[52px] w-full items-center justify-between px-4 text-left text-[17px] text-ink transition-colors active:bg-surface-3"
                            @click="switchFromDetail((s) => { meetupFor = s.id; })">
                            Zusammen laufen
                            <svg class="h-3.5 w-2 shrink-0 text-ink-3" viewBox="0 0 8 14" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="m1 1 6 6-6 6" /></svg>
                        </button>
                        <button v-if="shareable(detailSession)" type="button"
                            class="flex min-h-[52px] w-full items-center justify-between gap-3 px-4 text-left text-[17px] text-ink transition-colors active:bg-surface-3"
                            @click="switchFromDetail((s) => { shareFor = s.id; })">
                            <span>Teilen <span class="block text-[13px] text-ink-3">Freunde, Crew, Story oder Link</span></span>
                            <svg class="h-3.5 w-2 shrink-0 text-ink-3" viewBox="0 0 8 14" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="m1 1 6 6-6 6" /></svg>
                        </button>
                        <SaveAsWorkoutRow v-if="isRunSession(detailSession) && detailSession.type !== 'race_prep'"
                            :session-id="detailSession.id" :steps="detailSession.steps?.length ? detailSession.steps : aiSteps" />
                        <button v-if="detailSession.status === 'planned' && detailSession.planned_date !== event.event_date" type="button"
                            class="flex min-h-[52px] w-full items-center justify-between px-4 text-left text-[17px] text-ink transition-colors active:bg-surface-3"
                            @click="switchFromDetail(openSkipModal)">
                            Kein Training
                            <svg class="h-3.5 w-2 shrink-0 text-ink-3" viewBox="0 0 8 14" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="m1 1 6 6-6 6" /></svg>
                        </button>
                    </div>
                    <button v-if="canChange(detailSession)" type="button"
                        class="flex min-h-[52px] w-full items-center justify-center rounded-card bg-surface-2 text-[17px] text-danger transition-colors active:bg-surface-3"
                        @click="switchFromDetail((s) => deleteSession(s, true))">
                        Einheit löschen
                    </button>
                </div>
            </div>

            <template v-if="detailSession" #footer>
                <!-- Kraft: abhaken, und mit Garmin dieselbe Uhr-Zeile wie beim Lauf (GarminStrengthBuilder). -->
                <div v-if="detailIsStrength && detailSession.status === 'planned' && !isPastEvent" class="space-y-2">
                    <template v-if="detailSession.exercises?.length">
                        <div v-if="garminSync && detailOnWatchSoon" class="flex items-center gap-2.5 rounded-card bg-surface-2 px-4 py-3">
                            <svg class="h-5 w-5 shrink-0 text-success" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="m4.5 12.75 6 6 9-13.5" /></svg>
                            <p class="text-[15px] text-ink-2">Steht automatisch auf deiner Garmin-Uhr.</p>
                        </div>
                        <AppButton v-else-if="garminConnected" variant="secondary" block @click="openGarminModal">
                            Zu Garmin senden
                        </AppButton>
                    </template>
                    <AppButton v-if="detailSession.can_train" block @click="strengthRef?.start()">Training starten</AppButton>
                    <AppButton
                        block
                        :variant="detailSession.can_train ? 'secondary' : 'primary'"
                        :loading="completingId === detailSession.id"
                        @click="completeSession(detailSession)"
                    >
                        Als erledigt markieren
                    </AppButton>
                </div>

                <!-- Radeinheit: ein Zwift-Workout statt eines Laufs für die Uhr. -->
                <div v-else-if="detailSession.zwo_url" class="space-y-2">
                    <p v-if="$page.props.auth.zwiftSync" class="text-center text-[13px] leading-snug text-ink-3">
                        Kommt über intervals.icu von selbst in Zwift, ROUVY oder MyWhoosh, sieben Tage vorher.
                    </p>
                    <AppButton :href="detailSession.zwo_url" external download block :variant="$page.props.auth.zwiftSync ? 'secondary' : 'primary'">
                        Für Zwift herunterladen
                    </AppButton>
                </div>

<!--
                    Der Knopf richtet sich nach der Uhr (Usability-Befund P2-11):
                    mit Garmin-Abgleich steht die Einheit der nächsten sieben
                    Tage schon auf der Uhr, ohne Garmin ist die Apple Watch der
                    Weg. „Zu Garmin senden“ bleibt für Tage hinter dem Fenster.
                -->
                <div v-else-if="!detailIsStrength && !isRaceSession && (!detailIsSwim || detailSwim)" class="space-y-2">
                    <div v-if="garminSync && detailOnWatchSoon" class="flex items-center gap-2.5 rounded-card bg-surface-2 px-4 py-3">
                        <svg class="h-5 w-5 shrink-0 text-success" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="m4.5 12.75 6 6 9-13.5" /></svg>
                        <p class="text-[15px] text-ink-2">Steht automatisch auf deiner Garmin-Uhr.</p>
                    </div>
                    <div v-else-if="corosSync && detailOnCorosSoon && !detailIsSwim" class="flex items-center gap-2.5 rounded-card bg-surface-2 px-4 py-3">
                        <svg class="h-5 w-5 shrink-0 text-success" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="m4.5 12.75 6 6 9-13.5" /></svg>
                        <p class="text-[15px] text-ink-2">Steht automatisch auf deiner COROS-Uhr.</p>
                    </div>
                    <template v-else>
                        <!-- In der App per WorkoutKit direkt auf die Watch, sonst .workout-Datei
                             (auf dem iPhone antippen → Fitness → Hinzufügen). Neben Garmin
                             nur, wenn dort „Plan automatisch auf die Uhr“ aus ist. -->
                        <WatchButton v-if="detailSession.watch_url" :key="detailSession.id" :session-id="detailSession.id"
                            :href="detailSession.watch_url" block v-slot="{ done, note }">
                            {{ done ? 'Auf der Apple Watch ✓' : (note || 'Auf die Apple Watch') }}
                        </WatchButton>
                        <AppButton v-if="garminConnected" :variant="detailSession.watch_url ? 'secondary' : 'primary'" block @click="openGarminModal">
                            <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M6 12 3.269 3.125A59.769 59.769 0 0 1 21.485 12 59.768 59.768 0 0 1 3.27 20.875L5.999 12Zm0 0h7.5" />
                            </svg>
                            Zu Garmin senden
                        </AppButton>
                        <AppButton v-else :href="route('profile.edit', { section: 'connections' })" variant="plain" block>
                            Garmin-Uhr verbinden
                        </AppButton>
                    </template>
                </div>
            </template>
        </AppSheet>

        <WeekAvailabilitySheet v-if="isPlanTab" navigable
            :show="laterWeeksOpen" :week="laterWeeksStart"
            @close="laterWeeksOpen = false"
            @saved="onLaterWeekSaved" />

        <!-- Plan abbrechen -->
        <ConfirmSheet
            :show="cancelModal"
            title="Plan wirklich abbrechen?"
            message="Der Plan wird deaktiviert. Deine bereits absolvierten Einheiten bleiben erhalten. Du kannst danach für jedes Event einen neuen Plan erstellen."
            cancel-label="Behalten"
            confirm-label="Plan abbrechen"
            :loading="cancelLoading"
            @confirm="cancelPlan"
            @close="cancelModal = false"
        />

        <!-- Zu Garmin senden -->
        <GarminSendSheet
            :show="garminModal"
            :connected="garminConnected"
            :sending="garminSending"
            :error="garminError"
            :success="garminSuccess"
            @send="sendToGarminConnect"
            @close="garminModal = false"
        />
        <DragGhost :drag="drag" />
        <SessionDetailSheet :session-id="planlessDetailId" @close="planlessDetailId = null"
            @changed="reloadAfterSheet" />
        <MeetupSheet :show="meetupFor !== null" :session-id="meetupFor" @close="meetupFor = null" />
        <ShareSessionSheet :show="shareFor !== null" :session-id="shareFor" @close="shareFor = null" @meetup="meetupFor = shareFor; shareFor = null" />
    </AuthenticatedLayout>
</template>
