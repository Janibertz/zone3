<script setup>
/**
 * Onboarding in vier Schritten: Ziel, Zeit, Uhr, Coach (seit 05.12.2026,
 * Design-Prüfung, Mockups „Onboarding 1 Ziel“, „2 Zeit“, „4 Plan“).
 *
 * Vorher elf Schritte. Jans Vorgabe: der Fortschrittsbalken ist das
 * Wichtigste, niemand soll erschlagen werden, und es soll sich anfühlen wie
 * „gleich geht es los“. Darum fragt die Seite nur, was der erste Plan
 * braucht; Kraft und Rad stehen danach in der Checkliste auf Heute,
 * Trainingsmodell und Pulswerte im Profil.
 *
 * In den ersten drei Schritten spricht Zone3 (das Zeichen in der Blase), im
 * vierten stellt sich der gewählte Coach vor. Jeder Schritt speichert beim
 * „Weiter“; wer zurückgeht oder von der Uhr-Anmeldung zurückkommt, findet
 * seine Angaben wieder (`prefill`).
 */
import { ref, computed, watch, onMounted, onBeforeUnmount, nextTick } from 'vue';
import { Head, Link, usePage, router } from '@inertiajs/vue3';
import axios from 'axios';
import SegmentedControl from '@/Components/UI/SegmentedControl.vue';
import AppButton from '@/Components/UI/AppButton.vue';
import PartnerLogo from '@/Components/Brand/PartnerLogo.vue';
import FormGroup from '@/Components/UI/FormGroup.vue';
import FormRow from '@/Components/UI/FormRow.vue';
import Toggle from '@/Components/UI/Toggle.vue';
import Wordmark from '@/Components/Brand/Wordmark.vue';
import CoachBubble from '@/Components/Onboarding/CoachBubble.vue';
import StepBar from '@/Components/Onboarding/StepBar.vue';
import { availabilityFeedback, goalFeedback, openGoalFeedback } from '@/Composables/useOnboardingFeedback';
import AppleHealthCard from '@/Components/Settings/AppleHealthCard.vue';
import HealthConnectCard from '@/Components/Settings/HealthConnectCard.vue';
import PolarConnection from '@/Components/Settings/PolarConnection.vue';
import WhoopConnection from '@/Components/Settings/WhoopConnection.vue';
import SuuntoConnection from '@/Components/Settings/SuuntoConnection.vue';
import IntervalsConnection from '@/Components/Settings/IntervalsConnection.vue';
import RouvyConnection from '@/Components/Settings/RouvyConnection.vue';
import { isAndroidApp, isIosApp } from '@/Composables/useNativeApp';
import { raceTime, raceTimeInput } from '@/Composables/useFormat';
import CoachAvatar from '@/Components/Coach/CoachAvatar.vue';
import AiConsentText from '@/Components/Consent/AiConsentText.vue';
import ZoneIcon from '@/Components/Brand/ZoneIcon.vue';
import { useBold } from '@/Composables/useBold';
import { useBelowLg } from '@/Composables/useBelowLg';
import TriGoalPicker from '@/Components/Triathlon/TriGoalPicker.vue';
import TriTimeStep from '@/Components/Triathlon/TriTimeStep.vue';
import OnboardingOneQuestion from '@/Components/Onboarding/OneQuestion/OnboardingOneQuestion.vue';
import { useOneQuestionOnboarding } from '@/Composables/useOneQuestionOnboarding';
import { triTimeFrom, triGrid, triSettings, TRI_DISTANCES } from '@/Composables/useTriathlon';

const props = defineProps({
    coaches:     Array,
    // Unter der Coach-Wahl: der Coach ändert den Ton, nicht den Plan.
    coachNote:   { type: String, default: '' },
    resumeStep:  { type: String, default: null },
    connections: { type: Object, default: () => ({ strava: null, garmin: null, garminAvailable: false, garminStatus: null, source: { current: 'strava', usable: [] } }) },
    // Was über jeder Frage steht — gepflegt unter /admin/onboarding-texts.
    coachTexts:  { type: Object, default: () => ({}) },
    // Was schon gespeichert ist: Ziel dieses Durchgangs, Wochenraster, Startumfang.
    prefill:     { type: Object, default: () => ({}) },
});

const page = usePage();
const user = computed(() => page.props.auth.user);
const firstName = computed(() => user.value?.name?.split(' ')[0] ?? '');
const say = (key) => props.coachTexts?.[key] ?? '';

// ── Schritte ──────────────────────────────────────────────────────────────
// Wer die Einrichtung mit laufendem Plan wiederholt, ändert sein Ziel unter
// „Rennen“ — hier fiele sonst ein Plan mit seinem Ziel auseinander.
const hasPlan   = !!props.prefill?.has_plan;
const firstPlan = !!props.prefill?.first_plan;
const steps = [
    { key: 'welcome' },
    ...(hasPlan ? [] : [{ key: 'goal' }]),
    { key: 'availability' },
    { key: 'connect' },
    { key: 'coach' },
];
const totalSteps = steps.length - 1; // Willkommen zählt nicht

// Zurück von Garmin, Strava oder Telegram geht es bei den Uhren weiter, nicht
// vorn. Ältere Schlüssel (`notify`, `history`) gehören heute dorthin.
const RESUME = { notify: 'connect', history: 'connect' };
const current = ref(Math.max(0, steps.findIndex(s => s.key === (RESUME[props.resumeStep] ?? props.resumeStep))));
const stepKey = computed(() => steps[current.value].key);

function go(index) {
    current.value = index;
    nextTick(() => window.scrollTo({ top: 0 }));
}
function nextStep() { if (current.value < steps.length - 1) go(current.value + 1); }
function back() { if (current.value > 0) go(current.value - 1); }

/** Die Meldung liegt sonst hinter dem festen Knopf — „Weiter“ schien nichts zu tun. */
async function showError() {
    await nextTick();
    document.querySelector('[data-error]')?.scrollIntoView({ behavior: 'smooth', block: 'center' });
}

// ════════════════════════════════════════════════════════════════════════
// 1 — Ziel
// ════════════════════════════════════════════════════════════════════════
const RACES = [
    { value: '5km',           label: '5 km',     distance: 5       },
    { value: '10km',          label: '10 km',    distance: 10      },
    { value: 'half_marathon', label: 'HM',       distance: 21.0975 },
    { value: 'marathon',      label: 'Marathon', distance: 42.195  },
];
const OTHER_RACES = [
    { value: 'custom',         label: 'Eigene Strecke' },
    { value: 'backyard_ultra', label: 'Backyard Ultra' },
];
// Die drei Ziele ohne Rennen sind die bestehenden Ausrichtungen mit neuen
// Namen (Jan, 05.12.2026) — kein neuer Plantyp.
const OPEN_GOALS = [
    { value: 'speed',    title: 'Schneller werden', text: '5 oder 10 km, ohne festen Termin' },
    { value: 'maintain', title: 'Fit bleiben',      text: 'Regelmäßig laufen, Form halten' },
    { value: 'base',     title: 'Wieder anfangen',  text: 'Nach Pause, Krankheit oder ganz neu' },
];
const BACKYARD_LAP_KM = 6.706;

const saved     = props.prefill?.goal ?? null;
const savedRace = saved && !saved.open ? saved : null;

const goalKind = ref(saved?.open ? (OPEN_GOALS.some(g => g.value === saved.open_focus) ? saved.open_focus : 'base') : 'race');
const speedDistance = ref(saved?.open && saved.race_distance === '5km' ? '5km' : '10km');
const goalForm = ref({
    race_distance:       savedRace?.race_distance ?? 'half_marathon',
    distance_km:         savedRace?.distance_km ?? 21.0975,
    race_date:           savedRace?.race_date ?? '',
    // null = keine Zielzeit. Freiwillig: ohne sie plant Zone3 aufs Ankommen.
    target_time_hours:   savedRace?.target_time_hours ?? null,
    target_time_minutes: savedRace?.target_time_minutes ?? 0,
    target_yards:        savedRace?.target_yards ?? null,
});
const goalErrors  = ref({});
const goalLoading = ref(false);

// Triathlon: geschlossene Beta, nur für freigeschaltete Konten (Jan, 20.12.2026).
// Dunkel und in Sportfarben wie das Mockup „Zone3 Triathlon T1“.
const triOffered = computed(() => !!page.props.auth?.triathlon || saved?.sport === 'triathlon');
const sport = ref(saved?.sport === 'triathlon' ? 'triathlon' : 'run');

// Eine Frage je Seite (seit 01.01.2027, nur in der Vorschau).
const oneQuestion = useOneQuestionOnboarding({
    triOffered,
    triActive: () => !!(props.prefill?.has_plan && props.prefill?.tri?.active),
});
const triGoal = ref({
    race_distance: saved?.sport === 'triathlon' ? saved.race_distance : 'tri_sprint',
    swim_m:  saved?.swim_m ?? null,
    bike_km: saved?.bike_km ?? null,
    run_km:  saved?.run_km ?? null,
    race_date: saved?.sport === 'triathlon' ? saved.race_date : (savedRace?.race_date ?? ''),
});
if (!TRI_DISTANCES.some(d => d.value === triGoal.value.race_distance)) triGoal.value.race_distance = 'tri_sprint';
watch(triGoal, () => { goalErrors.value = {}; }, { deep: true });

const otherRace  = computed(() => OTHER_RACES.some(r => r.value === goalForm.value.race_distance));
const isBackyard = computed(() => goalForm.value.race_distance === 'backyard_ultra');
const backyardKm = computed(() => goalForm.value.target_yards
    ? (Number(goalForm.value.target_yards) * BACKYARD_LAP_KM).toLocaleString('de-DE', { maximumFractionDigits: 1 })
    : null);
const hourOptions = computed(() => Array.from({ length: goalForm.value.race_distance === 'custom' ? 24 : 10 }, (_, i) => i));

function pickRace(value) {
    goalForm.value.race_distance = value;
    goalForm.value.distance_km = RACES.find(r => r.value === value)?.distance ?? null;
    if (value === 'backyard_ultra') goalForm.value.target_time_hours = null;
}

// Morgen ist der früheste Renntag (der Server verlangt „nach heute“).
const minDate = (() => {
    const d = new Date();
    d.setDate(d.getDate() + 1);
    return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
})();
const dateLabel = computed(() => {
    if (!goalForm.value.race_date) return '';
    const d = new Date(`${goalForm.value.race_date}T12:00:00`);
    return Number.isNaN(d.getTime()) ? '' : d.toLocaleDateString('de-DE', { day: 'numeric', month: 'long', year: 'numeric' });
});
// Am Desktop öffnet ein Klick auf ein Datumsfeld den Kalender nicht von selbst.
function openPicker(event) {
    try { event.target.showPicker?.(); } catch { /* schon offen oder nicht erlaubt */ }
}

const goalReply = computed(() => {
    if (goalKind.value !== 'race') return openGoalFeedback({ open_focus: goalKind.value, race_distance: speedDistance.value });
    const race = RACES.find(r => r.value === goalForm.value.race_distance) ?? { value: goalForm.value.race_distance, distance: null };
    return goalFeedback(goalForm.value, race);
});
// Eine Meldung gilt für die Eingabe, zu der sie kam — nach einer Änderung stünde sie sonst weiter da.
watch([goalForm, goalKind, speedDistance], () => { goalErrors.value = {}; }, { deep: true });
const goalErrorList = computed(() => [...new Set(Object.values(goalErrors.value ?? {}).map(e => e?.[0]).filter(Boolean))]);

