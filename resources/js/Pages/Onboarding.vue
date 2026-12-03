<script setup>
import { ref, computed, watch, onMounted, onBeforeUnmount, nextTick } from 'vue';
import { Head, Link, usePage, router } from '@inertiajs/vue3';
import axios from 'axios';
import TrainingModelFields from '@/Components/Settings/TrainingModelFields.vue';
import BikeFields from '@/Components/Settings/BikeFields.vue';
import SegmentedControl from '@/Components/UI/SegmentedControl.vue';
import AppButton from '@/Components/UI/AppButton.vue';
import FormGroup from '@/Components/UI/FormGroup.vue';
import FormRow from '@/Components/UI/FormRow.vue';
import Toggle from '@/Components/UI/Toggle.vue';
import OpenGoalFields from '@/Components/Goal/OpenGoalFields.vue';
import Wordmark from '@/Components/Brand/Wordmark.vue';
import CoachBubble from '@/Components/Onboarding/CoachBubble.vue';
import { availabilityFeedback, goalFeedback, openGoalFeedback } from '@/Composables/useOnboardingFeedback';
import NotificationChoice from '@/Components/Settings/NotificationChoice.vue';
import AppleHealthCard from '@/Components/Settings/AppleHealthCard.vue';
import PolarConnection from '@/Components/Settings/PolarConnection.vue';
import WhoopConnection from '@/Components/Settings/WhoopConnection.vue';
import SuuntoConnection from '@/Components/Settings/SuuntoConnection.vue';
import IntervalsConnection from '@/Components/Settings/IntervalsConnection.vue';
import RouvyConnection from '@/Components/Settings/RouvyConnection.vue';
import { isIosApp } from '@/Composables/useNativeApp';
import { clockInput } from '@/Composables/useFormat';
import AiConsentText from '@/Components/Consent/AiConsentText.vue';

const props = defineProps({
    coaches:     Array,
    resumeStep:  { type: String, default: null },
    connections: { type: Object, default: () => ({ strava: null, garmin: null, garminAvailable: false, garminStatus: null, source: { current: 'strava', usable: [] } }) },
    // Was der Coach über jeder Frage sagt — gepflegt unter /admin/onboarding-texts.
    coachTexts:  { type: Object, default: () => ({}) },
    vapidPublicKey: { type: String, default: '' },
    telegram:    { type: Object, default: () => ({ available: false, linked: false }) },
});

const page = usePage();
const user = computed(() => page.props.auth.user);

// ── Steps ─────────────────────────────────────────────────────────────────
// Schritte über Schlüssel statt Nummern: mit Trainingsmodell und Rad kamen
// zwei Schritte in die Mitte, und jede feste Nummer im Template hätte sich
// verschoben.
const steps = [
    { key: 'welcome',      label: 'Willkommen'    },
    { key: 'coach',        label: 'Dein Coach'    },
    { key: 'profile',      label: 'Dein Profil'   },
    { key: 'model',        label: 'Trainingsmodell' },
    { key: 'availability', label: 'Verfügbarkeit' },
    { key: 'strength',     label: 'Kraft & Core'  },
    { key: 'bike',         label: 'Rad / Zwift'   },
    { key: 'goal',         label: 'Dein Ziel'     },
    { key: 'notify',       label: 'Benachrichtigungen' },
    { key: 'connect',      label: 'Verbindungen'  },
    // Nur, wenn keine Verbindung den Verlauf mitbringt (13.11.2026).
    { key: 'history',      label: 'Verlauf'       },
].map((s, i) => ({ ...s, number: i + 1 }));
// Zurück von Strava oder Garmin geht es beim Verbinden weiter, nicht vorn.
const currentStep = ref(steps.find(s => s.key === props.resumeStep)?.number ?? 1);
const totalSteps = steps.length;
const stepKey    = computed(() => steps[currentStep.value - 1].key);
function nextStep() { if (currentStep.value < totalSteps) currentStep.value++; }

// ════════════════════════════════════════════════════════════════════════
// STEP 2 — Coach selection
// ════════════════════════════════════════════════════════════════════════
const selectedCoachId = ref(user.value?.coach_id ?? props.coaches?.find(c => c.slug === 'max')?.id ?? null);

// Der Coach spricht ab seiner Wahl über jeder Frage (Jan, 07.11.2026).
const activeCoach = computed(() => props.coaches?.find(c => c.id === selectedCoachId.value) ?? null);
const firstName   = computed(() => user.value?.name?.split(' ')[0] ?? '');
const say = (key) => props.coachTexts?.[key] ?? '';

// Benachrichtigungen: Telegram oder Push, gleichrangig.
const notifyChoice = ref(null);
const notifyOn = computed(() => !!notifyChoice.value?.anyOn);
function refreshNotify() { router.reload({ only: ['telegram'] }); }
const aiConsent       = ref(!!user.value?.ai_coach_consent_at);
const coachLoading    = ref(false);
const coachError      = ref(null);

const coachColors = {
    orange: { bg: 'bg-warn', ring: 'ring-warn', light: 'bg-warn-soft', border: 'border-warn', badge: 'bg-warn-soft text-warn-ink' },
    blue:   { bg: 'bg-info',   ring: 'ring-info',   light: 'bg-info-soft',   border: 'border-info',   badge: 'bg-info-soft text-info-ink'   },
    green:  { bg: 'bg-success',  ring: 'ring-success',  light: 'bg-success-soft',  border: 'border-success',  badge: 'bg-success-soft text-success-ink'  },
    purple: { bg: 'bg-accent', ring: 'ring-accent', light: 'bg-accent-soft', border: 'border-accent', badge: 'bg-accent-soft text-accent-ink' },
};

const specialtyLabels = { motivator: 'Motivator', strategist: 'Strategin', companion: 'Begleiter', ultra: 'Ultra' };

async function submitCoach() {
    if (!selectedCoachId.value) return;
    coachLoading.value = true;
    coachError.value   = null;
    try {
        await axios.post(route('onboarding.coach'), { coach_id: selectedCoachId.value, ai_consent: true });
        nextStep();
    } catch {
        coachError.value = 'Fehler beim Speichern. Bitte versuche es erneut.';
    } finally {
        coachLoading.value = false;
    }
}

// ════════════════════════════════════════════════════════════════════════
// STEP 2 — Athlete profile
// ════════════════════════════════════════════════════════════════════════
// Two modes: 'know' = user knows values, 'estimate' = AI estimates from race
const profileMode = ref(null); // null = choose, 'know', 'estimate'

// ── Mode: know ──────────────────────────────────────────────────────────
const knownForm = ref({ threshold_heart_rate: '', max_heart_rate: '', threshold_speed: '' });
const knownErrors  = ref({});
const knownLoading = ref(false);

