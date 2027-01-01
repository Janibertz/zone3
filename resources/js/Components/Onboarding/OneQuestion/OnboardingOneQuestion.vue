<script setup>
/**
 * Onboarding mit einer Frage je Seite (seit 01.01.2027, nur in der Vorschau).
 *
 * Jan, 31.12.2026: „Ich finde bei enduco super, dass man pro Seite nicht viel
 * hat und man nicht erschlagen wird. Dadurch entzerrt sich alles.“ Mockup
 * „Onboarding mit einer Frage je Seite“ (MchMxEXEMi2vcrwcwaJA2b), Jans fünf
 * „ja“: ein Regler je Tag, der lange Lauf immer eine eigene Seite,
 * Auto-Weiter wo eine Antwort genügt, die Wochenübersicht am Ende der
 * Zeit-Fragen.
 *
 * Dieselben vier Abschnitte, dieselben Endpunkte und Regeln wie der alte
 * Stand in `Pages/Onboarding.vue`: das Ziel wird am Ende von „Ziel“
 * gespeichert (`onboarding.goal`), das Raster mit „Passt so“
 * (`onboarding.availability`, dasselbe Format), die Uhr wie bisher, der
 * Coach mit der KI-Einwilligung (`onboarding.coach`), dann
 * `onboarding.complete`. Die Antworten beim Eintragen kommen aus
 * `useOnboardingFeedback.js` und versprechen nur, was der Plan tut.
 *
 * Triathlon bleibt beim alten Stand (die Seite entscheidet das vorher).
 */
import { ref, computed, watch, onMounted, onBeforeUnmount, nextTick } from 'vue';
import { Head, Link, usePage, router } from '@inertiajs/vue3';
import axios from 'axios';
import StepBar from '@/Components/Onboarding/StepBar.vue';
import Wordmark from '@/Components/Brand/Wordmark.vue';
import ZoneIcon from '@/Components/Brand/ZoneIcon.vue';
import PartnerLogo from '@/Components/Brand/PartnerLogo.vue';
import CoachAvatar from '@/Components/Coach/CoachAvatar.vue';
import AiConsentText from '@/Components/Consent/AiConsentText.vue';
import SegmentedControl from '@/Components/UI/SegmentedControl.vue';
import AppleHealthCard from '@/Components/Settings/AppleHealthCard.vue';
import HealthConnectCard from '@/Components/Settings/HealthConnectCard.vue';
import PolarConnection from '@/Components/Settings/PolarConnection.vue';
import WhoopConnection from '@/Components/Settings/WhoopConnection.vue';
import SuuntoConnection from '@/Components/Settings/SuuntoConnection.vue';
import DaySliderRow from '@/Components/Training/DaySliderRow.vue';
import { placeLongDay, dayLabel, longDayOf } from '@/Composables/useDaySliders';
import { availabilityFeedback, openGoalFeedback, targetFeedback, weeksFeedback, weeksUntil, LONG_RUN_MINUTES } from '@/Composables/useOnboardingFeedback';
import { isAndroidApp, isIosApp } from '@/Composables/useNativeApp';
import { raceTime, raceTimeInput, RACE_TIME_HINT } from '@/Composables/useFormat';
import { APP_STORE_URL } from '@/appstore';

const props = defineProps({
    coaches:     Array,
    coachNote:   { type: String, default: '' },
    resumeStep:  { type: String, default: null },
    connections: { type: Object, default: () => ({ source: { current: 'strava', usable: [] } }) },
    coachTexts:  { type: Object, default: () => ({}) },
    prefill:     { type: Object, default: () => ({}) },
});

const page = usePage();
const user = computed(() => page.props.auth.user);
const firstName = computed(() => user.value?.name?.split(' ')[0] ?? '');

const hasPlan   = !!props.prefill?.has_plan;
const firstPlan = !!props.prefill?.first_plan;
const askVolume = !props.prefill?.has_runs;

// ════════════════════════════════════════════════════════════════════════
// Seiten und Abschnitte
// ════════════════════════════════════════════════════════════════════════
const SECTIONS = [
    ...(hasPlan ? [] : [{ key: 'goal', label: 'Ziel' }]),
    { key: 'time',  label: 'Zeit' },
    { key: 'watch', label: 'Uhr' },
    { key: 'coach', label: 'Coach' },
];
const SECTION_OF = (key) => ({ z: 'goal', t: 'time', u: 'watch', c: 'coach' })[key[0]] ?? null;

/** Die Seiten eines Abschnitts nach den Antworten bis jetzt. */
function pagesOf(section) {
    switch (section) {
        case 'goal':
            return goalKind.value === 'race'
                ? ['z-art', 'z-strecke', 'z-datum', 'z-zielzeit']
                : ['z-art', 'z-ohne', ...(goalKind.value === 'speed' ? ['z-schneller'] : [])];
        case 'time':
            return ['t-zeit', 't-lang', 't-termin', ...(askVolume ? ['t-umfang'] : []), 't-woche'];
        case 'watch':
            return ['u-uhr', 'u-zwei'];
        case 'coach':
            return ['c-coach', 'c-ki'];
        default:
            return [];
    }
}

const WATCH_SECOND = ['u-garmin', 'u-coros', 'u-anbieter', 'u-apple', 'u-fit', 'u-bestzeit'];

const RESUME = {
    connect: 'u-uhr', notify: 'u-uhr', history: 'u-uhr',
    goal: 'z-art', availability: 't-zeit', coach: 'c-coach',
};

/** Der Weg bis zu einer Seite, damit „Zurück“ nach dem Rückweg einer Uhr stimmt. */
function pathTo(key) {
    const path = ['start'];
    for (const s of SECTIONS) {
        for (const p of pagesOf(s.key)) {
            if (p === 'u-zwei') continue;
            if (p === key) return [...path, p];
            path.push(p);
        }
    }
    return ['start'];
}

// Der Weg steht erst fest, wenn Ziel und Zeit gelesen sind (unten).
const history = ref(['start']);
const current = computed(() => history.value.at(-1));
const section = computed(() => SECTION_OF(current.value));
const sectionIndex = computed(() => SECTIONS.findIndex(s => s.key === section.value));
const sectionPages = computed(() => pagesOf(section.value));
// Die wievielte Frage im Abschnitt: wie viele seiner Seiten auf dem Weg
// liegen. Ohne Nenner: wie viele Fragen ein Abschnitt hat, steht erst nach
// den Antworten fest, und „1 von 4“ → „2 von 2“ → „3 von 3“ sprang (01.01.2027).
const sectionTrail = computed(() => history.value.filter(k => SECTION_OF(k) === section.value));
const questionNo = computed(() => Math.max(1, sectionTrail.value.length));
const eyebrow = computed(() => ({
    section: SECTIONS[sectionIndex.value]?.label ?? '',
    text: `Frage ${questionNo.value}`,
}));
// Der Balken im Abschnitt: vorwärts nie kürzer als auf der Seite davor. Er
// rechnet mit den Seiten, die nach den Antworten bis jetzt kommen; kommt
// durch eine Antwort eine Seite dazu, hält er den Stand der Seite davor
// (`partLog`, je Eintrag im Verlauf, gemerkt in `go()`). „Zurück“ zeigt den
// Stand der früheren Seite.
const partLog = [];
const sectionPart = computed(() => {
    const n = sectionTrail.value.length;
    const raw = n / Math.max(n, sectionPages.value.length);
    const i = history.value.length - 2;
    const before = i >= 0 && SECTION_OF(history.value[i]) === section.value ? (partLog[i] ?? 0) : 0;
    return Math.max(raw, before);
});

const error = ref('');
let pending = null;

function clearPending() {
    if (pending) clearTimeout(pending);
    pending = null;
}
function go(key) {
    clearPending();
    error.value = '';
    partLog[history.value.length - 1] = sectionPart.value;
    history.value.push(key);
    nextTick(() => window.scrollTo({ top: 0 }));
}
function back() {
    clearPending();
    error.value = '';
    if (history.value.length > 1) history.value.pop();
    nextTick(() => window.scrollTo({ top: 0 }));
}
/** Zurück zu einer Seite, die schon im Verlauf steht („Zeiten ändern“). */
function jumpBack(key) {
    clearPending();
    error.value = '';
    const i = history.value.lastIndexOf(key);
    history.value = i >= 0 ? history.value.slice(0, i + 1) : [...history.value, key];
}
/** Auto-Weiter: eine Antwort genügt, die Wahl bleibt kurz sichtbar. */
function soon(run, ms = 380) {
    clearPending();
    const at = current.value;
    pending = setTimeout(() => { pending = null; if (current.value === at) run(); }, ms);
}
onBeforeUnmount(clearPending);

async function showError(text) {
    error.value = text;
    await nextTick();
    document.querySelector('[data-error]')?.scrollIntoView({ behavior: 'smooth', block: 'center' });
}
const firstError = (err) => err.response?.status === 422
    ? (Object.values(err.response.data.errors ?? {}).map(e => e?.[0]).find(Boolean) ?? 'Bitte prüf deine Angaben.')
    : 'Speichern fehlgeschlagen. Bitte versuch es noch einmal.';

// ════════════════════════════════════════════════════════════════════════
// 1 — Ziel
// ════════════════════════════════════════════════════════════════════════
const RACES = [
    { value: '5km',           label: '5 km',          name: '5-km-Lauf',   distance: 5,       minutes: 30 },
    { value: '10km',          label: '10 km',         name: '10-km-Lauf',  distance: 10,      minutes: 60 },
    { value: 'half_marathon', label: 'Halbmarathon',  name: 'Halbmarathon', distance: 21.0975, minutes: 120 },
    { value: 'marathon',      label: 'Marathon',      name: 'Marathon',    distance: 42.195,  minutes: 270 },
];
const OPEN_GOALS = [
    { value: 'speed',    title: 'Schneller werden', text: '5 oder 10 km, ohne festen Termin' },
    { value: 'maintain', title: 'Fit bleiben',      text: 'Regelmäßig laufen, Form halten' },
    { value: 'base',     title: 'Wieder anfangen',  text: 'Nach Pause, Krankheit oder ganz neu' },
];
const SPEED = [
    { value: '5km',  title: '5 km',  text: 'kurz und schnell' },
    { value: '10km', title: '10 km', text: 'Tempo, das hält' },
];
const BACKYARD_LAP_KM = 6.706;

const saved     = props.prefill?.goal ?? null;
const savedRace = saved && !saved.open && saved.sport !== 'triathlon' ? saved : null;

