<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import WellbeingSheet from '@/Components/WellbeingSheet.vue';
import AppSheet from '@/Components/UI/AppSheet.vue';
import AppButton from '@/Components/UI/AppButton.vue';
import WatchButton from '@/Components/Native/WatchButton.vue';
import StarterChecklistCard from '@/Components/StarterChecklistCard.vue';
import NotificationChoice from '@/Components/Settings/NotificationChoice.vue';
import { Head, Link, usePage } from '@inertiajs/vue3';
import { useCoachChat } from '@/Composables/useCoachChat';
import { router } from '@inertiajs/vue3';
import { useBold } from '@/Composables/useBold';
import { useBelowLg } from '@/Composables/useBelowLg';
import BoldBodyCards from '@/Components/Today/Bold/BodyCards.vue';
import BoldWeekCard from '@/Components/Today/Bold/WeekCard.vue';
import BoldNextTiles from '@/Components/Today/Bold/NextTiles.vue';
import BoldLastCard from '@/Components/Today/Bold/LastCard.vue';
import { ref, watch, computed, onMounted, onBeforeUnmount } from 'vue';
import axios from 'axios';
import { useOffline } from '@/Composables/useOffline';
import { isIosApp, nativePlugin } from '@/Composables/useNativeApp';
import { reloadWidget } from '@/Composables/useWidget';
import UpcomingSessions from '@/Components/Plan/UpcomingSessions.vue';
import SessionDetailSheet from '@/Components/Plan/SessionDetailSheet.vue';
import WeekAvailabilitySheet from '@/Components/Plan/WeekAvailabilitySheet.vue';
import WeekPreviewAsk from '@/Components/Plan/WeekPreviewAsk.vue';
import WeekFeelRow from '@/Components/Plan/WeekFeelRow.vue';
import TodayHero from '@/Components/Today/TodayHero.vue';
import RideLiveCard from '@/Components/Ride/RideLiveCard.vue';
import BrickHero from '@/Components/Triathlon/BrickHero.vue';
import SnapSlider from '@/Components/UI/SnapSlider.vue';
import RaceCard from '@/Components/Today/RaceCard.vue';
import CoachLine from '@/Components/Today/CoachLine.vue';
import BodyRow from '@/Components/Today/BodyRow.vue';
import LastActivityCard from '@/Components/Today/LastActivityCard.vue';
import TodayFriends from '@/Components/Today/TodayFriends.vue';
import FriendsButton from '@/Components/Friends/FriendsButton.vue';
import UserAvatar from '@/Components/UserAvatar.vue';
import PersonalRecordMoment from '@/Components/Moments/PersonalRecordMoment.vue';
import WeekDoneMoment from '@/Components/Moments/WeekDoneMoment.vue';
import PointsMoment from '@/Components/Points/PointsMoment.vue';
import WeekShareSheet from '@/Components/Share/WeekShareSheet.vue';
import RaceDoneMoment from '@/Components/Moments/RaceDoneMoment.vue';
import WrappedTeaser from '@/Components/Wrapped/WrappedTeaser.vue';
import WrappedTile from '@/Components/Wrapped/WrappedTile.vue';
import MaintenanceBanner from '@/Components/Offline/MaintenanceBanner.vue';
import { activityHref } from '@/Composables/useActivityLink';
import AppCard from '@/Components/UI/AppCard.vue';
import EmptyState from '@/Components/UI/EmptyState.vue';
import SectionHeader from '@/Components/UI/SectionHeader.vue';
import PageHeader from '@/Components/UI/PageHeader.vue';
import { paceValue, sessionType, stepAmount, stepProfile, swimSummary } from '@/Composables/useSessionTypes';
import { fmtIf } from '@/Composables/useFormat';
import StepProfile from '@/Components/UI/StepProfile.vue';
import ZoneSpinner from '@/Components/Loader/ZoneSpinner.vue';
import CoachThinking from '@/Components/Loader/CoachThinking.vue';

// Schwimmen geht nur als eigenes Workout mit Abschnitten auf die Garmin-Uhr (Paket 4).
const swimOnWatch = (item) => !!swimSummary(item?.steps);


const props = defineProps({
    goalCheck:        { type: Object, default: null },
    starterChecklist: { type: Object, default: null },
    notifyOptions:    { type: Object, default: () => ({ vapidPublicKey: '', telegram: { available: false, linked: false } }) },
    syncResult: {
        type: String,
        default: null,
    },
    /**
     * „Heute“ als ein Objekt aus `App\Services\Today\TodayView`: Zustand
     * (`state`), der Aufmacher als fertige Folien (`hero`), „Als Nächstes“
     * (`next`) und die Woche (`week`, dieselbe Rechnung wie Coach-Satz,
     * Widget und Telegram). Hier wird nichts entschieden oder nachgerechnet,
     * nur gezeichnet.
     */
    today: { type: Object, required: true },
    /** Freunde (`FriendFeed::today()`), null solange nicht freigeschaltet. */
    friends: { type: Object, default: null },
    coachRecommendation: {
        type: Object,
        default: null,
    },
    // Einstellungsvorschlag aus einem Muster (Stufe 4): {id, question, reason}
    settingProposal: { type: Object, default: null },
    raceCard: { type: Object, default: null },
    coachLine: { type: String, default: null },
    /** Die letzten fünf Einheiten für den Slider unter „Zuletzt“. */
    lastActivities: { type: Array, default: () => [] },
    hasWellbeingToday: {
        type: Boolean,
        default: false,
    },
    unratedSessions: {
        type: Array,
        default: () => [],
    },
    /** Der Wochenrückblick, nur von Sonntagabend bis Montagabend: { content, week_start }. */
    weeklyReview: {
        type: Object,
        default: null,
    },
    // Neue Bestzeit als Vollbild — siehe PersonalRecordMoment.
    // „Woche geschafft“ und „Rennen gelaufen“ — siehe MomentService.
    weekDone: { type: Object, default: null },
    pointsCard: { type: Object, default: null },
    raceRun:  { type: Object, default: null },
    wrappedTeaser: { type: Object, default: null },
    wrappedTile: { type: Object, default: null },
    personalRecord: {
        type: Object,
        default: null,
    },
    coachPrMessage: {
        type: String,
        default: null,
    },
    aiUsage: {
        type: Object,
        default: () => ({ used: 0, limit: 20 }),
    },
    returnToRun: {
        type: Object,
        default: null,
    },
    /**
     * Die Körperwerte von heute aus `AthleteInsights::body()`:
     * { readiness, wellbeing, metrics }. Form, Locker/Hart, Tempo und der
     * Verlauf der Erholung stehen seit 04.12.2026 in der Statistik.
     */
    body: { type: Object, default: () => ({ readiness: null, wellbeing: null, metrics: null }) },
    // Sonntag und Montag: passt die kommende Woche zum Raster im Profil?
    weekCheck: {
        type: Object,
        default: null,
    },
});

// PR banner dismissed state (local — dismissal is persisted server-side)
const prDismissed = ref(false);

// Immer nur ein Moment: Bestzeit, dann Rennen, dann Woche, zuletzt der
// Jahresrückblick (ab 20.12. und im Januar, einmal je Jahr).
const raceSeen = ref(false);
const weekSeen = ref(false);
const showPr   = computed(() => props.personalRecord && !prDismissed.value);
const showRace = computed(() => !showPr.value && props.raceRun && !raceSeen.value);
const showWeek = computed(() => !showPr.value && !showRace.value && props.weekDone && !weekSeen.value);
const wrappedSeen = ref(false);
const showWrapped = computed(() => !showPr.value && !showRace.value && !showWeek.value && props.wrappedTeaser && !wrappedSeen.value);
// Nach „Später“ steht der Rückblick als kleine Kachel da, bis er geöffnet ist.
// Punkte nach einer Einheit (Paket P1, nur Vorschau): nach allen anderen Momenten.
const pointsSeen = ref(false);
const showPoints = computed(() => !showPr.value && !showRace.value && !showWeek.value && !showWrapped.value && props.pointsCard && !pointsSeen.value);
function closePoints() {
    pointsSeen.value = true;
    axios.post(route('points.seen'), { session_id: props.pointsCard.session_id }).catch(() => {});
}
const wrappedTileYear = computed(() => props.wrappedTile?.year ?? (wrappedSeen.value ? props.wrappedTeaser?.year : null) ?? null);
function closeRace() {
    raceSeen.value = true;
    axios.post(route('moments.seen'), { kind: 'race', event_id: props.raceRun.event_id });
}
function closeWeek() {
    weekSeen.value = true;
    axios.post(route('moments.seen'), { kind: 'week', week_start: props.weekDone.week_start })
        .then(({ data }) => { if (data?.ask_review) askForReview(); })
        .catch(() => {});
}

// Apples Bewertungsdialog nach der ersten geschafften Woche, einmal je Konto.
// Nur in der iOS-App mit dem Plugin; ob der Dialog erscheint, entscheidet iOS.
function askForReview() {
    const review = isIosApp() ? nativePlugin('StoreReview') : null;
    if (!review) return;
    setTimeout(() => {
        review.requestReview()
            .then(() => axios.post(route('review.prompted')))
            .catch(() => {});
    }, 800);
}

async function dismissPr() {
    prDismissed.value = true;
    await axios.post(route('coach.pr.dismiss'));
}

// Return-to-run card dismissed state (local — dismissal is persisted server-side)
const returnToRunDismissed = ref(false);

async function dismissReturnToRun() {
    returnToRunDismissed.value = true;
    await axios.post(route('return-to-run.dismiss'));
}

const page  = usePage();
const coach = computed(() => page.props.coach ?? null);
const flash = page.props?.flash || {};

/**
 * Der Vorschlag des Coaches zur heutigen Einheit.
 *
 * Vorher hat der Wellbeing-Job die Einheit direkt umgeschrieben. Wer sich
 * auf ein Schwellentraining eingestellt hatte und zwanzig lockere Minuten
 * vorfand, erlebte seinen Plan als etwas, das ihm zustösst. Jetzt steht
 * hier ein Vorschlag, und die Entscheidung gehört dem Athleten.
 */

/**
 * Einheit tauschen — gegen ein geteiltes Workout.
 *
 * Gemeldet: „Ich hatte 30 Min Zone2 auf dem Plan, ich habe aber Bock auf
 * Intervalle." Der Plan sagt, was sinnvoll ist; die Tagesform sagt manchmal
 * etwas anderes, und darauf gab es bisher nur die Antwort „machen oder
 * lassen".
 *
 * Die Workouts kommen von Athleten, die sie freigegeben haben. Geteilt wird
 * die Struktur — die Paces rechnet der Server aus der Schwellenpace DIESES
 * Läufers.
 */
const swapOpen    = ref(false);
const swapLoading = ref(false);
const swapBusy    = ref(null);
const swapGroups  = ref({});
const swapTypes   = ref({});
const swapHasPaces = ref(true);
const swapCategory = ref(null);
// „Meine Workouts“ | „Geteilt“ (Jan, 08.12.2026): eigene zuerst, wenn es welche gibt.
const swapMine     = ref({});
const swapSharedGroups = ref({});
const swapSource   = ref('mine');

function setSwapSource(src) {
    swapSource.value   = src;
    swapGroups.value   = src === 'mine' ? swapMine.value : swapSharedGroups.value;
    swapCategory.value = Object.keys(swapGroups.value)[0] ?? null;
}

async function openSwap() {
    swapOpen.value = true;
    swapDetail.value = null;
    reportedName.value = null;

    swapLoading.value = true;
    try {
        // Mit der Einheit: Rad ersetzt nur einen lockeren Lauf, sonst fehlt es in der Liste.
        const { data } = await axios.get(route('workouts.shared'), { params: { session: mainSlide.value?.id } });
        // Ein leeres PHP-Array kommt als [] an, nicht als {}.
        swapSharedGroups.value = Array.isArray(data.workouts) ? {} : (data.workouts ?? {});
        swapMine.value         = Array.isArray(data.mine) ? {} : (data.mine ?? {});
        swapTypes.value        = data.types ?? {};
        swapHasPaces.value     = data.has_paces;
        setSwapSource(Object.keys(swapMine.value).length ? 'mine' : 'shared');
    } finally {
        swapLoading.value = false;
    }
}

/**
 * Erst ansehen, dann entscheiden.
 *
 * Gemeldet: „Ich kann mir die Workout-Struktur nicht angucken und ob in
 * der Beschreibung noch etwas steht." Eine Einheit zu übernehmen, ohne zu
 * wissen, was drinsteht, ist ein Blindkauf — und sie steht danach im Plan.
 */
const swapDetail = ref(null);

// Melden (App Store 1.2): danach verschwindet das Workout aus der eigenen
// Auswahl, die Admins entscheiden über die Freigabe.
const reportOpen   = ref(false);
const reportReason = ref('');
const reportBusy   = ref(false);
const reportedName = ref(null);

watch(swapDetail, () => { reportOpen.value = false; reportReason.value = ''; });

async function reportWorkout(workout) {
    if (reportBusy.value) return;
    reportBusy.value = true;
    try {
        await axios.post(route('workouts.report', workout.id), { reason: reportReason.value || null });
        const groups = swapSharedGroups.value;
        for (const type of Object.keys(groups)) {
            groups[type] = groups[type].filter((w) => w.id !== workout.id);
            if (!groups[type].length) delete groups[type];
        }
        if (swapSource.value === 'shared') setSwapSource('shared');
        reportedName.value = workout.name;
        swapDetail.value = null;
    } finally {
        reportBusy.value = false;
    }
}

function applyWorkout(workout) {
    const session = mainSlide.value;
    if (!session?.swap || swapBusy.value) return;

    swapBusy.value = workout.id;
    router.post(route('workouts.apply-to-session', [session.id, workout.id]), {}, {
        preserveScroll: true,
        onSuccess: () => { swapOpen.value = false; swapDetail.value = null; },
        onFinish:  () => { swapBusy.value = null; },
    });
}