async function submitKnown() {
    knownErrors.value  = {};
    knownLoading.value = true;
    try {
        await axios.post(route('onboarding.profile'), knownForm.value);
        nextStep();
    } catch (err) {
        if (err.response?.status === 422) knownErrors.value = err.response.data.errors;
    } finally {
        knownLoading.value = false;
    }
}

// ── Mode: estimate ───────────────────────────────────────────────────────
const raceDistances = [
    { value: '5km',           label: '5 km',           example: 'z.B. 25:00' },
    { value: '10km',          label: '10 km',           example: 'z.B. 52:00' },
    { value: 'half_marathon', label: 'Halbmarathon',   example: 'z.B. 1:50:00' },
    { value: 'marathon',      label: 'Marathon',        example: 'z.B. 3:45:00' },
];

const estimateForm = ref({
    age:           '',
    race_distance: 'half_marathon',
    race_time:     '',
    weekly_runs:   3,
});
const estimateErrors  = ref({});
const estimateLoading = ref(false);
const estimateResult  = ref(null); // AI-returned values shown for confirmation

const raceTimePlaceholder = computed(() =>
    raceDistances.find(d => d.value === estimateForm.value.race_distance)?.example ?? 'z.B. 1:50:00'
);

async function runEstimate() {
    estimateErrors.value  = {};
    estimateLoading.value = true;
    estimateResult.value  = null;
    try {
        const res = await axios.post(route('onboarding.estimate-profile'), estimateForm.value);
        estimateResult.value = res.data; // {threshold_heart_rate, max_heart_rate, threshold_speed}
    } catch (err) {
        if (err.response?.status === 422) estimateErrors.value = err.response.data.errors;
        else estimateErrors.value = { general: ['Schätzung fehlgeschlagen. Bitte versuche es erneut.'] };
    } finally {
        estimateLoading.value = false;
    }
}

async function confirmEstimate() {
    knownLoading.value = true;
    try {
        await axios.post(route('onboarding.profile'), estimateResult.value);
        nextStep();
    } catch (err) {
        estimateErrors.value = { general: ['Speichern fehlgeschlagen.'] };
    } finally {
        knownLoading.value = false;
    }
}

// ════════════════════════════════════════════════════════════════════════
// STEP 3 — Weekly availability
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

const durationOptions = [
    { value: 30,  label: '30 min' },
    { value: 45,  label: '45 min' },
    { value: 60,  label: '1 Std'  },
    { value: 90,  label: '1:30 Std' },
    { value: 120, label: '2 Std'  },
    { value: 180, label: '3 Std+' },
];

const availability = ref({
    monday:    { available: true,  duration_min: 60 },
    tuesday:   { available: false, duration_min: 0  },
    wednesday: { available: true,  duration_min: 60 },
    thursday:  { available: false, duration_min: 0  },
    friday:    { available: true,  duration_min: 60 },
    saturday:  { available: true,  duration_min: 90 },
    sunday:    { available: false, duration_min: 0  },
});

const availabilityLoading = ref(false);
const availabilityErrors  = ref({});

function toggleDay(key) {
    availability.value[key].available = !availability.value[key].available;
    if (!availability.value[key].available) {
        availability.value[key].duration_min = 0;
        delete availability.value[key].second_min;
    }
    else if (availability.value[key].duration_min === 0) availability.value[key].duration_min = 60;
}

// Zweites Zeitfenster (abends). Wer norwegisch trainiert, braucht es an den
// Doppel-Tagen; für alle anderen bleibt es aus.
const secondOptions = [30, 45, 60];
function toggleSecond(key) {
    if (availability.value[key].second_min) delete availability.value[key].second_min;
    else availability.value[key].second_min = 45;
}

// ════════════════════════════════════════════════════════════════════════
// Trainingsmodell
// ════════════════════════════════════════════════════════════════════════
const modelForm    = ref({ training_model: 'polarized', running_experience_years: null, has_lactate_meter: false, hills_available: true });
const modelLoading = ref(false);
const modelError   = ref(null);

async function submitModel() {
    modelLoading.value = true;
    modelError.value   = null;
    try {
        await axios.post(route('onboarding.training-model'), modelForm.value);
        nextStep();
    } catch (err) {
        modelError.value = Object.values(err?.response?.data?.errors ?? {})[0]?.[0] ?? 'Speichern fehlgeschlagen.';
    } finally {
        modelLoading.value = false;
    }
}

// Die Readiness braucht den Wochenumfang aus Strava, und Strava kommt erst
// im letzten Schritt. Hier zählt deshalb nur die Erfahrung.
const modelReadiness = computed(() => {
    const years = modelForm.value.running_experience_years;
    return years !== null && years !== '' && years < 2
        ? { recommended: false, reasons: [`Du läufst seit ${years} ${years === 1 ? 'Jahr' : 'Jahren'}. Doppel-Schwelle ist für Läufer mit mindestens 2 Jahren Erfahrung gedacht.`] }
        : { recommended: true, reasons: [] };
});

// ════════════════════════════════════════════════════════════════════════
// Rad / Zwift
// ════════════════════════════════════════════════════════════════════════
const bikeForm = ref({
    bike_enabled: false, bike_season: 'winter', bike_purpose: 'both',
    bike_max_per_week: 2, bike_preferred_days: [], ftp: null,
});
const bikeLoading = ref(false);
const bikeError   = ref(null);

async function submitBike() {
    bikeLoading.value = true;
    bikeError.value   = null;
    try {
        await axios.post(route('onboarding.bike'), { ...bikeForm.value, ftp: bikeForm.value.ftp || null });
        nextStep();
    } catch (err) {
        bikeError.value = Object.values(err?.response?.data?.errors ?? {})[0]?.[0] ?? 'Speichern fehlgeschlagen.';
    } finally {
        bikeLoading.value = false;
    }
}

async function submitAvailability() {
    availabilityErrors.value  = {};
    availabilityLoading.value = true;
    try {
        await axios.post(route('onboarding.availability'), { availability: availability.value });
        nextStep();
    } catch (err) {
        if (err.response?.status === 422) availabilityErrors.value = err.response.data.errors;
    } finally {
        availabilityLoading.value = false;
    }
}

// ════════════════════════════════════════════════════════════════════════
// STEP 4 — Race goal with target time
// ════════════════════════════════════════════════════════════════════════
const raceOptions = [
    { value: '5km',            label: '5 km',          distance: 5,        icon: '🏃' },
    { value: '10km',           label: '10 km',         distance: 10,       icon: '🏅' },
    { value: 'half_marathon',  label: 'Halbmarathon',  distance: 21.0975,  icon: '🥈' },
    { value: 'marathon',       label: 'Marathon',      distance: 42.195,   icon: '🏆' },
    { value: 'custom',         label: 'Andere Distanz',distance: null,     icon: '📍' },
    { value: 'backyard_ultra', label: 'Backyard Ultra',distance: null,     icon: '🔁' },
];