const goalKind = ref(saved?.open ? (OPEN_GOALS.some(g => g.value === saved.open_focus) ? saved.open_focus : 'base') : 'race');
// Was auf den Kacheln gewählt ist. Ein neues Konto startet ohne Auswahl:
// nur eine gespeicherte Antwort (Einrichtung wiederholt, Rückweg) ist markiert.
const picked = ref({
    kind:     savedRace ? 'race' : (saved?.open ? 'open' : null),
    distance: savedRace?.race_distance ?? null,
    open:     saved?.open ? (OPEN_GOALS.some(g => g.value === saved.open_focus) ? saved.open_focus : 'base') : null,
    speed:    saved?.open && saved.open_focus === 'speed' ? (saved.race_distance === '5km' ? '5km' : '10km') : null,
});
const speedDistance = ref(saved?.open && saved.race_distance === '5km' ? '5km' : '10km');
const goalForm = ref({
    race_distance:       savedRace?.race_distance ?? 'half_marathon',
    distance_km:         savedRace?.distance_km ?? 21.0975,
    race_date:           savedRace?.race_date ?? '',
    target_time_hours:   savedRace?.target_time_hours ?? null,
    target_time_minutes: savedRace?.target_time_minutes ?? 0,
    target_yards:        savedRace?.target_yards ?? null,
});
const otherOpen = ref(['custom', 'backyard_ultra'].includes(goalForm.value.race_distance));
const goalSaving = ref(false);

const isBackyard = computed(() => goalForm.value.race_distance === 'backyard_ultra');
const isCustom   = computed(() => goalForm.value.race_distance === 'custom');
const race = computed(() => RACES.find(r => r.value === goalForm.value.race_distance)
    ?? { value: goalForm.value.race_distance, distance: null, name: isBackyard.value ? 'Backyard Ultra' : 'Rennen' });
const raceKm = computed(() => race.value.distance ?? (Number(goalForm.value.distance_km) || null));

function pickRaceKind(kind) {
    goalKind.value = kind === 'race' ? 'race' : (OPEN_GOALS.some(g => g.value === goalKind.value) ? goalKind.value : 'maintain');
    if (kind === 'open' && goalKind.value === 'race') goalKind.value = 'maintain';
    picked.value.kind = kind;
    soon(() => go(kind === 'race' ? 'z-strecke' : 'z-ohne'));
}
function pickRace(value) {
    // Eine eigene Strecke startet leer: nur eine schon eingetragene eigene
    // Strecke bleibt stehen, nie die Länge der vorher gewählten Kachel
    // (sonst stand dort „21.0975“ vom Halbmarathon).
    const wasCustom = goalForm.value.race_distance === 'custom';
    goalForm.value.race_distance = value;
    picked.value.distance = value;
    const known = RACES.find(r => r.value === value);
    goalForm.value.distance_km = known?.distance ?? (value === 'custom' && wasCustom ? (Number(goalForm.value.distance_km) || null) : null);
    if (value === 'backyard_ultra') goalForm.value.target_time_hours = null;
    if (value !== 'custom') soon(() => go('z-datum'));
}
function customNext() {
    const km = Number(String(goalForm.value.distance_km ?? '').replace(',', '.'));
    if (!km || km <= 0) return showError('Trag bitte die Strecke in Kilometern ein.');
    goalForm.value.distance_km = km;
    go('z-datum');
}

// Morgen ist der früheste Renntag (der Server verlangt „nach heute“).
const minDate = (() => {
    const d = new Date();
    d.setDate(d.getDate() + 1);
    return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
})();
const raceDay = computed(() => {
    if (!goalForm.value.race_date) return null;
    const d = new Date(`${goalForm.value.race_date}T12:00:00`);
    if (Number.isNaN(d.getTime())) return null;
    return {
        day:  d.toLocaleDateString('de-DE', { weekday: 'short', day: 'numeric', month: 'long' }).replace('.,', ','),
        year: d.getFullYear(),
    };
});
const raceWeeks = computed(() => weeksUntil(goalForm.value.race_date));
const dateReply = computed(() => weeksFeedback(goalForm.value.race_date));
function openPicker(event) {
    try { event.target.showPicker?.(); } catch { /* schon offen oder nicht erlaubt */ }
}
function dateNext() {
    if (!goalForm.value.race_date) return showError('Wähle bitte den Renntag.');
    if (goalForm.value.race_date < minDate) return showError('Der Renntag muss in der Zukunft liegen.');
    go('z-zielzeit');
}

// Zielzeit als Regler mit −/+: ungefähre Vorgabe je Strecke, bis 10 km in
// Minuten, darüber in fünf Minuten.
const targetStep = computed(() => ((raceKm.value ?? 21) <= 10 ? 1 : 5));
function defaultTarget() {
    if (race.value.minutes) return race.value.minutes;
    const km = raceKm.value ?? 21;
    return Math.max(10, Math.round((km * 6.5) / 5) * 5);
}
const targetMinutes = ref(goalForm.value.target_time_hours !== null
    ? goalForm.value.target_time_hours * 60 + (goalForm.value.target_time_minutes ?? 0)
    : null);
watch(() => goalForm.value.race_distance, () => {
    if (!savedRace || savedRace.race_distance !== goalForm.value.race_distance) targetMinutes.value = null;
});
const shownTarget = computed(() => targetMinutes.value ?? defaultTarget());
const maxTarget = computed(() => (isCustom.value ? 23 * 60 + 55 : 9 * 60 + 55));
function stepTarget(dir) {
    const next = shownTarget.value + dir * targetStep.value;
    targetMinutes.value = Math.min(maxTarget.value, Math.max(targetStep.value, next));
}
const targetClock = computed(() => {
    const m = shownTarget.value;
    return m >= 60 ? `${Math.floor(m / 60)}:${String(m % 60).padStart(2, '0')}` : `${m} min`;
});
const targetReply = computed(() => targetFeedback({
    ...goalForm.value,
    target_time_hours: Math.floor(shownTarget.value / 60),
    target_time_minutes: shownTarget.value % 60,
}, race.value));

// Backyard: statt der Zeit die Runden.
const yards = ref(goalForm.value.target_yards ?? 10);
function stepYards(dir) { yards.value = Math.min(100, Math.max(1, yards.value + dir)); }
const yardsReply = computed(() => `${yards.value} ${yards.value === 1 ? 'Runde ist' : 'Runden sind'} ${(yards.value * BACKYARD_LAP_KM).toLocaleString('de-DE', { maximumFractionDigits: 1 })} km.`);

async function submitGoal(payload, then) {
    goalSaving.value = true;
    error.value = '';
    try {
        await axios.post(route('onboarding.goal'), payload);
        then();
    } catch (err) {
        showError(firstError(err));
    } finally {
        goalSaving.value = false;
    }
}
function saveRace(withTarget) {
    const f = goalForm.value;
    const timed = withTarget && !isBackyard.value;
    if (timed) {
        f.target_time_hours = Math.floor(shownTarget.value / 60);
        f.target_time_minutes = shownTarget.value % 60;
    } else if (!isBackyard.value) {
        f.target_time_hours = null;
    }
    f.target_yards = isBackyard.value && withTarget ? yards.value : null;
    submitGoal({
        race_distance:       f.race_distance,
        distance_km:         isCustom.value ? f.distance_km : (race.value.distance ?? null),
        race_date:           f.race_date,
        target_time_hours:   timed ? f.target_time_hours : null,
        target_time_minutes: timed ? f.target_time_minutes : null,
        target_yards:        f.target_yards,
    }, () => go('t-zeit'));
}
function pickOpen(focus) {
    goalKind.value = focus;
    picked.value.open = focus;
    if (focus === 'speed') return soon(() => go('z-schneller'));
    soon(() => saveOpen());
}
function pickSpeed(value) {
    speedDistance.value = value;
    picked.value.speed = value;
    soon(() => saveOpen());
}
function saveOpen() {
    submitGoal({
        goal_type: 'open',
        open_focus: goalKind.value,
        race_distance: goalKind.value === 'speed' ? speedDistance.value : null,
        open_test: true,
    }, () => go('t-zeit'));
}
const openReply = computed(() => openGoalFeedback({ open_focus: goalKind.value, race_distance: speedDistance.value }));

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
const DEFAULT_GRID = { monday: 60, tuesday: 0, wednesday: 45, thursday: 0, friday: 60, saturday: 90, sunday: 0 };
const FIXED_TYPES = [
    { value: 'interval',  label: 'Intervalle' },
    { value: 'tempo_run', label: 'Tempolauf' },
    { value: 'easy_run',  label: 'Lockerer Lauf' },
    { value: 'long_run',  label: 'Langer Lauf' },
];
const VOLUMES = [
    { value: 'none',   label: 'Noch gar nicht' },
    { value: 'upto10', label: 'Bis 10 km' },
    { value: '10to25', label: '10–25 km' },
    { value: '25to40', label: '25–40 km' },
    { value: 'more',   label: 'Mehr' },
];

const savedGrid = props.prefill?.availability ?? null;
const grid = ref(Object.fromEntries(days.map((d) => {
    const s = savedGrid?.[d.key];
    if (savedGrid) {
        const on = !!s?.available && (s?.duration_min ?? 0) > 0;
        return [d.key, { ...(s ?? {}), available: on, duration_min: on ? s.duration_min : 0 }];
    }
    const min = DEFAULT_GRID[d.key];
    return [d.key, { available: min > 0, duration_min: min }];
})));

// Stufen, Anzeige und langer Tag kommen aus `useDaySliders.js` (eine Stelle
// für Onboarding, „Deine Woche“ und das Blatt einer Woche). Eine Zahl aus dem
// Profil, die keine Stufe ist (75), bleibt, wie sie ist.
function slide(key, min) {
    longBase = null;   // ein Regler von Hand ist der neue Stand für den langen Lauf
    const day = grid.value[key];
    day.duration_min = min;
    day.available = min > 0;
    if (!day.available) {
        delete day.fixed;
        delete day.second_min;
    }
}

const openDays = computed(() => days.filter(d => grid.value[d.key].available));
const dayTotal = (key) => (grid.value[key].duration_min || 0) + (grid.value[key].second_min || 0);
const weekMinutes = computed(() => openDays.value.reduce((sum, d) => sum + dayTotal(d.key), 0));
const weekSum = computed(() => `${openDays.value.length} ${openDays.value.length === 1 ? 'Tag' : 'Tage'} · ${(weekMinutes.value / 60).toLocaleString('de-DE', { maximumFractionDigits: 1 })} h`);

/** Der lange Tag: der einzige längste, mindestens 70 Minuten. */
const longKey = computed(() => longDayOf(openDays.value.map(d => ({ key: d.key, minutes: grid.value[d.key].duration_min }))));

function timeNext() {
    if (!openDays.value.length) return showError('Schieb mindestens einen Tag nach rechts.');
    go('t-lang');
}