/**
 * Ein Abschnitt in einer Zeile: „1000 m · 4:10 /km · Zone 5".
 *
 * Die Ansage zuerst — Strecke, wenn das Workout eine vorgibt, sonst Zeit.
 * Bei einem Streckenabschnitt steht die geschaetzte Dauer dahinter in
 * Klammern, damit man die Einheit trotzdem einordnen kann.
 */
function stepLine(step) {
    // Schwimmen: Meter, Lage und Art, Tempo je 100 m.
    if (step.swim) {
        return [stepAmount(step), step.detail, step.pace_100m ? `${step.pace_100m} /100 m` : null].filter(Boolean).join(' · ');
    }
    const byDistance = Number(step.distance_m ?? 0) > 0;

    return [
        stepAmount(step),
        byDistance && step.duration_min ? `ca. ${step.duration_min} min` : null,
        step.pace_target ? `${step.pace_target} /km` : null,
        powerText(step),
        step.zone && step.power_low == null ? `Zone ${step.zone}` : null,
    ].filter(Boolean).join(' · ');
}

/** Rad: „88–93 % FTP · 220–232 W" (Watt nur mit FTP im Profil). */
function powerText(step) {
    if (step.power_low == null) return null;
    const lo = Math.round(step.power_low * 100), hi = Math.round((step.power_high ?? step.power_low) * 100);
    if (!step.watts && step.hr_low) return step.hr_low === step.hr_high ? `Puls ${step.hr_low}` : `Puls ${step.hr_low}–${step.hr_high}`;
    return [lo === hi ? `${lo} % FTP` : `${lo}–${hi} % FTP`, step.watts || null].filter(Boolean).join(' · ');
}

const stepTone = {
    warmup:   'bg-info-soft text-info-ink',
    work:     'bg-accent-soft text-accent-ink',
    rest:     'bg-surface-2 text-ink-3',
    cooldown: 'bg-success-soft text-success-ink',
};

const stepLabel = { warmup: 'Aufwärmen', work: 'Belastung', rest: 'Pause', cooldown: 'Auslaufen' };

/** „48 min · 9,4 km · 4:22 /km" — nur was gerechnet werden konnte. */
function workoutSummary(w) {
    const strength = Array.isArray(w.exercises);
    return [
        w.duration_min ? `${strength ? '~' : ''}${w.duration_min} min` : null,
        strength && w.exercises.length ? `${w.exercises.length} ${w.exercises.length === 1 ? 'Übung' : 'Übungen'}` : null,
        w.distance_m && !w.distance_km ? `${Number(w.distance_m).toLocaleString('de-DE')} m` : null,
        w.distance_km ? `${w.distance_km} km` : null,
        w.pace_target ? `${w.pace_target} /km` : null,
        w.pace_100m ? `${w.pace_100m} /100 m` : null,
        w.if ? `IF ${fmtIf(w.if)}` : null,
        w.tss ? `${w.tss} TSS` : null,
    ].filter(Boolean).join(' · ');
}

const recommendationBusy = ref(false);

const proposalBusy = ref(false);
function decideProposal(action) {
    if (!props.settingProposal || proposalBusy.value) return;
    proposalBusy.value = true;
    router.post(route(`setting-proposals.${action}`, props.settingProposal.id), {}, {
        preserveScroll: true,
        onFinish: () => { proposalBusy.value = false; },
    });
}

function decideRecommendation(action) {
    if (!props.coachRecommendation || recommendationBusy.value) return;

    recommendationBusy.value = true;
    router.post(route(`recommendations.${action}`, props.coachRecommendation.id), {}, {
        preserveScroll: true,
        onFinish: () => { recommendationBusy.value = false; },
    });
}

/** Nur die Grössen zeigen, die sich wirklich unterscheiden. */
const recommendationChanges = computed(() => {
    const r = props.coachRecommendation;
    if (!r) return [];

    const labels = {
        type: 'Art', title: 'Einheit', distance_km: 'Distanz',
        duration_min: 'Dauer', pace_target: 'Pace', zone: 'Zone', intensity: 'Intensität',
    };

    return Object.keys(labels)
        .filter((k) => String(r.before?.[k] ?? '') !== String(r.after?.[k] ?? ''))
        .map((k) => ({ label: labels[k], from: r.before?.[k] ?? '—', to: r.after?.[k] ?? '—' }));
});

/** Die Kennzahlen aus `recommendationChanges` — Art und Titel stehen schon in der Zeile darüber. */
// Vorher/neu als Höhenprofil auf demselben Maßstab (Mockup 25.11.2026):
// die kürzere Einheit endet früher, man sieht, was wegfällt.
const recommendationProfiles = computed(() => {
    const r = props.coachRecommendation;
    if (!r) return null;
    const before = stepProfile(r.before_steps);
    const after = stepProfile(r.after_steps);
    if (!before.length && !after.length) return null;
    const sum = (p) => p.reduce((t, s) => t + (Number(s.flex) || 0), 0);
    return { before, after, total: Math.max(sum(before), sum(after)) };
});

const recommendationNumbers = computed(() => {
    const units = { Distanz: 'km', Dauer: 'min', Pace: '/km' };
    const fmt = (label, v) => (v === '—' || v == null ? '—'
        : label === 'Pace' ? paceValue(v) ?? '—'
        : String(v).replace('.', ','));

    // Wie die Story-Karte: neuer Wert groß, der alte klein durchgestrichen
    // am Label. Höchstens drei Spalten — mehr passen auf 390 Pixel nicht.
    return recommendationChanges.value
        .filter((c) => ['Distanz', 'Dauer', 'Pace', 'Zone'].includes(c.label))
        .slice(0, 3)
        .map((c) => ({
            label: c.label,
            from:  fmt(c.label, c.from),
            to:    fmt(c.label, c.to),
            unit:  units[c.label] ?? null,
        }));
});

// Flash-Meldungen blenden sich nach ein paar Sekunden selbst aus.
const showFlash = ref(true);

function resetFlash() {
    showFlash.value = true;
    setTimeout(() => { showFlash.value = false; }, 4500);
}

watch(
    () => page.props.flash,
    () => {
        if (flash.success || flash.error) resetFlash();
    },
    { immediate: true }
);


// ── Inline-Rating (Noch zu bewerten) ─────────────────────────────────────────
const ratedIds       = ref(new Set());
const ratingOpenId   = ref(null);
const ratingStars    = ref(0);
const ratingEffort   = ref(0);
const ratingNotes    = ref('');
const ratingSavingId = ref(null);

const pendingRatingSessions = computed(() =>
    props.unratedSessions.filter(s => !ratedIds.value.has(s.id))
);

function openRating(session) {
    ratingOpenId.value = session.id;
    ratingStars.value  = 0;
    ratingEffort.value = 0;
    ratingNotes.value  = '';
}

async function submitRating(sessionId) {
    ratingSavingId.value = sessionId;
    try {
        // Ohne Netz bleibt die Bewertung auf dem Gerät (28.12.2026).
        const res = await useOffline().submit({
            kind: 'rate', method: 'patch', url: route('training-sessions.rate', sessionId),
            label: '„Wie lief’s?“', sub: props.unratedSessions.find((s) => s.id === sessionId)?.title ?? null, dedupe: `rate:${sessionId}`,
            data: {
                rating:           ratingStars.value  || null,
                effort_perceived: ratingEffort.value || null,
                feeling_notes:    ratingNotes.value  || null,
            },
        });
        ratedIds.value = new Set([...ratedIds.value, sessionId]);
        ratingOpenId.value = null;
        if (res.queued) useOffline().say('Bewertung gespeichert', 'Wird übertragen, sobald du Netz hast.');
        else router.reload({ only: ['unratedSessions'] });
    } finally {
        ratingSavingId.value = null;
    }
}
// „Nicht bewerten“ (09.11.2026): einzeln oder alle offenen auf einmal.
async function skipRating(ids) {
    ratedIds.value = new Set([...ratedIds.value, ...ids]);
    if (ids.includes(ratingOpenId.value)) ratingOpenId.value = null;
    await axios.patch(route('training-sessions.skip-rating'), { ids });
    router.reload({ only: ['unratedSessions'] });
}
const showWellbeingModal = ref(false);
const wellbeingEnteredToday = ref(props.hasWellbeingToday);
const wellbeingToast = ref(null);
let wellbeingToastTimer = null;

function showWellbeingToast(toast, ms = 5000) {
    wellbeingToast.value = toast;
    clearTimeout(wellbeingToastTimer);
    wellbeingToastTimer = ms ? setTimeout(() => { wellbeingToast.value = null; }, ms) : null;
}

// Die Prüfung der heutigen Einheit läuft im Hintergrund. Heute sagte bis
// 04.12.2026 „passt an …“ und dann nichts mehr, auch wenn alles blieb (Jan):
// jetzt fragt die Seite den Ausgang ab und sagt ihn.
let wellbeingCheckTimer = null;
function watchWellbeingCheck(checkId, startedAt = Date.now()) {
    clearTimeout(wellbeingCheckTimer);
    wellbeingCheckTimer = setTimeout(async () => {
        let status = null;
        try {
            status = (await axios.get(route('wellbeing.check', checkId))).data?.status ?? null;
        } catch { /* nächster Versuch */ }
        const name = coach.value ? coach.value.name : 'Dein Coach';
        if (status === 'changed') {
            router.reload({ only: ['coachRecommendation'] });
            showWellbeingToast({ type: 'success', message: `${name} schlägt dir eine Änderung vor. Du entscheidest.` });
        } else if (status === 'unchanged') {
            showWellbeingToast({ type: 'success', message: 'Passt so: deine Einheit bleibt, wie sie ist.' });
        } else if (status === 'failed' || Date.now() - startedAt > 90000) {
            showWellbeingToast({ type: 'success', message: 'Tagesform gespeichert. Deine Einheit bleibt, wie sie ist.' });
        } else {
            watchWellbeingCheck(checkId, startedAt);
        }
    }, 2000);
}
onBeforeUnmount(() => clearTimeout(wellbeingCheckTimer));

function onWellbeingSaved(data) {
    showWellbeingModal.value = false;
    wellbeingEnteredToday.value = true;
    // Ohne Netz: liegt auf dem Gerät, der Rest kommt beim Übertragen (28.12.2026).
    if (data?.queued) return;
    // Kacheln und Readiness zeigen die neuen Werte; ein Vorschlag zu den
    // alten Werten ist beim Speichern verfallen.
    router.reload({ only: ['body', 'coachRecommendation'] });
    if (data?.plan_adjusted) {
        showWellbeingToast({
            type: 'ai',
            message: (coach.value ? coach.value.name : 'Dein Coach') + ' prüft deine heutige Einheit…',
        }, data?.check_id ? 0 : 5000);
        if (data?.check_id) watchWellbeingCheck(data.check_id);
    } else {
        showWellbeingToast({
            type: 'success',
            message: data?.message ?? 'Tagesform gespeichert!',
        });
    }

    // Immediately fetch the recommendation now that wellbeing is available
    getTodayRecommendation();
}

const trainingRecommendation = ref(null); // structured object { type, title, description, distance_km, ... }
const recommendationLoading = ref(false);
const recommendationError = ref(null);
const showRecommendation = ref(false);
const recommendationHint = ref(null);
// Heute bewusst leer: die eingeplante Einheit ohne Plan wurde gelöscht oder
// ausgelassen. Ein Vorschlag kommt nur auf Wunsch (Jan, 28.11.2026).
const recommendationCleared = ref(false);
const restoringRecommendation = ref(false);
async function restoreRecommendation() {
    restoringRecommendation.value = true;
    try {
        await axios.post(route('ai.recommendation.restore'));
        await getTodayRecommendation();
        reloadWidget();
    } finally {
        restoringRecommendation.value = false;
    }
}
const adjustingDirection = ref(null); // 'harder' | 'softer' | null
const acceptingRecommendation = ref(false);

// ── Begrüßung ────────────────────────────────────────────────────────────────
const firstName = computed(() => (page.props.auth?.user?.name ?? '').split(' ')[0] || 'Athlet');

const todayLabel = computed(() =>
    new Date().toLocaleDateString('de-DE', { weekday: 'long', day: 'numeric', month: 'long' })
);

/** Datumszeile über „Heute", mit dem Wetter am Trainingsort, sobald es da ist. */
const headerLine = computed(() => {
    const w = weather.value;
    if (!w || w.temp_c == null) return todayLabel.value;

    return `${todayLabel.value} · ${Math.round(w.temp_c)}° ${w.description ?? ''}`.trim();
});

// ── Kennzahl-Kacheln ganz oben ───────────────────────────────────────────────
const checkinDone = computed(() => wellbeingEnteredToday.value);




// ── Wochenstreifen ───────────────────────────────────────────────────────────
/** Sieben Tage ab Montag mit Kilometern und Trainings-Flag. */
/**
 * Sportart-Filter fuer den Wochenblock.
 *
 * Das Dashboard bekommt alle Aktivitaeten aus Strava und rechnete sie
 * zusammen, als waeren es Laeufe: eine 40-km-Radfahrt landete in den
 * Wochenkilometern und faerbte den Tagesbalken, waehrend die Pace daneben
 * nur aus Laeufen kam. Jetzt zaehlt alles mit — aber sichtbar, und
 * umschaltbar.
 */
const { open: openChat, isOpen: chatOpen } = useCoachChat();