const BACKYARD_LAP_KM = 6.706;

const goalForm = ref({
    name:                '',
    race_distance:       'half_marathon',
    distance_km:         null,
    target_time_hours:   1,
    target_time_minutes: 45,
    target_yards:        null,
    race_date:           '',
});

// Plan ohne Rennen (10.11.2026): statt eines Rennens eine Ausrichtung.
const goalMode = ref('race');
const openGoal = ref({ open_focus: 'base', race_distance: '10km', open_test: true });

const goalErrorList = computed(() => [...new Set(Object.values(goalErrors.value ?? {}).map(e => e?.[0]).filter(Boolean))]);
const isBackyardGoal = computed(() => goalForm.value.race_distance === 'backyard_ultra');
const backyardGoalKm = computed(() =>
    goalForm.value.target_yards ? (Number(goalForm.value.target_yards) * BACKYARD_LAP_KM).toFixed(1).replace('.', ',') : null
);
const goalErrors  = ref({});
const goalLoading = ref(false);

// Name aus Distanz und Datum vorschlagen. Der Vorschlag folgt jeder
// Änderung, solange der Athlet ihn nicht selbst überschrieben hat — vorher
// blieb der erste Zwischenstand stehen: der Datums-Picker meldet beim Drehen
// schon Werte, und aus dem Mai 2027 wurde „Halbmarathon Dezember 2026“
// (Jan, 10.11.2026).
let autoName = '';
watch([() => goalForm.value.race_distance, () => goalForm.value.race_date], () => {
    const race = raceOptions.find(r => r.value === goalForm.value.race_distance);
    if (!race) return;
    if (goalForm.value.name && goalForm.value.name !== autoName) return; // selbst geschrieben
    const dateLabel = goalForm.value.race_date
        ? new Date(goalForm.value.race_date + 'T00:00:00').toLocaleDateString('de-DE', { month: 'long', year: 'numeric' })
        : '';
    autoName = dateLabel ? `${race.label} ${dateLabel}` : race.label;
    goalForm.value.name = autoName;
});

function selectRace(opt) {
    if (goalForm.value.name === autoName) goalForm.value.name = ''; // Vorschlag neu bilden
    goalForm.value.race_distance = opt.value;
    goalForm.value.distance_km = opt.distance ?? null;
}

const targetTimeFormatted = computed(() => {
    const h = goalForm.value.target_time_hours;
    const m = goalForm.value.target_time_minutes;
    if (h > 0) return `${h} Std. ${m} Min.`;
    return `${m} Min.`;
});

const selectedRace = computed(() =>
    raceOptions.find(r => r.value === goalForm.value.race_distance)
);

// Der Coach antwortet beim Eintragen (Idee B, 10.11.2026).
const goalReply = computed(() => goalMode.value === 'open'
    ? openGoalFeedback(openGoal.value)
    : goalFeedback(goalForm.value, selectedRace.value));
const availabilityReply = computed(() => availabilityFeedback(availability.value, days));

// ── Strength & Core (Step 5) ─────────────────────────────────────────────
const equipmentOptions = [
    { value: 'kettlebell', label: 'Kettlebell',    icon: '🏋️' },
    { value: 'dumbbells',  label: 'Kurzhanteln',   icon: '💪' },
    { value: 'gym',        label: 'Gym',           icon: '🏟️' },
    { value: 'bodyweight', label: 'Körpergewicht', icon: '🤸' },
    { value: 'band',       label: 'Band',          icon: '➰' },
];
const strengthForm = ref({
    strength_enabled:       false,
    strength_days_per_week: 2,
    strength_equipment:     [],
    strength_experience:    'intermediate',
});
const strengthLoading = ref(false);
function toggleEquipment(value) {
    const arr = strengthForm.value.strength_equipment;
    const i = arr.indexOf(value);
    if (i === -1) arr.push(value); else arr.splice(i, 1);
}
async function submitStrength() {
    strengthLoading.value = true;
    try {
        await axios.post(route('onboarding.strength'), { ...strengthForm.value });
    } catch (e) {
        // non-blocking — strength is optional
    } finally {
        strengthLoading.value = false;
        nextStep();
    }
}

async function submitGoal() {
    goalErrors.value  = {};
    goalLoading.value = true;
    try {
        await axios.post(route('onboarding.goal'), goalMode.value === 'open'
            ? { goal_type: 'open', ...openGoal.value }
            : { ...goalForm.value, race_date: goalForm.value.race_date });
        nextStep();
    } catch (err) {
        if (err.response?.status === 422) {
            goalErrors.value = err.response.data.errors;
            // Die Meldungen stehen unter dem Formular; auf dem iPhone liegt
            // das hinter dem festen Knopf. Ohne Scrollen schien „Weiter" nichts zu tun.
            await nextTick();
            document.querySelector('.z-error')?.scrollIntoView({ behavior: 'smooth', block: 'center' });
        } else {
            goalErrors.value = { general: ['Speichern fehlgeschlagen. Bitte versuch es noch einmal.'] };
        }
    } finally {
        goalLoading.value = false;
    }
}

// ════════════════════════════════════════════════════════════════════════
// Letzter Schritt — Verbindungen
// ════════════════════════════════════════════════════════════════════════
// Garmin und Strava gleichrangig, auch beide (Entscheidung von Jan,
// 28.10.2026). Beide Wege führen zum Anbieter und zurück ins Onboarding;
// abgeschlossen wird es erst mit „Fertig".
const stravaLinked = computed(() => !!props.connections?.strava);
// Strava nur nach Freischaltung (Jan, 03.11.2026): Strava hat keine freien
// Plätze, neue Athleten kommen über Garmin.
const stravaOffered = computed(() => !!page.props.auth?.strava);
const garminLinked = computed(() => !!props.connections?.garmin);
// Apple Health gibt es nur in der iOS-App (HealthKit), darum nur dort
// (09.11.2026). Im Browser bleibt der Schritt wie er war.
const iosApp        = isIosApp();
const appleConsent  = computed(() => !!props.connections?.appleHealth?.consent_at);
const anyLinked    = computed(() => stravaLinked.value || garminLinked.value || !!props.connections?.coros || !!props.connections?.polar || !!props.connections?.whoop || !!props.connections?.suunto || appleConsent.value);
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
    if (!document.hidden && stepKey.value === 'connect') router.reload({ only: ['connections'] });
}
onMounted(() => document.addEventListener('visibilitychange', refreshConnections));
onBeforeUnmount(() => document.removeEventListener('visibilitychange', refreshConnections));