// Der lange Lauf: der gewählte Tag wird der einzige längste.
const longNote = ref('');
// Hat die Wahl einen Tag verlängert, steht der Hinweis im Fuß über „Weiter“
// und es geht nicht von selbst weiter: er soll gelesen werden.
const longAdjusted = ref(false);
watch(current, (key) => {
    if (key !== 't-lang') return;
    const k = longKey.value;
    longAdjusted.value = false;
    longNote.value = k ? `${days.find(d => d.key === k).full} ist dein längster Tag. Passt.` : '';
});
// Die Zeiten vor der ersten Wahl: jede Wahl rechnet von hier, nicht von der
// letzten (`placeLongDay()`). Ein Regler von Hand setzt ihn zurück.
let longBase = null;
function pickLong(key) {
    if (key !== longKey.value) {
        longBase ??= Object.fromEntries(days.map(d => [d.key, grid.value[d.key].available ? (grid.value[d.key].duration_min || 0) : 0]));
        const placed = placeLongDay(longBase, key);
        for (const d of openDays.value) grid.value[d.key].duration_min = placed[d.key];
        const full = days.find(d => d.key === key).full;
        longAdjusted.value = placed[key] !== longBase[key];
        longNote.value = longAdjusted.value
            ? `Damit der lange Lauf am ${full} landet, bekommt der Tag ${dayLabel(placed[key])}.`
            : `${full} ist dein längster Tag. Passt.`;
        // Ändert die Wahl keinen Tag, genügt das Antippen wie angesagt — auch
        // nach einem Umweg (Mi → Mo → zurück Sa blieb sonst ohne „Weiter“ stehen).
        if (longAdjusted.value) clearPending();
        else soon(() => go('t-termin'));
    } else if (!longAdjusted.value) {
        soon(() => go('t-termin'));
    }
}

// Fester Termin: diese Seite zeigt höchstens einen. Stehen im Raster schon
// mehrere (im Profil eingetragen), fasst sie nur den an, den sie zeigt.
const shownFixedKey = days.find(d => grid.value[d.key].available && grid.value[d.key].fixed)?.key ?? null;
const fixedKey = ref(shownFixedKey);
const fixedOn = ref(fixedKey.value ? true : null);
const fixedType = ref(fixedKey.value ? grid.value[fixedKey.value].fixed.type : 'interval');
const fixedLabel = ref(fixedKey.value ? (grid.value[fixedKey.value].fixed.label ?? '') : '');
const fixedDays = computed(() => openDays.value);

/** Nimmt nur den Termin weg, den diese Seite zeigt bzw. gewählt hatte. */
function clearFixed() {
    for (const key of new Set([shownFixedKey, fixedKey.value])) {
        if (key) delete grid.value[key].fixed;
    }
}
function pickFixed(on) {
    fixedOn.value = on;
    if (!on) {
        clearFixed();
        fixedKey.value = null;
        soon(() => go(askVolume ? 't-umfang' : 't-woche'));
    }
}
function fixedNext() {
    if (fixedOn.value === null) return showError('Wähle Ja oder Nein.');
    if (fixedOn.value && !fixedKey.value) return showError('Wähle bitte den Tag des Termins.');
    clearFixed();
    if (fixedOn.value) {
        grid.value[fixedKey.value].fixed = { type: fixedType.value, label: fixedLabel.value.trim() };
    }
    go(askVolume ? 't-umfang' : 't-woche');
}
watch(openDays, (open) => {
    if (fixedKey.value && !open.some(d => d.key === fixedKey.value)) fixedKey.value = null;
});

const volume = ref(props.prefill?.starting_volume ?? null);
function pickVolume(value) {
    volume.value = value;
    soon(() => go('t-woche'));
}

const weekReply = computed(() => availabilityFeedback(grid.value, days, askVolume ? volume.value : null));
const topMinutes = computed(() => Math.max(60, ...openDays.value.map(d => dayTotal(d.key))));
function barTone(key) {
    const f = grid.value[key].fixed;
    if (f) return { interval: 'bg-sport-interval', tempo_run: 'bg-sport-tempo', long_run: 'bg-sport-long', easy_run: 'bg-sport-easy' }[f.type] ?? 'bg-sport-easy';
    return key === longKey.value ? 'bg-sport-long' : 'bg-sport-easy';
}

const timeSaving = ref(false);
async function saveTime() {
    if (!openDays.value.length) return showError('Wähle mindestens einen Tag.');
    if (askVolume && !volume.value) return showError('Wähle bitte, wie viel du zurzeit läufst.');
    timeSaving.value = true;
    error.value = '';
    try {
        const availability = Object.fromEntries(days.map((d) => {
            const day = grid.value[d.key];
            if (!day.available) return [d.key, { available: false, duration_min: 0 }];
            const out = { available: true, duration_min: day.duration_min };
            if (day.second_min) out.second_min = day.second_min;
            if (day.fixed) out.fixed = { type: day.fixed.type, label: day.fixed.label ?? '' };
            return [d.key, out];
        }));
        await axios.post(route('onboarding.availability'), {
            availability,
            starting_volume: askVolume ? volume.value : null,
        });
        go('u-uhr');
    } catch (err) {
        showError(firstError(err));
    } finally {
        timeSaving.value = false;
    }
}

// ════════════════════════════════════════════════════════════════════════
// 3 — Uhr
// ════════════════════════════════════════════════════════════════════════
const c = computed(() => props.connections ?? {});
const iosApp = isIosApp();
const androidApp = isAndroidApp();
const stravaOffered = computed(() => !!page.props.auth?.strava);
const appleConsent = computed(() => !!c.value.appleHealth?.consent_at);
const connectConsent = computed(() => !!c.value.healthConnect?.consent_at);

/** Die Kacheln: was hier wirklich geht, mit Haken, wenn verbunden. */
const tiles = computed(() => [
    c.value.garminAvailable && { key: 'garmin', brand: 'garmin', name: 'Garmin', linked: !!c.value.garmin, page: 'u-garmin' },
    c.value.corosAvailable  && { key: 'coros',  brand: 'coros',  name: 'COROS',  linked: !!c.value.coros,  page: 'u-coros' },
    c.value.suuntoAvailable && { key: 'suunto', brand: 'suunto', name: 'Suunto', linked: !!c.value.suunto, page: 'u-anbieter' },
    c.value.polarAvailable  && { key: 'polar',  brand: 'polar',  name: 'Polar',  linked: !!c.value.polar,  page: 'u-anbieter' },
    c.value.whoopAvailable  && { key: 'whoop',  brand: 'whoop',  name: 'WHOOP',  linked: !!c.value.whoop,  page: 'u-anbieter' },
    !androidApp && { key: 'apple', name: 'Apple Watch', linked: appleConsent.value, page: 'u-apple' },
    androidApp && c.value.healthConnect && { key: 'health_connect', name: 'Health Connect', text: 'Android', linked: connectConsent.value, page: 'u-anbieter' },
    stravaOffered.value && { key: 'strava', name: 'Strava', text: 'jede Uhr und App', linked: !!c.value.strava, page: 'u-anbieter' },
    { key: 'fit', name: 'FIT-Datei', text: 'andere Uhr', linked: false, page: 'u-fit' },
].filter(Boolean));
const anyLinked = computed(() => tiles.value.some(t => t.linked));
const provider = ref(null);
const providerName = computed(() => tiles.value.find(t => t.key === provider.value)?.name ?? '');

function pickWatch(tile) {
    provider.value = tile.key;
    soon(() => go(tile.page));
}
function withoutWatch() {
    provider.value = null;
    soon(() => go('u-bestzeit'));
}

// Aus der Homescreen-App öffnet iOS den Rückweg einer Uhr in Safari; beim
// Zurückwechseln die Verbindungen neu laden.
function refreshConnections() {
    if (!document.hidden && section.value === 'watch') router.reload({ only: ['connections'] });
}
onMounted(() => document.addEventListener('visibilitychange', refreshConnections));
onBeforeUnmount(() => document.removeEventListener('visibilitychange', refreshConnections));

const garminConsent = ref(false);
const garminBusy = ref(false);
const garminGranted = computed(() => {
    const g = c.value.garmin;
    if (!g) return '';
    return [g.activities && 'Aktivitäten', g.health && 'Erholungswerte', g.workouts && 'Workouts'].filter(Boolean).join(', ');
});
function connectGarmin() {
    if (!garminConsent.value) return;
    garminBusy.value = true;
    router.post(route('garmin.connect'), { ai_consent: true }, { onFinish: () => { garminBusy.value = false; } });
}
const corosConsent = ref(false);
const corosBusy = ref(false);
function connectCoros() {
    corosBusy.value = true;
    router.post(route('coros.connect'), { ai_consent: corosConsent.value }, { onFinish: () => { corosBusy.value = false; } });
}
function connectStrava() { window.location.href = route('strava.connect'); }

// Eine Quelle pro Athlet; wählbar, sobald mehrere liefern können.
const sourceOptions = computed(() => [
    { value: 'strava', label: 'Strava' }, { value: 'garmin', label: 'Garmin' }, { value: 'coros', label: 'COROS' },
    { value: 'suunto', label: 'Suunto' }, { value: 'polar', label: 'Polar' }, { value: 'whoop', label: 'WHOOP' }, { value: 'apple', label: 'Apple' },
    { value: 'health_connect', label: 'Health Connect' },
].filter(o => (c.value.source?.usable ?? []).includes(o.value)));
const sourceChoosable = computed(() => (c.value.source?.usable ?? []).length > 1);
const sourceValue = ref(c.value.source?.current ?? 'strava');
watch(() => c.value.source?.current, (now) => { if (now) sourceValue.value = now; });
watch(sourceValue, (source, previous) => {
    if (source === c.value.source?.current) return;
    router.patch(route('profile.activity-source'), { source }, {
        preserveScroll: true, preserveState: true, onError: () => { sourceValue.value = previous; },
    });
});

// Bestzeit (freiwillig): die Schwelle kommt über den VDOT, der Puls aus dem Alter.
const BEST = [
    { value: '5km', label: '5 km' }, { value: '10km', label: '10 km' },
    { value: 'half_marathon', label: 'Halbmarathon' }, { value: 'marathon', label: 'Marathon' },
];
// Beispiel je Strecke (Jan, 01.01.2027): eine übliche Zeit, in Minuten getippt
// genügt („55“ ist 55:00, „115“ beim Halbmarathon 1:55:00).
const BEST_EXAMPLES = { '5km': '25:00', '10km': '55:00', half_marathon: '1:55:00', marathon: '4:00:00' };
const BEST_TYPED = { '5km': '25', '10km': '55', half_marathon: '115', marathon: '240' };
const bestForm = ref({ race_distance: '5km', race_time: '', age: '' });
const bestBusy = ref(false);
const bestHint = ref(null);
const threshold = ref(props.prefill?.threshold ?? null);
// Das Alter ist Pflicht (der Server rechnet daraus die Pulszonen und verlangt
// es, `estimateProfile()`): „Weiter“ erst mit Zeit und Alter, ein Fehler
// steht direkt am Feld, nicht unten unter dem FIT-Link (01.01.2027).
const AGE_MIN = 14;
const AGE_MAX = 90;
const ageServerError = ref('');
// Erst nach einem Tipp auf „Weiter“: ein leeres Feld ist vorher kein Fehler.
const ageMissing = ref(false);
const ageError = computed(() => {
    if (ageServerError.value) return ageServerError.value;
    const raw = String(bestForm.value.age ?? '').trim();
    if (!raw) return ageMissing.value ? 'Bitte trag dein Alter ein.' : '';
    const n = Number(raw);
    return Number.isInteger(n) && n >= AGE_MIN && n <= AGE_MAX ? '' : `Bitte ein Alter zwischen ${AGE_MIN} und ${AGE_MAX}.`;
});
// Die Zeit, wie Zone3 sie liest: „55“ sind Minuten (raceTime, dieselbe Regel
// wie RaceTime in PHP). Der Fehler steht am Feld; ein Formatfehler erst nach
// dem Verlassen des Felds, nicht schon bei „1:“ mitten im Tippen.
const raceMeant = computed(() => raceTime(bestForm.value.race_time, bestForm.value.race_distance));
const raceTouched = ref(false);
const raceMissing = ref(false);
const raceServerError = ref('');
const raceError = computed(() => {
    if (raceServerError.value) return raceServerError.value;
    if (raceMissing.value && !String(bestForm.value.race_time ?? '').trim()) return 'Trag deine Zeit ein oder tippe unten auf „Keine, Tempo nach Gefühl“.';
    if (!raceTouched.value || !String(bestForm.value.race_time ?? '').trim() || raceMeant.value) return '';
    return RACE_TIME_HINT;
});
const raceLine = computed(() => {
    const meant = raceMeant.value;
    if (meant) return `Gilt als ${meant} ${meant.split(':').length === 3 ? 'Std.' : 'Min.'}`;
    const d = bestForm.value.race_distance;
    return `In Minuten, z. B. ${BEST_TYPED[d]} für ${BEST_EXAMPLES[d]}`;
});
const bestReady = computed(() => !!raceMeant.value && !raceServerError.value
    && String(bestForm.value.age ?? '').trim() !== '' && !ageError.value);