// Einsteiger-Checkliste: Punkte ohne eigene Seite öffnen hier etwas.
const notifySheet = ref(false);
function starterAction(action) {
    if (action === 'chat') openChat();
    else if (action === 'tagesform') showWellbeingModal.value = true;
    else if (action === 'notify') notifySheet.value = true;
}
function refreshStarter() {
    if (props.starterChecklist) router.reload({ only: ['starterChecklist', 'notifyOptions'] });
}
// Nach dem ersten „Hallo“ im Chat steht der Haken beim Schliessen.
watch(chatOpen, (open) => { if (!open) refreshStarter(); });

/**
 * Die wöchentliche Zielprüfung.
 *
 * Ein Trainingsplan steht auf der Annahme, dass das Ziel erreichbar ist —
 * und die hat bisher niemand nachgerechnet. Die Karte fragt nur, wenn es
 * etwas zu entscheiden gibt; alles Übrige entscheidet der Server.
 */
const goalBusy      = ref(false);
const goalAnswered  = ref(false);
const goalEditing   = ref(false);
// Vorbelegt mit dem Vorschlag, sonst mit dem heutigen Ziel — „0 : 0“ war
// ein Feld, das man erst leeren musste.
const goalHours     = ref(props.goalCheck?.suggested_hours ?? props.goalCheck?.target_hours ?? 0);
const goalMinutes   = ref(props.goalCheck?.suggested_minutes ?? props.goalCheck?.target_minutes ?? 0);

/** Die Knöpfe der Karte: `edit` öffnet die Eingabe, `confirm` lässt das Ziel stehen. */
function goalAct(action) {
    if (action === 'edit') {
        goalEditing.value = true;
    } else {
        goalConfirm();
    }
}

async function goalConfirm() {
    goalBusy.value = true;
    try {
        await axios.post('/api/goal-check/confirm');
        goalAnswered.value = true;
    } finally {
        goalBusy.value = false;
    }
}

async function goalAdjust() {
    goalBusy.value = true;
    try {
        await axios.post('/api/goal-check/adjust', {
            hours: Number(goalHours.value), minutes: Number(goalMinutes.value),
        });
        goalAnswered.value = true;
        // Der Plan rechnet im Hintergrund neu; die Seite holt sich den
        // neuen Stand, sobald der Job durch ist.
        setTimeout(() => router.reload({ preserveScroll: true }), 1500);
    } finally {
        goalBusy.value = false;
    }
}

/**
 * „Erklär mir das" — die Frage wandert in den Chat, wo man sie besprechen
 * kann. Die Karte bleibt: Nachfragen ist keine Entscheidung, und sie steht
 * beim nächsten Laden wieder da, bis eine gefallen ist.
 */
async function goalDiscuss() {
    goalBusy.value = true;
    try {
        await axios.post('/api/goal-check/discuss');
        const g = props.goalCheck ?? {};
        // Die Frage passt zum Urteil der Karte. Vorher fragte sie immer
        // „Warum passt meine Zielzeit nicht mehr?“, auch wenn die Karte
        // gerade gesagt hatte, das Tempo passe.
        const question = {
            too_ambitious:     `Warum ist meine Zielzeit ${g.target} für ${g.event_name} zu ehrgeizig?`,
            too_conservative:  `Warum traust du mir für ${g.event_name} mehr zu als ${g.target}?`,
            pace_ok_base_thin: `Mein Tempo passt für ${g.event_name}, aber die Ausdauer wird knapp. Was heißt das für mein Ziel ${g.target}?`,
            base_building:     `Mein Tempo passt für ${g.event_name}. Wie baut der Plan die Ausdauer für ${g.target} auf?`,
        }[g.kind] ?? `Wie realistisch ist meine Zielzeit ${g.target} für ${g.event_name}?`;
        openChat(question);
    } finally {
        goalBusy.value = false;
    }
}

/** Eine Zahl auf deutsch: 10,5 statt 10.5, 1.160 statt 1160. */
const fmtNum = (v, digits = 1) => Number(v || 0).toLocaleString('de-DE', { maximumFractionDigits: digits });

/** Die Einheiten der Woche (ohne ausgelassene — die lässt der Server schon weg). */
const weekItems = computed(() => (props.today.week?.days ?? []).flatMap((d) => d.items));

/**
 * Eine Woche, in der nichts steht und nichts gelaufen wurde (neues Konto
 * ohne Ziel), ist kein Block: sieben leere Säulen und „0 km“ sagen nichts.
 * Mit Rennen bleibt die Karte, weil dessen Zeile am Telefon in ihr steht.
 */
const weekHasContent = computed(() => weekItems.value.length > 0
    || (props.today.week?.run_km ?? 0) > 0
    || !!props.today.week?.pause
    || !!props.raceCard);

/**
 * Je Tag Farbe und Zustand, wie der Server sie festlegt (`TrainingWeek`):
 * done = erledigt oder gelaufen, today = heute offen, open = kommt noch,
 * rest = Ruhetag, empty = nichts, pause = Tag der Trainingspause.
 */
const weekDots = computed(() => {
    const labels = ['Mo', 'Di', 'Mi', 'Do', 'Fr', 'Sa', 'So'];
    const todayIso = new Date().toLocaleDateString('sv-SE');

    return (props.today.week?.days ?? []).map((d, i) => {
        const p = d.main;
        const isRest = p?.type === 'rest';
        const plannedKm = p && !isRest ? (p.planned_km || p.distance_km) : null;

        return {
            key: d.date,
            date: d.date,
            label: labels[i],
            isToday: d.date === todayIso,
            dot: p ? sessionType(p.type, p.sport_type).dot : (d.run_km > 0 ? 'bg-accent' : null),
            plain: p ? sessionType(p.type, p.sport_type).plain : 'text-accent',
            rest: isRest,
            state: d.state,
            runKm: d.run_km,
            km: d.run_km > 0 ? fmtNum(d.run_km) : (plannedKm ? fmtNum(plannedKm) : null),
        };
    });
});

// ── „Mehr Leben“ (Mockup vom 10.11.2026) ─────────────────────────────────
/**
 * Was oben im Foto steht, entscheidet der Server (`TodayView`): die
 * Trainingspause, die Einheit von heute, sonst die nächste — als fertige
 * Folien in Anzeige-Reihenfolge, mit Abzeichen und Ziel für „Details“.
 *
 * Nur der Tagesvorschlag kommt aus dem Browser (eigener Abruf, damit der
 * Seitenaufbau nie auf ein Modell wartet). Er steht oben, solange der Server
 * keinen Aufmacher hat; dahinter, was heute sonst schon gelaufen ist.
 */
const proposal = computed(() => (!props.today.hero && showRecommendation.value && trainingRecommendation.value) || null);
const heroSlides = computed(() => {
    if (props.today.hero) return props.today.hero.slides;
    if (!proposal.value) return [];
    const done = props.today.more ?? [];
    // Ein Ruhetag als Vorschlag fällt weg, sobald heute schon etwas gelaufen ist.
    if (proposal.value.type === 'rest' && done.length) return done;

    return [{
        ...proposal.value,
        key: 'proposal', main: true, proposal: true,
        badge: coach.value ? `Vorschlag von ${coach.value.name}` : 'Vorschlag',
    }, ...done];
});
const hasHero = computed(() => heroSlides.value.length > 0);

/**
 * Der Körper-Block fragt nach der Tagesform — aber nicht doppelt. Solange es
 * keine Werte zu zeigen gibt, schweigt er, wenn der nächste Schritt der
 * Einsteiger-Checkliste genau diese Frage ist oder wenn (ohne Planeinheit)
 * der Tagesvorschlag darauf wartet: dort steht die Frage dann, wo die
 * Antwort etwas auslöst.
 */
const showBody = computed(() => {
    const b = props.body ?? {};
    if (b.metrics?.latest || b.wellbeing || b.readiness) return true;
    if (props.starterChecklist?.items?.find((i) => !i.done && !i.optional)?.key === 'wellbeing') return false;
    return hasHero.value || props.today.state === 'plan';
});

/**
 * Der Coach-Block: ein Satz aus den Daten (`TodayExtras`). Von Sonntagabend
 * bis Montagabend hängt der Wochenrückblick daran; gibt es gerade keinen
 * Satz, kündigt der Block den Rückblick an.
 */
const showWeeklyReview = ref(false);
const coachText = computed(() => props.coachLine ?? (props.weeklyReview ? 'Dein Rückblick auf die Woche ist da.' : null));
const weeklyReviewRange = computed(() => {
    if (!props.weeklyReview) return null;
    const from = new Date(props.weeklyReview.week_start + 'T12:00:00');
    const to = new Date(from); to.setDate(from.getDate() + 6);
    const f = (d) => d.toLocaleDateString('de-DE', { day: 'numeric', month: 'long' });
    return `${f(from)} bis ${f(to)}`;
});
/** Die Folie mit den Knöpfen (vom Server), oder null. */
const mainSlide = computed(() => props.today.hero?.slides.find((s) => s.main) ?? null);
/**
 * Eine offene Einheit ohne Plan hat keine Planseite: „Details“ öffnet das
 * eigene Sheet (Mockup „Zone3 Details auf Heute“, Jan 28.11.2026).
 */
const detailSessionId = ref(null);
function sessionChanged() {
    // Nach Löschen oder Auslassen weiß erst der Server, ob Heute leer bleibt.
    router.reload({ preserveScroll: true, onFinish: () => getTodayRecommendation() });
    reloadWidget();
}
/** Datumszeile im Foto: „Dienstag, 10. Nov. · 8°“ (Mockup „Zone3 mutig“). */
const heroDateLine = computed(() => {
    const d = new Date().toLocaleDateString('de-DE', { weekday: 'long', day: 'numeric', month: 'short' });
    const t = weather.value?.temp_c;
    return t == null ? d : `${d} · ${Math.round(t)}°`;
});
const greeting = computed(() => {
    const h = new Date().getHours();
    const part = h < 11 ? 'Guten Morgen' : h < 18 ? 'Hallo' : 'Guten Abend';
    return `${part}, ${firstName.value}`;
});
const heroContext = computed(() => {
    const r = props.raceCard;
    const p = r?.progress;
    if (!p || p.starts_in > 0) return null;
    return r.open ? `Block ${r.block} · Woche ${p.week} von ${p.weeks}` : `Woche ${p.week} von ${p.weeks} · ${p.phase}`;
});

/** Säulenhöhe je Tag: geplante Minuten (ohne Ruhetag), sonst gelaufene Kilometer. */
const weekColumns = computed(() => {
    const minutes = new Map();
    weekItems.value.forEach((p) => {
        if (p.type === 'rest') return;
        // Ein fester Termin ohne Zahlen bekommt dieselbe Mindesthöhe wie auf der Planseite.
        minutes.set(p.date, (minutes.get(p.date) ?? 0) + (p.duration_min || (p.distance_km ? p.distance_km * 6 : 20)));
    });
    const days = weekDots.value.map((d) => {
        const km = d.runKm ?? 0;
        // Vor dem Planstart: heute steht der Vorschlag des Coaches als
        // blasse Säule da, sonst wäre die Woche leer, obwohl etwas ansteht.
        if (d.isToday && !minutes.has(d.date) && km <= 0 && proposal.value && proposal.value.type !== 'rest') {
            const s = proposal.value;
            return { ...d, dot: sessionType(s.type, s.sport_type).dot, plain: sessionType(s.type, s.sport_type).plain, state: 'today', size: s.duration_min || (s.distance_km ? s.distance_km * 6 : 0) };
        }
        return { ...d, size: minutes.get(d.date) ?? (km > 0 ? km * 6 : 0) };
    });
    const max = Math.max(1, ...days.map(d => d.size));
    // Ein Pausentag ist gestreift und etwas höher als ein leerer Tag: man
    // soll die Pause sehen, kein Versäumnis.
    return days.map(d => ({ ...d, height: d.state === 'pause' ? 24 : d.size > 0 ? Math.max(14, Math.round(d.size / max * 100)) : 10 }));
});

/** Legende: nur die Farben, die diese Woche vorkommen. */
const weekLegend = computed(() => {
    const seen = new Map();
    weekItems.value.forEach((p) => {
        if (p.type === 'rest') return;
        const meta = sessionType(p.type, p.sport_type);
        if (!seen.has(meta.dot)) seen.set(meta.dot, { dot: meta.dot, label: meta.label });
    });
    return [...seen.values()];
});

/** Ring um die Säule von heute in derselben Farbe — ausgeschrieben, damit Tailwind die Klassen findet. */
const TODAY_RING = {
    'bg-sport-easy': 'ring-sport-easy', 'bg-sport-long': 'ring-sport-long', 'bg-sport-tempo': 'ring-sport-tempo',
    'bg-sport-interval': 'ring-sport-interval', 'bg-sport-race': 'ring-sport-race', 'bg-sport-bike': 'ring-sport-bike',
    'bg-sport-swim': 'ring-sport-swim', 'bg-sport-strength': 'ring-sport-strength',
    'bg-accent': 'ring-accent', 'bg-ink-3': 'ring-ink-3',
};

/**
 * Gelaufen gegen geplant, vom Server (`TrainingWeek`), wie Coach-Satz und
 * Widget — in jedem Zustand. Vor dem Planstart und ohne Plan rechnete hier
 * bis 04.12.2026 der Browser alle Sportarten der letzten Aktivitäten
 * zusammen: Rad und Schwimmen standen als Laufkilometer da.
 */
/**
 * Vorschau (Jan, 23.12.2026): der untere Teil von Heute im mutigen Design,
 * nur am Telefon, für Konten mit Vorschau und ab dem großen Update für alle (`useBold()`). Der alte
 * Stand bleibt daneben stehen, bis Jan abnimmt.
 */