// Eine Quelle pro Athlet; wählbar, sobald beide liefern können.
const sourceOptions    = computed(() => [
    { value: 'strava', label: 'Strava' }, { value: 'garmin', label: 'Garmin' }, { value: 'coros', label: 'COROS' },
    { value: 'suunto', label: 'Suunto' }, { value: 'polar', label: 'Polar' }, { value: 'whoop', label: 'WHOOP' }, { value: 'apple', label: 'Apple' },
].filter((o) => (props.connections?.source?.usable ?? []).includes(o.value)));
const sourceChoosable  = computed(() => (props.connections?.source?.usable ?? []).length > 1);
const sourceValue      = ref(props.connections?.source?.current ?? 'strava');
watch(() => props.connections?.source?.current, (current) => { if (current) sourceValue.value = current; });
watch(sourceValue, (source, previous) => {
    if (source === props.connections?.source?.current) return;
    router.patch(route('profile.activity-source'), { source }, {
        preserveScroll: true,
        preserveState: true,
        onError: () => { sourceValue.value = previous; },
    });
});

function complete() { router.post(route('onboarding.complete')); }

// ════════════════════════════════════════════════════════════════════════
// Verlauf — FIT-Dateien (13.11.2026)
// ════════════════════════════════════════════════════════════════════════
// Strava, COROS (mit Einwilligung) und Apple Health bringen die letzten
// Wochen selbst mit; Garmin schickt nur Neues. Ohne Verlauf startet der Plan
// mit den eingetragenen Werten — mit ihm kennt Zone3 Schwelle, Umfang und
// Bestzeiten vom ersten Tag an.
const historyCovered = computed(() => stravaLinked.value || corosReadsData.value || appleConsent.value
    // Suunto (wie WHOOP) holt beim Verbinden sechs Wochen zurück.
    || !!props.connections?.suunto
    || (props.connections?.activityCount ?? 0) >= 5);

const historyInput  = ref(null);
const historyBusy   = ref(false);
const historyDone   = ref(0);
const historyTotal  = ref(0);
const historyCounts = ref({ imported: 0, known: 0, skipped: 0, unreadable: 0 });
const historyError  = ref(null);
const historyAny    = computed(() => historyCounts.value.imported + historyCounts.value.known > 0);

function pickHistory() { historyInput.value?.click(); }