async function submitGoal() {
    goalErrors.value  = {};
    goalLoading.value = true;
    try {
        if (sport.value === 'triathlon') {
            const t = triGoal.value;
            await axios.post(route('onboarding.goal'), {
                sport: 'triathlon',
                race_distance: t.race_distance,
                race_date: t.race_date,
                swim_m: t.swim_m, bike_km: t.bike_km, run_km: t.run_km,
            });
            nextStep();
            return;
        }
        const f = goalForm.value;
        const timed = !isBackyard.value && f.target_time_hours !== null;
        await axios.post(route('onboarding.goal'), goalKind.value === 'race'
            ? {
                race_distance:       f.race_distance,
                distance_km:         f.race_distance === 'custom' ? f.distance_km : (RACES.find(r => r.value === f.race_distance)?.distance ?? null),
                race_date:           f.race_date,
                target_time_hours:   timed ? f.target_time_hours : null,
                target_time_minutes: timed ? f.target_time_minutes : null,
                target_yards:        isBackyard.value ? f.target_yards : null,
            }
            : { goal_type: 'open', open_focus: goalKind.value, race_distance: goalKind.value === 'speed' ? speedDistance.value : null, open_test: true });
        nextStep();
    } catch (err) {
        goalErrors.value = err.response?.status === 422
            ? err.response.data.errors
            : { general: ['Speichern fehlgeschlagen. Bitte versuch es noch einmal.'] };
        showError();
    } finally {
        goalLoading.value = false;
    }
}

// ════════════════════════════════════════════════════════════════════════
// 2 — Zeit
// ════════════════════════════════════════════════════════════════════════
const days = [
    { key: 'monday',    label: 'Mo', full: 'Montag'     },
    { key: 'tuesday',   label: 'Di', full: 'Dienstag'   },
    { key: 'wednesday', label: 'Mi', full: 'Mittwoch'   },
    { key: 'thursday',  label: 'Do', full: 'Donnerstag' },
    { key: 'friday',    label: 'Fr', full: 'Freitag'    },
    { key: 'saturday',  label: 'Sa', full: 'Samstag'    },
    { key: 'sunday',    label: 'So', full: 'Sonntag'    },
];
const hoursLabel = (min) => (min < 60 ? `${min} min` : `${(min / 60).toLocaleString('de-DE')} h`);
const PER_DAY  = [30, 45, 60, 90];
const LONG_DAY = [60, 90, 120, 180];
const DETAIL_DURATIONS = [30, 45, 60, 90, 120, 180];
const FIXED_TYPES = [
    { value: 'interval',  label: 'Intervalle' },
    { value: 'tempo_run', label: 'Tempolauf' },
    { value: 'easy_run',  label: 'Lockerer Lauf' },
    { value: 'long_run',  label: 'Langer Lauf' },
];

/**
 * Passt ein gespeichertes Raster in die einfache Auswahl? Nur wenn genau ein
 * Tag länger ist als die anderen und nichts Besonderes daran hängt (fester
 * Termin, Abendfenster) — sonst öffnet sich „Tage einzeln“.
 */
function simpleFrom(grid) {
    const open = days.filter(d => grid?.[d.key]?.available);
    if (open.length < 2 || open.some(d => grid[d.key].fixed || grid[d.key].second_min)) return null;
    const minutes  = open.map(d => grid[d.key].duration_min);
    const distinct = [...new Set(minutes)].sort((a, b) => a - b);
    if (distinct.length !== 2 || minutes.filter(m => m === distinct[1]).length !== 1) return null;
    if (!PER_DAY.includes(distinct[0]) || !LONG_DAY.includes(distinct[1])) return null;
    return {
        days:    open.map(d => d.key),
        perDay:  distinct[0],
        longDay: open.find(d => grid[d.key].duration_min === distinct[1]).key,
        longMin: distinct[1],
    };
}

const savedGrid   = props.prefill?.availability ?? null;
const savedSimple = savedGrid ? simpleFrom(savedGrid) : null;

// Einfache Auswahl: Tage, Zeit an den meisten Tagen, der lange Tag.
const simple     = ref(!savedGrid || !!savedSimple);
const chosenDays = ref(savedSimple?.days ?? ['monday', 'wednesday', 'friday', 'saturday']);
const perDay     = ref(savedSimple?.perDay ?? 60);
const longDay    = ref(savedSimple?.longDay ?? 'saturday');
const longMin    = ref(savedSimple?.longMin ?? 90);

function toggleChosen(key) {
    const i = chosenDays.value.indexOf(key);
    if (i === -1) chosenDays.value.push(key); else chosenDays.value.splice(i, 1);
}

// Der lange Lauf liegt an einem der gewählten Tage: Samstag, sonst Sonntag, sonst der letzte.
const longDayOptions = computed(() => {
    const open = days.filter(d => chosenDays.value.includes(d.key));
    return open.map(d => ({ value: d.key, label: open.length <= 3 ? d.full : d.label }));
});
watch(chosenDays, (keys) => {
    if (keys.includes(longDay.value)) return;
    longDay.value = ['saturday', 'sunday'].find(k => keys.includes(k))
        ?? days.filter(d => keys.includes(d.key)).at(-1)?.key ?? 'saturday';
}, { deep: true });

// Der lange Tag ist länger als die anderen — sonst wüsste der Plan nicht, wohin mit dem langen Lauf.
const longMinOptions = computed(() => LONG_DAY.filter(m => m > perDay.value).map(m => ({ value: m, label: hoursLabel(m) })));
watch(perDay, (per) => {
    if (longMin.value <= per) longMin.value = per < 90 ? 90 : 120;
});

function gridFromSimple() {
    return Object.fromEntries(days.map(d => {
        const on = chosenDays.value.includes(d.key);
        return [d.key, { available: on, duration_min: on ? (d.key === longDay.value ? longMin.value : perDay.value) : 0 }];
    }));
}

// „Tage einzeln“: das Raster je Tag, mit festem Termin (Laufclub).
const grid = ref(savedGrid && !savedSimple ? JSON.parse(JSON.stringify(savedGrid)) : gridFromSimple());
for (const d of days) grid.value[d.key] ??= { available: false, duration_min: 0 };

function openDetail() {
    grid.value = gridFromSimple();
    simple.value = false;
}
function toggleDay(key) {
    const day = grid.value[key];
    day.available = !day.available;
    if (!day.available) {
        day.duration_min = 0;
        delete day.fixed;
        delete day.second_min;
    } else if (!day.duration_min) {
        day.duration_min = 60;
    }
}
function toggleFixed(key) {
    const day = grid.value[key];
    if (day.fixed) delete day.fixed; else day.fixed = { type: 'interval', label: '' };
}

const availability = computed(() => (simple.value ? gridFromSimple() : grid.value));
const anyDay = computed(() => days.some(d => availability.value[d.key]?.available));

// „Wie viel läufst du zurzeit?“ — der Startumfang, bis echte Läufe da sind.
// Wer schon Läufe im Konto hat, wird nicht gefragt: dann zählen die.
const VOLUMES = [
    { value: 'none',   label: 'Noch gar nicht' },
    { value: 'upto10', label: 'Bis 10 km' },
    { value: '10to25', label: '10–25 km' },
    { value: '25to40', label: '25–40 km' },
    { value: 'more',   label: 'Mehr' },
];
const askVolumeRun = !props.prefill?.has_runs;
// Ein Triathlonplan rechnet in Stunden, nicht mit dem Laufumfang — dort fragt der Schritt nicht danach.
const triPlan = computed(() => sport.value === 'triathlon' || (hasPlan && !!props.prefill?.tri?.active));
const triTime = ref(triTimeFrom(savedGrid, props.prefill?.tri ?? {}));
const askVolume = askVolumeRun;
const volume    = ref(props.prefill?.starting_volume ?? null);

const availabilityReply   = computed(() => availabilityFeedback(availability.value, days, askVolume ? volume.value : null));
const availabilityErrors  = ref([]);
const availabilityLoading = ref(false);
watch([availability, volume], () => { availabilityErrors.value = []; }, { deep: true });

async function submitAvailability() {
    availabilityErrors.value = [];
    if (triPlan.value) return submitTriTime();
    if (!anyDay.value) availabilityErrors.value.push('Wähle mindestens einen Tag.');
    if (askVolume && !volume.value) availabilityErrors.value.push('Wähle bitte, wie viel du zurzeit läufst.');
    if (availabilityErrors.value.length) return showError();

    availabilityLoading.value = true;
    try {
        await axios.post(route('onboarding.availability'), {
            availability:    availability.value,
            starting_volume: askVolume ? volume.value : null,
        });
        nextStep();
    } catch (err) {
        availabilityErrors.value = err.response?.status === 422
            ? [...new Set(Object.values(err.response.data.errors ?? {}).map(e => e?.[0]).filter(Boolean))]
            : ['Speichern fehlgeschlagen. Bitte versuch es noch einmal.'];
        showError();
    } finally {
        availabilityLoading.value = false;
    }
}

async function submitTriTime() {
    const grid = triGrid(triTime.value);
    if (!Object.values(grid).some(d => d.available)) {
        availabilityErrors.value = ['Wähle mindestens einen Tag.'];
        return showError();
    }
    availabilityLoading.value = true;
    try {
        await axios.post(route('onboarding.availability'), { availability: grid, starting_volume: null });
        await axios.post(route('triathlon.settings'), triSettings(triTime.value));
        nextStep();
    } catch (err) {
        availabilityErrors.value = err.response?.status === 422
            ? [...new Set(Object.values(err.response.data.errors ?? {}).map(e => e?.[0]).filter(Boolean))]
            : ['Speichern fehlgeschlagen. Bitte versuch es noch einmal.'];
        showError();
    } finally {
        availabilityLoading.value = false;
    }
}

// Mutiges Design (Paket 6, Boards „Onboarding“, 24.12.2026): nur in der
// Vorschau und am Telefon. Seit 24.12.2026 auch die Triathlon-Schritte (Jan:
// „jetzt im Triathlon Thread nachziehen“): dort Papier bzw. Nacht nach Gerät
// und Sportfarben aus den Tokens statt des festen dunklen Mockups T1.
const newLook = useBold();
const belowLg = useBelowLg();
const bold = computed(() => newLook.value && belowLg.value);

/** Ohne Vorschau stehen Ziel und Zeit eines Triathlons dunkel, wie im Mockup T1. */
const triStep = computed(() => (stepKey.value === 'goal' && sport.value === 'triathlon')
    || (stepKey.value === 'availability' && triPlan.value));
const darkStep = computed(() => triStep.value && !bold.value);

/** Coach-Farbe aus `avatar_color` (CoachVoice): Fläche und Kante. */
const COACH_TONES = {
    orange: { bg: 'bg-accent',     edge: 'border-accent' },
    blue:   { bg: 'bg-sport-race', edge: 'border-sport-race' },
    green:  { bg: 'bg-sport-easy', edge: 'border-sport-easy' },
    purple: { bg: 'bg-sport-bike', edge: 'border-sport-bike' },
};
const coachTone = (coach) => COACH_TONES[coach?.avatar_color] ?? COACH_TONES.orange;
const otherCoaches = computed(() => (props.coaches ?? []).filter(c => c.id !== selectedCoachId.value));

/** Platzhalter der Admin-Texte, wie in der Blase. */
const fill = (text, coach = null) => (text ?? '')
    .replaceAll('{name}', firstName.value || '')
    .replaceAll('{coach}', coach?.name ?? 'dein Coach')
    .replace(/\s+,/g, ',');

const longDayFull = computed(() => days.find(d => d.key === longDay.value)?.full ?? '');
const longDayPick = ref(false);

// ════════════════════════════════════════════════════════════════════════
// 3 — Uhr
// ════════════════════════════════════════════════════════════════════════
// Garmin und Strava gleichrangig, auch beide (Entscheidung von Jan,
// 28.10.2026). Jeder Weg führt zum Anbieter und zurück in diesen Schritt.
const stravaLinked = computed(() => !!props.connections?.strava);
// Strava nur nach Freischaltung (Jan, 03.11.2026).
const stravaOffered = computed(() => !!page.props.auth?.strava);
const garminLinked = computed(() => !!props.connections?.garmin);
// Apple Health gibt es nur in der iOS-App (HealthKit).
const iosApp       = isIosApp();
const appleConsent = computed(() => !!props.connections?.appleHealth?.consent_at);
// Health Connect gibt es nur in der Android-App.
const androidApp    = isAndroidApp();
const connectConsent = computed(() => !!props.connections?.healthConnect?.consent_at);
const anyLinked    = computed(() => stravaLinked.value || garminLinked.value || !!props.connections?.coros || !!props.connections?.polar || !!props.connections?.whoop || !!props.connections?.suunto || appleConsent.value || connectConsent.value);
const garminGranted = computed(() => {
    const c = props.connections?.garmin;
    if (!c) return '';
    return [c.activities && 'Aktivitäten', c.health && 'Erholungswerte', c.workouts && 'Workouts'].filter(Boolean).join(', ');
});