watch(() => bestForm.value.age, () => { ageServerError.value = ''; ageMissing.value = false; });
watch(() => [bestForm.value.race_time, bestForm.value.race_distance], () => { raceServerError.value = ''; raceMissing.value = false; bestHint.value = null; });
// Das Feld, dem noch etwas fehlt: „Weiter“ ist dann nur grau, nicht gesperrt.
// Ein Tipp zeigt den Fehler am Feld und holt es über die feste Leiste
// (Tester, 01.01.2027: bei 320 × 640 lag „Dein Alter“ unter der Leiste, und
// das graue „Weiter“ sagte nicht, warum).
// Warum „Weiter“ grau ist, für Screenreader (das Knopf bleibt bedienbar).
const bestMissing = computed(() => {
    if (bestReady.value) return '';
    if (raceServerError.value) return raceServerError.value;
    if (!String(bestForm.value.race_time ?? '').trim()) return 'Es fehlt noch deine Zeit.';
    if (!raceMeant.value) return RACE_TIME_HINT;
    return ageError.value || 'Es fehlt noch dein Alter.';
});
const raceBox = ref(null);
const ageBox = ref(null);
function showMissingBest() {
    const timeOk = !!raceMeant.value && !raceServerError.value;
    if (!timeOk) {
        raceTouched.value = true;
        raceMissing.value = true;
    } else {
        ageMissing.value = true;
    }
    nextTick(() => {
        const box = timeOk ? ageBox.value : raceBox.value;
        box?.scrollIntoView({ block: 'center', behavior: 'smooth' });
        box?.querySelector('input')?.focus({ preventScroll: true });
    });
}
async function saveBest() {
    if (!bestReady.value) return showMissingBest();
    bestBusy.value = true;
    bestHint.value = null;
    error.value = '';
    try {
        const { data } = await axios.post(route('onboarding.estimate-profile'), { ...bestForm.value, race_time: raceMeant.value });
        await axios.post(route('onboarding.profile'), data);
        threshold.value = data.threshold_speed;
        await leaveWatch();
    } catch (err) {
        const body = err.response?.data ?? {};
        const ageMsg = err.response?.status === 422 ? body.errors?.age?.[0] : null;
        if (ageMsg) {
            ageServerError.value = ageMsg;
            return;
        }
        const raceMsg = err.response?.status === 422 ? body.errors?.race_time?.[0] : null;
        if (raceMsg) {
            raceServerError.value = raceMsg;
            bestHint.value = BEST.find(b => b.value === body.suggestion) ?? null;
            return;
        }
        showError(err.response?.status === 422
            ? (Object.values(body.errors ?? {}).map(e => e?.[0]).find(Boolean) ?? body.message ?? 'Das passt nicht zusammen.')
            : 'Das hat nicht geklappt. Bitte versuch es noch einmal.');
        bestHint.value = BEST.find(b => b.value === body.suggestion) ?? null;
    } finally {
        bestBusy.value = false;
    }
}
function takeHint() {
    bestForm.value.race_distance = bestHint.value.value;
    saveBest();
}

// Bisherige Läufe als FIT-Dateien, eine Datei je Anfrage.
const historyInput = ref(null);
const historyBusy = ref(false);
const historyDone = ref(0);
const historyTotal = ref(0);
const historyCounts = ref({ imported: 0, known: 0, skipped: 0, unreadable: 0 });
const historyAny = computed(() => historyCounts.value.imported + historyCounts.value.known > 0);
let historyClosed = false;
function pickHistory() { historyInput.value?.click(); }
async function uploadHistory(event) {
    const files = Array.from(event.target.files ?? []);
    event.target.value = '';
    if (!files.length) return;
    historyBusy.value = true;
    historyDone.value = 0;
    historyTotal.value = files.length;
    historyClosed = false;
    for (const file of files) {
        const body = new FormData();
        body.append('file', file);
        try {
            const { data } = await axios.post(route('activities.upload-history'), body);
            for (const k of Object.keys(historyCounts.value)) historyCounts.value[k] += data[k] ?? 0;
        } catch {
            historyCounts.value.unreadable++;
        }
        historyDone.value++;
    }
    historyBusy.value = false;
}
const historyLine = computed(() => {
    if (historyBusy.value) return `Lädt … ${historyDone.value} von ${historyTotal.value}`;
    if (!historyTotal.value) return '';
    const n = historyCounts.value.imported + historyCounts.value.known;
    return n ? `${n} ${n === 1 ? 'Lauf' : 'Läufe'} übernommen.` : 'In den Dateien war kein Lauf, den wir lesen konnten.';
});

/** Nach dem Verlauf einmal die Schwelle anstoßen, dann zum Coach. */
async function leaveWatch() {
    if (historyAny.value && !historyClosed) {
        historyClosed = true;
        try { await axios.post(route('activities.upload-history.done')); } catch { /* kommt mit dem nächsten Lauf */ }
    }
    go('c-coach');
}

// ════════════════════════════════════════════════════════════════════════
// 4 — Coach
// ════════════════════════════════════════════════════════════════════════
const SPECIALTY = { motivator: 'Motivator', strategist: 'Strategin', companion: 'Begleiter', ultra: 'Ultra' };
const COACH_TONES = {
    orange: { bg: 'bg-accent',     edge: 'border-accent' },
    blue:   { bg: 'bg-sport-race', edge: 'border-sport-race' },
    green:  { bg: 'bg-sport-easy', edge: 'border-sport-easy' },
    purple: { bg: 'bg-sport-bike', edge: 'border-sport-bike' },
};
const coachTone = (coach) => COACH_TONES[coach?.avatar_color] ?? COACH_TONES.orange;
const selectedCoachId = ref(user.value?.coach_id ?? props.coaches?.find(co => co.slug === 'max')?.id ?? null);
const activeCoach = computed(() => props.coaches?.find(co => co.id === selectedCoachId.value) ?? null);
const otherCoaches = computed(() => (props.coaches ?? []).filter(co => co.id !== selectedCoachId.value));
const fill = (text, coach = null) => (text ?? '')
    .replaceAll('{name}', firstName.value || '')
    .replaceAll('{coach}', coach?.name ?? 'dein Coach')
    .replace(/\s+,/g, ',');
const coachIntro = computed(() => fill(activeCoach.value?.intro || props.coachTexts?.coach || '', activeCoach.value));

const aiConsent = ref(!!user.value?.ai_coach_consent_at);
const finishing = ref(false);
async function finish() {
    if (!aiConsent.value) return showError('Setze bitte den Haken: ohne die Einwilligung kann dein Coach keinen Plan schreiben.');
    if (!selectedCoachId.value) return;
    finishing.value = true;
    error.value = '';
    try {
        await axios.post(route('onboarding.coach'), { coach_id: selectedCoachId.value, ai_consent: true });
    } catch {
        finishing.value = false;
        return showError('Speichern fehlgeschlagen. Bitte versuch es noch einmal.');
    }
    router.post(route('onboarding.complete'), {}, { onError: () => { finishing.value = false; } });
}
// Nach dem Rückweg einer Uhr an der Stelle weiter, an der man war.
history.value = pathTo(RESUME[props.resumeStep] ?? '__');

const finishLabel = firstPlan ? 'Plan erstellen' : (hasPlan ? 'Fertig' : 'Weiter zum Plan');

// ════════════════════════════════════════════════════════════════════════
// Der Fuß: je Seite ein Knopf, ein Link darunter oder der Hinweis aufs Tippen.
// ════════════════════════════════════════════════════════════════════════
const foot = computed(() => {
    switch (current.value) {
        case 'z-art':
        case 'z-ohne':
        case 'z-schneller':
        case 't-umfang':
            return { tap: true };
        case 't-lang':
            return longAdjusted.value
                ? { label: 'Weiter', run: () => go('t-termin'), note: longNote.value }
                : { tap: true, note: longNote.value };
        case 'z-strecke':
            return isCustom.value ? { label: 'Weiter', run: customNext } : { tap: true };
        case 'z-datum':
            return { label: 'Weiter', run: dateNext };
        case 'z-zielzeit':
            return isBackyard.value
                ? { label: 'Weiter', run: () => saveRace(true), busy: goalSaving.value }
                : { label: 'Weiter', run: () => saveRace(true), busy: goalSaving.value, link: 'Ohne Zielzeit weiter', linkRun: () => saveRace(false) };
        case 't-zeit':
            return { label: 'Weiter', run: timeNext };
        case 't-termin':
            // „Ja“ geht nicht von selbst weiter (Tag und Art folgen), nur „Nein“.
            return fixedOn.value ? { label: 'Weiter', run: fixedNext } : {};
        case 't-woche':
            return { label: 'Passt so', run: saveTime, busy: timeSaving.value };
        case 'u-uhr':
            return anyLinked.value ? { label: 'Weiter', run: leaveWatch, disabled: historyBusy.value } : { tap: true };
        case 'u-garmin':
            return c.value.garmin
                ? { label: 'Weiter', run: leaveWatch }
                : { label: 'Mit Garmin verbinden', run: connectGarmin, busy: garminBusy.value, disabled: !garminConsent.value, link: 'Andere Uhr wählen', linkRun: back };
        case 'u-coros':
            return c.value.coros
                ? { label: 'Weiter', run: leaveWatch }
                : { label: 'Mit COROS verbinden', run: connectCoros, busy: corosBusy.value, link: 'Andere Uhr wählen', linkRun: back };
        case 'u-anbieter':
        case 'u-apple':
            return { label: 'Weiter', run: leaveWatch, link: 'Andere Uhr wählen', linkRun: back };
        case 'u-fit':
            return { label: 'Weiter', run: leaveWatch, disabled: historyBusy.value, link: 'Andere Uhr wählen', linkRun: back };
        case 'u-bestzeit':
            return { label: 'Weiter', run: saveBest, busy: bestBusy.value, disabled: historyBusy.value, dim: !bestReady.value, why: bestMissing.value, link: 'Keine, Tempo nach Gefühl', linkRun: leaveWatch };
        case 'c-coach':
            return { label: 'Weiter', run: () => go('c-ki') };
        case 'c-ki':
            return { label: finishLabel, run: finish, busy: finishing.value, disabled: !aiConsent.value };
        default:
            return {};
    }
});