async function uploadHistory(event) {
    const files = Array.from(event.target.files ?? []);
    event.target.value = '';
    if (!files.length) return;

    historyBusy.value  = true;
    historyError.value = null;
    historyDone.value  = 0;
    historyTotal.value = files.length;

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

async function finishHistory() {
    try { await axios.post(route('activities.upload-history.done')); } catch { /* Schwelle kommt dann mit dem nächsten Lauf */ }
    complete();
}

function back() {
    if (stepKey.value === 'profile' && profileMode.value) {
        profileMode.value = null;
        estimateResult.value = null;
        return;
    }
    if (currentStep.value > 1) currentStep.value--;
}

/** Der Knopf unten: je Schritt eine Hauptaktion, wo sinnvoll „Überspringen“ darunter. */
const bar = computed(() => {
    switch (stepKey.value) {
        case 'welcome':
            return { label: 'Los geht’s', run: nextStep };
        case 'coach': {
            const name = props.coaches?.find(c => c.id === selectedCoachId.value)?.name;
            // Kein Überspringen: ohne Einwilligung in die KI gibt es keinen Plan (App Store 5.1.2(i)).
            return { label: name ? `Mit ${name} trainieren` : 'Coach wählen', run: submitCoach,
                disabled: !selectedCoachId.value || !aiConsent.value, loading: coachLoading.value };
        }
        case 'profile':
            if (!profileMode.value) return { skip: nextStep, skipLabel: 'Später eintragen' };
            if (profileMode.value === 'know') return { label: 'Weiter', run: submitKnown, loading: knownLoading.value };
            return estimateResult.value
                ? { label: 'Übernehmen', run: confirmEstimate, loading: knownLoading.value }
                : { label: 'Zonen schätzen', run: runEstimate, loading: estimateLoading.value };
        case 'model':
            return { label: 'Weiter', run: submitModel, loading: modelLoading.value };
        case 'availability':
            return { label: 'Weiter', run: submitAvailability, loading: availabilityLoading.value,
                disabled: !days.some(d => availability.value[d.key].available) };
        case 'strength':
            // Ausgeschaltet tun „Weiter“ und „Überspringen“ dasselbe — dann nur einer.
            return { label: 'Weiter', run: submitStrength, loading: strengthLoading.value, skip: strengthForm.value.strength_enabled ? nextStep : null };
        case 'bike':
            return { label: 'Weiter', run: submitBike, loading: bikeLoading.value, skip: bikeForm.value.bike_enabled ? nextStep : null };
        case 'goal':
            return { label: 'Ziel sichern', run: submitGoal, loading: goalLoading.value, skip: nextStep };
        case 'notify':
            return notifyOn.value
                ? { label: 'Weiter', run: nextStep }
                : { skip: nextStep, skipLabel: 'Nicht jetzt' };
        case 'connect':
            if (historyCovered.value) return { label: 'Fertig', run: complete };
            return anyLinked.value
                ? { label: 'Weiter', run: nextStep }
                : { skip: nextStep, skipLabel: 'Später verbinden' };
        case 'history':
            return historyAny.value
                ? { label: 'Fertig', run: finishHistory, disabled: historyBusy.value }
                : { skip: complete, skipLabel: 'Ohne Verlauf starten' };
        default:
            return {};
    }
});
</script>

<template>
    <Head title="Willkommen" />

    <!--
        Redesign 29.10.2026: Vollbild wie das Plan-Interview — Fortschritt als
        Segmente oben, eine große Frage je Schritt, Eingaben als gruppierte
        Listen, der Knopf unten fest. Vorher Karten mit Rahmen, Emoji-Kacheln
        und neun Kreise als Schrittanzeige.
    -->
    <div class="min-h-screen bg-canvas text-ink">
        <div class="mx-auto flex max-w-xl items-center gap-3 px-4 pt-[max(env(safe-area-inset-top),16px)]">
            <button type="button" aria-label="Zurück" :disabled="currentStep === 1 && !profileMode"
                class="flex h-8 w-8 shrink-0 items-center justify-center rounded-full bg-surface-2 text-ink-2 transition active:opacity-60 disabled:invisible"
                @click="back">
                <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.6" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M15.75 19.5 8.25 12l7.5-7.5" /></svg>
            </button>
            <div class="grid flex-1 gap-1" :style="{ gridTemplateColumns: `repeat(${totalSteps}, minmax(0, 1fr))` }">
                <i v-for="s in steps" :key="s.key" class="block h-1 rounded-full transition-colors duration-200"
                    :class="s.number <= currentStep ? 'bg-accent' : 'bg-surface-2'" />
            </div>
            <span class="w-8 shrink-0 text-right text-[13px] tabular-nums text-ink-3">{{ currentStep }}/{{ totalSteps }}</span>
        </div>

        <main class="mx-auto max-w-xl space-y-7 px-4 pb-44 pt-8">

            <!-- ── Willkommen ──
                 Vollbild mit Foto (09.11.2026, Mockup 5): der erste Eindruck
                 nach der Anmeldung. Liegt über Kopfzeile und Knopfleiste und
                 bringt beides selbst mit. -->
            <template v-if="stepKey === 'welcome'">
                <div class="fixed inset-0 z-20 overflow-y-auto bg-black text-white">
                    <img src="/images/moments/bestzeit.jpg" alt="" aria-hidden="true"
                        class="pointer-events-none fixed inset-0 h-full w-full object-cover object-[30%_center]" />
                    <div class="pointer-events-none fixed inset-0" aria-hidden="true"
                        style="background: linear-gradient(to bottom, rgba(0,0,0,0.4) 0%, rgba(0,0,0,0) 22%, rgba(0,0,0,0.25) 42%, rgba(0,0,0,0.9) 66%, #000 100%);" />

                    <div class="relative mx-auto flex min-h-full max-w-xl flex-col px-5 pt-[max(env(safe-area-inset-top),16px)] pb-[max(env(safe-area-inset-bottom),16px)]">
                        <div class="mt-2 grid gap-1" :style="{ gridTemplateColumns: `repeat(${totalSteps}, minmax(0, 1fr))` }">
                            <i v-for="st in steps" :key="st.key" class="block h-1 rounded-full" :class="st.number <= currentStep ? 'bg-white' : 'bg-white/30'" />
                        </div>

                        <div class="min-h-[30vh] flex-1" />

                        <Wordmark class="h-6 text-white" />
                        <h1 class="mt-4 text-[40px] font-extrabold leading-[1.02] tracking-[-0.04em]">Schön, dass du da bist, {{ user?.name?.split(' ')[0] }}.</h1>
                        <p class="mt-3 text-[17px] leading-snug text-white/80">
                            Ein paar Fragen, dann steht dein erster Plan. Er richtet sich nach deiner Zeit, deiner Uhr und deinem Ziel.
                        </p>
                        <ul class="mt-5 space-y-2.5">
                            <li v-for="line in ['Ein Coach, der mitdenkt', 'Jede Einheit direkt auf der Uhr', 'Der Plan passt sich deiner Tagesform an']" :key="line"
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
            </template>

            <!-- ── Coach ── -->
            <template v-else-if="stepKey === 'coach'">
                <header>
                    <h1 class="text-[34px] font-extrabold leading-[41px] tracking-[-0.035em]">Wähle deinen Coach</h1>
                    <CoachBubble class="mt-4" :coach="activeCoach" :name="firstName" :text="say('coach')" />
                </header>
                <FormGroup :footer="coaches.find(c => c.id === selectedCoachId)?.description">
                    <button v-for="coach in coaches" :key="coach.id" type="button" role="radio" :aria-checked="selectedCoachId === coach.id"
                        class="flex w-full items-center gap-3 px-4 py-3 text-left transition-colors active:bg-surface-2"
                        @click="selectedCoachId = coach.id">
                        <span class="flex h-11 w-11 shrink-0 items-center justify-center rounded-full text-[15px] font-bold text-white"
                            :class="coachColors[coach.avatar_color]?.bg ?? 'bg-accent'">{{ coach.avatar_initials }}</span>
                        <span class="min-w-0 flex-1">
                            <span class="block text-[17px]">{{ coach.name }} <span class="text-ink-3">· {{ specialtyLabels[coach.specialty] ?? coach.specialty }}</span></span>
                            <span class="block text-[13px] leading-snug text-ink-3">„{{ coach.tagline }}“</span>
                        </span>
                        <svg class="h-5 w-5 shrink-0 text-accent" :class="selectedCoachId === coach.id ? '' : 'invisible'" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.6" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="m4.5 12.75 6 6 9-13.5" /></svg>
                    </button>
                </FormGroup>
                <AiConsentText v-model="aiConsent" class="mx-1" />
                <p v-if="coachError" class="z-error mx-4">{{ coachError }}</p>
            </template>

            <!-- ── Werte ── -->
            <template v-else-if="stepKey === 'profile'">
                <header>
                    <h1 class="text-[34px] font-extrabold leading-[41px] tracking-[-0.035em]">Deine Werte</h1>
                    <CoachBubble class="mt-4" :coach="activeCoach" :name="firstName" :text="say('profile')" />
                </header>

                <FormGroup v-if="!profileMode">
                    <button v-for="opt in [
                            { mode: 'know', title: 'Ich kenne meine Werte', text: 'Schwellenpuls, Maximalpuls und Schwellenpace eintragen' },
                            { mode: 'estimate', title: 'Aus einer Bestzeit schätzen', text: 'Eine Wettkampf- oder schnelle Trainingszeit genügt' },
                        ]" :key="opt.mode" type="button"
                        class="flex w-full items-center gap-3 px-4 py-3 text-left transition-colors active:bg-surface-2"
                        @click="profileMode = opt.mode">
                        <span class="min-w-0 flex-1">
                            <span class="block text-[17px]">{{ opt.title }}</span>
                            <span class="block text-[13px] leading-snug text-ink-3">{{ opt.text }}</span>
                        </span>
                        <svg class="h-4 w-4 shrink-0 text-ink-3/60" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.6" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="m8.25 4.5 7.5 7.5-7.5 7.5" /></svg>
                    </button>
                    <template #footer>Ohne Angaben schätzt Zone3 die Werte später aus deinen Läufen.</template>
                </FormGroup>

                <template v-else-if="profileMode === 'know'">
                    <FormGroup footer="Schwelle heißt: das, was du etwa 60 Minuten halten kannst.">
                        <FormRow as="label" label="Schwellenpuls">
                            <input v-model="knownForm.threshold_heart_rate" type="number" inputmode="numeric" min="100" max="220" placeholder="z. B. 168" class="z-inline w-28" />
                            <span class="text-[17px] text-ink-3">bpm</span>
                        </FormRow>
                        <FormRow as="label" label="Maximalpuls">
                            <input v-model="knownForm.max_heart_rate" type="number" inputmode="numeric" min="100" max="220" placeholder="z. B. 192" class="z-inline w-28" />
                            <span class="text-[17px] text-ink-3">bpm</span>
                        </FormRow>
                        <FormRow as="label" label="Schwellenpace">
                            <input :value="knownForm.threshold_speed" @input="knownForm.threshold_speed = clockInput($event)" type="text" inputmode="numeric" autocomplete="off" placeholder="z. B. 5:30" class="z-inline w-28" />
                            <span class="text-[17px] text-ink-3">/km</span>
                        </FormRow>
                    </FormGroup>
                    <p v-for="k in ['threshold_heart_rate', 'max_heart_rate', 'threshold_speed']" v-show="knownErrors[k]" :key="k" class="z-error mx-4">{{ knownErrors[k]?.[0] }}</p>
                </template>

                <template v-else-if="profileMode === 'estimate' && !estimateResult">
                    <FormGroup title="Beste Distanz" plain>
                        <SegmentedControl v-model="estimateForm.race_distance" :options="raceDistances.map(d => ({ value: d.value, label: d.value === 'half_marathon' ? 'HM' : d.label }))" />
                    </FormGroup>
                    <FormGroup footer="Kein Wettkampf? Dann deine schnellste Trainingszeit über die Strecke. Die Schwelle rechnet Zone3 daraus über den VDOT, den Puls über eine Faustformel nach dem Alter.">
                        <FormRow as="label" label="Zeit">
                            <input :value="estimateForm.race_time" @input="estimateForm.race_time = clockInput($event, 3)" type="text" inputmode="numeric" autocomplete="off" :placeholder="raceTimePlaceholder.replace('z.B. ', 'z. B. ')" class="z-inline w-32" />
                        </FormRow>
                        <FormRow as="label" label="Alter">
                            <input v-model="estimateForm.age" type="number" inputmode="numeric" min="14" max="90" placeholder="z. B. 35" class="z-inline w-24" />
                        </FormRow>
                    </FormGroup>
                    <p v-for="k in ['age', 'race_time', 'general']" v-show="estimateErrors[k]" :key="k" class="z-error mx-4">{{ estimateErrors[k]?.[0] }}</p>
                </template>

                <template v-else-if="profileMode === 'estimate'">
                    <div class="grid grid-cols-3 gap-3">
                        <div v-for="v in [
                                ['Schwellenpuls', estimateResult.threshold_heart_rate, 'bpm'],
                                ['Maximalpuls', estimateResult.max_heart_rate, 'bpm'],
                                ['Schwelle', estimateResult.threshold_speed, '/km'],
                            ]" :key="v[0]" class="rounded-card bg-surface px-3 py-3">
                            <p class="text-[13px] text-ink-3">{{ v[0] }}</p>
                            <p class="font-rounded text-[24px] font-bold">{{ v[1] }}<span class="ml-0.5 text-[13px] font-semibold text-ink-3">{{ v[2] }}</span></p>
                        </div>
                    </div>
                    <p class="mx-4 text-[13px] text-ink-3">Geschätzt: die Schwelle aus deiner Zeit (VDOT {{ estimateResult.vdot?.toLocaleString('de-DE') }}), der Puls aus deinem Alter. Mit Uhr misst Zone3 beides später genauer; ändern kannst du die Werte jederzeit im Profil.</p>
                    <AppButton variant="plain" class="mx-4" @click="estimateResult = null">Neu berechnen</AppButton>
                </template>
            </template>

            <!-- ── Trainingsmodell ── -->
            <template v-else-if="stepKey === 'model'">
                <header>
                    <h1 class="text-[34px] font-extrabold leading-[41px] tracking-[-0.035em]">Wie willst du trainieren?</h1>
                    <CoachBubble class="mt-4" :coach="activeCoach" :name="firstName" :text="say('model')" />
                </header>
                <TrainingModelFields v-model="modelForm" :readiness="modelReadiness" />
                <p v-if="modelError" class="z-error mx-4">{{ modelError }}</p>
            </template>

            <!-- ── Zeit ── -->
            <template v-else-if="stepKey === 'availability'">
                <header>
                    <h1 class="text-[34px] font-extrabold leading-[41px] tracking-[-0.035em]">Wann kannst du trainieren?</h1>
                    <CoachBubble class="mt-4" :coach="activeCoach" :name="firstName" :text="say('availability')" />
                </header>
                <FormGroup :footer="days.some(d => availability[d.key].available)
                        ? `${days.filter(d => availability[d.key].available).length} Tage · ${days.filter(d => availability[d.key].available).reduce((s, d) => s + availability[d.key].duration_min, 0)} min pro Woche`
                            + (modelForm.training_model === 'norwegian' ? '. Für die Doppel-Schwelle braucht es mindestens zwei Tage mit Abendfenster.' : '')
                        : 'Wähle mindestens einen Tag.'">
                    <div v-for="day in days" :key="day.key" class="px-4 py-2">
                        <div class="flex min-h-[32px] items-center gap-3">
                            <span class="flex-1 text-[17px]" :class="availability[day.key].available ? 'text-ink' : 'text-ink-3'">{{ day.full }}</span>
                            <Toggle :model-value="availability[day.key].available" :label="`${day.full} verfügbar`" @update:model-value="toggleDay(day.key)" />
                        </div>
                        <div v-if="availability[day.key].available" class="mt-2 space-y-2 pb-1">
                            <SegmentedControl v-model="availability[day.key].duration_min"
                                :options="durationOptions.map(o => ({ value: o.value, label: o.value < 60 ? `${o.value}′` : `${(o.value / 60).toLocaleString('de-DE')} h` }))" />
                            <template v-if="modelForm.training_model === 'norwegian'">
                                <button type="button" @click="toggleSecond(day.key)"
                                    class="h-8 rounded-full px-3 text-[13px] font-semibold transition active:scale-[0.97]"
                                    :class="availability[day.key].second_min ? 'bg-accent-soft text-accent-ink' : 'bg-surface-2 text-ink-2'">
                                    {{ availability[day.key].second_min ? 'Abends ✓' : '+ Abends' }}
                                </button>
                                <SegmentedControl v-if="availability[day.key].second_min" v-model="availability[day.key].second_min"
                                    :options="secondOptions.map(m => ({ value: m, label: `abends ${m}′` }))" />
                            </template>
                        </div>
                    </div>
                </FormGroup>
                <CoachBubble v-if="availabilityReply" :coach="activeCoach" :name="firstName" :text="availabilityReply" aria-live="polite" />
            </template>

            <!-- ── Kraft ── -->
            <template v-else-if="stepKey === 'strength'">
                <header>
                    <h1 class="text-[34px] font-extrabold leading-[41px] tracking-[-0.035em]">Kraft und Rumpf</h1>
                    <CoachBubble class="mt-4" :coach="activeCoach" :name="firstName" :text="say('strength')" />
                </header>
                <FormGroup>
                    <FormRow label="Kraft einplanen" hint="Ergänzend zum Laufen">
                        <Toggle v-model="strengthForm.strength_enabled" label="Kraft einplanen" />
                    </FormRow>
                    <template v-if="strengthForm.strength_enabled">
                        <FormRow as="label" label="Pro Woche">
                            <select v-model.number="strengthForm.strength_days_per_week" class="z-inline appearance-none text-ink-3">
                                <option v-for="n in 4" :key="n" :value="n">{{ n }}×</option>
                            </select>
                        </FormRow>
                        <FormRow as="label" label="Erfahrung">
                            <select v-model="strengthForm.strength_experience" class="z-inline appearance-none text-ink-3">
                                <option value="beginner">Anfänger</option>
                                <option value="intermediate">Mittel</option>
                                <option value="advanced">Fortgeschritten</option>
                            </select>
                        </FormRow>
                        <FormRow label="Ausrüstung" hint="Keine Auswahl heißt Körpergewicht." stacked>
                            <div class="flex flex-wrap gap-2">
                                <button v-for="opt in equipmentOptions" :key="opt.value" type="button" @click="toggleEquipment(opt.value)"
                                    class="h-8 rounded-full px-3 text-[15px] font-semibold transition active:scale-[0.97]"
                                    :class="strengthForm.strength_equipment.includes(opt.value) ? 'bg-accent text-white' : 'bg-surface-2 text-ink-2'">
                                    {{ opt.label }}
                                </button>
                            </div>
                        </FormRow>
                    </template>
                </FormGroup>
            </template>

            <!-- ── Rad ── -->
            <template v-else-if="stepKey === 'bike'">
                <header>
                    <h1 class="text-[34px] font-extrabold leading-[41px] tracking-[-0.035em]">Rad als Abwechslung?</h1>
                    <CoachBubble class="mt-4" :coach="activeCoach" :name="firstName" :text="say('bike')" />
                </header>
                <BikeFields v-model="bikeForm" />
                <p v-if="bikeError" class="z-error mx-4">{{ bikeError }}</p>
            </template>

            <!-- ── Ziel ── -->
            <template v-else-if="stepKey === 'goal'">
                <header>
                    <h1 class="text-[34px] font-extrabold leading-[41px] tracking-[-0.035em]">Was ist dein Ziel?</h1>
                    <CoachBubble class="mt-4" :coach="activeCoach" :name="firstName" :text="say('goal')" />
                </header>
                <SegmentedControl v-model="goalMode" :options="[{ value: 'race', label: 'Ein Rennen' }, { value: 'open', label: 'Ohne Rennen' }]" />
                <OpenGoalFields v-if="goalMode === 'open'" v-model="openGoal" />
                <template v-else>
                <FormGroup title="Rennen">
                    <button v-for="opt in raceOptions" :key="opt.value" type="button" role="radio" :aria-checked="goalForm.race_distance === opt.value"
                        class="flex min-h-[48px] w-full items-center gap-3 px-4 py-2 text-left transition-colors active:bg-surface-2"
                        @click="selectRace(opt)">
                        <span class="flex-1 text-[17px]">{{ opt.label }}</span>
                        <span v-if="opt.distance && !opt.label.includes('km')" class="text-[15px] text-ink-3">{{ opt.distance.toLocaleString('de-DE', { maximumFractionDigits: 1 }) }} km</span>
                        <svg class="h-5 w-5 shrink-0 text-accent" :class="goalForm.race_distance === opt.value ? '' : 'invisible'" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.6" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="m4.5 12.75 6 6 9-13.5" /></svg>
                    </button>
                </FormGroup>
                <FormGroup :footer="isBackyardGoal ? '1 Yard = 1 Stunde = eine Runde von 6,706 km, jede startet zur vollen Stunde.' : null">
                    <FormRow v-if="goalForm.race_distance === 'custom'" as="label" label="Distanz">
                        <input v-model="goalForm.distance_km" type="number" inputmode="decimal" min="0.1" step="0.1" placeholder="15" class="z-inline w-20" />
                        <span class="text-[17px] text-ink-3">km</span>
                    </FormRow>
                    <FormRow as="label" label="Name">
                        <input v-model="goalForm.name" type="text" placeholder="optional" class="z-inline w-3/5" />
                    </FormRow>
                    <FormRow as="label" label="Datum">
                        <input v-model="goalForm.race_date" type="date" class="z-inline w-40" />
                    </FormRow>
                    <FormRow v-if="isBackyardGoal" as="label" label="Ziel">
                        <input v-model="goalForm.target_yards" type="number" inputmode="numeric" min="1" max="100" placeholder="24" class="z-inline w-14" />
                        <span class="text-[17px] text-ink-3">Std<template v-if="backyardGoalKm"> · {{ backyardGoalKm }} km</template></span>
                    </FormRow>
                    <FormRow v-else label="Zielzeit">
                        <select v-model.number="goalForm.target_time_hours" class="z-inline appearance-none" aria-label="Stunden">
                            <option v-for="h in 24" :key="h - 1" :value="h - 1">{{ h - 1 }} h</option>
                        </select>
                        <select v-model.number="goalForm.target_time_minutes" class="z-inline appearance-none" aria-label="Minuten">
                            <option v-for="m in 60" :key="m - 1" :value="m - 1">{{ String(m - 1).padStart(2, '0') }} min</option>
                        </select>
                    </FormRow>
                </FormGroup>
                </template>
                <CoachBubble v-if="goalReply" :coach="activeCoach" :name="firstName" :text="goalReply" aria-live="polite" />
                <p v-for="msg in goalErrorList" :key="msg" class="z-error mx-4">{{ msg }}</p>
            </template>

            <!-- ── Benachrichtigungen ── -->
            <template v-else-if="stepKey === 'notify'">
                <header>
                    <h1 class="text-[34px] font-extrabold leading-[41px] tracking-[-0.035em]">Wo erreiche ich dich?</h1>
                    <CoachBubble class="mt-4" :coach="activeCoach" :name="firstName" :text="say('notify')" />
                </header>
                <NotificationChoice ref="notifyChoice" :vapid-public-key="vapidPublicKey" :telegram="telegram" @changed="refreshNotify" />
            </template>

            <!-- ── Verbindungen ── -->
            <template v-else-if="stepKey === 'connect'">
                <header>
                    <h1 class="text-[34px] font-extrabold leading-[41px] tracking-[-0.035em]">Woher kommen deine Läufe?</h1>
                    <CoachBubble class="mt-4" :coach="activeCoach" :name="firstName" :text="say('connect')" />
                    <p class="mt-3 text-[15px] text-ink-3">
                        Was passiert mit deinen Daten?
                        <a href="/faq#daten" target="_blank" rel="noopener" class="text-accent">Kurz erklärt</a>
                    </p>
                </header>
                <FormGroup>
                    <template v-if="connections.garminAvailable">
                        <div class="flex min-h-[60px] items-center gap-3 px-4 py-2">
                            <span class="flex h-[30px] w-[30px] shrink-0 items-center justify-center rounded-[8px] bg-ink text-canvas">
                                <svg class="h-[18px] w-[18px]" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><rect x="7" y="6" width="10" height="12" rx="2" /><path stroke-linecap="round" stroke-linejoin="round" d="M9 6l.5-2.5h5L15 6M9 18l.5 2.5h5L15 18" /></svg>
                            </span>
                            <span class="min-w-0 flex-1">
                                <span class="block text-[17px]">Garmin Connect</span>
                                <span class="block text-[13px] leading-snug" :class="garminLinked && !garminGranted ? 'text-warn-ink' : 'text-ink-3'">
                                    <template v-if="garminLinked && garminGranted">Verbunden · {{ garminGranted }}</template>
                                    <template v-else-if="garminLinked">Verbunden, aber keine Daten freigegeben</template>
                                    <template v-else>Läufe, Schlaf, HRV und Ruhepuls von der Uhr</template>
                                </span>
                            </span>
                            <svg v-if="garminLinked" class="h-5 w-5 shrink-0 text-success" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.6" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="m4.5 12.75 6 6 9-13.5" /></svg>
                        </div>
                        <div v-if="!garminLinked" class="space-y-3 px-4 py-3">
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
                        <p v-if="connections.garminStatus?.type === 'error'" class="px-4 py-3 text-[13px] text-danger">{{ connections.garminStatus.message }}</p>
                    </template>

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
                    <div v-if="connections.corosAvailable" class="flex min-h-[60px] items-center gap-3 px-4 py-2">
                        <span class="flex h-[30px] w-[30px] shrink-0 items-center justify-center rounded-[8px] bg-ink text-canvas">
                            <svg class="h-[18px] w-[18px]" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><circle cx="12" cy="12" r="6" /><path stroke-linecap="round" stroke-linejoin="round" d="M9 6l.5-2.5h5L15 6M9 18l.5 2.5h5L15 18M12 9.5V12l1.5 1.5" /></svg>
                        </span>
                        <span class="min-w-0 flex-1">
                            <span class="block text-[17px]">COROS</span>
                            <span class="block text-[13px] leading-snug text-ink-3">
                                <template v-if="corosLinked">Verbunden · Workouts auf die Uhr<template v-if="corosReadsData"> · Aktivitäten und Erholung</template></template>
                                <template v-else>Plan auf die Uhr, auf Wunsch Läufe, Schlaf und HRV</template>
                            </span>
                        </span>
                        <svg v-if="corosLinked" class="h-5 w-5 shrink-0 text-success" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.6" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="m4.5 12.75 6 6 9-13.5" /></svg>
                    </div>
                    <div v-if="connections.corosAvailable && !corosLinked" class="space-y-3 px-4 py-3">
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
                    <p v-if="connections.corosStatus?.type === 'error'" class="px-4 py-3 text-[13px] text-danger">{{ connections.corosStatus.message }}</p>
                    <SuuntoConnection v-if="connections.suuntoAvailable" :connection="connections.suunto"
                        :status="connections.suuntoStatus?.type === 'error' ? connections.suuntoStatus : null" />
                    <PolarConnection v-if="connections.polarAvailable" :connection="connections.polar"
                        :status="connections.polarStatus?.type === 'error' ? connections.polarStatus : null" />
                    <WhoopConnection v-if="connections.whoopAvailable" :connection="connections.whoop"
                        :status="connections.whoopStatus?.type === 'error' ? connections.whoopStatus : null" />
                    <IntervalsConnection v-if="connections.intervalsAvailable" :connection="connections.intervals"
                        :status="connections.intervalsStatus?.type === 'error' ? connections.intervalsStatus : null" />
                    <RouvyConnection v-if="connections.rouvyAvailable" :connection="connections.rouvy"
                        :status="connections.rouvyStatus?.type === 'error' ? connections.rouvyStatus : null" />
                    <AppleHealthCard v-if="iosApp && connections.appleHealth" :state="connections.appleHealth"
                        :activity-source="connections.source?.current"
                        source-hint="Trainings aus Apple Health übernimmt Zone3, wenn du darunter bei „Neue Aktivitäten kommen von“ Apple wählst." />
                    <template v-if="garminLinked && !stravaLinked" #footer>
                        <template v-if="stravaOffered">Garmin schickt nur neue Läufe. Verbinde zusätzlich Strava, damit Zone3 auch deine bisherigen kennt — daraus kommen Schwellenpace, Wochenumfang und Bestzeiten vom ersten Tag an.</template>
                        <template v-else>Garmin schickt nur neue Läufe. Deine bisherigen kannst du im nächsten Schritt als FIT-Dateien laden.</template>
                    </template>
                </FormGroup>

                <FormGroup v-if="sourceChoosable" title="Neue Aktivitäten kommen von" plain
                    footer="Eine Quelle, damit kein Lauf doppelt zählt. Änderbar im Profil.">
                    <SegmentedControl v-model="sourceValue" :options="sourceOptions" />
                </FormGroup>
            </template>
            <!-- ── Verlauf (FIT-Dateien) ── -->
            <template v-else-if="stepKey === 'history'">
                <header>
                    <h1 class="text-[34px] font-extrabold leading-[41px] tracking-[-0.035em]">Deine letzten Läufe</h1>
                    <CoachBubble class="mt-4" :coach="activeCoach" :name="firstName" :text="say('history')" />
                </header>
                <FormGroup footer="Am besten die letzten sechs Wochen. Mehrere Dateien auf einmal gehen, ZIP-Dateien auch.">
                    <div class="space-y-3 px-4 py-4">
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
                    </div>
                </FormGroup>
                <FormGroup title="So kommst du an die Dateien">
                    <div class="space-y-2 px-4 py-3 text-[15px] leading-snug text-ink-2">
                        <p><span class="text-ink">Garmin Connect:</span> Aktivität öffnen, Zahnrad, „Original exportieren“. Die ZIP kannst du direkt wählen.</p>
                        <p><span class="text-ink">Zwift:</span> am PC oder Mac im Ordner Dokumente/Zwift/Activities.</p>
                        <p><span class="text-ink">Andere Uhren und Apps:</span> beim Teilen oder Exportieren „FIT“ wählen.</p>
                    </div>
                </FormGroup>
            </template>
        </main>

        <!-- Knopf unten fest -->
        <!-- Innen dieselbe Breite und derselbe Rand wie die Spalte, sonst fluchtet der Knopf nicht (Befund N19). -->
        <div class="fixed inset-x-0 bottom-0 z-10 bg-canvas/90 pb-[max(env(safe-area-inset-bottom),16px)] pt-3 backdrop-blur-xl">
            <div class="mx-auto max-w-xl space-y-1 px-4">
                <AppButton v-if="bar.label" size="lg" block :disabled="bar.disabled" :loading="bar.loading" @click="bar.run">{{ bar.label }}</AppButton>
                <button v-if="bar.skip" type="button" class="flex h-11 w-full items-center justify-center text-[17px] text-accent active:opacity-60" @click="bar.skip">
                    {{ bar.skipLabel ?? 'Überspringen' }}
                </button>
            </div>
        </div>
    </div>
</template>