function connectStrava() { window.location.href = route('strava.connect'); }

// COROS: ohne Einwilligung nur der Plan auf die Uhr, mit Einwilligung auch
// Aktivitäten und Erholungswerte (COROS-Bedingung, wie im Profil).
const corosLinked    = computed(() => !!props.connections?.coros);
const corosReadsData = computed(() => !!props.connections?.coros?.reads_data);
const corosConsent   = ref(false);
const corosBusy      = ref(false);
function connectCoros() {
    corosBusy.value = true;
    router.post(route('coros.connect'), { ai_consent: corosConsent.value }, { onFinish: () => { corosBusy.value = false; } });
}

// Jede Uhr ist eine Zeile; Einwilligung und Knopf klappen beim Antippen auf.
const garminOpen    = ref(false);
const corosOpen     = ref(false);
const garminConsent = ref(false);
const garminBusy    = ref(false);
function connectGarmin() {
    if (!garminConsent.value) return;
    garminBusy.value = true;
    router.post(route('garmin.connect'), { ai_consent: true }, {
        onFinish: () => { garminBusy.value = false; },
    });
}

// Aus der Homescreen-App öffnet iOS den Rückweg von Garmin in Safari. Wer
// danach in die App zurückwechselt, sieht diese Seite im alten Stand —
// beim Zurückkommen deshalb die Verbindungen neu laden.
function refreshConnections() {
    if (!document.hidden && !oneQuestion.value && stepKey.value === 'connect') router.reload({ only: ['connections'] });
}
onMounted(() => document.addEventListener('visibilitychange', refreshConnections));
onBeforeUnmount(() => document.removeEventListener('visibilitychange', refreshConnections));

// Eine Quelle pro Athlet; wählbar, sobald mehrere liefern können.
const sourceOptions    = computed(() => [
    { value: 'strava', label: 'Strava' }, { value: 'garmin', label: 'Garmin' }, { value: 'coros', label: 'COROS' },
    { value: 'suunto', label: 'Suunto' }, { value: 'polar', label: 'Polar' }, { value: 'whoop', label: 'WHOOP' }, { value: 'apple', label: 'Apple' },
    { value: 'health_connect', label: 'Health Connect' },
].filter((o) => (props.connections?.source?.usable ?? []).includes(o.value)));
const sourceChoosable  = computed(() => (props.connections?.source?.usable ?? []).length > 1);
const sourceValue      = ref(props.connections?.source?.current ?? 'strava');
watch(() => props.connections?.source?.current, (now) => { if (now) sourceValue.value = now; });
watch(sourceValue, (source, previous) => {
    if (source === props.connections?.source?.current) return;
    router.patch(route('profile.activity-source'), { source }, {
        preserveScroll: true,
        preserveState: true,
        onError: () => { sourceValue.value = previous; },
    });
});

// ── Aus einer Bestzeit schätzen (freiwillig) ────────────────────────────
// Ohne Läufe kennt Zone3 kein Tempo. Eine Bestzeit reicht für den Anfang;
// die Schwelle kommt daraus über den VDOT, der Puls aus dem Alter.
// Eine Zahl ohne Doppelpunkt sind Minuten („55“ ist 55:00, raceTime), wie im
// neuen Onboarding (Jan, 01.01.2027).
const BEST_EXAMPLES = { '5km': '25:00', '10km': '55:00', half_marathon: '1:55:00', marathon: '4:00:00' };
const BEST_TYPED = { '5km': '25', '10km': '55', half_marathon: '115', marathon: '240' };
const bestOpen    = ref(false);
const bestForm    = ref({ race_distance: '10km', race_time: '', age: '' });
const bestErrors  = ref([]);
const bestHint    = ref(null);   // „Meintest du 5 km?“
const bestLoading = ref(false);
const threshold   = ref(props.prefill?.threshold ?? null);
const bestSaved   = ref(false);
const bestMeant   = computed(() => raceTime(bestForm.value.race_time, bestForm.value.race_distance));
const bestLine    = computed(() => bestMeant.value
    ? `Gilt als ${bestMeant.value} ${bestMeant.value.split(':').length === 3 ? 'Std.' : 'Min.'}`
    : `In Minuten, z. B. ${BEST_TYPED[bestForm.value.race_distance]} für ${BEST_EXAMPLES[bestForm.value.race_distance]}`);

async function saveBest() {
    bestErrors.value  = [];
    bestHint.value    = null;
    bestLoading.value = true;
    try {
        const { data } = await axios.post(route('onboarding.estimate-profile'), { ...bestForm.value, race_time: bestMeant.value ?? bestForm.value.race_time });
        await axios.post(route('onboarding.profile'), data);
        threshold.value = data.threshold_speed;
        bestSaved.value = true;
        bestOpen.value  = false;
    } catch (err) {
        const body = err.response?.data ?? {};
        bestErrors.value = err.response?.status === 422
            ? [...new Set(Object.values(body.errors ?? {}).map(e => e?.[0]).filter(Boolean))]
            : ['Das hat nicht geklappt. Bitte versuch es noch einmal.'];
        bestHint.value = RACES.find(r => r.value === body.suggestion) ?? null;
    } finally {
        bestLoading.value = false;
    }
}
function takeHint() {
    bestForm.value.race_distance = bestHint.value.value;
    saveBest();
}

// ── Bisherige Läufe als FIT-Dateien (13.11.2026) ────────────────────────
// Strava, COROS (mit Einwilligung), Suunto und Apple Health bringen die
// letzten Wochen selbst mit; Garmin schickt nur Neues.
const historyCovered = computed(() => stravaLinked.value || corosReadsData.value || appleConsent.value
    || !!props.connections?.suunto
    || (props.connections?.activityCount ?? 0) >= 5);

const historyOpen   = ref(false);
const historyInput  = ref(null);
const historyBusy   = ref(false);
const historyDone   = ref(0);
const historyTotal  = ref(0);
const historyCounts = ref({ imported: 0, known: 0, skipped: 0, unreadable: 0 });
const historyError  = ref(null);
const historyAny    = computed(() => historyCounts.value.imported + historyCounts.value.known > 0);
let historyClosed   = false;

function pickHistory() { historyInput.value?.click(); }

async function uploadHistory(event) {
    const files = Array.from(event.target.files ?? []);
    event.target.value = '';
    if (!files.length) return;

    historyBusy.value  = true;
    historyError.value = null;
    historyDone.value  = 0;
    historyTotal.value = files.length;
    historyClosed      = false;

    // Nacheinander: ein Request je Datei hält den Webprozess nur kurz, und
    // der Fortschritt stimmt.
    for (const file of files) {
        const body = new FormData();
        body.append('file', file);
        try {
            const { data } = await axios.post(route('activities.upload-history'), body);
            for (const k of Object.keys(historyCounts.value)) historyCounts.value[k] += data[k] ?? 0;
        } catch (err) {
            historyCounts.value.unreadable++;
            historyError.value = err.response?.data?.errors?.file?.[0] ?? null;
        }
        historyDone.value++;
    }

    historyBusy.value = false;
}

/** Nach dem Verlauf einmal die Schwelle anstoßen, dann weiter. */
async function leaveConnect() {
    if (historyAny.value && !historyClosed) {
        historyClosed = true;
        try { await axios.post(route('activities.upload-history.done')); } catch { /* Schwelle kommt dann mit dem nächsten Lauf */ }
    }
    nextStep();
}

// ════════════════════════════════════════════════════════════════════════
// 4 — Coach
// ════════════════════════════════════════════════════════════════════════
const SPECIALTY = { motivator: 'Motivator', strategist: 'Strategin', companion: 'Begleiter', ultra: 'Ultra' };

const selectedCoachId = ref(user.value?.coach_id ?? props.coaches?.find(c => c.slug === 'max')?.id ?? null);
const activeCoach     = computed(() => props.coaches?.find(c => c.id === selectedCoachId.value) ?? null);
const aiConsent       = ref(!!user.value?.ai_coach_consent_at);
const coachLoading    = ref(false);
const coachError      = ref(null);
watch(aiConsent, () => { coachError.value = null; });

async function finish() {
    coachError.value = null;
    // Ohne Einwilligung in die KI gibt es keinen Plan (App Store 5.1.2(i)).
    if (!aiConsent.value) {
        coachError.value = 'Setze bitte den Haken: ohne die Einwilligung kann dein Coach keinen Plan schreiben.';
        return;
    }
    if (!selectedCoachId.value) return;

    coachLoading.value = true;
    try {
        await axios.post(route('onboarding.coach'), { coach_id: selectedCoachId.value, ai_consent: true });
    } catch {
        coachError.value   = 'Speichern fehlgeschlagen. Bitte versuch es noch einmal.';
        coachLoading.value = false;
        return;
    }
    // Der Server entscheidet, wohin es geht: „Dein Plan steht“ (erster Plan),
    // Interview (späterer Plan) oder Heute (Plan läuft schon).
    router.post(route('onboarding.complete'), {}, { onError: () => { coachLoading.value = false; } });
}

/** Der Knopf unten: je Schritt eine Aktion. */
const bar = computed(() => {
    switch (stepKey.value) {
        case 'goal':
            return { label: 'Weiter', run: submitGoal, loading: goalLoading.value };
        case 'availability':
            return { label: 'Weiter', run: submitAvailability, loading: availabilityLoading.value };
        case 'connect':
            return { label: anyLinked.value ? 'Weiter' : 'Ohne Uhr weiter', run: leaveConnect, disabled: historyBusy.value };
        case 'coach':
            return { label: firstPlan ? 'Plan erstellen' : (hasPlan ? 'Fertig' : 'Weiter zum Plan'), run: finish, loading: coachLoading.value };
        default:
            return {};
    }
});
</script>