// Eine Kachel trägt genau einen Grund: `bg-surface` nur, solange sie nicht
// gewählt ist — sonst gewinnt im CSS die Fläche, und die Wahl ist unsichtbar.
const TILE_BASE = 'rounded-[24px] text-left transition active:scale-[0.98]';
const TILE = `${TILE_BASE} bg-surface`;
const PICKED = '-rotate-[1.6deg] bg-sport-race text-[#0B0B12] motion-reduce:rotate-0';
const LONG_PICKED = '-rotate-[1deg] bg-sport-long text-[#0B0B12] motion-reduce:rotate-0';
function tile(picked, pickedClass = PICKED) {
    return picked ? `${TILE_BASE} ${pickedClass}` : TILE;
}
</script>

<template>
    <Head title="Willkommen" />

    <!-- ── Start ── -->
    <div v-if="current === 'start'" data-onb-one="start" class="fixed inset-0 z-20 overflow-y-auto bg-accent text-[#0B0B12]">
        <img src="/images/moments/bestzeit.jpg" alt="" aria-hidden="true"
            class="onb-one-photo-img pointer-events-none absolute inset-x-0 top-0 w-full object-cover object-[30%_center]" />
        <div class="relative mx-auto flex min-h-full max-w-xl flex-col">
            <div class="onb-one-photo shrink-0" />
            <div class="relative flex flex-1 flex-col bg-accent px-[22px] pb-[max(env(safe-area-inset-bottom),18px)] pt-[96px]"
                style="clip-path: polygon(0 70px, 100% 0, 100% 100%, 0 100%);">
                <span class="absolute right-5 top-[44px] rotate-[8deg] rounded-[10px] bg-sport-long px-3 py-1.5 text-[14px] font-black text-[#0B0B12] motion-reduce:rotate-0">2 Minuten</span>
                <Wordmark class="h-[22px] self-start text-[#0B0B12]" />
                <h1 class="mt-4 text-[44px] font-black leading-[0.95] tracking-[-0.045em] max-[359px]:text-[36px]">
                    {{ SECTIONS.length === 4 ? 'Vier' : 'Drei' }} Schritte.<br>Je eine Frage.
                </h1>
                <ul class="mt-4 flex flex-wrap gap-2" aria-label="Die Schritte">
                    <li v-for="(s, i) in SECTIONS" :key="s.key"
                        class="rounded-full bg-[#0B0B12] px-3.5 py-1.5 text-[15px] font-black text-white motion-reduce:rotate-0"
                        :class="i % 2 ? '-rotate-[3deg]' : ''">{{ s.label }}</li>
                </ul>
                <p class="mt-4 text-[16px] font-bold leading-snug">
                    {{ hasPlan && !firstPlan ? 'Danach ist alles wieder eingestellt.' : 'Danach steht deine erste Woche.' }}
                </p>
                <div class="min-h-[28px] flex-1" />
                <button type="button"
                    class="flex h-14 w-full shrink-0 items-center justify-center rounded-full bg-[#0B0B12] text-[18px] font-black text-white transition active:scale-[0.97]"
                    @click="go(SECTIONS[0].key === 'goal' ? 'z-art' : 't-zeit')">
                    Los geht’s
                </button>
            </div>
        </div>
    </div>

    <div v-else class="min-h-screen bg-canvas text-ink" :data-onb-one="current">
        <div class="mx-auto flex min-h-[100dvh] max-w-xl flex-col px-5 pt-[max(env(safe-area-inset-top),16px)]">
            <StepBar class="mt-3.5" bold back :step="sectionIndex + 1" :total="SECTIONS.length"
                :part="sectionPart" @back="back" />

            <p class="mt-3 text-[12px] font-black uppercase tracking-[0.1em] text-ink-3" data-onb-eyebrow :data-onb-part="sectionPart">
                <span class="text-accent">{{ eyebrow.section }}</span> · {{ eyebrow.text }}
            </p>

            <main class="flex flex-1 flex-col gap-4 pt-2" :class="current === 'u-bestzeit' ? 'pb-24' : 'pb-10'">
                <!-- ══ Ziel ══ -->
                <template v-if="current === 'z-art'">
                    <h1 class="onb-h1">Läufst du auf ein Rennen hin?</h1>
                    <p class="onb-lead"><ZoneIcon class="h-9 w-9 shrink-0 !rounded-[12px]" /><span>Sag uns dein Ziel, den Rest bauen wir drumherum.</span></p>
                    <div class="flex flex-col gap-3" role="radiogroup" aria-label="Ziel">
                        <button type="button" role="radio" :aria-checked="picked.kind === 'race'" class="px-6 py-7"
                            :class="tile(picked.kind === 'race')" @click="pickRaceKind('race')">
                            <span class="block text-[26px] font-black leading-tight tracking-[-0.03em]">Ja, auf ein Rennen</span>
                            <span class="mt-1 block text-[15px] font-bold" :class="picked.kind === 'race' ? '' : 'text-ink-3'">mit Datum, Zielzeit freiwillig</span>
                        </button>
                        <button type="button" role="radio" :aria-checked="picked.kind === 'open'" class="px-6 py-7"
                            :class="tile(picked.kind === 'open')" @click="pickRaceKind('open')">
                            <span class="block text-[26px] font-black leading-tight tracking-[-0.03em]">Nein, ohne Rennen</span>
                            <span class="mt-1 block text-[15px] font-bold" :class="picked.kind === 'open' ? '' : 'text-ink-3'">schneller werden, fit bleiben oder wieder anfangen</span>
                        </button>
                    </div>
                </template>

                <template v-else-if="current === 'z-strecke'">
                    <h1 class="onb-h1">Welche Strecke?</h1>
                    <div class="grid grid-cols-2 gap-2.5" role="radiogroup" aria-label="Strecke">
                        <button v-for="r in RACES" :key="r.value" type="button" role="radio" :aria-checked="picked.distance === r.value"
                            class="min-h-[76px] px-4 py-4 text-[20px] font-black leading-tight tracking-[-0.02em] max-[359px]:px-3 max-[359px]:text-[16px]"
                            :class="tile(picked.distance === r.value)" @click="pickRace(r.value)">{{ r.label }}</button>
                        <template v-if="otherOpen">
                            <button type="button" role="radio" :aria-checked="picked.distance === 'custom'"
                                class="min-h-[76px] px-4 py-4 text-[18px] font-black leading-tight" :class="tile(picked.distance === 'custom')" @click="pickRace('custom')">Eigene Strecke</button>
                            <button type="button" role="radio" :aria-checked="picked.distance === 'backyard_ultra'"
                                class="min-h-[76px] px-4 py-4 text-[18px] font-black leading-tight" :class="tile(picked.distance === 'backyard_ultra')" @click="pickRace('backyard_ultra')">Backyard Ultra</button>
                        </template>
                    </div>
                    <button v-if="!otherOpen" type="button" class="onb-link" @click="otherOpen = true">Andere Strecke oder Backyard Ultra</button>
                    <label v-if="isCustom" class="block rounded-[24px] bg-surface px-5 py-4">
                        <span class="block text-[12px] font-black uppercase tracking-[0.1em] text-ink-3">Strecke in Kilometern</span>
                        <input v-model="goalForm.distance_km" data-onb-km type="text" inputmode="decimal" placeholder="z. B. 15"
                            class="mt-1 w-full border-0 bg-transparent p-0 text-[34px] font-black tracking-[-0.03em] text-ink placeholder-ink-3/50 focus:ring-0" />
                    </label>
                </template>

                <template v-else-if="current === 'z-datum'">
                    <h1 class="onb-h1">Wann ist {{ isBackyard ? 'dein Backyard Ultra' : (race.value === 'custom' ? 'dein Rennen' : `dein ${race.name}`) }}?</h1>
                    <label class="relative mt-2 block cursor-pointer rounded-[24px] bg-surface px-5 py-5">
                        <span v-if="raceWeeks !== null && raceWeeks >= 0" class="absolute -right-1 -top-4 rotate-[4deg] rounded-[12px] bg-sport-long px-3 py-1.5 text-[15px] font-black text-[#0B0B12] shadow-card motion-reduce:rotate-0">
                            {{ raceWeeks }} {{ raceWeeks === 1 ? 'Woche' : 'Wochen' }}
                        </span>
                        <span class="block text-[12px] font-black uppercase tracking-[0.1em] text-ink-3">Renntag</span>
                        <span class="mt-1 block text-[40px] font-black leading-[1.05] tracking-[-0.045em] max-[359px]:text-[32px]">{{ raceDay ? raceDay.day : 'Tag wählen' }}</span>
                        <span class="mt-1 block text-[15px] font-bold text-ink-2">{{ raceDay ? `${raceDay.year} · antippen zum Ändern` : 'antippen, dann im Kalender' }}</span>
                        <input v-model="goalForm.race_date" type="date" :min="minDate" data-onb-date aria-label="Renntag"
                            class="absolute inset-0 h-full w-full cursor-pointer opacity-0" @click="openPicker" />
                    </label>
                    <p v-if="dateReply" aria-live="polite" data-onb-reply class="onb-reply bg-sport-race">{{ dateReply }}</p>
                </template>

                <template v-else-if="current === 'z-zielzeit'">
                    <template v-if="isBackyard">
                        <h1 class="onb-h1">Wie viele Runden?</h1>
                        <p class="onb-lead"><ZoneIcon class="h-9 w-9 shrink-0 !rounded-[12px]" /><span>Eine Runde sind 6,7 km, jede Stunde eine.</span></p>
                        <div class="rounded-[24px] bg-surface px-5 py-5">
                            <span class="block text-[12px] font-black uppercase tracking-[0.1em] text-ink-3">Dein Ziel</span>
                            <div class="mt-2 flex items-center justify-between gap-3">
                                <button type="button" class="onb-step" aria-label="Eine Runde weniger" @click="stepYards(-1)">−</button>
                                <span class="text-[56px] font-black tabular-nums leading-none tracking-[-0.05em]">{{ yards }}</span>
                                <button type="button" class="onb-step" aria-label="Eine Runde mehr" @click="stepYards(1)">+</button>
                            </div>
                        </div>
                        <p aria-live="polite" data-onb-reply class="onb-reply bg-sport-race">{{ yardsReply }}</p>
                    </template>
                    <template v-else>
                        <h1 class="onb-h1">Hast du eine Zielzeit?</h1>
                        <p class="onb-lead"><ZoneIcon class="h-9 w-9 shrink-0 !rounded-[12px]" /><span>Freiwillig. Ohne Zielzeit planen wir aufs Ankommen.</span></p>
                        <div class="rounded-[24px] bg-surface px-5 py-5">
                            <span class="block text-[12px] font-black uppercase tracking-[0.1em] text-ink-3">Zielzeit {{ isCustom ? `${String(raceKm).replace('.', ',')} km` : race.name }}</span>
                            <div class="mt-2 flex items-center justify-between gap-3">
                                <button type="button" class="onb-step" :aria-label="`${targetStep} ${targetStep === 1 ? 'Minute' : 'Minuten'} schneller`" @click="stepTarget(-1)">−</button>
                                <span class="min-w-0 text-center text-[56px] font-black tabular-nums leading-none tracking-[-0.05em] max-[359px]:text-[44px]" data-onb-target>{{ targetClock }}</span>
                                <button type="button" class="onb-step" :aria-label="`${targetStep} ${targetStep === 1 ? 'Minute' : 'Minuten'} langsamer`" @click="stepTarget(1)">+</button>
                            </div>
                        </div>
                        <p v-if="targetReply" aria-live="polite" data-onb-reply class="onb-reply bg-sport-race">{{ targetReply }}</p>
                    </template>
                </template>

                <template v-else-if="current === 'z-ohne'">
                    <h1 class="onb-h1">Was willst du erreichen?</h1>
                    <div class="flex flex-col gap-3" role="radiogroup" aria-label="Ziel ohne Rennen">
                        <button v-for="g in OPEN_GOALS" :key="g.value" type="button" role="radio" :aria-checked="picked.open === g.value"
                            class="px-6 py-5" :class="tile(picked.open === g.value)" :disabled="goalSaving" @click="pickOpen(g.value)">
                            <span class="block text-[22px] font-black leading-tight tracking-[-0.03em]">{{ g.title }}</span>
                            <span class="mt-1 block text-[15px] font-bold" :class="picked.open === g.value ? '' : 'text-ink-3'">{{ g.text }}</span>
                        </button>
                    </div>
                    <p v-if="picked.open && goalKind !== 'speed' && openReply" aria-live="polite" data-onb-reply class="onb-reply bg-sport-race">{{ openReply }}</p>
                </template>

                <template v-else-if="current === 'z-schneller'">
                    <h1 class="onb-h1">Über welche Strecke?</h1>
                    <div class="grid grid-cols-2 gap-2.5" role="radiogroup" aria-label="Strecke">
                        <button v-for="s in SPEED" :key="s.value" type="button" role="radio" :aria-checked="picked.speed === s.value"
                            class="px-5 py-6" :class="tile(picked.speed === s.value)" :disabled="goalSaving" @click="pickSpeed(s.value)">
                            <span class="block text-[26px] font-black leading-tight tracking-[-0.03em]">{{ s.title }}</span>
                            <span class="mt-1 block text-[15px] font-bold" :class="picked.speed === s.value ? '' : 'text-ink-3'">{{ s.text }}</span>
                        </button>
                    </div>
                    <p v-if="picked.speed && openReply" aria-live="polite" data-onb-reply class="onb-reply bg-sport-race">{{ openReply }}</p>
                </template>

                <!-- ══ Zeit ══ -->
                <template v-else-if="current === 't-zeit'">
                    <h1 class="onb-h1">Wie viel Zeit hast du?</h1>
                    <p class="onb-lead"><ZoneIcon class="h-9 w-9 shrink-0 !rounded-[12px]" /><span>Zieh je Tag. Ganz links heißt frei, da plant Zone3 nichts.</span></p>
                    <div class="rounded-[24px] bg-surface px-4">
                        <DaySliderRow v-for="d in days" :key="d.key" :day-key="d.key" :name="d.full" :short="d.label"
                            :minutes="grid[d.key].duration_min" :available="grid[d.key].available"
                            :long="longKey === d.key" :fixed="!!grid[d.key].fixed"
                            @update:minutes="slide(d.key, $event)" />
                    </div>
                    <div class="flex items-baseline justify-between px-1">
                        <span class="text-[30px] font-black tracking-[-0.04em]" data-onb-sum>{{ weekSum }}</span>
                        <span class="text-[15px] font-bold text-ink-3">pro Woche</span>
                    </div>
                </template>

                <template v-else-if="current === 't-lang'">
                    <h1 class="onb-h1">Wo passt der lange Lauf?</h1>
                    <p class="onb-lead"><ZoneIcon class="h-9 w-9 shrink-0 !rounded-[12px]" /><span>Ein Tag in der Woche wird länger. Er braucht mindestens {{ LONG_RUN_MINUTES }} Minuten.</span></p>
                    <div class="flex flex-col gap-2.5" role="radiogroup" aria-label="Tag des langen Laufs">
                        <button v-for="d in openDays" :key="d.key" type="button" role="radio" :aria-checked="longKey === d.key"
                            class="flex items-center justify-between gap-3 px-5 py-4"
                            :class="tile(longKey === d.key, LONG_PICKED)" @click="pickLong(d.key)">
                            <span class="text-[20px] font-black">{{ d.full }}</span>
                            <span class="text-[15px] font-black tabular-nums" :class="longKey === d.key ? '' : 'text-ink-3'">{{ dayLabel(grid[d.key].duration_min) }}</span>
                        </button>
                    </div>
                </template>

                <template v-else-if="current === 't-termin'">
                    <h1 class="onb-h1">Hast du einen festen Termin?</h1>
                    <p class="onb-lead"><ZoneIcon class="h-9 w-9 shrink-0 !rounded-[12px]" /><span>Laufclub, Lauftreff, Vereinstraining: Zone3 plant drumherum.</span></p>
                    <div class="grid grid-cols-2 gap-2.5" role="radiogroup" aria-label="Fester Termin">
                        <button type="button" role="radio" :aria-checked="fixedOn === false" class="px-5 py-5" :class="tile(fixedOn === false)" @click="pickFixed(false)">
                            <span class="block text-[22px] font-black leading-tight">Nein</span>
                            <span class="mt-1 block text-[14px] font-bold" :class="fixedOn === false ? '' : 'text-ink-3'">weiter geht’s</span>
                        </button>
                        <button type="button" role="radio" :aria-checked="fixedOn === true" class="px-5 py-5" :class="tile(fixedOn === true)" @click="pickFixed(true)">
                            <span class="block text-[22px] font-black leading-tight">Ja, jede Woche</span>
                            <span class="mt-1 block text-[14px] font-bold" :class="fixedOn === true ? '' : 'text-ink-3'">Tag und Art wählen</span>
                        </button>
                    </div>
                    <template v-if="fixedOn">
                        <p class="onb-label">An welchem Tag?</p>
                        <div class="flex flex-wrap gap-2" role="radiogroup" aria-label="Tag des Termins">
                            <button v-for="d in fixedDays" :key="d.key" type="button" role="radio" :aria-checked="fixedKey === d.key"
                                class="onb-chip" :class="fixedKey === d.key ? 'bg-ink text-canvas' : 'bg-surface text-ink'" @click="fixedKey = d.key">{{ d.full }}</button>
                        </div>
                        <p class="onb-label">Was steht meist an?</p>
                        <div class="flex flex-wrap gap-2" role="radiogroup" aria-label="Art des Termins">
                            <button v-for="t in FIXED_TYPES" :key="t.value" type="button" role="radio" :aria-checked="fixedType === t.value"
                                class="onb-chip" :class="fixedType === t.value ? 'bg-ink text-canvas' : 'bg-surface text-ink'" @click="fixedType = t.value">{{ t.label }}</button>
                        </div>
                        <label class="block">
                            <span class="onb-label block">Name, freiwillig</span>
                            <input v-model="fixedLabel" type="text" maxlength="40" placeholder="z. B. Laufclub"
                                class="mt-2 w-full rounded-[20px] border-0 bg-surface px-5 py-4 text-[17px] text-ink placeholder-ink-3/60 focus:ring-2 focus:ring-accent/40" />
                        </label>
                        <p class="px-1 text-[13px] leading-snug text-ink-3">Den Inhalt gibt dein Trainer vor. Der Termin zählt für die Woche.</p>
                    </template>
                </template>

                <template v-else-if="current === 't-umfang'">
                    <h1 class="onb-h1">Wie viel läufst du zurzeit?</h1>
                    <p class="onb-lead"><ZoneIcon class="h-9 w-9 shrink-0 !rounded-[12px]" /><span>Pro Woche, grob geschätzt. Sobald Läufe da sind, zählen die.</span></p>
                    <div class="flex flex-col gap-2.5" role="radiogroup" aria-label="Umfang pro Woche">
                        <button v-for="v in VOLUMES" :key="v.value" type="button" role="radio" :aria-checked="volume === v.value"
                            class="px-5 py-4 text-[20px] font-black" :class="tile(volume === v.value)" @click="pickVolume(v.value)">{{ v.label }}</button>
                    </div>
                </template>

                <template v-else-if="current === 't-woche'">
                    <h1 class="onb-h1">So sieht deine Woche aus.</h1>
                    <div class="relative mt-2 rounded-[24px] bg-surface px-4 pb-4 pt-12">
                        <span class="absolute -right-1 -top-4 rotate-[3deg] rounded-[12px] bg-sport-long px-3 py-1.5 text-[15px] font-black text-[#0B0B12] shadow-card motion-reduce:rotate-0">{{ weekSum }}</span>
                        <div class="flex h-[190px] items-end justify-between gap-1.5" aria-hidden="true">
                            <div v-for="d in days" :key="d.key" class="flex min-w-0 flex-1 flex-col items-center justify-end gap-1">
                                <span v-if="grid[d.key].available" class="whitespace-nowrap text-[11px] font-black text-ink-3">{{ dayLabel(dayTotal(d.key)) }}</span>
                                <span v-if="grid[d.key].available" class="block w-full max-w-[40px] rounded-[10px]" :class="barTone(d.key)"
                                    :style="{ height: `${Math.max(24, (dayTotal(d.key) / topMinutes) * 130)}px` }" />
                                <span v-else class="block h-6 w-full max-w-[40px] rounded-[10px] border-2 border-dashed border-line-strong" />
                            </div>
                        </div>
                        <div class="mt-2 flex justify-between gap-1.5">
                            <span v-for="d in days" :key="d.key" class="flex-1 text-center text-[13px] font-black">{{ d.label }}</span>
                        </div>
                        <ul class="sr-only">
                            <li v-for="d in days" :key="d.key">{{ d.full }}: {{ dayLabel(dayTotal(d.key)) }}<template v-if="longKey === d.key">, langer Lauf</template><template v-if="grid[d.key].fixed">, fester Termin</template></li>
                        </ul>
                    </div>
                    <p v-if="weekReply" aria-live="polite" data-onb-reply class="onb-reply bg-sport-easy">{{ weekReply }}</p>
                    <button type="button" class="onb-link" @click="jumpBack('t-zeit')">Zeiten ändern</button>
                    <p class="px-1 text-[13px] leading-[1.45] text-ink-3">
                        Kraft und Rad kannst du nach dem ersten Plan auf Heute dazunehmen, das Trainingsmodell unter Ich.
                        Vorgabe bis dahin: 80/20, nur Laufen.
                    </p>
                </template>

                <!-- ══ Uhr ══ -->
                <template v-else-if="current === 'u-uhr'">
                    <h1 class="onb-h1">Welche Uhr trägst du?</h1>
                    <p class="onb-lead"><ZoneIcon class="h-9 w-9 shrink-0 !rounded-[12px]" /><span>Mit Uhr sieht Zone3 jeden Lauf und gleicht ihn mit dem Plan ab.</span></p>
                    <div class="grid grid-cols-2 gap-2.5" role="radiogroup" aria-label="Deine Uhr">
                        <button v-for="t in tiles" :key="t.key" type="button" role="radio" :aria-checked="provider === t.key"
                            class="relative flex min-h-[84px] flex-col items-center justify-center px-3 py-4 text-center"
                            :class="[TILE, provider === t.key ? 'ring-2 ring-sport-race' : '']" @click="pickWatch(t)">
                            <PartnerLogo v-if="t.brand" :brand="t.brand" :height="20" />
                            <span v-else class="block text-[19px] font-black leading-tight">{{ t.name }}</span>
                            <span v-if="t.brand" class="sr-only">{{ t.name }}</span>
                            <span v-if="t.text" class="mt-0.5 block text-[13px] font-bold text-ink-3">{{ t.text }}</span>
                            <span v-if="t.linked" class="absolute right-2.5 top-2.5 flex h-5 w-5 items-center justify-center rounded-full bg-sport-easy text-[#0B0B12]" aria-label="verbunden">
                                <svg class="h-3 w-3" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3.6" stroke-linecap="round" stroke-linejoin="round"><path d="M5 12.5l4.5 4.5L19 7" /></svg>
                            </span>
                        </button>
                    </div>
                    <button type="button" class="rounded-[24px] border-2 border-dashed border-line-strong px-6 py-5 text-left text-[19px] font-black transition active:scale-[0.98]"
                        @click="withoutWatch">Ich laufe ohne Uhr</button>
                    <div v-if="sourceChoosable" class="space-y-2">
                        <p class="onb-label">Neue Aktivitäten kommen von</p>
                        <SegmentedControl v-model="sourceValue" :options="sourceOptions" />
                    </div>
                    <a href="/faq#daten" target="_blank" rel="noopener" class="onb-link">Was passiert mit deinen Daten? Kurz erklärt</a>
                </template>

                <template v-else-if="current === 'u-garmin'">
                    <h1 class="onb-h1">Garmin verbinden.</h1>
                    <ul class="rounded-[24px] bg-surface px-5">
                        <li v-for="(line, i) in ['Jeder Lauf mit Runden und Strecke', 'Schlaf, HRV und Ruhepuls', 'Dein Plan auf der Uhr']" :key="line"
                            class="flex items-center gap-3 border-b border-line py-3.5 text-[16px] font-bold last:border-b-0">
                            <span class="flex h-7 w-7 shrink-0 items-center justify-center rounded-[8px] text-[#0B0B12]" :class="['bg-sport-easy', 'bg-sport-swim', 'bg-sport-long'][i]">
                                <svg class="h-3.5 w-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 12.5l4.5 4.5L19 7" /></svg>
                            </span>{{ line }}
                        </li>
                    </ul>
                    <p v-if="c.garmin" class="onb-reply bg-sport-easy">Verbunden<template v-if="garminGranted"> · {{ garminGranted }}</template></p>
                    <label v-else class="flex cursor-pointer items-start gap-3 rounded-[24px] bg-surface px-5 py-4">
                        <input v-model="garminConsent" type="checkbox" class="mt-0.5 h-6 w-6 shrink-0 rounded-[8px] border-2 border-line-strong text-accent focus:ring-accent/40" />
                        <span class="text-[15px] font-bold leading-snug text-ink">
                            Ich willige ein, dass Zone3 meine Garmin-Daten für Plan, Auswertungen und Coach an OpenAI übermittelt.
                            Nicht zum Training von KI-Modellen. Widerruf jederzeit durch Trennen.
                            <Link :href="route('privacy')" class="text-accent">Datenschutz</Link>
                        </span>
                    </label>
                    <p v-if="c.garminStatus?.type === 'error'" class="px-1 text-[13px] text-danger">{{ c.garminStatus.message }}</p>
                    <p class="px-1 text-[13px] leading-snug text-ink-3">Die Anmeldung läuft direkt bei Garmin. Aktiviere dort alle Freigaben. Landest du in Safari, wechsle zurück in die App.</p>
                </template>

                <template v-else-if="current === 'u-coros'">
                    <h1 class="onb-h1">COROS verbinden.</h1>
                    <p v-if="c.coros" class="onb-reply bg-sport-easy">Verbunden · Workouts auf die Uhr<template v-if="c.coros.reads_data"> · Aktivitäten und Erholung</template></p>
                    <template v-else>
                        <ul class="rounded-[24px] bg-surface px-5">
                            <li class="border-b border-line py-3.5 text-[16px] font-bold">Dein Plan im COROS-Kalender</li>
                            <li class="py-3.5 text-[16px] font-bold">Auf Wunsch Läufe, Schlaf und HRV</li>
                        </ul>
                        <label class="flex cursor-pointer items-start gap-3 rounded-[24px] bg-surface px-5 py-4">
                            <input v-model="corosConsent" type="checkbox" class="mt-0.5 h-6 w-6 shrink-0 rounded-[8px] border-2 border-line-strong text-accent focus:ring-accent/40" />
                            <span class="text-[15px] font-bold leading-snug text-ink">
                                Auch Daten übernehmen: Ich willige ein, dass Zone3 meine COROS-Daten (Aktivitäten, Schlaf, HRV, Ruhepuls) für Plan, Auswertungen und Coach an OpenAI übermittelt.
                                Nicht zum Training von KI-Modellen. Widerruf jederzeit im Profil.
                                <Link :href="route('privacy')" class="text-accent">Datenschutz</Link>
                            </span>
                        </label>
                        <p class="px-1 text-[13px] leading-snug text-ink-3">Die Anmeldung läuft direkt bei COROS. Ohne Haken schreibt Zone3 nur deinen Plan in den COROS-Kalender.</p>
                    </template>
                    <p v-if="c.corosStatus?.type === 'error'" class="px-1 text-[13px] text-danger">{{ c.corosStatus.message }}</p>
                </template>

                <template v-else-if="current === 'u-anbieter'">
                    <h1 class="onb-h1">{{ providerName }} verbinden.</h1>
                    <div class="onb-provider overflow-hidden rounded-[24px] bg-surface">
                        <SuuntoConnection v-if="provider === 'suunto'" :connection="c.suunto" :status="c.suuntoStatus?.type === 'error' ? c.suuntoStatus : null" />
                        <PolarConnection v-else-if="provider === 'polar'" :connection="c.polar" :status="c.polarStatus?.type === 'error' ? c.polarStatus : null" />
                        <WhoopConnection v-else-if="provider === 'whoop'" :connection="c.whoop" :status="c.whoopStatus?.type === 'error' ? c.whoopStatus : null" />
                        <HealthConnectCard v-else-if="provider === 'health_connect'" :state="c.healthConnect" :activity-source="c.source?.current"
                            source-hint="Trainings aus Health Connect übernimmt Zone3, wenn du auf der Seite davor Health Connect als Quelle wählst." />
                        <div v-else-if="provider === 'strava'" class="flex min-h-[60px] items-center gap-3 px-5 py-4">
                            <span class="min-w-0 flex-1">
                                <span class="block text-[17px] font-black">Strava</span>
                                <span class="block text-[13px] leading-snug text-ink-3">
                                    <template v-if="c.strava">Verbunden<template v-if="c.strava.username"> · {{ c.strava.username }}</template></template>
                                    <template v-else>Läufe von jeder Uhr und App, auch die bisherigen</template>
                                </span>
                            </span>
                            <button v-if="!c.strava" type="button" class="shrink-0 text-[17px] font-black text-accent active:opacity-60" @click="connectStrava">Verbinden</button>
                        </div>
                    </div>
                </template>

                <template v-else-if="current === 'u-apple'">
                    <h1 class="onb-h1">Apple Watch verbinden.</h1>
                    <AppleHealthCard v-if="iosApp && c.appleHealth" :state="c.appleHealth" :activity-source="c.source?.current"
                        source-hint="Trainings aus Apple Health übernimmt Zone3, wenn du auf der Seite davor Apple als Quelle wählst." />
                    <template v-else>
                        <p class="rounded-[24px] bg-surface px-5 py-4 text-[16px] font-bold leading-snug">
                            Die Apple Watch verbindest du in der iPhone-App von Zone3: dort liest Zone3 Apple Health, und dein Plan kommt auf die Uhr.
                        </p>
                        <a :href="APP_STORE_URL" target="_blank" rel="noopener" class="onb-link">Zone3 im App Store</a>
                        <p class="px-1 text-[13px] leading-snug text-ink-3">Du kannst hier weitermachen und die App später verbinden.</p>
                    </template>
                </template>

                <template v-else-if="current === 'u-fit'">
                    <h1 class="onb-h1">Bisherige Läufe laden.</h1>
                    <p class="onb-lead"><ZoneIcon class="h-9 w-9 shrink-0 !rounded-[12px]" /><span>Von jeder Uhr als FIT-Dateien, auch als ZIP. Daraus lernt Zone3 dein Tempo.</span></p>
                    <button type="button" class="rounded-[24px] border-2 border-dashed border-line-strong px-6 py-5 text-left text-[19px] font-black transition active:scale-[0.98] disabled:opacity-60"
                        :disabled="historyBusy" @click="pickHistory">Dateien wählen</button>
                    <p v-if="historyLine" aria-live="polite" class="px-1 text-[15px] font-bold text-ink-2">{{ historyLine }}</p>
                    <p class="px-1 text-[13px] leading-snug text-ink-3">Neue Läufe lädst du später unter Aktivitäten hoch.</p>
                </template>

                <template v-else-if="current === 'u-bestzeit'">
                    <h1 class="onb-h1">Kennst du eine Bestzeit?</h1>
                    <p class="onb-lead"><ZoneIcon class="h-9 w-9 shrink-0 !rounded-[12px]" /><span>Dann passen die Tempi vom ersten Lauf an. Sonst laufen wir erst nach Gefühl.</span></p>
                    <div class="flex flex-wrap gap-2" role="radiogroup" aria-label="Strecke der Bestzeit">
                        <button v-for="b in BEST" :key="b.value" type="button" role="radio" :aria-checked="bestForm.race_distance === b.value"
                            class="onb-chip" :class="bestForm.race_distance === b.value ? 'bg-ink text-canvas' : 'bg-surface text-ink'" @click="bestForm.race_distance = b.value">{{ b.label }}</button>
                    </div>
                    <div ref="raceBox" class="scroll-mb-44 scroll-mt-24">
                        <label class="block rounded-[24px] bg-surface px-5 py-4" :class="raceError ? 'ring-2 ring-danger' : ''">
                            <span class="block text-[12px] font-black uppercase tracking-[0.1em] text-ink-3">Deine Zeit über {{ BEST.find(b => b.value === bestForm.race_distance)?.label }}</span>
                            <input v-model="bestForm.race_time" type="text" inputmode="decimal" autocomplete="off" :placeholder="BEST_EXAMPLES[bestForm.race_distance]" aria-label="Deine Zeit"
                                :aria-invalid="raceError ? 'true' : 'false'" aria-describedby="onb-race-line onb-race-error"
                                class="mt-1 w-full border-0 bg-transparent p-0 text-[44px] font-black tabular-nums tracking-[-0.045em] text-ink placeholder-ink-3/40 focus:ring-0"
                                data-onb-race-time
                                @input="bestForm.race_time = raceTimeInput($event)" @blur="raceTouched = true" />
                            <span id="onb-race-line" data-onb-race-line class="block text-[15px] font-bold text-ink-2">{{ raceLine }}</span>
                            <span class="block text-[13px] font-bold text-ink-3">aus diesem Jahr, gerne aus einem Rennen</span>
                        </label>
                        <p v-if="raceError" id="onb-race-error" data-onb-race-error role="alert" class="mt-1.5 px-5 text-[14px] font-bold text-danger">{{ raceError }}</p>
                        <button v-if="bestHint" type="button" class="onb-link mt-1.5" @click="takeHint">Meintest du {{ bestHint.label }}?</button>
                    </div>
                    <div ref="ageBox" class="scroll-mb-44 scroll-mt-24" data-onb-age>
                        <label class="flex items-center justify-between gap-3 rounded-[24px] bg-surface px-5 py-3.5"
                            :class="ageError ? 'ring-2 ring-danger' : ''">
                            <span class="min-w-0">
                                <span class="block text-[15px] font-bold text-ink">Dein Alter</span>
                                <span class="block text-[13px] font-bold text-ink-3">Pflicht, für die Pulszonen</span>
                            </span>
                            <input v-model="bestForm.age" type="text" inputmode="numeric" maxlength="2" placeholder="Jahre" aria-label="Dein Alter"
                                required aria-required="true" :aria-invalid="ageError ? 'true' : 'false'" aria-describedby="onb-age-error"
                                class="w-20 border-0 bg-transparent p-0 text-right text-[20px] font-black text-ink placeholder-ink-3/40 placeholder:text-[15px] placeholder:font-bold focus:ring-0" />
                        </label>
                        <p v-if="ageError" id="onb-age-error" data-onb-age-error role="alert" class="mt-1.5 px-5 text-[14px] font-bold text-danger">{{ ageError }}</p>
                    </div>
                    <button type="button" class="onb-link" :disabled="historyBusy" @click="pickHistory">Bisherige Läufe laden (FIT-Dateien, auch als ZIP)</button>
                    <p v-if="historyLine" aria-live="polite" class="px-1 text-[15px] font-bold text-ink-2">{{ historyLine }}</p>
                </template>

                <!-- ══ Coach ══ -->
                <template v-else-if="current === 'c-coach'">
                    <h1 class="onb-h1">Wer coacht dich?</h1>
                    <div class="grid grid-cols-3 gap-2.5" role="radiogroup" aria-label="Dein Coach">
                        <button v-if="activeCoach" type="button" role="radio" aria-checked="true"
                            class="col-span-3 flex -rotate-[1deg] items-center gap-3.5 rounded-[26px] p-4 text-left text-[#0B0B12] motion-reduce:rotate-0"
                            :class="coachTone(activeCoach).bg">
                            <CoachAvatar :coach="activeCoach" class="h-[76px] w-[76px] shrink-0 text-[22px]" />
                            <span class="min-w-0 flex-1">
                                <span class="block text-[11px] font-extrabold uppercase tracking-[0.08em]">{{ SPECIALTY[activeCoach.specialty] ?? activeCoach.specialty }}</span>
                                <span class="block text-[28px] font-black leading-[1.05] tracking-[-0.03em]">{{ activeCoach.name }}</span>
                                <span class="mt-0.5 block text-[14px] font-extrabold leading-snug">„{{ activeCoach.tagline }}“</span>
                            </span>
                        </button>
                        <button v-for="co in otherCoaches" :key="co.id" type="button" role="radio" aria-checked="false"
                            class="flex min-w-0 flex-col items-center gap-1.5 rounded-[22px] border-b-[5px] bg-surface p-3 text-center transition active:scale-[0.96] max-[359px]:px-1.5"
                            :class="coachTone(co).edge" @click="selectedCoachId = co.id">
                            <CoachAvatar :coach="co" class="h-12 w-12 text-[15px]" />
                            <span class="block max-w-full truncate text-[15px] font-black">{{ co.name }}</span>
                            <span class="block max-w-full text-[10px] font-extrabold uppercase leading-tight tracking-[0.04em] text-ink-3 hyphens-auto max-[359px]:tracking-normal" lang="de">{{ SPECIALTY[co.specialty] ?? co.specialty }}</span>
                        </button>
                    </div>
                    <div v-if="coachIntro" class="flex items-end gap-2.5">
                        <CoachAvatar v-if="activeCoach" :coach="activeCoach" class="h-9 w-9 shrink-0 text-[12px]" />
                        <p class="min-w-0 flex-1 rounded-[20px] rounded-bl-[6px] bg-surface px-4 py-3 text-[15px] font-semibold leading-[1.4] text-ink">
                            <span class="sr-only">{{ activeCoach?.name ?? 'Zone3' }}: </span>{{ coachIntro }}
                        </p>
                    </div>
                    <p v-if="coachNote" class="px-1 text-[13px] font-bold leading-snug text-ink-3">{{ coachNote }}</p>
                </template>

                <template v-else-if="current === 'c-ki'">
                    <h1 class="onb-h1">Ein Haken noch.</h1>
                    <div class="flex items-end gap-2.5">
                        <CoachAvatar v-if="activeCoach" :coach="activeCoach" class="h-9 w-9 shrink-0 text-[12px]" />
                        <p class="min-w-0 flex-1 rounded-[20px] rounded-bl-[6px] bg-surface px-4 py-3 text-[15px] font-bold leading-[1.4] text-ink">
                            <span class="sr-only">{{ activeCoach?.name ?? 'Zone3' }}: </span>Damit ich dir antworten kann, brauche ich dein Okay. Dann schreibe ich deinen Plan.
                        </p>
                    </div>
                    <AiConsentText only="text" class="rounded-[24px] bg-surface px-5 py-4" />
                </template>

                <p v-if="error" data-error role="alert" class="px-1 text-[15px] font-bold leading-snug text-danger">{{ error }}</p>
            </main>

            <div class="sticky bottom-0 -mx-5 bg-canvas px-5 pb-[max(env(safe-area-inset-bottom),16px)] pt-3">
                <!-- Der Haken steht über dem Knopf in der festen Leiste (Jan, 05.12.2026):
                     darunter lag er bei 320 px außerhalb des Bilds, und „Plan erstellen“
                     war grau, ohne dass man sah, warum. -->
                <AiConsentText v-if="current === 'c-ki'" v-model="aiConsent" only="check" tone="card" class="mb-3" data-onb-consent />
                <p v-if="foot.note" aria-live="polite" data-onb-note class="onb-reply mb-3 bg-sport-long">{{ foot.note }}</p>
                <p v-if="foot.tap" class="py-3 text-center text-[14px] font-bold text-ink-3">Antippen genügt, es geht von selbst weiter.</p>
                <template v-else-if="foot.label">
                    <button type="button" data-onb-next :disabled="foot.disabled || foot.busy"
                        :aria-describedby="foot.why ? 'onb-next-why' : undefined" :data-onb-dim="foot.dim ? '' : undefined"
                        class="flex h-14 w-full items-center justify-center rounded-full bg-accent text-[18px] font-black text-[#0B0B12] transition active:scale-[0.97] disabled:opacity-50"
                        :class="foot.dim ? 'opacity-50' : ''"
                        @click="foot.run">{{ foot.busy ? 'Einen Moment …' : foot.label }}</button>
                    <span v-if="foot.why" id="onb-next-why" class="sr-only" data-onb-next-why>{{ foot.why }}</span>
                    <button v-if="foot.link" type="button" class="mt-1 flex h-11 w-full items-center justify-center text-[16px] font-black text-accent active:opacity-60"
                        :disabled="foot.busy" @click="foot.linkRun">{{ foot.link }}</button>
                </template>
            </div>
        </div>

        <input ref="historyInput" type="file" multiple accept=".fit,.zip,application/zip,application/octet-stream,*/*" class="hidden" @change="uploadHistory" />
    </div>