const newLook = useBold();
// Desktop in voller Breite (Boards „Desktop · Heute“ und „iPad quer“), mit `useBold()`.
const belowLg = useBelowLg();
const desk = computed(() => newLook.value && !belowLg.value);
const isBrickHero = (item) => item.sport_type === 'Brick' && item.status !== 'completed';
const boldHead = computed(() => (newLook.value ? 'max-lg:text-[22px] max-lg:font-black max-lg:tracking-[-0.03em]' : ''));
const boldLink = computed(() => (newLook.value ? 'max-lg:font-extrabold' : ''));
/** Das Rennen als Fußzeile der Wochenkarte: Name, darunter Tage, Planwoche, Phase. */
const boldRace = computed(() => {
    const r = props.raceCard;
    if (!r) return null;
    const days = r.days === 0 ? 'Heute' : `${r.days} ${r.days === 1 ? 'Tag' : 'Tage'}`;
    const p = r.progress;
    const week = p?.starts_in > 0 ? `Plan startet in ${p.starts_in} ${p.starts_in === 1 ? 'Tag' : 'Tagen'}` : heroContext.value;
    return { name: r.name, href: r.href, line: [days, week].filter(Boolean).join(' · ') };
});

const weekRunKm = computed(() => props.today.week?.run_km ?? 0);
/** Die Woche als Story-Bild (Ideen A und B): nur, wenn etwas geplant ist. */
const weekShareOpen = ref(false);
const weekShareable = computed(() => weekItems.value.some((it) => it.type !== 'rest' && !it.appointment));
const weekPlannedKm = computed(() => props.today.week?.planned_km ?? 0);





const weather = ref(null);

onMounted(() => {
    // Weather chip — loaded async so it never blocks the dashboard render.
    axios.get(route('weather.today'))
        .then(({ data }) => { weather.value = data.weather; })
        .catch(() => {});
});






// Pace color: schnell = grün, langsam = orange





async function getTodayRecommendation() {
    recommendationLoading.value = true;
    recommendationError.value = null;
    showRecommendation.value = false;
    recommendationHint.value = null;
    try {
        // GET liest nur, was gespeichert ist oder ohne Modell feststeht. Steht
        // der Vorschlag noch aus, lässt ihn erst der POST schreiben — ein
        // Abruf, der Geld kostet, hängt nie an GET (04.12.2026).
        let { data } = await axios.get(route('ai.recommendation.today'));
        if (data.pending) ({ data } = await axios.post(route('ai.recommendation.generate')));
        recommendationCleared.value = !!data.cleared;
        if (data.cleared) {
            showRecommendation.value = false;
            trainingRecommendation.value = null;
        } else if (data.wellbeing_exists) {
            showRecommendation.value = true;
            trainingRecommendation.value = data.recommendation;
        } else {
            showRecommendation.value = false;
            recommendationHint.value = data.recommendation_message || 'Bitte trage deine Tagesform für heute ein.';
        }
    } catch (error) {
        recommendationError.value = 'Fehler: ' + (error.response?.data?.message || error.message);
    } finally {
        recommendationLoading.value = false;
    }
}

async function adjustRecommendation(direction) {
    adjustingDirection.value = direction;
    try {
        const response = await axios.post(route('ai.recommendation.adjust'), {
            direction,
            current: trainingRecommendation.value,
        });
        if (response.data.recommendation) {
            trainingRecommendation.value = response.data.recommendation;
            reloadWidget();
        }
    } catch (error) {
        recommendationError.value = 'Fehler beim Anpassen: ' + (error.response?.data?.message || error.message);
    } finally {
        adjustingDirection.value = null;
    }
}

async function acceptRecommendation() {
    acceptingRecommendation.value = true;
    try {
        await axios.post(route('ai.recommendation.accept'), trainingRecommendation.value);
        // Die Einheit steht jetzt im Kalender: der Server liefert sie als
        // Aufmacher („Eingeplant“, mit Details). Vorher blieb der Vorschlag
        // mit „Einplanen“ stehen, bis man die Seite neu lud.
        await new Promise((resolve) => router.reload({ preserveScroll: true, onFinish: resolve }));
        reloadWidget();
    } catch (error) {
        recommendationError.value = 'Fehler beim Speichern: ' + (error.response?.data?.message || error.message);
    } finally {
        acceptingRecommendation.value = false;
    }
}




onMounted(() => {
    getTodayRecommendation();

    // Telegram-Knopf und Push öffnen /dashboard?tagesform=1 — direkt der
    // Check-in, sofern er noch fehlt. Der Parameter fliegt wieder raus,
    // sonst öffnet ein Neuladen das Sheet erneut.
    const url = new URL(window.location.href);
    if (url.searchParams.has('tagesform')) {
        if (!wellbeingEnteredToday.value) showWellbeingModal.value = true;
        url.searchParams.delete('tagesform');
        window.history.replaceState(window.history.state, '', url.pathname + url.search + url.hash);
    }
});



// ── Wochenabfrage ────────────────────────────────────────────────────────────
// Das Raster im Profil beschreibt die normale Woche. Urlaub, Schichtdienst
// oder eine volle Woche waren bisher nirgends eintragbar — die Ausnahmen je
// Datum gab es zwar im Backend, aber ohne Bedienung.
const weekCheck        = ref(props.weekCheck);
const weekSheet        = ref(false);
const weekSaving       = ref(false);

async function confirmWeek() {
    weekSaving.value = true;
    try {
        await axios.post(route('week-availability.confirm'));
        weekCheck.value = null;
    } finally {
        weekSaving.value = false;
    }
}

function weekSaved() {
    weekSheet.value = false;
    weekCheck.value = null;
}
</script>