<template>
    <OnboardingOneQuestion v-if="oneQuestion" v-bind="$props" />

    <Head v-if="!oneQuestion" title="Willkommen" />

    <div v-if="!oneQuestion" class="min-h-screen transition-colors duration-300" :class="darkStep ? 'bg-[#0B0B12] text-white' : 'bg-canvas text-ink'">

        <!-- ── Willkommen ──
             Vollbild mit Foto (09.11.2026, Mockup 5): der erste Eindruck nach
             der Anmeldung. Der Balken steht schon da, noch leer — vier kurze
             Fragen, mehr kommt nicht. -->
        <div v-if="stepKey === 'welcome' && bold" data-bold-onboarding="welcome" class="fixed inset-0 z-20 overflow-y-auto bg-accent text-[#0B0B12]">
            <img src="/images/moments/bestzeit.jpg" alt="" aria-hidden="true"
                class="onb-photo-img pointer-events-none absolute inset-x-0 top-0 w-full object-cover object-[30%_center]" />
            <div class="relative flex min-h-full flex-col">
                <div class="onb-photo shrink-0" />
                <div class="relative flex flex-1 flex-col bg-accent px-[22px] pb-[max(env(safe-area-inset-bottom),18px)] pt-[96px]"
                    style="clip-path: polygon(0 70px, 100% 0, 100% 100%, 0 100%);">
                    <span class="absolute right-5 top-[44px] rotate-[8deg] rounded-[10px] bg-sport-long px-3 py-1.5 text-[14px] font-black text-[#0B0B12] motion-reduce:rotate-0">2 Minuten</span>
                    <Wordmark class="h-[22px] self-start text-[#0B0B12]" />
                    <h1 class="mt-4 text-[50px] font-black leading-[0.95] tracking-[-0.045em] max-[359px]:text-[40px]">
                        Dein Plan.<br>In {{ totalSteps === 4 ? 'vier' : 'drei' }} Schritten.
                    </h1>
                    <p class="mt-3.5 text-[16px] font-bold leading-snug">
                        <template v-if="totalSteps === 4">Ziel, Zeit, Uhr, Coach. Danach steht deine erste Woche.</template>
                        <template v-else-if="firstPlan">Zeit, Uhr, Coach. Danach steht deine erste Woche.</template>
                        <template v-else>Zeit, Uhr, Coach. Danach ist alles wieder eingestellt.</template>
                    </p>
                    <div class="min-h-[28px] flex-1" />
                    <button type="button"
                        class="flex h-14 w-full shrink-0 items-center justify-center rounded-full bg-[#0B0B12] text-[18px] font-black text-white transition active:scale-[0.97]"
                        @click="nextStep">
                        Los geht’s
                    </button>
                </div>
            </div>
        </div>

        <div v-else-if="stepKey === 'welcome'" class="fixed inset-0 z-20 overflow-y-auto bg-black text-white">
            <img src="/images/moments/bestzeit.jpg" alt="" aria-hidden="true"
                class="pointer-events-none fixed inset-0 h-full w-full object-cover object-[30%_center]" />
            <div class="pointer-events-none fixed inset-0" aria-hidden="true"
                style="background: linear-gradient(to bottom, rgba(0,0,0,0.4) 0%, rgba(0,0,0,0) 22%, rgba(0,0,0,0.25) 42%, rgba(0,0,0,0.9) 66%, #000 100%);" />

            <div class="relative mx-auto flex min-h-full max-w-xl flex-col px-5 pb-[max(env(safe-area-inset-bottom),16px)] pt-[max(env(safe-area-inset-top),16px)]">
                <StepBar class="mt-3.5" :step="0" :total="totalSteps" on-photo />

                <div class="min-h-[30vh] flex-1" />

                <Wordmark class="h-6 self-start text-white" />
                <h1 class="mt-4 text-[40px] font-extrabold leading-[1.02] tracking-[-0.04em]">Schön, dass du da bist, {{ firstName }}.</h1>
                <p class="mt-3 text-[17px] leading-snug text-white/80">
                    <template v-if="firstPlan">{{ totalSteps === 4 ? 'Vier' : 'Drei' }} kurze Fragen, dann steht dein erster Plan.</template>
                    <template v-else-if="hasPlan">Drei kurze Fragen, dann ist alles wieder eingestellt.</template>
                    <template v-else>Vier kurze Fragen, dann geht es an deinen Plan.</template>
                    Er richtet sich nach deinem Ziel, deiner Zeit und deiner Uhr.
                </p>
                <ul class="mt-5 space-y-2.5">
                    <li v-for="line in ['Ein Coach, der mitdenkt', 'Jede Einheit direkt auf der Uhr', 'Der Plan folgt deiner Tagesform']" :key="line"
                        class="flex items-center gap-3 text-[17px]">
                        <span class="flex h-7 w-7 shrink-0 items-center justify-center rounded-full bg-accent/25 text-[#2997ff]">
                            <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 12l5 5 9-10" /></svg>
                        </span>
                        {{ line }}
                    </li>
                </ul>

                <button type="button"
                    class="mt-8 flex h-[54px] w-full items-center justify-center rounded-full bg-white text-[19px] font-bold text-black transition active:scale-[0.97]"
                    @click="nextStep">
                    Los geht’s
                </button>
            </div>
        </div>

        <template v-else>
            <div class="mx-auto max-w-xl px-5 pt-[max(env(safe-area-inset-top),16px)]">
                <StepBar class="mt-3.5" :step="current" :total="totalSteps" back :tri="darkStep" :bold="bold" @back="back" />
            </div>

            <main class="mx-auto flex max-w-xl flex-col px-5 pt-[22px]" :class="[stepKey === 'coach' ? 'pb-64' : 'pb-40', bold ? 'gap-3.5' : 'gap-[18px]']" :data-bold-onboarding="bold ? stepKey : null">

                <!-- ══ 1 · Ziel ══ -->
                <!-- ══ 1 · Ziel, Triathlon (geschlossene Beta) ══ -->
                <template v-if="stepKey === 'goal' && sport === 'triathlon' && bold">
                    <h1 class="text-[38px] font-black leading-[0.98] tracking-[-0.045em] text-ink max-[359px]:text-[32px]">Was willst du finishen?</h1>
                    <div class="flex items-center gap-3">
                        <ZoneIcon class="h-9 w-9 shrink-0 !rounded-[12px]" />
                        <p class="min-w-0 flex-1 text-[14px] font-semibold leading-snug text-ink-2">Schwimmen, Rad, Laufen: wähl deine Distanz, den Rest bauen wir drumherum.</p>
                    </div>
                    <div class="flex flex-wrap gap-1.5" role="radiogroup" aria-label="Sportart">
                        <button type="button" role="radio" aria-checked="false" class="h-9 rounded-full bg-surface px-3.5 text-[14px] font-extrabold text-ink-2 active:scale-[0.97]" @click="sport = 'run'">Laufen</button>
                        <button type="button" role="radio" aria-checked="true" class="h-9 rounded-full bg-ink px-3.5 text-[14px] font-extrabold text-canvas">Triathlon <span class="text-[11px] opacity-60">Beta</span></button>
                        <span class="flex h-9 items-center whitespace-nowrap rounded-full border-2 border-dashed border-ink/20 px-3 text-[14px] font-extrabold text-ink-3">Hyrox · bald</span>
                    </div>
                    <TriGoalPicker v-model="triGoal" sticker bold :min-date="minDate" />
                    <p v-for="msg in goalErrorList" :key="msg" data-error role="alert" class="mx-1 text-[15px] font-bold leading-snug text-danger">{{ msg }}</p>
                </template>

                <template v-else-if="stepKey === 'goal' && sport === 'triathlon'">
                    <h1 class="text-[38px] font-black leading-[0.95] tracking-[-0.045em]">Was willst<br>du finishen?</h1>
                    <div class="flex gap-1.5" role="radiogroup" aria-label="Sportart">
                        <button type="button" role="radio" aria-checked="false" class="tri-k rounded-full bg-[#1C1C26] px-3 py-2 text-[#A1A1AA] active:scale-[0.97]" @click="sport = 'run'">Laufen</button>
                        <button type="button" role="radio" aria-checked="true" class="tri-k rounded-full bg-white px-3 py-2 text-[#0B0B12]">Triathlon</button>
                        <span class="tri-k rounded-full border-[1.5px] border-dashed border-[#3F3F4A] px-3 py-2 text-[#8B8B96]">Hyrox · bald</span>
                    </div>
                    <TriGoalPicker v-model="triGoal" sticker :min-date="minDate" />
                    <p v-for="msg in goalErrorList" :key="msg" data-error role="alert" class="mx-1 text-[15px] leading-snug text-[#FF8A80]">{{ msg }}</p>
                </template>

                <template v-else-if="stepKey === 'goal' && bold">
                    <h1 class="text-[38px] font-black leading-[0.98] tracking-[-0.045em] text-ink max-[359px]:text-[32px]">Worauf trainierst du?</h1>
                    <div class="flex items-center gap-3">
                        <ZoneIcon class="h-9 w-9 shrink-0 !rounded-[12px]" />
                        <p class="min-w-0 flex-1 text-[14px] font-semibold leading-snug text-ink-2">{{ fill(say('goal')) }}</p>
                    </div>
                    <div v-if="triOffered" class="flex gap-1.5" role="radiogroup" aria-label="Sportart">
                        <button type="button" role="radio" aria-checked="true" class="h-9 rounded-full bg-ink px-3.5 text-[14px] font-extrabold text-canvas">Laufen</button>
                        <button type="button" role="radio" aria-checked="false" class="h-9 rounded-full bg-surface px-3.5 text-[14px] font-extrabold text-ink-2 active:scale-[0.97]" @click="sport = 'triathlon'">Triathlon <span class="text-[11px] text-ink-3">Beta</span></button>
                    </div>

                    <div class="flex rounded-full bg-surface p-1" role="radiogroup" aria-label="Dein Ziel">
                        <button type="button" role="radio" :aria-checked="goalKind === 'race'"
                            class="h-10 flex-1 rounded-full text-[14px] font-extrabold transition active:scale-[0.97]"
                            :class="goalKind === 'race' ? 'bg-ink text-canvas' : 'text-ink-2'" @click="goalKind = 'race'">Rennen</button>
                        <button type="button" role="radio" :aria-checked="goalKind !== 'race'"
                            class="h-10 flex-1 rounded-full text-[14px] font-extrabold transition active:scale-[0.97]"
                            :class="goalKind !== 'race' ? 'bg-ink text-canvas' : 'text-ink-2'" @click="goalKind === 'race' && (goalKind = 'speed')">Ohne Rennen</button>
                    </div>

                    <template v-if="goalKind === 'race'">
                        <p class="mx-1 mt-1 text-[11px] font-extrabold uppercase tracking-[0.08em] text-ink-3">Distanz</p>
                        <div class="grid grid-cols-2 gap-2.5" role="radiogroup" aria-label="Distanz">
                            <button v-for="r in RACES" :key="r.value" type="button" role="radio" :aria-checked="goalForm.race_distance === r.value"
                                class="flex h-16 items-center justify-center rounded-[20px] text-[18px] max-[359px]:text-[16px] font-black tracking-[-0.02em] transition active:scale-[0.97]"
                                :class="goalForm.race_distance === r.value ? 'bg-sport-race text-[#0B0B12] -rotate-[1.5deg] motion-reduce:rotate-0' : 'bg-surface text-ink'"
                                @click="pickRace(r.value)">{{ r.value === 'half_marathon' ? 'Halbmarathon' : r.label }}</button>
                        </div>
                        <button v-if="!otherRace" type="button" class="mx-1 self-start text-[14px] font-extrabold text-accent active:opacity-60" @click="pickRace('custom')">
                            Andere Strecke oder Backyard Ultra
                        </button>
                        <template v-else>
                            <div class="grid grid-cols-2 gap-2.5" role="radiogroup" aria-label="Andere Strecke">
                                <button v-for="r in OTHER_RACES" :key="r.value" type="button" role="radio" :aria-checked="goalForm.race_distance === r.value"
                                    class="flex h-14 items-center justify-center rounded-[20px] px-2 text-[15px] font-black transition active:scale-[0.97]"
                                    :class="goalForm.race_distance === r.value ? 'bg-sport-race text-[#0B0B12]' : 'bg-surface text-ink'"
                                    @click="pickRace(r.value)">{{ r.label }}</button>
                            </div>
                            <label v-if="!isBackyard" class="flex min-h-[60px] items-center justify-between gap-3 rounded-[20px] bg-surface px-4">
                                <span class="text-[15px] font-extrabold">Strecke</span>
                                <span class="flex items-baseline gap-1 text-[17px] font-black">
                                    <input v-model.number="goalForm.distance_km" type="number" inputmode="decimal" min="0.1" max="500" step="0.1" placeholder="z. B. 15"
                                        class="z-inline w-24 !text-accent" />
                                    <span class="text-ink-3">km</span>
                                </span>
                            </label>
                            <label v-else class="flex min-h-[60px] items-center justify-between gap-3 rounded-[20px] bg-surface px-4">
                                <span class="text-[15px] font-extrabold">Runden <span class="block text-[12px] font-bold text-ink-3">zu je einer Stunde</span></span>
                                <input v-model.number="goalForm.target_yards" type="number" inputmode="numeric" min="1" max="100" placeholder="z. B. 12"
                                    class="z-inline w-20 text-[17px] font-black !text-accent" />
                            </label>
                        </template>

                        <label class="relative flex min-h-[60px] items-center justify-between gap-3 rounded-[20px] bg-surface px-4">
                            <span class="text-[15px] font-extrabold">Wann</span>
                            <span class="text-[17px] font-black" :class="dateLabel ? 'text-ink' : 'text-accent'">{{ dateLabel || 'Wählen' }}</span>
                            <input v-model="goalForm.race_date" type="date" :min="minDate" aria-label="Datum des Rennens"
                                class="absolute inset-0 h-full w-full cursor-pointer text-[17px] opacity-0" @click="openPicker" />
                        </label>
                        <div v-if="!isBackyard" class="flex min-h-[60px] items-center justify-between gap-3 rounded-[20px] bg-surface px-4">
                            <span class="text-[15px] font-extrabold">Zielzeit <span class="block text-[12px] font-bold text-ink-3">freiwillig</span></span>
                            <span class="flex items-center gap-2 text-[17px] font-black">
                                <select v-model="goalForm.target_time_hours" aria-label="Zielzeit, Stunden" class="z-inline cursor-pointer appearance-none !text-accent">
                                    <option :value="null">keine</option>
                                    <option v-for="h in hourOptions" :key="h" :value="h">{{ h }} h</option>
                                </select>
                                <select v-if="goalForm.target_time_hours !== null" v-model="goalForm.target_time_minutes" aria-label="Zielzeit, Minuten"
                                    class="z-inline cursor-pointer appearance-none !text-accent">
                                    <option v-for="m in 60" :key="m" :value="m - 1">{{ String(m - 1).padStart(2, '0') }} min</option>
                                </select>
                            </span>
                        </div>
                        <p v-else-if="backyardKm" class="mx-1 text-[13px] font-bold text-ink-3">{{ goalForm.target_yards }} Runden sind {{ backyardKm }} km.</p>
                    </template>

                    <div v-else class="flex flex-col gap-2.5" role="radiogroup" aria-label="Ziel ohne Rennen">
                        <div v-for="g in OPEN_GOALS" :key="g.value" class="rounded-[20px] transition"
                            :class="goalKind === g.value ? 'bg-sport-race text-[#0B0B12] -rotate-[1deg] motion-reduce:rotate-0' : 'bg-surface text-ink'">
                            <button type="button" role="radio" :aria-checked="goalKind === g.value"
                                class="block w-full px-4 py-3.5 text-left active:opacity-70" @click="goalKind = g.value">
                                <span class="block text-[18px] font-black tracking-[-0.02em]">{{ g.title }}</span>
                                <span class="block text-[13px] font-bold" :class="goalKind === g.value ? '' : 'text-ink-3'">{{ g.text }}</span>
                            </button>
                            <div v-if="g.value === 'speed' && goalKind === 'speed'" class="flex gap-2 px-4 pb-3.5" role="radiogroup" aria-label="Distanz">
                                <button v-for="d in ['5km', '10km']" :key="d" type="button" role="radio" :aria-checked="speedDistance === d"
                                    class="h-11 flex-1 rounded-full text-[15px] font-black transition active:scale-[0.97]"
                                    :class="speedDistance === d ? 'bg-[#0B0B12] text-white' : 'bg-white/35 text-[#0B0B12]'"
                                    @click="speedDistance = d">{{ d === '5km' ? '5 km' : '10 km' }}</button>
                            </div>
                        </div>
                    </div>

                    <p v-for="msg in goalErrorList" :key="msg" data-error role="alert" class="mx-1 text-[15px] font-bold leading-snug text-danger">{{ msg }}</p>
                    <p v-if="goalReply" aria-live="polite" class="rounded-[20px] bg-sport-race px-4 py-3.5 text-[15px] font-extrabold leading-snug text-[#0B0B12]">{{ fill(goalReply) }}</p>
                </template>

                <template v-else-if="stepKey === 'goal'">
                    <h1 class="text-[34px] font-black leading-[1.1] tracking-[-0.035em]">Worauf trainierst du hin?</h1>
                    <div v-if="triOffered" class="flex gap-1.5" role="radiogroup" aria-label="Sportart">
                        <button type="button" role="radio" aria-checked="true" class="h-9 rounded-full bg-accent px-3.5 text-[15px] font-semibold text-on-accent">Laufen</button>
                        <button type="button" role="radio" aria-checked="false" class="h-9 rounded-full bg-surface-2 px-3.5 text-[15px] font-semibold text-ink-2 active:scale-[0.97]" @click="sport = 'triathlon'">Triathlon <span class="text-[12px] text-ink-3">Beta</span></button>
                    </div>
                    <CoachBubble :name="firstName" :text="say('goal')" />

                    <div class="overflow-hidden rounded-[14px] bg-surface" role="radiogroup" aria-label="Dein Ziel">
                        <!-- Ein Rennen -->
                        <div>
                            <button type="button" role="radio" :aria-checked="goalKind === 'race'"
                                class="flex w-full items-center gap-3 px-4 text-left transition-colors active:bg-surface-2"
                                :class="goalKind === 'race' ? 'pb-0 pt-3.5' : 'py-3.5'" @click="goalKind = 'race'">
                                <span class="min-w-0 flex-1">
                                    <span class="block text-[17px]" :class="goalKind === 'race' ? 'font-bold' : ''">Ein Rennen</span>
                                    <span v-if="goalKind !== 'race'" class="block text-[13px] text-ink-3">5 km bis Marathon, mit Datum</span>
                                </span>
                                <span v-if="goalKind === 'race'" class="flex h-5 w-5 shrink-0 items-center justify-center rounded-full bg-accent text-on-accent" aria-hidden="true">
                                    <svg class="h-3 w-3" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3.4" stroke-linecap="round" stroke-linejoin="round"><path d="M5 12.5l4.5 4.5L19 7" /></svg>
                                </span>
                            </button>

                            <div v-if="goalKind === 'race'" class="px-4 pb-1.5">
                                <SegmentedControl class="mt-2.5" size="lg" aria-label="Distanz"
                                    :model-value="goalForm.race_distance" :options="RACES" @update:model-value="pickRace" />

                                <button v-if="!otherRace" type="button" class="mt-2 text-[13px] text-accent active:opacity-60" @click="pickRace('custom')">
                                    Andere Strecke oder Backyard Ultra
                                </button>
                                <template v-else>
                                    <SegmentedControl class="mt-2" size="lg" aria-label="Andere Strecke"
                                        :model-value="goalForm.race_distance" :options="OTHER_RACES" @update:model-value="pickRace" />
                                    <label v-if="!isBackyard" class="mt-1 flex min-h-[44px] items-center justify-between gap-3 border-b border-line py-2">
                                        <span class="text-[17px]">Strecke</span>
                                        <span class="flex items-baseline gap-1 text-[17px]">
                                            <input v-model.number="goalForm.distance_km" type="number" inputmode="decimal" min="0.1" max="500" step="0.1" placeholder="z. B. 15"
                                                class="z-inline w-24 !text-accent" />
                                            <span class="text-ink-3">km</span>
                                        </span>
                                    </label>
                                    <label v-else class="mt-1 flex min-h-[44px] items-center justify-between gap-3 border-b border-line py-2">
                                        <span class="text-[17px]">Ziel <span class="text-[13px] text-ink-3">Runden zu je einer Stunde</span></span>
                                        <input v-model.number="goalForm.target_yards" type="number" inputmode="numeric" min="1" max="100" placeholder="z. B. 12"
                                            class="z-inline w-20 !text-accent" />
                                    </label>
                                </template>

                                <label class="relative mt-1 flex min-h-[44px] items-center justify-between gap-3 border-b border-line py-2">
                                    <span class="text-[17px]">Datum</span>
                                    <span class="text-[17px] text-accent">{{ dateLabel || 'Wählen' }}</span>
                                    <input v-model="goalForm.race_date" type="date" :min="minDate" aria-label="Datum des Rennens"
                                        class="absolute inset-0 h-full w-full cursor-pointer text-[17px] opacity-0" @click="openPicker" />
                                </label>

                                <div v-if="!isBackyard" class="flex min-h-[44px] items-center justify-between gap-3 py-2">
                                    <span class="text-[17px]">Zielzeit <span class="text-[13px] text-ink-3">optional</span></span>
                                    <span class="flex items-center gap-2">
                                        <select v-model="goalForm.target_time_hours" aria-label="Zielzeit, Stunden" class="z-inline cursor-pointer appearance-none !text-accent">
                                            <option :value="null">keine</option>
                                            <option v-for="h in hourOptions" :key="h" :value="h">{{ h }} h</option>
                                        </select>
                                        <select v-if="goalForm.target_time_hours !== null" v-model="goalForm.target_time_minutes" aria-label="Zielzeit, Minuten"
                                            class="z-inline cursor-pointer appearance-none !text-accent">
                                            <option v-for="m in 60" :key="m" :value="m - 1">{{ String(m - 1).padStart(2, '0') }} min</option>
                                        </select>
                                    </span>
                                </div>
                                <p v-else-if="backyardKm" class="py-2 text-[13px] text-ink-3">{{ goalForm.target_yards }} Runden sind {{ backyardKm }} km.</p>
                            </div>
                        </div>

                        <!-- Ohne Rennen -->
                        <div v-for="g in OPEN_GOALS" :key="g.value" class="border-t border-line">
                            <button type="button" role="radio" :aria-checked="goalKind === g.value"
                                class="flex w-full items-center gap-3 px-4 py-3.5 text-left transition-colors active:bg-surface-2" @click="goalKind = g.value">
                                <span class="min-w-0 flex-1">
                                    <span class="block text-[17px]" :class="goalKind === g.value ? 'font-bold' : ''">{{ g.title }}</span>
                                    <span class="block text-[13px] text-ink-3">{{ g.text }}</span>
                                </span>
                                <span v-if="goalKind === g.value" class="flex h-5 w-5 shrink-0 items-center justify-center rounded-full bg-accent text-on-accent" aria-hidden="true">
                                    <svg class="h-3 w-3" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3.4" stroke-linecap="round" stroke-linejoin="round"><path d="M5 12.5l4.5 4.5L19 7" /></svg>
                                </span>
                            </button>
                            <div v-if="g.value === 'speed' && goalKind === 'speed'" class="px-4 pb-3.5">
                                <SegmentedControl v-model="speedDistance" size="lg" aria-label="Distanz"
                                    :options="[{ value: '5km', label: '5 km' }, { value: '10km', label: '10 km' }]" />
                            </div>
                        </div>
                    </div>

                    <p v-for="msg in goalErrorList" :key="msg" data-error role="alert" class="mx-1 text-[15px] leading-snug text-danger">{{ msg }}</p>
                    <CoachBubble v-if="goalReply" :name="firstName" :text="goalReply" aria-live="polite" />
                </template>

                <!-- ══ 2 · Zeit ══ -->
                <!-- ══ 2 · Zeit, Triathlon ══ -->
                <template v-else-if="stepKey === 'availability' && triPlan && bold">
                    <h1 class="text-[38px] font-black leading-[0.98] tracking-[-0.045em] text-ink max-[359px]:text-[32px]">Wann hast du Zeit?</h1>
                    <div class="flex items-center gap-3">
                        <ZoneIcon class="h-9 w-9 shrink-0 !rounded-[12px]" />
                        <p class="min-w-0 flex-1 text-[14px] font-semibold leading-snug text-ink-2">Tipp die Tage an. Ein zweiter Tipp macht daraus einen Beckentag, ein dritter Rad draußen.</p>
                    </div>
                    <TriTimeStep v-model="triTime" bold :distance="sport === 'triathlon' ? triGoal.race_distance : (prefill?.goal?.race_distance ?? 'tri_sprint')" />
                    <p v-for="msg in availabilityErrors" :key="msg" data-error role="alert" class="mx-1 text-[15px] font-bold leading-snug text-danger">{{ msg }}</p>
                </template>

                <template v-else-if="stepKey === 'availability' && triPlan">
                    <h1 class="text-[38px] font-black leading-[0.95] tracking-[-0.045em]">Wann hast<br>du Zeit?</h1>
                    <TriTimeStep v-model="triTime" :distance="sport === 'triathlon' ? triGoal.race_distance : (prefill?.goal?.race_distance ?? 'tri_sprint')" />
                    <p v-for="msg in availabilityErrors" :key="msg" data-error role="alert" class="mx-1 text-[15px] leading-snug text-[#FF8A80]">{{ msg }}</p>
                </template>

                <template v-else-if="stepKey === 'availability'">
                    <template v-if="bold">
                        <h1 class="text-[38px] font-black leading-[0.98] tracking-[-0.045em] text-ink max-[359px]:text-[32px]">Wann hast du Zeit?</h1>
                        <div class="flex items-center gap-3">
                            <ZoneIcon class="h-9 w-9 shrink-0 !rounded-[12px]" />
                            <p class="min-w-0 flex-1 text-[14px] font-semibold leading-snug text-ink-2">{{ fill(say('availability')) }}</p>
                        </div>
                    </template>
                    <template v-else>
                        <h1 class="text-[34px] font-black leading-[1.1] tracking-[-0.035em]">Wann kannst du laufen?</h1>
                        <CoachBubble :name="firstName" :text="say('availability')" />
                    </template>

                    <!-- Tage einzeln: je Tag Zeit und fester Termin. -->
                    <template v-if="!simple">
                        <FormGroup>
                            <div v-for="day in days" :key="day.key" class="px-4 py-2">
                                <div class="flex min-h-[32px] items-center gap-3">
                                    <span class="min-w-0 flex-1 truncate text-[17px]" :class="grid[day.key].available ? 'text-ink' : 'text-ink-3'">
                                        {{ day.full }}
                                        <span v-if="grid[day.key].fixed" class="text-[15px] text-accent"> · {{ grid[day.key].fixed.label || 'Fester Termin' }}</span>
                                    </span>
                                    <Toggle :model-value="grid[day.key].available" :label="`${day.full} verfügbar`" @update:model-value="toggleDay(day.key)" />
                                </div>
                                <div v-if="grid[day.key].available" class="mt-2 space-y-2 pb-1">
                                    <SegmentedControl v-model="grid[day.key].duration_min" :aria-label="`Zeit am ${day.full}`"
                                        :options="DETAIL_DURATIONS.map(m => ({ value: m, label: m < 60 ? `${m}′` : hoursLabel(m) }))" />
                                    <button type="button" @click="toggleFixed(day.key)"
                                        class="h-8 rounded-full px-3 text-[13px] font-semibold transition active:scale-[0.97]"
                                        :class="grid[day.key].fixed ? 'bg-accent-soft text-accent-ink' : 'bg-surface-2 text-ink-2'">
                                        {{ grid[day.key].fixed ? 'Fester Termin ✓' : '+ Fester Termin' }}
                                    </button>
                                    <div v-if="grid[day.key].fixed" class="space-y-2 rounded-field bg-surface-2 p-3">
                                        <div class="flex gap-2">
                                            <input v-model="grid[day.key].fixed.label" type="text" maxlength="40" placeholder="z. B. Laufclub"
                                                :aria-label="`Name des Termins am ${day.full}`" class="z-input min-w-0 flex-1 bg-surface py-2" />
                                            <select v-model="grid[day.key].fixed.type" :aria-label="`Art des Termins am ${day.full}`" class="z-input w-36 bg-surface py-2">
                                                <option v-for="t in FIXED_TYPES" :key="t.value" :value="t.value">{{ t.label }}</option>
                                            </select>
                                        </div>
                                        <p class="text-[13px] leading-snug text-ink-3">Der Termin zählt für die Woche. Den Inhalt gibt dein Trainer vor, Zone3 plant drumherum.</p>
                                    </div>
                                </div>
                            </div>
                        </FormGroup>
                        <button type="button" class="mx-1 -mt-1.5 self-start text-[15px] text-accent active:opacity-60" :class="bold ? 'font-extrabold' : ''" @click="simple = true">
                            Zurück zur einfachen Auswahl
                        </button>
                    </template>

                    <template v-if="bold && (simple || askVolume)">
                        <template v-if="simple">
                            <div class="flex gap-1.5" role="group" aria-label="Tage">
                                <button v-for="day in days" :key="day.key" type="button" :aria-pressed="chosenDays.includes(day.key)" :aria-label="day.full"
                                    class="flex h-[58px] min-w-0 flex-1 items-center justify-center rounded-[18px] text-[15px] font-black transition active:scale-[0.94]"
                                    :class="chosenDays.includes(day.key) ? (day.key === longDay ? 'bg-sport-long text-[#0B0B12]' : 'bg-sport-easy text-[#0B0B12]') : 'bg-surface text-ink-3'"
                                    @click="toggleChosen(day.key)">{{ day.label }}</button>
                            </div>
                            <p v-if="chosenDays.length" class="mx-1 flex flex-wrap items-center gap-x-1.5 text-[13px] font-bold text-ink-2">
                                <span class="h-3 w-3 shrink-0 rounded-[4px] bg-sport-long" aria-hidden="true"></span>
                                Langer Lauf am {{ longDayFull }}
                                <button v-if="longDayOptions.length > 1" type="button" :aria-expanded="longDayPick" class="-my-2 py-2 font-extrabold text-accent active:opacity-60" @click="longDayPick = !longDayPick">· ändern</button>
                            </p>
                            <div v-if="longDayPick && longDayOptions.length > 1" class="flex flex-wrap gap-2" role="radiogroup" aria-label="Langer Lauf am">
                                <button v-for="o in longDayOptions" :key="o.value" type="button" role="radio" :aria-checked="longDay === o.value" class="h-11 rounded-full px-4 text-[14px] font-extrabold transition active:scale-[0.97]"
                                    :class="longDay === o.value ? 'bg-sport-long text-[#0B0B12]' : 'bg-surface text-ink'" @click="longDay = o.value; longDayPick = false">{{ o.label }}</button>
                            </div>
                            <div role="radiogroup" aria-label="Meist pro Tag">
                                <p class="mx-1 mb-2 mt-1 text-[11px] font-extrabold uppercase tracking-[0.08em] text-ink-3">Meist pro Tag</p>
                                <div class="flex flex-wrap gap-2">
                                    <button v-for="m in PER_DAY" :key="m" type="button" role="radio" :aria-checked="perDay === m" class="h-11 rounded-full px-4 text-[14px] font-extrabold transition active:scale-[0.97]"
                                        :class="perDay === m ? 'bg-ink text-canvas' : 'bg-surface text-ink'" @click="perDay = m">{{ hoursLabel(m) }}</button>
                                </div>
                            </div>
                            <div v-if="chosenDays.length" role="radiogroup" aria-label="Zeit am langen Tag">
                                <p class="mx-1 mb-2 mt-1 text-[11px] font-extrabold uppercase tracking-[0.08em] text-ink-3">Zeit am langen Tag</p>
                                <div class="flex flex-wrap gap-2">
                                    <button v-for="o in longMinOptions" :key="o.value" type="button" role="radio" :aria-checked="longMin === o.value" class="h-11 rounded-full px-4 text-[14px] font-extrabold transition active:scale-[0.97]"
                                        :class="longMin === o.value ? 'bg-ink text-canvas' : 'bg-surface text-ink'" @click="longMin = o.value">{{ o.label }}</button>
                                </div>
                            </div>
                        </template>
                        <div v-if="askVolume" role="radiogroup" aria-label="Wie viel läufst du zurzeit pro Woche?">
                            <p class="mx-1 mb-2 mt-1 text-[11px] font-extrabold uppercase tracking-[0.08em] text-ink-3">Wie viel läufst du zurzeit pro Woche?</p>
                            <div class="flex flex-wrap gap-2">
                                <button v-for="v in VOLUMES" :key="v.value" type="button" role="radio" :aria-checked="volume === v.value" class="h-11 rounded-full px-4 text-[14px] font-extrabold transition active:scale-[0.97]"
                                    :class="volume === v.value ? 'bg-ink text-canvas' : 'bg-surface text-ink'" @click="volume = v.value">{{ v.label }}</button>
                            </div>
                        </div>
                    </template>

                    <div v-else-if="simple || askVolume" class="flex flex-col gap-4 rounded-[14px] bg-surface p-4">
                        <template v-if="simple">
                            <div role="group" aria-label="Tage">
                                <p class="mb-2 text-[13px] text-ink-3">Tage</p>
                                <div class="flex justify-between gap-1">
                                    <button v-for="day in days" :key="day.key" type="button" :aria-pressed="chosenDays.includes(day.key)" :aria-label="day.full"
                                        class="flex aspect-square w-10 min-w-0 shrink items-center justify-center rounded-full text-[15px] font-bold transition active:scale-[0.94]"
                                        :class="chosenDays.includes(day.key) ? 'bg-accent text-on-accent' : 'bg-surface-2 text-ink-2'"
                                        @click="toggleChosen(day.key)">{{ day.label }}</button>
                                </div>
                            </div>
                            <div>
                                <p class="mb-2 text-[13px] text-ink-3">Meist pro Tag</p>
                                <SegmentedControl v-model="perDay" size="lg" aria-label="Meist pro Tag" :options="PER_DAY.map(m => ({ value: m, label: hoursLabel(m) }))" />
                            </div>
                            <div v-if="longDayOptions.length > 1">
                                <p class="mb-2 text-[13px] text-ink-3">Langer Lauf am</p>
                                <SegmentedControl v-model="longDay" size="lg" aria-label="Langer Lauf am" :options="longDayOptions" />
                            </div>
                            <div v-if="chosenDays.length">
                                <p class="mb-2 text-[13px] text-ink-3">Zeit am langen Tag</p>
                                <SegmentedControl v-model="longMin" size="lg" aria-label="Zeit am langen Tag" :options="longMinOptions" />
                            </div>
                        </template>
                        <div v-if="askVolume" role="radiogroup" aria-label="Wie viel läufst du zurzeit pro Woche?">
                            <p class="mb-2 text-[13px] text-ink-3">Wie viel läufst du zurzeit pro Woche?</p>
                            <div class="flex flex-wrap gap-2">
                                <button v-for="v in VOLUMES" :key="v.value" type="button" role="radio" :aria-checked="volume === v.value"
                                    class="h-9 rounded-full px-3.5 text-[15px] font-semibold transition active:scale-[0.97]"
                                    :class="volume === v.value ? 'bg-accent text-on-accent' : 'bg-surface-2 text-ink-2'"
                                    @click="volume = v.value">{{ v.label }}</button>
                            </div>
                        </div>
                    </div>

                    <p v-for="msg in availabilityErrors" :key="msg" data-error role="alert" class="mx-1 text-[15px] leading-snug text-danger">{{ msg }}</p>
                    <p v-if="bold && availabilityReply" aria-live="polite" class="rounded-[20px] bg-sport-easy px-4 py-3.5 text-[15px] font-extrabold leading-snug text-[#0B0B12]">{{ fill(availabilityReply) }}</p>
                    <CoachBubble v-else-if="availabilityReply" :name="firstName" :text="availabilityReply" aria-live="polite" />

                    <button v-if="simple" type="button" class="mx-1 self-start text-left text-[15px] leading-snug text-accent active:opacity-60" :class="bold ? 'font-extrabold' : ''" @click="openDetail">
                        {{ bold ? 'Tage einzeln einstellen' : 'Fester Termin wie ein Laufclub? Tage einzeln einstellen' }}
                    </button>
                    <p class="mx-1 text-[13px] leading-[1.45] text-ink-3">
                        Kraft und Rad kannst du nach dem ersten Plan auf Heute dazunehmen, das Trainingsmodell unter Ich.
                        Vorgabe bis dahin: 80/20, nur Laufen.
                    </p>
                </template>

                <!-- ══ 3 · Uhr ══ -->
                <template v-else-if="stepKey === 'connect'">
                    <template v-if="bold">
                        <h1 class="text-[38px] font-black leading-[0.98] tracking-[-0.045em] text-ink max-[359px]:text-[32px]">Welche Uhr trägst du?</h1>
                        <div class="flex items-center gap-3">
                            <ZoneIcon class="h-9 w-9 shrink-0 !rounded-[12px]" />
                            <p class="min-w-0 flex-1 text-[14px] font-semibold leading-snug text-ink-2">{{ fill(say('connect')) }}</p>
                        </div>
                    </template>
                    <template v-else>
                        <h1 class="text-[34px] font-black leading-[1.1] tracking-[-0.035em]">{{ triPlan ? 'Woher kommt dein Training?' : 'Woher kommen deine Läufe?' }}</h1>
                        <CoachBubble :name="firstName" :text="say('connect')" />
                    </template>

                    <FormGroup>
                        <div v-if="connections.garminAvailable">
                            <div class="flex min-h-[60px] items-center gap-3 px-4 py-2">
                                <span class="min-w-0 flex-1">
                                    <span class="flex min-h-[24px] items-center pb-0.5"><PartnerLogo brand="garmin" :height="18" /></span>
                                    <span class="block text-[13px] leading-snug" :class="garminLinked && !garminGranted ? 'text-warn-ink' : 'text-ink-3'">
                                        <template v-if="garminLinked && garminGranted">Verbunden · {{ garminGranted }}</template>
                                        <template v-else-if="garminLinked">Verbunden, aber keine Daten freigegeben</template>
                                        <template v-else>Läufe, Schlaf, HRV und Ruhepuls</template>
                                    </span>
                                </span>
                                <svg v-if="garminLinked" class="h-5 w-5 shrink-0 text-success" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.6" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="m4.5 12.75 6 6 9-13.5" /></svg>
                                <button v-else type="button" :aria-expanded="garminOpen" class="shrink-0 text-[17px] text-accent active:opacity-60" @click="garminOpen = !garminOpen">
                                    {{ garminOpen ? 'Schließen' : 'Verbinden' }}
                                </button>
                            </div>
                            <div v-if="!garminLinked && garminOpen" class="space-y-3 px-4 pb-3">
                                <label class="flex items-start gap-3 text-[15px] leading-snug text-ink-2">
                                    <input v-model="garminConsent" type="checkbox" class="mt-0.5 h-5 w-5 shrink-0 rounded-md border-line-strong text-accent focus:ring-accent/40" />
                                    <span>
                                        Ich willige ein, dass Zone3 meine Garmin-Daten für Plan, Auswertungen und Coach an OpenAI übermittelt.
                                        Die Daten werden nicht zum Training von KI-Modellen verwendet. Widerruf jederzeit durch Trennen.
                                        <Link :href="route('privacy')" class="text-accent">Datenschutz</Link>
                                    </span>
                                </label>
                                <AppButton variant="secondary" block :disabled="!garminConsent" :loading="garminBusy" @click="connectGarmin">Mit Garmin verbinden</AppButton>
                                <p class="text-[13px] leading-snug text-ink-3">Die Anmeldung läuft direkt bei Garmin. Aktiviere dort alle Freigaben. Landest du danach in Safari, wechsle einfach zurück in die App.</p>
                            </div>
                            <p v-if="connections.garminStatus?.type === 'error'" class="px-4 pb-3 text-[13px] text-danger">{{ connections.garminStatus.message }}</p>
                        </div>

                        <div v-if="stravaOffered" class="flex min-h-[60px] items-center gap-3 px-4 py-2">
                            <span class="flex h-[30px] w-[30px] shrink-0 items-center justify-center rounded-[8px] bg-warn text-white">
                                <svg class="h-[18px] w-[18px]" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M15.387 17.944l-2.089-4.116h-3.065L15.387 24l5.15-10.172h-3.066m-7.008-5.599l2.836 5.598h4.172L10.463 0l-7 13.828h4.169" /></svg>
                            </span>
                            <span class="min-w-0 flex-1">
                                <span class="block text-[17px]">Strava</span>
                                <span class="block text-[13px] leading-snug text-ink-3">
                                    <template v-if="stravaLinked">Verbunden<template v-if="connections.strava.username"> · {{ connections.strava.username }}</template></template>
                                    <template v-else>Läufe von jeder Uhr und App, auch die bisherigen</template>
                                </span>
                            </span>
                            <svg v-if="stravaLinked" class="h-5 w-5 shrink-0 text-success" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.6" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="m4.5 12.75 6 6 9-13.5" /></svg>
                            <button v-else type="button" class="shrink-0 text-[17px] text-accent active:opacity-60" @click="connectStrava">Verbinden</button>
                        </div>
                        <div v-if="connections.corosAvailable">
                        <div class="flex min-h-[60px] items-center gap-3 px-4 py-2">
                            <span class="min-w-0 flex-1">
                                <span class="flex min-h-[24px] items-center pb-0.5"><PartnerLogo brand="coros" :height="18" /></span>
                                <span class="block text-[13px] leading-snug text-ink-3">
                                    <template v-if="corosLinked">Verbunden · Workouts auf die Uhr<template v-if="corosReadsData"> · Aktivitäten und Erholung</template></template>
                                    <template v-else>Plan auf die Uhr, auf Wunsch Läufe, Schlaf und HRV</template>
                                </span>
                            </span>
                            <svg v-if="corosLinked" class="h-5 w-5 shrink-0 text-success" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.6" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="m4.5 12.75 6 6 9-13.5" /></svg>
                            <button v-else type="button" :aria-expanded="corosOpen" class="shrink-0 text-[17px] text-accent active:opacity-60" @click="corosOpen = !corosOpen">
                                {{ corosOpen ? 'Schließen' : 'Verbinden' }}
                            </button>
                        </div>
                        <div v-if="!corosLinked && corosOpen" class="space-y-3 px-4 pb-3">
                            <label class="flex items-start gap-3 text-[15px] leading-snug text-ink-2">
                                <input v-model="corosConsent" type="checkbox" class="mt-0.5 h-5 w-5 shrink-0 rounded-md border-line-strong text-accent focus:ring-accent/40" />
                                <span>
                                    Auch Daten übernehmen: Ich willige ein, dass Zone3 meine COROS-Daten (Aktivitäten, Schlaf, HRV, Ruhepuls) für Plan, Auswertungen und Coach an OpenAI übermittelt.
                                    Nicht zum Training von KI-Modellen. Widerruf jederzeit im Profil.
                                    <Link :href="route('privacy')" class="text-accent">Datenschutz</Link>
                                </span>
                            </label>
                            <AppButton variant="secondary" block :loading="corosBusy" @click="connectCoros">Mit COROS verbinden</AppButton>
                            <p class="text-[13px] leading-snug text-ink-3">Die Anmeldung läuft direkt bei COROS. Ohne Haken schreibt Zone3 nur deinen Plan in den COROS-Kalender.</p>
                        </div>
                        <p v-if="connections.corosStatus?.type === 'error'" class="px-4 pb-3 text-[13px] text-danger">{{ connections.corosStatus.message }}</p>
                        </div>
                        <SuuntoConnection collapsible v-if="connections.suuntoAvailable" :connection="connections.suunto"
                            :status="connections.suuntoStatus?.type === 'error' ? connections.suuntoStatus : null" />
                        <PolarConnection collapsible v-if="connections.polarAvailable" :connection="connections.polar"
                            :status="connections.polarStatus?.type === 'error' ? connections.polarStatus : null" />
                        <WhoopConnection collapsible v-if="connections.whoopAvailable" :connection="connections.whoop"
                            :status="connections.whoopStatus?.type === 'error' ? connections.whoopStatus : null" />
                        <IntervalsConnection collapsible v-if="connections.intervalsAvailable" :connection="connections.intervals"
                            :status="connections.intervalsStatus?.type === 'error' ? connections.intervalsStatus : null" />
                        <RouvyConnection collapsible v-if="connections.rouvyAvailable" :connection="connections.rouvy"
                            :status="connections.rouvyStatus?.type === 'error' ? connections.rouvyStatus : null" />
                        <AppleHealthCard v-if="iosApp && connections.appleHealth" :state="connections.appleHealth"
                            :activity-source="connections.source?.current"
                            source-hint="Trainings aus Apple Health übernimmt Zone3, wenn du darunter bei „Neue Aktivitäten kommen von“ Apple wählst." />
                        <HealthConnectCard v-if="androidApp && connections.healthConnect" :state="connections.healthConnect"
                            :activity-source="connections.source?.current"
                            source-hint="Trainings aus Health Connect übernimmt Zone3, wenn du darunter bei „Neue Aktivitäten kommen von“ Health Connect wählst." />
                        <template #footer>
                            <template v-if="garminLinked && !stravaLinked && stravaOffered">Garmin schickt nur neue Läufe. Verbinde zusätzlich Strava, damit Zone3 auch deine bisherigen kennt.</template>
                            <template v-else-if="garminLinked && !historyCovered">Garmin schickt nur neue Läufe. Deine bisherigen kannst du unten als FIT-Dateien laden.</template>
                            <template v-else>
                                Was passiert mit deinen Daten?
                                <a href="/faq#daten" target="_blank" rel="noopener" class="text-accent">Kurz erklärt</a>
                            </template>
                        </template>
                    </FormGroup>

                    <FormGroup v-if="sourceChoosable" title="Neue Aktivitäten kommen von" plain
                        footer="Eine Quelle, damit kein Lauf doppelt zählt. Änderbar im Profil.">
                        <SegmentedControl v-model="sourceValue" :options="sourceOptions" />
                    </FormGroup>

                    <!-- Freiwillig: Tempo aus einer Bestzeit, Verlauf als FIT-Dateien. -->
                    <FormGroup title="Freiwillig">
                        <div>
                            <button type="button" :aria-expanded="bestOpen"
                                class="flex w-full items-center gap-3 px-4 py-3 text-left transition-colors active:bg-surface-2" @click="bestOpen = !bestOpen">
                                <span class="min-w-0 flex-1">
                                    <span class="block text-[17px]">Aus einer Bestzeit schätzen</span>
                                    <span class="block text-[13px] leading-snug text-ink-3">
                                        <template v-if="threshold">Deine Schwelle: {{ threshold }} pro Kilometer<template v-if="bestSaved"> · übernommen</template></template>
                                        <template v-else>Tempi, die vom ersten Lauf an passen</template>
                                    </span>
                                </span>
                                <svg v-if="threshold && !bestOpen" class="h-5 w-5 shrink-0 text-success" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.6" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="m4.5 12.75 6 6 9-13.5" /></svg>
                                <svg v-else class="h-4 w-4 shrink-0 text-ink-3/60 transition-transform duration-200 ease-in-out-strong" :class="bestOpen ? 'rotate-90' : ''" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.6" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="m8.25 4.5 7.5 7.5-7.5 7.5" /></svg>
                            </button>
                            <div v-if="bestOpen" class="space-y-3 px-4 pb-4">
                                <SegmentedControl v-model="bestForm.race_distance" size="lg" aria-label="Distanz der Bestzeit" :options="RACES" />
                                <div class="rounded-field bg-surface-2">
                                    <FormRow as="label" label="Zeit">
                                        <input :value="bestForm.race_time" type="text" inputmode="decimal" autocomplete="off"
                                            :placeholder="`z. B. ${BEST_EXAMPLES[bestForm.race_distance]}`" class="z-inline w-32" aria-describedby="onb-best-line"
                                            @input="bestForm.race_time = raceTimeInput($event)" />
                                    </FormRow>
                                    <p id="onb-best-line" data-onb-best-line class="px-4 pb-2 text-right text-[13px] leading-snug text-ink-3">{{ bestLine }}</p>
                                    <FormRow as="label" label="Alter" class="border-t border-line">
                                        <input v-model="bestForm.age" type="number" inputmode="numeric" min="14" max="90" placeholder="z. B. 35" class="z-inline w-24" />
                                    </FormRow>
                                </div>
                                <p v-for="msg in bestErrors" :key="msg" role="alert" class="text-[15px] leading-snug text-danger">{{ msg }}</p>
                                <AppButton v-if="bestHint" variant="secondary" block :loading="bestLoading" @click="takeHint">Als {{ bestHint.label === 'HM' ? 'Halbmarathon' : bestHint.label }} übernehmen</AppButton>
                                <AppButton variant="secondary" block :loading="bestLoading && !bestHint" :disabled="!bestForm.race_time || !bestForm.age" @click="saveBest">Schätzen und übernehmen</AppButton>
                                <p class="text-[13px] leading-snug text-ink-3">Kein Wettkampf? Dann deine schnellste Trainingszeit über die Strecke aus den letzten Monaten. Mit jedem Lauf rechnet Zone3 genauer.</p>
                            </div>
                        </div>

                        <div v-if="!historyCovered">
                            <button type="button" :aria-expanded="historyOpen"
                                class="flex w-full items-center gap-3 px-4 py-3 text-left transition-colors active:bg-surface-2" @click="historyOpen = !historyOpen">
                                <span class="min-w-0 flex-1">
                                    <span class="block text-[17px]">Bisherige Läufe laden</span>
                                    <span class="block text-[13px] leading-snug text-ink-3">
                                        <template v-if="historyAny">{{ historyCounts.imported + historyCounts.known }} {{ historyCounts.imported + historyCounts.known === 1 ? 'Aktivität' : 'Aktivitäten' }} übernommen</template>
                                        <template v-else>FIT-Dateien der letzten Wochen, auch als ZIP</template>
                                    </span>
                                </span>
                                <svg class="h-4 w-4 shrink-0 text-ink-3/60 transition-transform duration-200 ease-in-out-strong" :class="historyOpen ? 'rotate-90' : ''" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.6" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="m8.25 4.5 7.5 7.5-7.5 7.5" /></svg>
                            </button>
                            <div v-if="historyOpen" class="space-y-3 px-4 pb-4">
                                <!-- Kein strenges accept: iOS kennt .fit nicht als Dateityp und graut solche Dateien sonst aus. Geprüft wird auf dem Server. -->
                                <input ref="historyInput" type="file" multiple accept=".fit,.zip,application/zip,application/octet-stream" class="hidden" @change="uploadHistory" />
                                <AppButton variant="secondary" block :loading="historyBusy" @click="pickHistory">
                                    {{ historyAny ? 'Weitere Dateien wählen' : 'Dateien wählen' }}
                                </AppButton>
                                <p v-if="historyBusy" class="text-[15px] text-ink-2" aria-live="polite">Lese Datei {{ Math.min(historyDone + 1, historyTotal) }} von {{ historyTotal }} …</p>
                                <p v-else-if="historyTotal" class="text-[15px] leading-snug text-ink-2" aria-live="polite">
                                    <template v-if="historyCounts.imported">{{ historyCounts.imported }} {{ historyCounts.imported === 1 ? 'Aktivität' : 'Aktivitäten' }} übernommen.</template>
                                    <template v-if="historyCounts.known"> {{ historyCounts.known }} schon da.</template>
                                    <template v-if="historyCounts.unreadable"> {{ historyCounts.unreadable }} nicht lesbar.</template>
                                    <template v-if="historyCounts.skipped"> {{ historyCounts.skipped }} übersprungen.</template>
                                </p>
                                <p v-if="historyError" role="alert" class="text-[13px] text-danger">{{ historyError }}</p>
                                <div class="space-y-1.5 text-[13px] leading-snug text-ink-3">
                                    <p>Am besten die letzten sechs Wochen. Daraus liest Zone3 Schwelle, Wochenumfang und Bestzeiten.</p>
                                    <p><span class="text-ink-2">Garmin Connect:</span> Aktivität öffnen, Zahnrad, „Original exportieren“. Die ZIP kannst du direkt wählen.</p>
                                    <p><span class="text-ink-2">Zwift:</span> am PC oder Mac im Ordner Dokumente/Zwift/Activities.</p>
                                    <p><span class="text-ink-2">Andere Uhren und Apps:</span> beim Teilen oder Exportieren „FIT“ wählen.</p>
                                </div>
                            </div>
                        </div>
                    </FormGroup>
                </template>

                <!-- ══ 4 · Coach ══ -->
                <template v-else-if="stepKey === 'coach' && bold">
                    <h1 class="text-[38px] font-black leading-[0.98] tracking-[-0.045em] text-ink max-[359px]:text-[32px]">Wer coacht dich?</h1>
                    <div class="grid grid-cols-3 gap-2.5" role="radiogroup" aria-label="Dein Coach">
                        <button v-if="activeCoach" type="button" role="radio" aria-checked="true" data-testid="bold-coach-active"
                            class="col-span-3 flex -rotate-[1deg] items-center gap-3.5 rounded-[26px] p-4 text-left text-[#0B0B12] motion-reduce:rotate-0"
                            :class="coachTone(activeCoach).bg">
                            <CoachAvatar :coach="activeCoach" class="h-[72px] w-[72px] shrink-0 text-[22px]" />
                            <span class="min-w-0 flex-1">
                                <span class="block text-[11px] font-extrabold uppercase tracking-[0.08em]">{{ SPECIALTY[activeCoach.specialty] ?? activeCoach.specialty }}</span>
                                <span class="block text-[26px] font-black leading-[1.05] tracking-[-0.03em]">{{ activeCoach.name }}</span>
                                <span class="mt-0.5 block text-[14px] font-extrabold leading-snug">„{{ activeCoach.tagline }}“</span>
                            </span>
                        </button>
                        <button v-for="coach in otherCoaches" :key="coach.id" type="button" role="radio" aria-checked="false"
                            class="flex min-w-0 flex-col items-center gap-1.5 rounded-[22px] border-b-[5px] bg-surface p-3 text-center transition active:scale-[0.96] max-[359px]:px-1.5"
                            :class="coachTone(coach).edge" @click="selectedCoachId = coach.id">
                            <CoachAvatar :coach="coach" class="h-12 w-12 text-[15px]" />
                            <span class="block max-w-full truncate text-[15px] font-black">{{ coach.name }}</span>
                            <span class="block max-w-full text-[10px] font-extrabold uppercase leading-tight tracking-[0.04em] text-ink-3 hyphens-auto max-[359px]:tracking-normal" lang="de">{{ SPECIALTY[coach.specialty] ?? coach.specialty }}</span>
                        </button>
                    </div>
                    <div v-if="activeCoach?.intro || say('coach')" class="flex items-start gap-2.5">
                        <CoachAvatar v-if="activeCoach" :coach="activeCoach" class="h-9 w-9 shrink-0 text-[12px]" />
                        <p class="min-w-0 flex-1 rounded-[20px] rounded-tl-[6px] bg-surface px-3.5 py-3 text-[15px] font-semibold leading-[1.4] text-ink">
                            <span class="sr-only">{{ activeCoach?.name ?? 'Zone3' }}: </span>{{ fill(activeCoach?.intro || say('coach'), activeCoach) }}
                        </p>
                    </div>
                    <p v-if="coachNote" class="mx-1 text-[12px] font-bold leading-snug text-ink-3">{{ coachNote }}</p>
                    <AiConsentText only="text" class="mx-1" />
                </template>

                <template v-else-if="stepKey === 'coach'">
                    <h1 class="text-[34px] font-black leading-[1.1] tracking-[-0.035em]">Wer begleitet dich?</h1>
                    <CoachBubble :coach="activeCoach" :name="firstName" :text="activeCoach?.intro || say('coach')" />

                    <FormGroup :footer="coachNote">
                        <button v-for="coach in coaches" :key="coach.id" type="button" role="radio" :aria-checked="selectedCoachId === coach.id"
                            class="flex w-full items-center gap-3 px-4 py-3 text-left transition-colors active:bg-surface-2"
                            @click="selectedCoachId = coach.id">
                            <CoachAvatar :coach="coach" class="h-[52px] w-[52px] text-[17px]" />
                            <span class="min-w-0 flex-1">
                                <span class="block text-[17px]" :class="selectedCoachId === coach.id ? 'font-bold' : ''">{{ coach.name }} <span class="font-normal text-ink-3">· {{ SPECIALTY[coach.specialty] ?? coach.specialty }}</span></span>
                                <span class="block text-[13px] leading-snug text-ink-3">„{{ coach.tagline }}“</span>
                            </span>
                            <span class="flex h-5 w-5 shrink-0 items-center justify-center rounded-full bg-accent text-on-accent" :class="selectedCoachId === coach.id ? '' : 'invisible'" aria-hidden="true">
                                <svg class="h-3 w-3" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3.4" stroke-linecap="round" stroke-linejoin="round"><path d="M5 12.5l4.5 4.5L19 7" /></svg>
                            </span>
                        </button>
                    </FormGroup>

                    <AiConsentText only="text" class="mx-1" />
                </template>
            </main>

            <!-- Knopf unten fest. Beim Coach steht der Haken direkt darüber (Befund 03). -->
            <div class="fixed inset-x-0 bottom-0 z-10 pb-[max(env(safe-area-inset-bottom),16px)] pt-1" :class="darkStep ? 'bg-[#0B0B12]' : 'bg-canvas'">
                <!-- Deckend statt Material: unter einem halb durchsichtigen Balken stand die Erklärung zur KI lesbar hinter dem Knopf. -->
                <div class="pointer-events-none absolute inset-x-0 -top-6 h-6 bg-gradient-to-t to-transparent" :class="darkStep ? 'from-[#0B0B12]' : 'from-canvas'" aria-hidden="true"></div>
                <div class="mx-auto max-w-xl space-y-2.5 px-5">
                    <template v-if="stepKey === 'coach'">
                        <p v-if="coachError" role="alert" class="mx-1 text-[15px] leading-snug text-danger">{{ coachError }}</p>
                        <label v-if="bold" class="flex cursor-pointer items-start gap-3 px-1">
                            <input v-model="aiConsent" type="checkbox" class="peer sr-only" />
                            <span class="flex h-6 w-6 shrink-0 items-center justify-center rounded-[8px] border-2 border-accent text-transparent peer-checked:bg-accent peer-checked:text-[#0B0B12] peer-focus-visible:ring-2 peer-focus-visible:ring-accent/50" aria-hidden="true">
                                <svg class="h-3.5 w-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3.6" stroke-linecap="round" stroke-linejoin="round"><path d="M5 12.5l4.5 4.5L19 7" /></svg>
                            </span>
                            <span class="text-[13px] font-bold leading-snug text-ink">
                                Ich willige ein, dass Zone3 diese Daten an OpenAI übermittelt.
                                <a href="/privacy#ki" target="_blank" class="text-accent">Mehr in der Datenschutzerklärung</a>
                            </span>
                        </label>
                        <AiConsentText v-else v-model="aiConsent" only="check" />
                    </template>
                    <button v-if="bar.label && bold" type="button" :disabled="bar.disabled || bar.loading" data-bold-next
                        class="flex h-14 w-full items-center justify-center rounded-full bg-accent text-[18px] font-black text-[#0B0B12] transition active:scale-[0.97] disabled:opacity-60"
                        @click="bar.run">{{ bar.loading ? 'Einen Moment …' : bar.label }}</button>
                    <button v-else-if="bar.label && darkStep" type="button" :disabled="bar.loading"
                        class="flex h-[54px] w-full items-center justify-center rounded-full bg-[#FF7A1A] text-[18px] font-black text-[#0B0B12] transition active:scale-[0.97] disabled:opacity-60"
                        @click="bar.run">{{ bar.loading ? 'Einen Moment …' : bar.label }}</button>
                    <AppButton v-else-if="bar.label" size="lg" block class="!h-[54px] !text-[18px] !font-bold"
                        :disabled="bar.disabled" :loading="bar.loading" @click="bar.run">{{ bar.label }}</AppButton>
                </div>
            </div>
        </template>
    </div>