</template>

<style>
[data-onb-one="start"] {
    --onb-photo: max(110px, min(44vh, 380px, calc(100vh - 440px)));
}
@supports (height: 100dvh) {
    [data-onb-one="start"] { --onb-photo: max(110px, min(44vh, 380px, calc(100dvh - 440px))); }
}
[data-onb-one="start"] .onb-one-photo { height: var(--onb-photo); }
[data-onb-one="start"] .onb-one-photo-img { height: calc(var(--onb-photo) + 140px); }

[data-onb-one] .onb-h1 {
    font-size: 38px;
    font-weight: 900;
    line-height: 0.98;
    letter-spacing: -0.045em;
    color: rgb(var(--z-ink));
    overflow-wrap: break-word;
}
@media (max-width: 359px) { [data-onb-one] .onb-h1 { font-size: 31px; } }
[data-onb-one] .onb-lead {
    display: flex;
    align-items: center;
    gap: 12px;
    font-size: 15px;
    font-weight: 600;
    line-height: 1.35;
    color: rgb(var(--z-ink-2));
}
[data-onb-one] .onb-lead > span { min-width: 0; flex: 1; }
[data-onb-one] .onb-reply {
    border-radius: 22px;
    padding: 14px 18px;
    font-size: 15px;
    font-weight: 800;
    line-height: 1.35;
    color: #0B0B12;
}
[data-onb-one] .onb-link {
    align-self: flex-start;
    padding: 0 4px;
    text-align: left;
    font-size: 16px;
    font-weight: 900;
    line-height: 1.3;
    color: rgb(var(--z-accent-text));
}
[data-onb-one] .onb-label {
    padding: 0 4px;
    font-size: 12px;
    font-weight: 900;
    text-transform: uppercase;
    letter-spacing: 0.1em;
    color: rgb(var(--z-ink-3));
}
[data-onb-one] .onb-chip {
    min-height: 44px;
    border-radius: 9999px;
    padding: 0 18px;
    font-size: 16px;
    font-weight: 900;
    transition: transform 150ms cubic-bezier(0.23, 1, 0.32, 1);
}
[data-onb-one] .onb-chip:active { transform: scale(0.96); }
[data-onb-one] .onb-step {
    display: flex;
    height: 56px;
    width: 56px;
    flex-shrink: 0;
    align-items: center;
    justify-content: center;
    border-radius: 9999px;
    background: rgb(var(--z-surface-2));
    font-size: 28px;
    font-weight: 900;
    color: rgb(var(--z-ink));
}
[data-onb-one] .onb-step:active { background: rgb(var(--z-surface-3)); }

/* Die Verbindungsbausteine aus dem Profil tragen eigene Zeilenränder. */
[data-onb-one] .onb-provider > * { background: transparent; }
</style>