<template>
    <Head title="Übersicht" />

    <AuthenticatedLayout :immersive="hasHero" wide>

        <!--
            Grosser Titel mit dem Datum darueber, wie „Übersicht" in Health.
            Der Farbschleier der enduco-Richtung ist weg: Farbe steht nur
            noch dort, wo sie etwas bedeutet.
        -->
        <div class="min-h-screen">
            <PageHeader v-if="!hasHero" :eyebrow="headerLine" title="Heute" class="lg:hidden">
                <template v-if="props.friends" #action>
                    <FriendsButton :unseen="props.friends.unseen" />
                </template>
            </PageHeader>
            <header v-if="desk" data-testid="bold-head-desk" class="flex items-end justify-between gap-4 px-7 pt-9 xl:px-9 xl:pt-8">
                <div class="min-w-0">
                    <p class="truncate text-[13px] font-extrabold uppercase tracking-[0.08em] text-ink-3">{{ headerLine }}</p>
                    <h1 class="mt-1 text-[44px] font-black leading-none tracking-[-0.035em] text-ink">Heute</h1>
                </div>
                <FriendsButton v-if="props.friends" :unseen="props.friends.unseen" tone="label" class="!font-extrabold" />
            </header>
            <PageHeader v-else :eyebrow="headerLine" :title="greeting" class="hidden lg:block">
                <template #action>
                    <div class="flex items-center gap-2.5">
                    <FriendsButton v-if="props.friends" :unseen="props.friends.unseen" tone="label" />
                    <button type="button" @click="openChat()"
                        class="inline-flex h-11 items-center gap-2 rounded-full bg-accent px-[18px] text-[15px] font-semibold text-on-accent transition active:scale-95">
                        <svg class="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M21 12a8 8 0 0 1-11.6 7.1L4 20l1-4.6A8 8 0 1 1 21 12z" /></svg>
                        Coach
                    </button>
                    </div>
                </template>
            </PageHeader>

            <div class="px-4 pb-8" :class="[desk ? 'space-y-[18px] px-7 pt-5 xl:px-9' : 'space-y-7 pt-2 lg:space-y-6 lg:px-8', hasHero ? 'max-lg:!pt-0 max-lg:!space-y-[22px]' : '']">
                <!-- ══════════════════════════════════════════════════
                     REIHE 1: HEUTE MIT FOTO + RENNEN (Mockup „Zone3 mit mehr
                     Leben", 10.11.2026). Am Telefon randlos bis unter die
                     Statusleiste, mit Datum, „Heute" und Avatar im Foto.
                     ══════════════════════════════════════════════════ -->
                <div v-if="hasHero" :class="desk ? 'flex gap-[18px]' : 'grid gap-5 lg:grid-cols-3'">
                    <!-- Mehrere Einheiten heute: wischbar mit Punkten (Jan, 17.11.2026). -->
                    <SnapSlider :items="heroSlides" :item-key="(s) => s.key" label="Heute" overlay class="max-lg:-mx-4"
                        :class="desk ? 'min-w-0 flex-[1.9]' : (props.raceCard ? 'lg:col-span-2' : 'lg:col-span-3')">
                    <template #default="{ item }">
                    <!-- Triathlon: eine offene Koppel hat ihren eigenen Aufmacher (T1-Mockup, Bildschirm 5). -->
                    <component :is="isBrickHero(item) ? BrickHero : TodayHero"
                        :session="item" :badge="item.badge" :context="heroContext" immersive flush
                        v-bind="isBrickHero(item) ? {} : { desk }">
                        <template #top>
                            <!-- Ohne Avatar: „Ich“ ist seit Dezember 2026 ein Tab in der Leiste. -->
                            <div class="flex items-start justify-between gap-3">
                                <div>
                                    <p class="text-[11px] font-extrabold uppercase tracking-[0.08em]">{{ heroDateLine }}</p>
                                    <h1 class="text-[38px] font-black leading-none tracking-[-0.045em]">Heute</h1>
                                </div>
                                <!-- Freunde: der Weg zur Timeline, mit der Zahl des Neuen (09.12.2026). -->
                                <FriendsButton v-if="props.friends" :unseen="props.friends.unseen" tone="photo" />
                            </div>
                        </template>

                        <!-- Freunde feuern an: ein schräger Sticker im Foto (Mockup „Zone3 mutig“; Sticker nur an Momenten). -->
                        <template v-if="props.friends?.cheers && item.main" #sticker>
                            <Link :href="route('friends.index')" class="hero-sticker block max-w-[230px] rounded-[12px] bg-[#0B0B12] px-3.5 py-2.5 text-[14px] font-black leading-tight text-[color:var(--hero-sticker)]">
                                <span class="block truncate">{{ props.friends.cheers.line }}</span>
                                <span v-if="props.friends.cheers.quote" class="mt-0.5 block truncate text-[12px] font-bold text-white/85">
                                    „{{ props.friends.cheers.quote.text }}“
                                </span>
                            </Link>
                        </template>
                        <Link v-if="props.friends?.cheers && item.main && (!desk || isBrickHero(item))" :href="route('friends.index')"
                            :class="item.sport_type === 'Brick' && item.status !== 'completed' ? 'flex' : 'hidden lg:flex'"
                            class="mb-3 items-center gap-2.5 rounded-[16px] bg-white/15 px-3 py-2.5 text-white backdrop-blur-md transition active:scale-[0.99]">
                            <span class="flex shrink-0 -space-x-2">
                                <UserAvatar v-for="p in props.friends.cheers.people.slice(0, 3)" :key="p.id" :user="p" size="sm" class="ring-2 ring-white/40" />
                            </span>
                            <span class="min-w-0">
                                <span class="block truncate text-[15px] font-semibold">{{ props.friends.cheers.line }}</span>
                                <span v-if="props.friends.cheers.quote" class="block truncate text-[13px] text-white/85">
                                    „{{ props.friends.cheers.quote.text }}“ · {{ props.friends.cheers.quote.from }}
                                </span>
                            </span>
                        </Link>

                        <!-- Readiness unter 25: Ruhetag empfohlen, der Athlet darf ablehnen (Jan, 18.11.2026) -->
                        <div v-if="item.proposal && item.readiness_rest" class="flex flex-wrap items-center gap-2.5">
                            <button type="button" @click="adjustRecommendation('harder')" :disabled="adjustingDirection !== null"
                                class="hero-btn hero-btn-2">
                                <ZoneSpinner v-if="adjustingDirection === 'harder'" class="h-3.5 w-3.5" />
                                Trotzdem trainieren
                            </button>
                        </div>
                        <!-- Vorschlag des Coaches: Einplanen ist die Entscheidung -->
                        <div v-else-if="item.proposal && item.type !== 'rest'" class="flex flex-wrap items-center gap-2.5">
                            <button type="button" @click="acceptRecommendation()" :disabled="acceptingRecommendation || adjustingDirection !== null"
                                class="hero-btn hero-btn-1">
                                <ZoneSpinner v-if="acceptingRecommendation" class="h-4 w-4" />
                                Einplanen
                            </button>
                            <button type="button" @click="adjustRecommendation('softer')" :disabled="adjustingDirection !== null || acceptingRecommendation"
                                class="hero-btn hero-btn-2">
                                <ZoneSpinner v-if="adjustingDirection === 'softer'" class="h-3.5 w-3.5" />
                                Leichter
                            </button>
                            <button type="button" @click="adjustRecommendation('harder')" :disabled="adjustingDirection !== null || acceptingRecommendation"
                                class="hero-btn hero-btn-2">
                                <ZoneSpinner v-if="adjustingDirection === 'harder'" class="h-3.5 w-3.5" />
                                Schwerer
                            </button>
                        </div>
                        <!-- Eine Einheit oder Aktivität: wohin „Details“ führt und ob „Tauschen“ geht, sagt der Server. -->
                        <div v-else-if="!item.proposal && (item.details_href || item.sheet || item.main) && item.type !== 'rest'" class="flex flex-wrap items-center gap-2.5">
                            <Link v-if="item.details_href" :href="item.details_href"
                                class="hero-btn hero-btn-1">
                                Details
                            </Link>
                            <button v-else-if="item.sheet" type="button" @click="detailSessionId = item.id"
                                class="hero-btn hero-btn-1">
                                Details
                            </button>
                            <template v-if="item.main">
                                <button v-if="item.swap" type="button" @click="openSwap"
                                    class="hero-btn hero-btn-2">
                                    Tauschen
                                </button>
                                <a v-if="item.zwo_url && item.status === 'planned' && $page.props.auth.ride" :href="route('ride.show', item.id)"
                                    class="hero-btn hero-btn-1"
                                    data-ride-start>
                                    Jetzt fahren
                                </a>
                                <span v-if="item.zwo_url && item.status === 'planned' && $page.props.auth.zwiftSync"
                                    class="hero-btn hero-btn-2">
                                    Kommt in deine Rad-App
                                </span>
                                <a v-else-if="item.zwo_url && item.status === 'planned'" :href="item.zwo_url" download
                                    class="hero-btn hero-btn-2">
                                    Für Zwift
                                </a>
                                <span v-else-if="$page.props.auth.garminSync && item.status === 'planned' && item.type !== 'race_prep' && (item.sport_type !== 'Swim' || swimOnWatch(item)) && (!['Ride', 'VirtualRide', 'EBikeRide', 'Brick'].includes(item.sport_type) || item.garmin_bike)"
                                    class="hero-btn hero-btn-2">
                                    <svg class="h-[18px] w-[18px]" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="6" y="6" width="12" height="12" rx="3" /><path d="M9 6l.6-3h4.8L15 6M9 18l.6 3h4.8l.6-3" /></svg>
                                    Steht auf deiner Garmin
                                </span>
                                <WatchButton v-else-if="item.watch_url && item.status === 'planned'"
                                    :session-id="item.id" :href="item.watch_url" variant="secondary"
                                    class="hero-btn hero-btn-2 !border-0" v-slot="{ done }">
                                    <span class="inline-flex items-center gap-2">
                                        <svg v-if="done" class="h-[18px] w-[18px]" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 12.5l4.5 4.5L19 7.5" /></svg>
                                        <svg v-else class="h-[18px] w-[18px]" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="6" y="6" width="12" height="12" rx="3" /><path d="M9 6l.6-3h4.8L15 6M9 18l.6 3h4.8l.6-3" /></svg>
                                        {{ done ? 'Auf der Watch' : 'Auf die Watch' }}
                                    </span>
                                </WatchButton>
                            </template>
                        </div>
                    </component>
                    </template>
                    </SnapSlider>
                    <RaceCard v-if="props.raceCard" :race="props.raceCard" :bold="desk" :class="desk ? 'flex-1' : 'max-lg:hidden'" />
                </div>

                <!-- Wartung angekündigt (28.12.2026); ab lg steht sie als Band über der Seite. -->
                <MaintenanceBanner class="lg:hidden" />

                <!-- Zone3 Ride: am Laptop läuft eine Fahrt, das iPhone wird zur Fernbedienung. -->
                <RideLiveCard v-if="$page.props.auth.ride" />

                <!-- Einsteiger-Checkliste — fest oben, bis alles erledigt ist. -->
                <StarterChecklistCard v-if="starterChecklist" :checklist="starterChecklist" @action="starterAction" />

                <!-- ══════════════════════════════════════════════════
                     ZIELPRÜFUNG — wöchentlich, nur bei echter Abweichung
                     ══════════════════════════════════════════════════ -->
                <AppCard v-if="goalCheck && !goalAnswered">
                    <!-- Urteil in einer Zeile, dann der Satz, dann je eine Zeile
                         für Tempo und Umfang. Texte, Farben und Knöpfe kommen
                         fertig vom Server (GoalCheckService). -->
                    <p class="text-[13px] font-bold" :class="goalCheck.status.tone === 'ok' ? 'text-success-ink' : 'text-warn-ink'">
                        {{ goalCheck.status.label }}
                    </p>
                    <h2 class="mt-1 text-[22px] font-extrabold leading-[1.2] tracking-[-0.02em] text-ink">{{ goalCheck.headline }}</h2>

                    <ul class="mt-2">
                        <li v-for="row in goalCheck.rows" :key="row.label" class="flex items-start gap-3 border-t border-line py-3">
                            <span class="mt-[5px] h-3 w-3 shrink-0 rounded-full" :class="row.tone === 'ok' ? 'bg-success' : 'bg-warn'" aria-hidden="true" />
                            <p class="min-w-0 text-[16px] leading-[1.4] text-ink">
                                <b class="font-bold">{{ row.label }}</b>
                                <span class="block text-[15px] text-ink-2">{{ row.text }}</span>
                            </p>
                        </li>
                    </ul>

                    <!-- Anpassen: der Vorschlag steht drin, änderbar bleibt er. -->
                    <div v-if="goalEditing" class="mt-1 rounded-field bg-surface-2 p-3">
                        <p class="text-[13px] font-medium text-ink-2">Neue Zielzeit</p>
                        <div class="mt-2 flex items-center gap-2">
                            <input v-model="goalHours" type="number" min="0" max="23" inputmode="numeric"
                                class="z-input w-20 text-center" aria-label="Stunden" />
                            <span class="text-lg font-bold text-ink-3">:</span>
                            <input v-model="goalMinutes" type="number" min="0" max="59" inputmode="numeric"
                                class="z-input w-20 text-center" aria-label="Minuten" />
                            <span class="text-[13px] text-ink-3">h : min</span>
                        </div>
                        <div class="mt-3 flex gap-2">
                            <AppButton variant="ghost" size="md" class="flex-1" @click="goalEditing = false">
                                Zurück
                            </AppButton>
                            <AppButton size="md" class="flex-1" :loading="goalBusy" @click="goalAdjust">
                                Ziel setzen
                            </AppButton>
                        </div>
                        <p class="mt-2 text-[12px] text-ink-3">
                            Der Plan wird danach neu berechnet. Von dir gesetzte Einheiten bleiben erhalten.
                        </p>
                    </div>

                    <template v-else>
                        <!-- Nebeneinander, solange beide Beschriftungen in eine
                             Zeile passen; auf schmalen Telefonen untereinander. -->
                        <div class="mt-1 flex flex-wrap gap-2.5">
                            <AppButton size="md" class="flex-1 whitespace-nowrap !px-2 !text-[16px] lg:flex-none lg:!px-6" :loading="goalBusy" @click="goalAct(goalCheck.primary.action)">
                                {{ goalCheck.primary.label }}
                            </AppButton>
                            <AppButton v-if="goalCheck.secondary" variant="secondary" size="md" class="flex-1 whitespace-nowrap !px-2 !text-[16px] lg:flex-none lg:!px-6" :loading="goalBusy" @click="goalAct(goalCheck.secondary.action)">
                                {{ goalCheck.secondary.label }}
                            </AppButton>
                        </div>
                        <div class="mt-3 flex flex-wrap items-center gap-x-5 gap-y-1">
                            <button v-if="goalCheck.link" type="button" class="text-[16px] text-accent active:opacity-60" @click="goalAct(goalCheck.link.action)">
                                {{ goalCheck.link.label }}
                            </button>
                            <button type="button" class="text-[16px] text-accent active:opacity-60" :disabled="goalBusy" @click="goalDiscuss">
                                Erklär mir das
                            </button>
                        </div>
                    </template>
                </AppCard>

                <!-- ══════════════════════════════════════════════════
                     WOCHENABFRAGE — Sonntag und Montag
                     ══════════════════════════════════════════════════ -->
                <!-- Mit Vorschau: „Wie war deine Woche?“ darüber (Board E, 02.01.2027). -->
                <WeekFeelRow v-if="weekCheck?.feel" :feel="weekCheck.feel" />
                <!-- Mit Vorschau-Schalter: „Passt die Vorschau so?“ mit Säulen (Wochenvorschau, 23.12.2026). -->
                <WeekPreviewAsk v-if="weekCheck?.preview" :preview="weekCheck.preview" :saving="weekSaving"
                    @confirm="confirmWeek" @change="weekSheet = true" />
                <AppCard v-else-if="weekCheck">
                    <div class="flex flex-wrap items-start justify-between gap-4">
                        <div class="min-w-0 flex-1">
                            <h2 class="text-[17px] font-semibold text-ink">Passt deine kommende Woche?</h2>
                            <p v-if="weekCheck.adjusted" class="mt-1 text-[13px] leading-relaxed text-ink-3">
                                Für diese Woche hast du schon etwas eingetragen. Der Plan richtet sich danach.
                            </p>
                            <p v-else class="mt-1 text-[13px] leading-relaxed text-ink-3">
                                Der Plan geht von deinem üblichen Wochenraster aus. Urlaub, Schichten oder
                                eine volle Woche kannst du hier einmalig eintragen.
                            </p>
                        </div>
                        <!-- Volle Breite auf dem Telefon, 44 Pixel hoch statt 36. -->
                        <div class="flex w-full gap-2 sm:w-auto sm:shrink-0">
                            <AppButton variant="ghost" size="md" class="flex-1 sm:flex-none" :loading="weekSaving" @click="confirmWeek">
                                {{ weekCheck.adjusted ? 'Passt so' : 'Wie immer' }}
                            </AppButton>
                            <AppButton variant="secondary" size="md" class="flex-1 sm:flex-none" @click="weekSheet = true">
                                {{ weekCheck.adjusted ? 'Ansehen' : 'Anpassen' }}
                            </AppButton>
                        </div>
                    </div>
                </AppCard>

                <!--
                    Hier stand eine Begrüßungskarte („Guten Abend, Viel Spaß bei
                    deinem Training" plus ein KI-Spruch auf Englisch). Sie kostete
                    jeden Tag einen Modellaufruf und sagte nichts, was die Seite
                    nicht ohnehin zeigt. Geblieben ist sie nur dort, wo sie etwas
                    will: eine neue Bestzeit feiern. Nach der Tagesform fragt
                    seit 04.12.2026 der Körper-Block weiter unten.
                    Das Wetter steht in der Datumszeile darüber.
                -->
                <AppCard v-if="coachPrMessage && !personalRecord && !prDismissed">
                    <h2 class="text-[22px] font-bold leading-7 tracking-tight text-ink">Stark gelaufen, {{ firstName }}!</h2>
                    <p class="mt-2 text-[15px] leading-relaxed text-ink-2">{{ coachPrMessage }}</p>
                    <AppButton size="md" variant="secondary" class="mt-4" @click="dismissPr">Danke, gesehen</AppButton>
                </AppCard>

                <!-- Meldungen -->
                <AppCard v-if="props.syncResult">
                    <p class="text-[15px] text-ink-2">{{ props.syncResult }}</p>
                </AppCard>
                <AppCard v-if="flash.success && showFlash">
                    <p class="text-[15px] font-medium text-success-ink">{{ flash.success }}</p>
                </AppCard>
                <AppCard v-if="flash.error && showFlash">
                    <p class="text-[15px] font-medium text-danger-ink">{{ flash.error }}</p>
                </AppCard>

                <!-- ══════════════════════════════════════════════════
                     VORSCHLAG DES COACHES
                     ═══════════════════════════════════════════════════
                     Kein Automatismus mehr: der Coach schlägt vor, der
                     Athlet entscheidet. -->
                <!--
                    Aufbau wie die Story-Karte (28.10.2026): vorher → nachher
                    in einer Zeile, ein Satz Begründung, zwei gleich breite
                    Knöpfe. Vorher eine gelbe Warnbox mit drei Textblöcken —
                    ein Vorschlag ist keine Warnung.
                -->
                <div v-if="props.coachRecommendation" class="rounded-card bg-surface p-5">
                    <p class="flex items-center gap-2 text-[15px] font-semibold text-accent-ink">
                        <svg class="h-[18px] w-[18px] shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M12 3v3m0 12v3M3 12h3m12 0h3M12 7.5c.6 2.4 2.1 3.9 4.5 4.5-2.4.6-3.9 2.1-4.5 4.5-.6-2.4-2.1-3.9-4.5-4.5 2.4-.6 3.9-2.1 4.5-4.5Z" />
                        </svg>
                        Vorschlag vom Coach
                    </p>

                    <div class="mt-2.5 flex flex-wrap items-baseline gap-x-2.5 gap-y-0.5">
                        <span class="text-[17px] text-ink-3 line-through decoration-[1.5px]">{{ props.coachRecommendation.before?.title }}</span>
                        <span class="text-ink-3" aria-hidden="true">→</span>
                        <span class="text-[20px] font-bold leading-7 tracking-tight text-ink">{{ props.coachRecommendation.after?.title }}</span>
                    </div>

                    <!-- Nur die Zahlen, die sich ändern: neu groß, alt am Label -->
                    <div v-if="recommendationNumbers.length" class="mt-4 grid gap-2"
                        :class="recommendationNumbers.length === 3 ? 'grid-cols-[1fr_1fr_1.4fr]' : 'grid-cols-2'">
                        <div v-for="c in recommendationNumbers" :key="c.label" class="min-w-0">
                            <p class="text-[13px] text-ink-3">
                                {{ c.label }} <span class="tabular-nums line-through">{{ c.from }}</span>
                            </p>
                            <p class="whitespace-nowrap">
                                <span class="font-rounded font-bold tabular-nums tracking-tight text-ink"
                                    :class="c.to.length > 6 ? 'text-[20px] leading-8' : 'text-[30px] leading-9'">{{ c.to }}</span>
                                <span v-if="c.unit && c.to !== '—'" class="ml-0.5 text-[15px] font-semibold text-ink-3">{{ c.unit }}</span>
                            </p>
                        </div>
                    </div>

                    <div v-if="recommendationProfiles" class="mt-4 space-y-2" aria-label="Ablauf vorher und neu">
                        <div class="grid grid-cols-[52px_minmax(0,1fr)] items-end gap-3">
                            <span class="text-[13px] text-ink-3">vorher</span>
                            <StepProfile v-if="recommendationProfiles.before.length" :parts="recommendationProfiles.before" :total="recommendationProfiles.total"
                                :height="26" class="opacity-40" label="Ablauf vorher" />
                            <span v-else class="text-[13px] text-ink-3">—</span>
                        </div>
                        <div class="grid grid-cols-[52px_minmax(0,1fr)] items-end gap-3">
                            <span class="text-[13px] font-semibold text-ink">neu</span>
                            <StepProfile v-if="recommendationProfiles.after.length" :parts="recommendationProfiles.after" :total="recommendationProfiles.total"
                                :height="26" label="Ablauf neu" />
                            <span v-else class="text-[13px] text-ink-2">Ruhetag</span>
                        </div>
                    </div>

                    <p v-if="props.coachRecommendation.reason" class="mt-3 text-[15px] leading-snug text-ink-2">
                        {{ props.coachRecommendation.reason }}
                    </p>

                    <div class="mt-4 grid grid-cols-2 gap-2">
                        <AppButton variant="secondary" block :disabled="recommendationBusy" @click="decideRecommendation('reject')">
                            Ablehnen
                        </AppButton>
                        <AppButton block :disabled="recommendationBusy" @click="decideRecommendation('accept')">
                            Annehmen
                        </AppButton>
                    </div>
                </div>

                <!--
                    Einstellungsvorschlag aus einem Muster (Stufe 4, 01.12.2026):
                    gleiche Form wie der Vorschlag zur Einheit, gilt ab Montag.
                -->
                <div v-if="props.settingProposal" class="rounded-card bg-surface p-5">
                    <p class="flex items-center gap-2 text-[15px] font-semibold text-accent-ink">
                        <svg class="h-[18px] w-[18px] shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M6.75 3v2.25M17.25 3v2.25M3 18.75V7.5a2.25 2.25 0 0 1 2.25-2.25h13.5A2.25 2.25 0 0 1 21 7.5v11.25m-18 0A2.25 2.25 0 0 0 5.25 21h13.5A2.25 2.25 0 0 0 21 18.75m-18 0v-7.5A2.25 2.25 0 0 1 5.25 9h13.5A2.25 2.25 0 0 1 21 11.25v7.5" />
                        </svg>
                        Vorschlag für deine Woche
                    </p>
                    <p class="mt-2.5 text-[20px] font-bold leading-7 tracking-tight text-ink">{{ props.settingProposal.question }}</p>
                    <p class="mt-2 text-[15px] leading-snug text-ink-2">{{ props.settingProposal.reason }}</p>
                    <div class="mt-4 grid grid-cols-2 gap-2">
                        <AppButton variant="secondary" block :disabled="proposalBusy" @click="decideProposal('reject')">
                            Ablehnen
                        </AppButton>
                        <AppButton block :disabled="proposalBusy" @click="decideProposal('accept')">
                            Annehmen
                        </AppButton>
                    </div>
                </div>

                <WrappedTile v-if="wrappedTileYear" :year="wrappedTileYear" />

                <!-- ══════════════════════════════════════════════════
                     HEUTIGES TRAINING (ohne Plan oder ohne Einheit)
                     ══════════════════════════════════════════════════ -->
                <section v-if="!hasHero">
                    <SectionHeader title="Training">
                        <template #action>
                            <AppButton v-if="props.today.state !== 'no_plan'" variant="plain" :href="props.today.plan_href">
                                Plan
                            </AppButton>
                            <span v-else-if="props.aiUsage.limit - props.aiUsage.used <= 5" class="text-[13px] text-ink-3"
                                :title="`${props.aiUsage.used} von ${props.aiUsage.limit} Coach-Anfragen heute verbraucht`">
                                noch {{ Math.max(0, props.aiUsage.limit - props.aiUsage.used) }} Coach-Anfragen
                            </span>
                        </template>
                    </SectionHeader>

                    <template v-if="props.today.state === 'plan'">
                        <AppCard>
                            <!-- Diese Woche nichts mehr (Jan, 02.01.2027): derselbe Satz wie im Widget. -->
                            <EmptyState title="Heute steht nichts an"
                                :description="props.today.week_empty
                                    ? ['Diese Woche ist nichts mehr geplant.', props.today.week_empty.line].filter(Boolean).join(' ')
                                    : 'Erholung gehört zum Training. Genieß den freien Tag.'"
                                :data-week-empty-today="props.today.week_empty ? '' : null">
                                <AppButton href="/events" variant="secondary">Zum Plan</AppButton>
                            </EmptyState>
                        </AppCard>
                    </template>

                    <!-- ── Ohne Plan: Empfehlung ────────────────────── -->
                    <template v-else>
                        <p v-if="props.today.bridge" class="mb-3 px-1 text-[15px] leading-snug text-ink-2">
                            Dein Plan startet am {{ props.today.bridge.date }}. Bis dahin schlägt dir der Coach jeden Tag etwas vor, das die Form hält.
                        </p>
                        <!-- Eine eingeplante Einheit oder ein Vorschlag stehen oben im Foto; hier nur, was davor kommt. -->
                        <AppCard v-if="recommendationLoading">
                            <CoachThinking class="py-1" :coach="coach" :text="coach ? null : 'Empfehlung wird geladen'" />
                        </AppCard>

                        <AppCard v-else-if="recommendationError">
                            <p class="text-[15px] text-danger-ink">{{ recommendationError }}</p>
                        </AppCard>

                        <!-- Heute bewusst leer (Jan, 28.11.2026): Vorschlag nur auf Wunsch. -->
                        <AppCard v-else-if="recommendationCleared">
                            <p class="text-[17px] font-bold text-ink">Heute steht nichts an</p>
                            <p class="mt-1 text-[15px] text-ink-3">Du hast die Einheit von heute gestrichen. Willst du doch laufen, schlägt dir dein Coach etwas vor.</p>
                            <AppButton size="sm" class="mt-4" :loading="restoringRecommendation" @click="restoreRecommendation">Doch einen Vorschlag holen</AppButton>
                        </AppCard>

                        <!-- Ohne Tagesform gibt es keinen Vorschlag: die Frage steht hier, wo er hinkommt. -->
                        <AppCard v-else-if="!checkinDone">
                            <p class="text-[17px] font-bold text-ink">Wie geht’s dir heute?</p>
                            <p class="mt-1 text-[15px] text-ink-3">Trag kurz deine Tagesform ein, danach schlägt dir {{ coach ? coach.name : 'dein Coach' }} eine Einheit vor.</p>
                            <AppButton size="sm" class="mt-4" @click="showWellbeingModal = true">Tagesform eintragen</AppButton>
                        </AppCard>

                        <AppCard v-else-if="recommendationHint">
                            <p class="text-[15px] font-bold text-ink">Fast geschafft</p>
                            <p class="mt-1 text-[15px] text-ink-3">{{ recommendationHint }}</p>
                            <AppButton size="sm" class="mt-4" @click="showWellbeingModal = true">Tagesform eintragen</AppButton>
                        </AppCard>

                        <AppCard v-else>
                            <EmptyState title="Noch keine Empfehlung" description="Dein Coach schlägt dir eine Einheit passend zu deiner Tagesform vor.">
                                <AppButton @click="getTodayRecommendation">Empfehlung holen</AppButton>
                            </EmptyState>
                        </AppCard>
                    </template>
                </section>

                <!-- Ohne Aufmacher: das Rennen am Desktop als eigene Reihe -->
                <RaceCard v-if="!hasHero && props.raceCard" :race="props.raceCard" class="max-lg:hidden lg:!h-auto" />

                <!-- ══════════════════════════════════════════════════
                     KÖRPER: Readiness, Tagesform und die Werte der Uhr. Der Block
                     ist zugleich die Frage nach der Tagesform. Solange die
                     Checkliste danach fragt, fragt er nicht ein zweites Mal.
                     ══════════════════════════════════════════════════ -->
                <BoldBodyCards v-if="newLook && showBody" :desk="desk" :class="desk ? '' : 'lg:hidden'" :body="props.body" @tagesform="showWellbeingModal = true" />
                <BodyRow v-if="showBody && !desk" :class="newLook ? 'max-lg:hidden' : ''" :body="props.body" @tagesform="showWellbeingModal = true" />

                <!-- ══════════════════════════════════════════════════
                     COACH + WOCHE. Am Telefon: Coach, Woche mit dem Rennen als Fußzeile.
                     ══════════════════════════════════════════════════ -->
                <div v-if="desk && (weekHasContent || coachText || props.today.next.length)" data-testid="bold-row3-desk" class="flex gap-[18px]">
                    <BoldWeekCard v-if="weekHasContent" desk class="min-w-0 flex-[1.25]" :columns="weekColumns" :run-km="weekRunKm" :planned-km="weekPlannedKm"
                        :shareable="weekShareable" :pause-line="props.today.week?.pause?.line ?? null" :race="boldRace" @share="weekShareOpen = true" />
                    <div class="flex min-w-0 flex-[2] flex-col gap-3.5">
                        <CoachLine v-if="coachText" desk :text="coachText" :coach="coach" :review="!!props.weeklyReview"
                            @reply="openChat()" @review="showWeeklyReview = true" />
                        <template v-if="props.today.next.length">
                            <div class="flex items-baseline justify-between">
                                <h2 class="text-[22px] font-black tracking-[-0.02em] text-ink">Als Nächstes</h2>
                                <Link :href="props.today.plan_href" class="text-[15px] font-extrabold text-accent">Plan</Link>
                            </div>
                            <BoldNextTiles desk :sessions="props.today.next" @open="detailSessionId = $event" />
                        </template>
                    </div>
                </div>
                <div v-if="!desk && (weekHasContent || coachText)" class="grid gap-[22px] lg:grid-cols-3 lg:gap-5">
                    <CoachLine v-if="coachText" :text="coachText" :coach="coach" :review="!!props.weeklyReview" :class="weekHasContent ? 'lg:col-start-3 lg:row-start-1' : 'lg:col-span-3'"
                        @reply="openChat()" @review="showWeeklyReview = true" />
                    <!-- Vorschau (mutiges Design): am Telefon die Woche nach dem Board „Heute · weiter unten“. -->
                    <BoldWeekCard v-if="newLook && weekHasContent" class="lg:hidden" :columns="weekColumns" :run-km="weekRunKm" :planned-km="weekPlannedKm"
                        :shareable="weekShareable" :pause-line="props.today.week?.pause?.line ?? null" :race="boldRace" @share="weekShareOpen = true" />
                    <section v-if="weekHasContent" aria-label="Deine Woche" class="min-w-0 rounded-[20px] bg-surface p-[18px] lg:col-span-2 lg:col-start-1 lg:row-start-1 lg:rounded-[24px] lg:px-7 lg:py-[26px]"
                        :class="[coachText ? '' : 'lg:col-span-3', newLook ? 'max-lg:hidden' : '']">
                        <div class="flex items-baseline justify-between gap-4">
                            <Link href="/statistics" class="text-[20px] font-extrabold tracking-[-0.02em] text-ink lg:text-[22px]">
                                <span class="lg:hidden">Woche</span><span class="hidden lg:inline">Deine Woche</span>
                            </Link>
                            <div class="flex items-baseline gap-1">
                                <p class="whitespace-nowrap text-[13px] tabular-nums text-ink-3 lg:text-[15px]">
                                    <span class="text-[22px] font-extrabold tracking-[-0.03em] text-ink lg:text-[28px]">{{ fmtNum(weekRunKm) }}</span>
                                    <template v-if="weekPlannedKm"> von {{ fmtNum(weekPlannedKm) }} km</template><template v-else> km</template>
                                </p>
                                <button v-if="weekShareable" type="button" aria-label="Woche teilen" data-testid="week-share-button"
                                    class="-mr-2 self-center rounded-full p-2 text-accent transition active:scale-95"
                                    @click="weekShareOpen = true">
                                    <svg class="h-[18px] w-[18px]" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 15V3M8 7l4-4 4 4M5 12v7a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2v-7" /></svg>
                                </button>
                            </div>
                        </div>
                        <!-- Säulen: Höhe = geplante Minuten, voll = erledigt, blass = geplant, Ring = heute -->
                        <div class="mt-3.5 grid h-24 grid-cols-7 items-end gap-2 lg:mt-[22px] lg:h-[150px] lg:gap-3" role="list" aria-label="Diese Woche">
                            <div v-for="d in weekColumns" :key="d.key" role="listitem" class="flex h-full flex-col justify-end"
                                :aria-label="`${d.label}: ${d.state === 'pause' ? 'Pause' : d.km ?? 'nichts'}`">
                                <div class="rounded-[7px] transition-[height] duration-500 ease-out-strong lg:rounded-[10px]"
                                    :style="{ height: d.height + '%' }"
                                    :class="[
                                        d.state === 'pause' ? 'bg-pause-stripes' : !d.dot || d.rest ? 'bg-surface-3' : d.dot,
                                        d.dot && !d.rest && d.state !== 'done' && d.state !== 'today' ? 'opacity-25' : '',
                                        d.state === 'today' && d.dot && !d.rest ? 'ring-2 ring-offset-2 ring-offset-surface ' + (TODAY_RING[d.dot] ?? 'ring-accent') : '',
                                    ]" />
                            </div>
                        </div>
                        <div class="mt-2 grid grid-cols-7 gap-2 text-center text-[12px] text-ink-3 lg:mt-2.5 lg:gap-3 lg:text-[13px]">
                            <span v-for="d in weekColumns" :key="d.key" :class="d.isToday ? 'font-extrabold text-ink' : ''">
                                <span class="lg:hidden">{{ d.label.charAt(0) }}</span><span class="hidden lg:inline">{{ d.label }}</span>
                            </span>
                        </div>
                        <!-- Trainingspause in dieser Woche: ein Satz, warum die Tage leer sind (`TrainingWeek`). -->
                        <p v-if="props.today.week?.pause" class="mt-3.5 flex items-center gap-2.5 rounded-[12px] bg-surface-2 px-3 py-2.5 text-[15px] leading-5 text-ink lg:mt-4">
                            <span aria-hidden="true" class="flex h-[26px] w-[26px] shrink-0 items-center justify-center gap-[3px] rounded-full bg-surface-3">
                                <span class="h-2.5 w-[3px] rounded-full bg-ink-2" /><span class="h-2.5 w-[3px] rounded-full bg-ink-2" />
                            </span>
                            <span>{{ props.today.week.pause.line }}</span>
                        </p>
                        <div v-if="weekLegend.length" class="mt-4 hidden flex-wrap gap-x-4 gap-y-1.5 lg:flex">
                            <span v-for="l in weekLegend" :key="l.dot" class="inline-flex items-center gap-1.5 text-[13px] text-ink-2">
                                <span class="h-2 w-2 rounded-full" :class="l.dot" />{{ l.label }}
                            </span>
                        </div>
                        <!-- Am Telefon steht das Rennen als Zeile in der Wochenkarte; ab lg neben dem Aufmacher. -->
                        <RaceCard v-if="props.raceCard" :race="props.raceCard" row class="mt-4 border-t border-line pt-3.5 lg:hidden" />
                    </section>
                </div>

                <!-- Freunde: wen du anfeuern kannst, was sie erledigt haben. Nur mit Inhalt. -->
                <TodayFriends v-if="props.friends" :class="newLook ? 'max-lg:hidden' : ''" :friends="props.friends" />

                <!-- ══════════════════════════════════════════════════
                     REIHE 3: ALS NÄCHSTES + ZULETZT
                     ══════════════════════════════════════════════════ -->
                <div v-if="(props.today.next.length && !desk) || props.lastActivities.length" class="grid gap-[22px] lg:grid-cols-3 lg:gap-5">
                    <section v-if="props.today.next.length && !desk" aria-label="Als Nächstes" class="min-w-0"
                        :class="props.lastActivities.length ? 'lg:col-span-2' : 'lg:col-span-3'">
                        <div class="mx-1 mb-2.5 flex items-baseline justify-between lg:mx-0 lg:mb-3">
                            <h2 class="text-[20px] font-extrabold tracking-[-0.02em] text-ink lg:text-[22px]" :class="boldHead">Als Nächstes</h2>
                            <Link :href="props.today.plan_href" class="text-[15px] font-semibold text-accent" :class="boldLink">Plan</Link>
                        </div>
                        <BoldNextTiles v-if="newLook" class="lg:hidden" :sessions="props.today.next" @open="detailSessionId = $event" />
                        <UpcomingSessions :class="newLook ? 'max-lg:hidden' : ''" :sessions="props.today.next" @open="detailSessionId = $event" />
                    </section>
                    <section v-if="props.lastActivities.length" aria-label="Zuletzt" class="min-w-0"
                        :class="props.today.next.length && !desk ? '' : 'lg:col-span-3'">
                        <div class="mx-1 mb-2.5 flex items-baseline justify-between lg:mx-0 lg:mb-3">
                            <h2 class="text-[20px] font-extrabold tracking-[-0.02em] text-ink lg:text-[22px]" :class="boldHead">Zuletzt</h2>
                            <Link href="/activities" class="text-[15px] font-semibold text-accent" :class="boldLink">Alle</Link>
                        </div>
                        <SnapSlider v-if="newLook && !desk" class="lg:hidden" :items="props.lastActivities" label="Zuletzt" :peek="62" :gap="10">
                            <template #default="{ item }">
                                <BoldLastCard :activity="item" />
                            </template>
                        </SnapSlider>
                        <div v-if="desk" data-testid="bold-last-desk" class="grid grid-cols-3 gap-[18px] 2xl:grid-cols-4">
                            <BoldLastCard v-for="(item, i) in props.lastActivities.slice(0, 4)" :key="item.id" :activity="item" :class="i === 3 ? 'max-2xl:hidden' : ''" />
                        </div>
                        <SnapSlider v-else :class="newLook ? 'max-lg:hidden' : ''" :items="props.lastActivities" label="Zuletzt" :peek="28" :gap="10">
                            <template #default="{ item }">
                                <LastActivityCard :activity="item" />
                            </template>
                        </SnapSlider>
                    </section>
                </div>

                <!-- Vorschau: am Telefon stehen die Freunde nach „Zuletzt“ (Board „Heute · weiter unten“). -->
                <TodayFriends v-if="newLook && props.friends" bold class="lg:hidden" :friends="props.friends" />

                <!-- Wiedereinstieg -->
                <AppCard v-if="returnToRun && !returnToRunDismissed" title="Wiedereinstieg" :subtitle="`nach ${returnToRun.trigger_label} · Stufe ${returnToRun.step} von ${returnToRun.total_steps}`">
                    <div class="mb-3 flex items-center gap-1.5">
                        <div v-for="s in returnToRun.steps" :key="s.n"
                            class="h-1.5 flex-1 rounded-full"
                            :class="s.n <= returnToRun.step ? 'bg-success' : 'bg-surface-3'" />
                    </div>
                    <p class="text-[15px] font-semibold text-ink">{{ returnToRun.current.label }}</p>
                    <p class="mt-0.5 text-[15px] text-ink-3">{{ returnToRun.current.rule }}</p>
                    <div v-if="returnToRun.current.max_min" class="mt-3 flex flex-wrap gap-2 text-[13px] text-ink-3">
                        <span class="rounded-full bg-surface-2 px-3 py-1">max. {{ returnToRun.current.max_min }} min</span>
                        <span v-if="returnToRun.current.zone" class="rounded-full bg-surface-2 px-3 py-1">Zone {{ returnToRun.current.zone }}</span>
                    </div>
                    <AppButton size="sm" variant="secondary" class="mt-4" @click="dismissReturnToRun">Wiedereinstieg abschließen</AppButton>
                    <!-- Abschließen gilt auch für den Plan (ReturnToRunService::forPlan). -->
                    <p v-if="props.today.state === 'plan' && returnToRun.step < returnToRun.total_steps" class="mt-2 text-[13px] text-ink-3">
                        Fühlst du dich wieder fit? Dann plant {{ coach ? coach.name : 'dein Coach' }} ab morgen wieder normal.
                    </p>
                </AppCard>

                <!-- Kein Plan -->
                <AppCard v-if="props.today.state === 'no_plan'" tappable href="/events">
                    <div class="flex items-center gap-4">
                        <div class="flex h-11 w-11 shrink-0 items-center justify-center rounded-full bg-surface-2 text-ink-3"><svg class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M12 10.5v6m3-3H9m3.75-9.75H6.75A2.25 2.25 0 0 0 4.5 6v13.5A2.25 2.25 0 0 0 6.75 21h10.5A2.25 2.25 0 0 0 19.5 19.5V6a2.25 2.25 0 0 0-2.25-2.25H12.75Z" /></svg></div>
                        <div class="min-w-0 flex-1">
                            <p class="text-[15px] font-bold text-ink">Noch kein Trainingsplan</p>
                            <p class="mt-0.5 text-[13px] text-ink-3">
                                {{ coach ? coach.name + ' erstellt' : 'Erstelle' }} dir einen Plan fürs nächste Event.
                            </p>
                        </div>
                        <svg class="h-5 w-5 shrink-0 text-ink-3" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                            <path stroke-linecap="round" stroke-linejoin="round" d="m8.25 4.5 7.5 7.5-7.5 7.5" />
                        </svg>
                    </div>
                </AppCard>

                <!-- ══════════════════════════════════════════════════
                     NOCH ZU BEWERTEN
                     ══════════════════════════════════════════════════ -->
                <section v-if="pendingRatingSessions.length > 0">
                    <SectionHeader title="Wie lief's?">
                        <template v-if="pendingRatingSessions.length > 1" #action>
                            <AppButton variant="plain" size="sm" @click="skipRating(pendingRatingSessions.map(s => s.id))">Alle überspringen</AppButton>
                        </template>
                    </SectionHeader>
                    <AppCard flush>
                        <div class="divide-y divide-line">
                            <div v-for="session in pendingRatingSessions" :key="session.id">
                                <div v-if="ratingOpenId !== session.id" class="flex items-center">
                                <button @click="openRating(session)"
                                    class="flex min-w-0 flex-1 items-center justify-between gap-3 py-4 pl-5 pr-2 text-left transition-colors hover:bg-surface-2">
                                    <div class="flex min-w-0 items-center gap-3">
                                        <svg class="h-5 w-5 shrink-0 text-ink-3" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.7" aria-hidden="true" v-html="sessionType(session.type).icon" />
                                        <div class="min-w-0">
                                            <p class="truncate text-[15px] font-semibold text-ink">{{ session.activity_name || session.title || 'Einheit' }}</p>
                                            <p class="text-[13px] text-ink-3">
                                                {{ new Date(session.planned_date).toLocaleDateString('de-DE', {day:'2-digit', month:'short'}) }}
                                                {{ session.distance_km ? `· ${session.distance_km} km` : '' }}
                                            </p>
                                        </div>
                                    </div>
                                    <span class="shrink-0 rounded-full bg-surface-2 px-3 py-1.5 text-[13px] font-semibold text-ink">Bewerten</span>
                                </button>
                                <button type="button" :aria-label="'Nicht bewerten: ' + (session.activity_name || session.title || 'Einheit')"
                                    class="mr-3 flex h-11 w-11 shrink-0 items-center justify-center rounded-full text-ink-3 transition active:scale-90 hover:text-ink"
                                    @click="skipRating([session.id])">
                                    <svg class="h-[18px] w-[18px]" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M6 18 18 6M6 6l12 12" /></svg>
                                </button>
                                </div>

                                <div v-else class="px-5 py-4">
                                    <div class="mb-4 flex items-center justify-between">
                                        <div class="flex min-w-0 items-center gap-2">
                                            <svg class="h-5 w-5 shrink-0 text-ink-3" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.7" aria-hidden="true" v-html="sessionType(session.type).icon" />
                                            <p class="truncate text-[15px] font-bold text-ink">{{ session.activity_name || session.title || 'Einheit' }}</p>
                                        </div>
                                        <button @click="ratingOpenId = null" class="ml-2 shrink-0 text-lg leading-none text-ink-3 hover:text-ink"><svg class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M6 18 18 6M6 6l12 12" /></svg></button>
                                    </div>

                                    <p class="mb-2 text-[13px] font-semibold text-ink-2">Wie war die Einheit?</p>
                                    <div class="mb-4 flex items-center gap-1.5">
                                        <button v-for="star in 5" :key="star"
                                            @click="ratingStars = ratingStars === star ? 0 : star"
                                            class="flex h-10 w-10 items-center justify-center rounded-full text-lg transition"
                                            :class="star <= ratingStars ? 'scale-110 bg-warn-soft' : 'bg-surface-2 opacity-40 hover:opacity-70'"
                                        >⭐</button>
                                        <span class="ml-2 text-[13px] text-ink-3">{{ ['','Sehr schwer','Schwer','Okay','Gut','Top'][ratingStars] }}</span>
                                    </div>

                                    <p class="mb-2 text-[13px] font-semibold text-ink-2">Anstrengung (RPE)</p>
                                    <!--
                                        Zehn Knoepfe zu 36 Pixel passen auf dem
                                        Telefon nicht in eine Zeile: die Skala
                                        brach als 7 + 3 um und war als Skala
                                        nicht mehr lesbar. Zwei Reihen zu fuenf
                                        sind geordnet und besser zu treffen.
                                    -->
                                    <div class="mb-4 grid grid-cols-5 gap-1.5 sm:grid-cols-10">
                                        <button v-for="n in 10" :key="n"
                                            @click="ratingEffort = ratingEffort === n ? 0 : n"
                                            class="h-11 rounded-full text-[13px] font-bold transition active:scale-90 sm:h-9"
                                            :class="n === ratingEffort
                                                ? (n <= 3 ? 'bg-success text-white' : n <= 6 ? 'bg-warn text-white' : 'bg-danger text-white')
                                                : 'bg-surface-2 text-ink-3 hover:bg-surface-3'"
                                        >{{ n }}</button>
                                    </div>

                                    <textarea v-model="ratingNotes" rows="2" placeholder="Notizen (optional)…" class="z-input mb-3 resize-none" />

                                    <div class="flex items-center gap-3">
                                        <AppButton size="sm" block
                                            :loading="ratingSavingId === session.id"
                                            :disabled="!ratingStars && !ratingEffort && !ratingNotes"
                                            @click="submitRating(session.id)">Speichern</AppButton>
                                        <button type="button" class="shrink-0 text-[13px] font-semibold text-ink-3 hover:text-ink" @click="skipRating([session.id])">Nicht bewerten</button>
                                        <a v-if="session.activity_id" :href="activityHref(session.activity_id, '/dashboard')" class="shrink-0 text-[13px] text-ink-3 hover:text-ink">Details</a>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </AppCard>
                </section>

                <!--
                    Hier standen bis 04.12.2026 elf Module zum Sortieren (Form,
                    Locker/Hart, Tempo, Erholung, Aktivitäten, Rennen …). Heute
                    zeigt nur noch, was jetzt zu tun ist; der Rest steht in der
                    Statistik unter „Form“ und „Erholung“.
                -->
                <p class="pt-1 text-center">
                    <Link :href="route('statistics.index', { tab: 'form' })" class="text-[15px] font-semibold text-accent active:opacity-60">
                        Form, Locker/Hart und Tempo: in der Statistik
                    </Link>
                </p>

            </div>
        </div>

        <!-- Wellbeing Modal -->
        <!-- Wellbeing / plan-adjust toast -->
        <Transition enter-active-class="transition duration-300" enter-from-class="opacity-0 translate-y-4" leave-active-class="transition duration-200" leave-to-class="opacity-0 translate-y-4">
            <div v-if="wellbeingToast" class="fixed bottom-6 left-1/2 -translate-x-1/2 z-50 flex items-center gap-3 px-5 py-3 rounded-card shadow-xl text-sm font-medium"
                :class="wellbeingToast.type === 'ai'
                    ? 'bg-accent text-on-accent'
                    : 'bg-success text-white'">
                <ZoneSpinner v-if="wellbeingToast.type === 'ai'" class="h-4 w-4 shrink-0" />
                <svg v-else class="h-4 w-4 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.5"><path stroke-linecap="round" stroke-linejoin="round" d="m4.5 12.75 6 6 9-13.5"/></svg>
                {{ wellbeingToast.message }}
            </div>
        </Transition>

        <WellbeingSheet
            :show="showWellbeingModal"
            @close="showWellbeingModal = false"
            @saved="onWellbeingSaved"
        />

        <!-- ══════════════════════════════════════════════════
             ÜBERSICHT ANPASSEN
             ══════════════════════════════════════════════════
             Pfeile statt Ziehen: im Sheet kollidiert Ziehen mit dem
             Wischen, das das Sheet schliesst, und mit dem Scrollen. -->
        <SessionDetailSheet :session-id="detailSessionId" @close="detailSessionId = null" @changed="sessionChanged" />

        <!-- Wochenrückblick: Sonntagabend bis Montagabend im Coach-Block, danach unter „Was der Coach sich merkt“. -->
        <AppSheet dialog :show="showWeeklyReview" title="Deine Woche im Rückblick" :subtitle="weeklyReviewRange" @close="showWeeklyReview = false">
            <p v-if="props.weeklyReview" class="whitespace-pre-line text-[17px] leading-[25px] text-ink">{{ props.weeklyReview.content }}</p>
            <div class="mt-5 flex flex-wrap items-center gap-x-5 gap-y-2">
                <AppButton size="md" @click="showWeeklyReview = false; openChat()">Dem Coach antworten</AppButton>
                <Link :href="route('more.memory')" class="text-[16px] text-accent active:opacity-60">Frühere Rückblicke</Link>
            </div>
        </AppSheet>

        <AppSheet dialog :show="notifySheet" title="Benachrichtigungen" subtitle="Telegram, Push oder beides" @close="notifySheet = false; refreshStarter()">
            <NotificationChoice :vapid-public-key="notifyOptions.vapidPublicKey" :telegram="notifyOptions.telegram" @changed="refreshStarter" />
        </AppSheet>



        <!-- ══════════════════════════════════════════════════
             WOCHE ANPASSEN
             ══════════════════════════════════════════════════ -->
        <WeekAvailabilitySheet
            :show="weekSheet"
            :week="weekCheck?.weekStart ?? null"
            :days="weekCheck?.days ?? null"
            @close="weekSheet = false"
            @saved="weekSaved" />


        <!-- ══════════════════════════════════════════════════
             EINHEIT TAUSCHEN
             ═══════════════════════════════════════════════════
             Von Athleten gebaut und freigegeben. Geteilt wird die
             Struktur; die Paces stehen für DEINE Schwellenpace. -->
        <AppSheet :show="swapOpen" title="Einheit tauschen" @close="swapOpen = false">
            <div class="space-y-4">
                <p v-if="mainSlide?.title" class="text-[13px] text-ink-3">Heute steht: {{ mainSlide.title }}</p>

                <div v-if="!swapDetail" class="grid grid-cols-2 gap-1 rounded-[10px] bg-surface-2 p-0.5" role="tablist">
                    <button v-for="src in [['mine', 'Meine Workouts'], ['shared', 'Geteilt']]" :key="src[0]" type="button" role="tab"
                        :aria-selected="swapSource === src[0]"
                        class="h-8 rounded-[8px] text-[13px] font-semibold transition-colors"
                        :class="swapSource === src[0] ? 'bg-surface text-ink shadow-sm' : 'text-ink-2'"
                        @click="setSwapSource(src[0])">{{ src[1] }}</button>
                </div>

                <p v-if="!swapDetail" class="text-[13px] text-ink-3">
                    {{ swapSource === 'mine' ? 'Deine Workouts. Die Paces richten sich nach deiner Schwelle.' : 'Von anderen Athleten freigegeben. Die Paces sind für dich gerechnet.' }}
                </p>

                <p v-if="!swapHasPaces" class="rounded-field bg-warn-soft px-3 py-2 text-[13px] text-warn-ink">
                    Ohne Schwellenpace lassen sich keine Zielzeiten berechnen — die Struktur stimmt, die
                    Paces fehlen.
                </p>

                <p v-if="swapLoading" class="text-[13px] text-ink-3">Wird geladen …</p>

                <p v-else-if="!swapDetail && !Object.keys(swapGroups).length" class="text-[13px] text-ink-3">
                    <template v-if="swapSource === 'mine'">Du hast noch kein eigenes Workout. Unter „Ich → Workouts“ baust du eins.</template>
                    <template v-else>Noch hat niemand ein Workout freigegeben.</template>
                </p>

                <!-- ── Detailansicht: erst ansehen, dann entscheiden ── -->
                <template v-if="swapDetail">
                    <button class="text-[13px] text-ink-3 hover:text-ink" @click="swapDetail = null">
                        ← Zurück zur Auswahl
                    </button>

                    <div>
                        <h3 class="text-[17px] font-semibold text-ink">{{ swapDetail.name }}</h3>
                        <p class="mt-0.5 text-[13px] text-ink-3">
                            {{ swapTypes[swapDetail.type] ?? swapDetail.type }}<template v-if="!swapDetail.is_mine"> · von {{ swapDetail.author }}</template>
                            <span v-if="swapDetail.times_used"> · {{ swapDetail.times_used }}× genutzt</span>
                        </p>
                    </div>

                    <div class="flex flex-wrap gap-3 rounded-field bg-surface-2 px-3 py-2 text-[13px]">
                        <span v-if="swapDetail.duration_min">
                            <span class="font-semibold text-ink">{{ swapDetail.duration_min }}</span> min
                        </span>
                        <span v-if="swapDetail.distance_km">
                            <span class="font-semibold text-ink">{{ swapDetail.distance_km }}</span> km
                        </span>
                        <span v-if="swapDetail.pace_target">
                            <span class="font-semibold text-ink">{{ swapDetail.pace_target }}</span> /km
                        </span>
                        <span v-if="swapDetail.distance_m && !swapDetail.distance_km">
                            <span class="font-semibold text-ink">{{ Number(swapDetail.distance_m).toLocaleString('de-DE') }}</span> m
                        </span>
                        <span v-if="swapDetail.pace_100m">
                            <span class="font-semibold text-ink">{{ swapDetail.pace_100m }}</span> /100 m
                        </span>
                    </div>

                    <p v-if="swapDetail.description" class="whitespace-pre-line text-[14px] text-ink-2">
                        {{ swapDetail.description }}
                    </p>
                    <p v-else class="text-[13px] text-ink-3 italic">Keine Beschreibung hinterlegt.</p>

                    <!-- Die Struktur, Abschnitt für Abschnitt. -->
                    <div v-if="swapDetail.steps?.length" class="space-y-1.5">
                        <p class="text-[13px] font-medium text-ink-2">Ablauf</p>

                        <div v-for="(st, i) in swapDetail.steps" :key="i"
                            class="flex items-baseline gap-2 rounded-field bg-surface px-3 py-2">
                            <span class="shrink-0 rounded-full px-2 py-0.5 text-[11px] font-medium"
                                :class="stepTone[st.type] ?? 'bg-surface-2 text-ink-3'">
                                {{ (st.swim && { warmup: 'Einschwimmen', cooldown: 'Ausschwimmen' }[st.type]) || stepLabel[st.type] || st.type }}
                            </span>
                            <div class="min-w-0">
                                <p class="text-[14px] text-ink">
                                    <span v-if="st.repetitions" class="font-semibold">{{ st.repetitions }}× </span>{{ st.label }}
                                </p>
                                <p class="text-[12px] text-ink-3">{{ stepLine(st) }}</p>
                            </div>
                        </div>
                    </div>

                    <!-- Kraft: die Übungen mit Sätzen statt Abschnitten. -->
                    <div v-if="swapDetail.exercises?.length" class="space-y-1.5">
                        <div v-for="x in swapDetail.exercises" :key="x.key"
                            class="flex items-center gap-3 rounded-field bg-surface-2 px-3 py-2">
                            <img v-if="x.image_url" :src="x.image_url" alt="" class="h-10 w-10 shrink-0 rounded-[8px] bg-[#D8F1FD] object-cover" loading="lazy" />
                            <span class="min-w-0 flex-1 truncate text-[14px] text-ink">{{ x.name }}</span>
                            <span class="shrink-0 text-[13px] text-ink-3">{{ x.label }}</span>
                        </div>
                    </div>

                    <div v-if="swapDetail.tags?.length" class="flex flex-wrap gap-1">
                        <span v-for="t in swapDetail.tags" :key="t"
                            class="rounded-full bg-surface-2 px-2 py-0.5 text-[11px] text-ink-3">{{ t }}</span>
                    </div>

                    <div class="flex flex-col gap-2 pt-1">
                        <AppButton block :disabled="swapBusy !== null" @click="applyWorkout(swapDetail)">
                            Heute statt {{ mainSlide?.title }}
                        </AppButton>
                        <AppButton variant="plain" block :disabled="swapBusy !== null" @click="swapDetail = null">
                            Doch nicht
                        </AppButton>
                    </div>

                    <p class="text-[12px] text-ink-3">
                        Ersetzt deine heutige Einheit „{{ mainSlide?.title }}“ und bleibt dann stehen —
                        auch wenn der Plan neu berechnet wird.
                    </p>

                    <div v-if="!swapDetail.is_mine" class="border-t border-line pt-3">
                        <button v-if="!reportOpen" type="button" class="text-[13px] text-ink-3 active:opacity-60" @click="reportOpen = true">
                            Workout melden
                        </button>
                        <div v-else class="space-y-2">
                            <p class="text-[13px] text-ink-2">Was stimmt nicht? Wir sehen es uns an, und du siehst das Workout nicht mehr.</p>
                            <textarea v-model="reportReason" rows="2" maxlength="500" placeholder="Grund (optional)"
                                class="w-full rounded-field border-line bg-surface px-3 py-2 text-[16px] text-ink focus:border-accent focus:ring-accent/40" />
                            <div class="flex gap-2">
                                <AppButton variant="secondary" :disabled="reportBusy" @click="reportWorkout(swapDetail)">Melden</AppButton>
                                <AppButton variant="plain" :disabled="reportBusy" @click="reportOpen = false">Abbrechen</AppButton>
                            </div>
                        </div>
                    </div>
                </template>

                <template v-else>
                    <p v-if="reportedName" class="rounded-field bg-success-soft px-3 py-2 text-[13px] text-success-ink">
                        Danke. „{{ reportedName }}“ ist gemeldet und für dich ausgeblendet.
                    </p>
                    <!-- Nach Lauftyp: die Frage lautet „ich habe Bock auf Intervalle", nicht
                         „ich suche Workout 47". -->
                    <div class="flex flex-wrap gap-2">
                        <button
                            v-for="(list, type) in swapGroups" :key="type"
                            class="rounded-full px-3 py-1 text-xs font-medium transition-colors"
                            :class="swapCategory === type
                                ? 'bg-accent text-on-accent'
                                : 'bg-surface-2 text-ink-2 hover:bg-surface-3'"
                            @click="swapCategory = type">
                            {{ swapTypes[type] ?? type }} ({{ list.length }})
                        </button>
                    </div>

                    <div class="space-y-2">
                        <button
                            v-for="w in (swapGroups[swapCategory] ?? [])" :key="w.id"
                            class="w-full rounded-card border border-line bg-surface px-4 py-3 text-left transition-colors hover:bg-surface-2"
                            @click="swapDetail = w">
                            <div class="flex items-baseline justify-between gap-2">
                                <span class="text-[15px] font-medium text-ink">{{ w.name }}</span>
                                <span v-if="!w.is_mine" class="shrink-0 text-[12px] text-ink-3">von {{ w.author }}</span>
                            </div>

                            <p class="mt-0.5 text-[13px] text-ink-2">{{ workoutSummary(w) }}</p>
                            <StepProfile v-if="w.steps?.length" :steps="w.steps" :height="18" class="mt-2" />
                            <p v-if="w.exercises?.length" class="mt-1 line-clamp-2 text-[12px] text-ink-3">{{ w.exercises.map(x => x.name).join(' · ') }}</p>
                            <p v-if="w.description" class="mt-1 text-[12px] text-ink-3">{{ w.description }}</p>

                            <p v-if="w.steps?.length" class="mt-2 text-[12px] text-ink-3">
                                <span v-for="(st, i) in w.steps" :key="i">
                                    <span v-if="st.repetitions">{{ st.repetitions }}× </span><span>{{ st.label }}</span><span
                                        v-if="stepAmount(st)">, {{ stepAmount(st) }}</span><span v-if="i < w.steps.length - 1"> · </span>
                                </span>
                            </p>
                        </button>
                    </div>
                </template>
            </div>
        </AppSheet>

        <PersonalRecordMoment v-if="personalRecord && !prDismissed"
            :record="personalRecord" :message="coachPrMessage" @close="dismissPr" />
        <RaceDoneMoment v-if="showRace" :race="raceRun" @close="closeRace" />
        <WeekDoneMoment v-if="showWeek" :week="weekDone" @close="closeWeek" />
        <WrappedTeaser v-if="showWrapped" :teaser="wrappedTeaser" @close="wrappedSeen = true" />
        <PointsMoment v-if="showPoints" :card="pointsCard" @close="closePoints" />
        <WeekShareSheet :show="weekShareOpen" :week="props.today.week" :context="heroContext" :race="props.raceCard" @close="weekShareOpen = false" />
    </AuthenticatedLayout>
</template>

<style scoped>
.activities-scroll::-webkit-scrollbar {
    display: none;
}
</style>