</template>

<style>
/* Mutiger Start: das Foto nimmt 44 % der Höhe (höchstens 380 px), auf einem
   kurzen Bildschirm (320 × 568, iPhone SE) nur so viel, dass „Los geht’s“ ohne
   Scrollen im Bild steht. 440 px braucht die Farbfläche darunter mit Titel in
   drei Zeilen, Text, Knopf und Abständen. */
[data-bold-onboarding="welcome"] {
    --onb-photo: max(110px, min(44vh, 380px, calc(100vh - 440px)));
}
@supports (height: 100dvh) {
    [data-bold-onboarding="welcome"] {
        --onb-photo: max(110px, min(44vh, 380px, calc(100dvh - 440px)));
    }
}
[data-bold-onboarding="welcome"] .onb-photo { height: var(--onb-photo); }
[data-bold-onboarding="welcome"] .onb-photo-img { height: calc(var(--onb-photo) + 140px); }

/* Mutiges Onboarding, Schritt „Uhr“: jede Verbindung ist eine eigene Karte. */
[data-bold-onboarding="connect"] .z-group {
    display: flex;
    flex-direction: column;
    gap: 10px;
    overflow: visible;
    border-radius: 0;
    background: transparent;
}
[data-bold-onboarding="connect"] .z-group > * {
    border-radius: 20px;
    background-color: rgb(var(--z-surface));
    background-image: none;
}
[data-bold-onboarding="connect"] .z-group button.text-accent {
    font-weight: 800;
}
</style>
