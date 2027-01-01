<script setup>
import { clearWidget } from '@/Composables/useWidget';
import { usePush } from '@/Composables/usePush';
import { isAndroidApp, isIosApp, isNativeApp } from '@/Composables/useNativeApp';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, useForm, usePage, Link, router } from '@inertiajs/vue3';
import InputError from '@/Components/InputError.vue';
import AppSheet from '@/Components/UI/AppSheet.vue';
import AppButton from '@/Components/UI/AppButton.vue';
import PartnerLogo from '@/Components/Brand/PartnerLogo.vue';
import ConfirmSheet from '@/Components/UI/ConfirmSheet.vue';
import AppleHealthCard from '@/Components/Settings/AppleHealthCard.vue';
import HealthConnectCard from '@/Components/Settings/HealthConnectCard.vue';
import PolarConnection from '@/Components/Settings/PolarConnection.vue';
import WhoopConnection from '@/Components/Settings/WhoopConnection.vue';
import SuuntoConnection from '@/Components/Settings/SuuntoConnection.vue';
import IntervalsConnection from '@/Components/Settings/IntervalsConnection.vue';
import RouvyConnection from '@/Components/Settings/RouvyConnection.vue';
import AppleWatchCard from '@/Components/Settings/AppleWatchCard.vue';
import SegmentedControl from '@/Components/UI/SegmentedControl.vue';
import PageHeader from '@/Components/UI/PageHeader.vue';
import BackLink from '@/Components/UI/BackLink.vue';
import { useNewNav } from '@/Composables/useNewNav';
import FormGroup from '@/Components/UI/FormGroup.vue';
import FormRow from '@/Components/UI/FormRow.vue';
import Toggle from '@/Components/UI/Toggle.vue';
import { ref, computed, watch, nextTick, onMounted, onBeforeUnmount } from 'vue';
import axios from 'axios';
import CoachAvatar from '@/Components/Coach/CoachAvatar.vue';
import ZoneSpinner from '@/Components/Loader/ZoneSpinner.vue';

const props = defineProps({
    mustVerifyEmail:       Boolean,
    hasPassword:           { type: Boolean, default: true },
    status:                String,
    stravaConnected:       Boolean,
    stravaAccount:         Object,
    notificationSettings:  Object,
    vapidPublicKey:        String,
    athleteStats:          Object,
    coaches:               { type: Array, default: () => [] },
    // Unter der Coach-Wahl: der Coach ändert den Ton, nicht den Plan.
    coachNote:             { type: String, default: '' },
    activeCoach:           { type: Object, default: null },
    personalRecords:       { type: Array, default: () => [] },
    prHistory:             { type: Object, default: () => ({}) },
    telegram:              { type: Object, default: () => ({ available: false, linked: false }) },
    calendarFeed:          { type: Object, default: null },
    garminOfficial:        { type: Object, default: () => ({ available: false, connection: null }) },
    coros:                 { type: Object, default: () => ({ available: false, connection: null }) },
    polar:                 { type: Object, default: () => ({ available: false, connection: null }) },
    whoop:                 { type: Object, default: () => ({ available: false, connection: null }) },
    suunto:                { type: Object, default: () => ({ available: false, connection: null }) },
    intervals:             { type: Object, default: () => ({ available: false, connection: null }) },
    rouvy:                 { type: Object, default: () => ({ available: false, connection: null }) },
    activitySource:        { type: Object, default: () => ({ current: 'strava', usable: [] }) },
    appleHealth:           { type: Object, default: () => ({ consent_at: null, watch_metrics: false, synced_at: null }) },
    appleWatch:            { type: Object, default: null },
});

const page = usePage();
const user = computed(() => page.props.auth.user);
// Kommt der Athlet von Garmin zurück, landet er direkt bei den Verbindungen —
// sonst sähe er die Rückmeldung zum Verbinden gar nicht.
const backFromGarmin = !!props.garminOfficial?.status || !!props.coros?.status || !!props.polar?.status || !!props.whoop?.status || !!props.suunto?.status || !!props.intervals?.status || !!props.rouvy?.status;
// „Ich“ und „Einstellungen“ verlinken direkt in einen Abschnitt (/profile?section=connections).
const SECTION_KEYS = ['personal', 'coach', 'notifications', 'connections', 'security', 'account'];
const query = typeof window !== 'undefined' ? new URLSearchParams(window.location.search) : null;
const requestedSection = query?.get('section') ?? null;
// Zurück führt dorthin, woher die Zeile kam: „Einstellungen“ hängt `from` an, „Ich“ nicht.
const navPreview = useNewNav();
const cameFrom = query?.get('from') === 'einstellungen'
    ? { label: 'Einstellungen', href: route('more.settings') }
    : { label: 'Ich', href: route('more') };
const startSection = backFromGarmin ? 'connections' : (SECTION_KEYS.includes(requestedSection) ? requestedSection : null);
const activeTab = ref(startSection ?? 'personal');

// Strava nur nach Freischaltung (Jan, 03.11.2026); wer verbunden ist, behält es.
const stravaOffered = computed(() => !!usePage().props.auth?.strava);
function connectionsHint() {
    const on = [props.garminOfficial?.connection && 'Garmin', props.stravaConnected && 'Strava'].filter(Boolean);
    return on.length ? `${on.join(' und ')} verbunden` : 'Uhr noch nicht verbunden';
}

// Alle vier Zahlen beziehen sich auf Laeufe — deshalb steht hier "Läufe"
// und nicht "Aktivitäten": Radtouren und Schwimmen zaehlen nicht mit.
const heroStats = computed(() => [
    { label: 'Läufe',        value: props.athleteStats?.total_runs ?? 0 },
    { label: 'Kilometer',    value: Number(props.athleteStats?.total_km ?? 0).toLocaleString('de-DE', { maximumFractionDigits: 0 }) },
    { label: 'Längster',     value: Number(props.athleteStats?.longest_km ?? 0).toLocaleString('de-DE', { maximumFractionDigits: 1 }), unit: 'km' },
    { label: 'Ø Pace',       value: props.athleteStats?.avg_pace   ?? '–' },
]);

const tabs = [
    { key: 'personal',      label: 'Persönlich',         hint: () => user.value?.name },
    { key: 'coach',         label: 'Mein Coach',         short: 'Coach',         hint: () => savedCoachName.value },
    { key: 'notifications', label: 'Benachrichtigungen', short: 'Mitteilungen', hint: () => null },
    { key: 'connections',   label: 'Verbindungen',       hint: () => connectionsHint() },
    { key: 'security',      label: 'Sicherheit',         hint: () => null },
    { key: 'account',       label: 'Konto',              hint: () => null },
];

/**
 * Auf dem Telefon ist das Profil eine Einstellungsliste, kein Reiterband.
 *
 * Sieben Reiter ergaben eine Leiste von 802 Pixeln bei 343 sichtbaren:
 * zweieinhalb Reiter zu sehen, viereinhalb hinter dem rechten Rand.
 * Benachrichtigungen, Verbindungen, Sicherheit und Konto waren damit
 * praktisch versteckt. Ab lg bleibt es beim Reiterband — dort ist der Platz
 * da, und der Wechsel ohne Seitenwechsel ist bequemer.
 */
const sectionOpen = ref(!!startSection);

function openSection(key) {
    activeTab.value = key;
    sectionOpen.value = true;
    nextTick(() => window.scrollTo({ top: 0 }));
}

const activeTabLabel = computed(() => tabs.find(t => t.key === activeTab.value)?.label ?? '');

const distanceOptions = ['5 km', '10 km', 'Halbmarathon', 'Marathon', 'Ultra'];

// ── Coach selection ────────────────────────────────────────────────────────
const selectedCoachId  = ref(props.activeCoach?.id ?? null);
const coachSaving      = ref(false);
const coachSaved       = ref(false);
const savedCoachName   = ref(props.activeCoach?.name ?? null);

const selectedCoach = computed(() => props.coaches?.find(c => c.id === selectedCoachId.value));

const specialtyLabels = { motivator: 'Motivator', strategist: 'Strategin', companion: 'Begleiter', ultra: 'Ultra' };

// Wie in den iOS-Einstellungen: antippen heißt auswählen, ohne Sichern-Knopf.
function chooseCoach(id) {
    if (id === selectedCoachId.value && savedCoachName.value) return;
    selectedCoachId.value = id;
    saveCoach();
}

async function saveCoach() {
    if (!selectedCoachId.value) return;
    coachSaving.value = true;
    coachSaved.value  = false;
    try {
        await axios.patch(route('profile.coach'), { coach_id: selectedCoachId.value });
        savedCoachName.value     = selectedCoach.value?.name ?? null;
        coachSaved.value = true;
        setTimeout(() => coachSaved.value = false, 4000);
    } finally {
        coachSaving.value = false;
    }
}

// ── Avatar upload + crop ─────────────────────────────────────────────────────
const avatarInput    = ref(null);
const avatarPreview  = ref(null);
const avatarUploading = ref(false);
const avatarImgError  = ref(false);

// Crop modal state
const showCropModal  = ref(false);
const cropImageSrc   = ref('');
const cropperEl      = ref(null);   // the <img> inside the modal
let   cropperInstance = null;

function triggerAvatarUpload() {
    avatarInput.value?.click();
}

// When user selects a file → open crop modal instead of uploading directly
function onAvatarChange(e) {
    const file = e.target.files[0];
    if (!file) return;
    // Reset input so same file can be re-selected
    e.target.value = '';

    const reader = new FileReader();
    reader.onload = (ev) => {
        cropImageSrc.value = ev.target.result;
        showCropModal.value = true;
        nextTick(initCropper);
    };
    reader.readAsDataURL(file);
}

async function initCropper() {
    if (!cropperEl.value) return;
    // Lazy-load cropperjs
    const [Cropper, _css] = await Promise.all([
        import('cropperjs').then(m => m.default),
        import('cropperjs/dist/cropper.css'),
    ]);
    if (cropperInstance) { cropperInstance.destroy(); cropperInstance = null; }
    cropperInstance = new Cropper(cropperEl.value, {
        aspectRatio: 1,
        viewMode:    1,
        dragMode:    'move',
        autoCropArea: 0.85,
        cropBoxResizable: false,
        cropBoxMovable:   false,
        center: true,
        guides: false,
        background: false,
        highlight:  false,
    });
}

function closeCropModal() {
    if (cropperInstance) { cropperInstance.destroy(); cropperInstance = null; }
    showCropModal.value = false;
    cropImageSrc.value  = '';
}

async function confirmCrop() {
    if (!cropperInstance) return;
    avatarUploading.value = true;

    try {
        // Export cropped canvas at 400×400
        const canvas = cropperInstance.getCroppedCanvas({ width: 400, height: 400, imageSmoothingQuality: 'high' });
        const blob   = await new Promise(resolve => canvas.toBlob(resolve, 'image/jpeg', 0.9));

        // Preview immediately
        avatarPreview.value  = canvas.toDataURL('image/jpeg', 0.9);
        avatarImgError.value = false;
        closeCropModal();

        // Upload
        const formData = new FormData();
        formData.append('avatar', blob, 'avatar.jpg');
        await axios.post(route('profile.avatar'), formData, { headers: { 'Content-Type': 'multipart/form-data' } });
    } catch {
        avatarPreview.value = null;
    } finally {
        avatarUploading.value = false;
    }
}

onBeforeUnmount(() => {
    if (cropperInstance) { cropperInstance.destroy(); cropperInstance = null; }
});

const avatarUrl = computed(() => {
    if (avatarPreview.value) return avatarPreview.value;
    if (user.value.avatar && !avatarImgError.value) return '/storage/' + user.value.avatar;
    return null;
});

const initials = computed(() => {
    const parts = (user.value.name ?? '').trim().split(' ');
    if (parts.length >= 2) return (parts[0][0] + parts[parts.length - 1][0]).toUpperCase();
    return (user.value.name ?? 'U').slice(0, 2).toUpperCase();
});

// ── Push Notification state ──────────────────────────────────────────────────
const nativeApp = isNativeApp();
const iosApp = isIosApp();
const androidApp = isAndroidApp();
const {
    supported: pushSupported, permission: pushPermission, subscribed: pushSubscribed,
    loading: pushLoading, error: pushError, subscribe: subscribePush, unsubscribe: unsubscribePush,
} = usePush(props.vapidPublicKey);
const pushTestSent     = ref(false);

const notifSettings = ref({
    wellbeing_reminder_time: props.notificationSettings?.wellbeing_reminder_time ?? '08:00',
    notify_threshold_pace:   props.notificationSettings?.notify_threshold_pace ?? true,
    notify_plan_updated:     props.notificationSettings?.notify_plan_updated ?? true,
    notify_monthly_review:   props.notificationSettings?.notify_monthly_review ?? true,
    notify_coach_checkins:   props.notificationSettings?.notify_coach_checkins ?? true,
});
const notifSaving = ref(false);
const notifSaved  = ref(false);

// Newsletter opt-in/out
const newsletterOptIn  = ref(user.value?.newsletter_opt_in ?? true);
const newsletterSaving = ref(false);
const newsletterSaved  = ref(false);

async function toggleNewsletter() {
    newsletterSaving.value = true;
    try {
        await axios.post(route('newsletter.preference'), { newsletter_opt_in: newsletterOptIn.value });
        newsletterSaved.value = true;
        setTimeout(() => { newsletterSaved.value = false; }, 2500);
    } finally {
        newsletterSaving.value = false;
    }
}

async function sendTestPush() {
    try { await axios.post(route('push.test')); pushTestSent.value = true; setTimeout(() => { pushTestSent.value = false; }, 3000); }
    catch (e) { pushError.value = e?.response?.data?.error ?? 'Test fehlgeschlagen.'; }
}

// Schalter wirken sofort, wie überall auf iOS.
function setNotif(key, value) {
    notifSettings.value[key] = value;
    saveNotifSettings();
}

async function saveNotifSettings() {
    notifSaving.value = true;
    try { await axios.patch(route('push.settings'), notifSettings.value); notifSaved.value = true; setTimeout(() => { notifSaved.value = false; }, 2500); }
    finally { notifSaving.value = false; }
}

// ── Personal info form ───────────────────────────────────────────────────────
const profileForm = useForm({
    name:              user.value.name,
    email:             user.value.email,
    bio:               user.value.bio ?? '',
    location:          user.value.location ?? '',
    birth_year:        user.value.birth_year ?? '',
    favorite_distance: user.value.favorite_distance ?? '',
});

// ── Password form ────────────────────────────────────────────────────────────
const passwordInput = ref(null);
const currentPasswordInput = ref(null);
const passwordForm = useForm({ current_password: '', password: '', password_confirmation: '' });

const updatePassword = () => {
    passwordForm.put(route('password.update'), {
        preserveScroll: true,
        onSuccess: () => passwordForm.reset(),
        onError: () => {
            if (passwordForm.errors.password) { passwordForm.reset('password', 'password_confirmation'); passwordInput.value?.focus(); }
            if (passwordForm.errors.current_password) { passwordForm.reset('current_password'); currentPasswordInput.value?.focus(); }
        },
    });
};

// ── Persönliche Rekorde ─────────────────────────────────────────────────────
const hasAnyPr = computed(() => (props.personalRecords ?? []).some(d => d.entries.length > 0));
const prDistances = computed(() => (props.personalRecords ?? []).filter(d => d.entries.length > 0));
const medal = (rank) => String(rank);

/**
 * Der Verlauf der Bestzeit einer Distanz.
 *
 * Vorher zeichnete die Linie jeden einzelnen Best-Effort, den Strava je
 * gemeldet hat — bei 89 Läufen also 89 Punkte, überwiegend lockere
 * Dauerläufe. Zwischen Minimum und Maximum normiert ergab das ein Zickzack,
 * in dem jeder ruhige Lauf ein Ausschlag war. Es stand neben einer Karte
 * mit der Überschrift „Persönliche Rekorde" und zeigte alles außer denen.
 *
 * Gezeichnet wird jetzt das laufende Minimum: die Treppe, auf der sich die
 * Bestzeit verbessert hat. Sie kann nur fallen, steht also nie im
 * Widerspruch zu den drei Zeiten darunter — und eine flache Linie heißt
 * schlicht: seit dem ersten Mal nicht mehr unterboten.
 */
function prTrend(key) {
    const pts = props.prHistory?.[key] ?? [];
    if (pts.length < 2) return null;

    let best = Infinity;
    const records = pts.map(p => {
        best = Math.min(best, p.elapsed_time);
        return { date: p.date, time: best };
    });

    const first = records[0].time;
    const last  = records[records.length - 1].time;
    const range = (first - last) || 1;

    const w = 96, h = 24, n = records.length;

    // Ohne jede Verbesserung ist die Treppe eine Gerade — dann zeigt eine
    // Linie auf halber Hoehe ehrlicher an, dass sich nichts getan hat, als
    // eine, die am oberen Rand klebt.
    const path = records.map((r, i) => {
        const x = (i / (n - 1)) * w;
        const y = first === last ? h / 2 : h - 2 - ((first - r.time) / range) * (h - 4);
        return (i === 0 ? 'M' : 'L') + x.toFixed(1) + ' ' + y.toFixed(1);
    }).join(' ');

    const gained = Math.round(first - last);

    return {
        path,
        w, h,
        endX: w,
        endY: first === last ? h / 2 : 2,
        gained,
        label: gained > 0
            ? `−${formatGain(gained)} seit ${monthLabel(records[0].date)}`
            : `unverändert seit ${monthLabel(records[0].date)}`,
    };
}

/** „27 s" oder „1:12" — Sekunden bleiben Sekunden, ab einer Minute wird es Zeit. */
function formatGain(sec) {
    if (sec < 60) return `${sec} s`;
    return `${Math.floor(sec / 60)}:${String(sec % 60).padStart(2, '0')} min`;
}

function monthLabel(iso) {
    return new Date(iso + 'T00:00:00').toLocaleDateString('de-DE', { month: 'short', year: '2-digit' });
}

// ── Delete account ───────────────────────────────────────────────────────────
const confirmingDeletion  = ref(false);
const deletePasswordInput = ref(null);
const deleteForm = useForm({ password: '', confirm: '', reason: '' });

const confirmDeletion = () => { confirmingDeletion.value = true; nextTick(() => deletePasswordInput.value?.focus()); };
const deleteAccount = () => {
    deleteForm.delete(route('profile.destroy'), {
        preserveScroll: true,
        // Wie beim Abmelden: Widget, gespeicherte Seiten und das Bild von Heute gehen mit.
        onSuccess: () => { clearWidget(); closeDeleteModal(); },
        onError:   () => deletePasswordInput.value?.focus(),
        onFinish:  () => deleteForm.reset(),
    });
};
const closeDeleteModal = () => { confirmingDeletion.value = false; deleteForm.clearErrors(); deleteForm.reset(); };

// ── Strava disconnect ────────────────────────────────────────────────────────
const confirmStravaDisconnect = ref(false);
const stravaDisconnectForm = useForm({});
const disconnectStrava = () => { stravaDisconnectForm.delete(route('strava.disconnect'), { onSuccess: () => { confirmStravaDisconnect.value = false; } }); };

// ── Telegram ─────────────────────────────────────────────────────────────────
// Verbinden öffnet den Bot mit einem Einmal-Code (Inertia::location auf t.me).
const telegramForm = useForm({});
const linkTelegram   = () => telegramForm.post(route('telegram.link'));
const unlinkTelegram = () => telegramForm.delete(route('telegram.unlink'), { preserveScroll: true });

// ── Kalender-Abo ─────────────────────────────────────────────────────────────
// Die URL ist geheim: wer sie hat, sieht den Plan. Neu erzeugen macht die alte tot.
const calendarForm   = useForm({});
const calendarCopied = ref(false);
const confirmCalendarRenew = ref(false);
const createCalendarFeed = () => calendarForm.post(route('calendar-feed.store'), {
    preserveScroll: true,
    onSuccess: () => { confirmCalendarRenew.value = false; },
});
const removeCalendarFeed = () => calendarForm.delete(route('calendar-feed.destroy'), { preserveScroll: true });
const copyCalendarUrl = async () => {
    try {
        await navigator.clipboard.writeText(props.calendarFeed.url);
        calendarCopied.value = true;
        setTimeout(() => { calendarCopied.value = false; }, 2000);
    } catch {
        window.prompt('Adresse kopieren:', props.calendarFeed.url);
    }
};

// ── Garmin-Verbindung (OAuth) ────────────────────────────────────────────────
const showGarminForm = ref(false);

// Die Einwilligung ist Pflicht: Garmin verlangt sie für die KI-Auswertung.
const garminConsent        = ref(false);
const garminOAuthBusy      = ref(false);

const garminOfficialConnection = computed(() => props.garminOfficial?.connection ?? null);
const garminLinked = computed(() => !!garminOfficialConnection.value);
const garminGranted = computed(() => {
    const c = garminOfficialConnection.value;
    if (!c) return '';
    return [c.activities && 'Aktivitäten', c.health && 'Erholungswerte', c.workouts && 'Workouts'].filter(Boolean).join(', ');
});

function connectGarminOfficial() {
    if (!garminConsent.value) return;
    garminOAuthBusy.value = true;
    router.post(route('garmin.connect'), { ai_consent: true }, {
        onFinish: () => { garminOAuthBusy.value = false; },
    });
}

// Plan automatisch auf die Uhr (Training API, die nächsten 7 Tage).
const garminWorkoutSync = ref(props.garminOfficial?.workoutSync ?? true);
function toggleGarminWorkoutSync() {
    const enabled = !garminWorkoutSync.value;
    garminWorkoutSync.value = enabled;
    router.patch(route('profile.garmin-workout-sync'), { enabled }, {
        preserveScroll: true,
        onError: () => { garminWorkoutSync.value = !enabled; },
    });
}

function disconnectGarminOfficial() {
    garminOAuthBusy.value = true;
    router.delete(route('garmin.connection.destroy'), {
        preserveScroll: true,
        onFinish: () => { garminOAuthBusy.value = false; },
    });
}

// ── COROS (MCP): nur Workouts auf die Uhr, heute und morgen ─────────────────
const corosConnection = computed(() => props.coros?.connection ?? null);
const corosBusy = ref(false);
const corosWorkoutSync = ref(props.coros?.connection?.workout_sync ?? true);
// Daten von COROS nur mit Einwilligung (COROS-Bedingung). Beim Verbinden
// freiwillig — ohne Haken gehen nur Workouts auf die Uhr.
const corosConsent = ref(false);
const corosReadsData = ref(props.coros?.connection?.reads_data ?? false);
watch(() => props.coros?.connection?.reads_data, (v) => { corosReadsData.value = !!v; });
function connectCoros() {
    corosBusy.value = true;
    router.post(route('coros.connect'), { ai_consent: corosConsent.value }, { onFinish: () => { corosBusy.value = false; } });
}
function toggleCorosDataImport() {
    const enabled = !corosReadsData.value;
    corosReadsData.value = enabled;
    router.patch(route('coros.data-import'), { enabled, ai_consent: enabled }, {
        preserveScroll: true,
        onError: () => { corosReadsData.value = !enabled; },
    });
}
function disconnectCoros() {
    corosBusy.value = true;
    router.delete(route('coros.connection.destroy'), {
        preserveScroll: true,
        onFinish: () => { corosBusy.value = false; },
    });
}
function toggleCorosWorkoutSync() {
    const enabled = !corosWorkoutSync.value;
    corosWorkoutSync.value = enabled;
    router.patch(route('coros.workout-sync'), { enabled }, {
        preserveScroll: true,
        onError: () => { corosWorkoutSync.value = !enabled; },
    });
}

// ── Aktivitäten kommen von ───────────────────────────────────────────────────
// Eine Quelle pro Athlet. Wählbar nur, wenn mindestens zwei liefern können
// (Strava verbunden, Garmin mit Freigabe, COROS, Apple Health oder Health Connect mit Einwilligung).
const activitySourceOptions = computed(() => [
    { value: 'strava', label: 'Strava' }, { value: 'garmin', label: 'Garmin' }, { value: 'coros', label: 'COROS' },
    { value: 'suunto', label: 'Suunto' }, { value: 'polar', label: 'Polar' }, { value: 'whoop', label: 'WHOOP' }, { value: 'apple', label: 'Apple' },
    { value: 'health_connect', label: 'Health Connect' },
].filter((o) => (props.activitySource?.usable ?? []).includes(o.value)));
const activitySourceChoosable = computed(() => (props.activitySource?.usable ?? []).length > 1);
const activitySourceValue = ref(props.activitySource?.current ?? 'strava');
watch(activitySourceValue, (source, previous) => {
    if (source === props.activitySource?.current) return;
    router.patch(route('profile.activity-source'), { source }, {
        preserveScroll: true,
        onError: () => { activitySourceValue.value = previous; },
    });
});

// ── Helpers ──────────────────────────────────────────────────────────────────
// Die Formularfelder der App liegen in app.css (.z-input) — hier nur der Verweis.
const inputClass = 'z-input';
</script>

<template>
    <Head title="Profil" />
    <AuthenticatedLayout>
        <!--
            Redesign 29.10.2026: das Profil war die letzte Seite in der alten
            Optik — Karten mit eigener Kopfzeile, graue Kästen darin, kleine
            Schrift, selbstgebaute Schalter. Jetzt gruppierte Listen wie in den
            iOS-Einstellungen (FormGroup/FormRow/Toggle), dieselben wie auf „Mehr“.
            Auf dem Telefon ist ein Abschnitt eine Unterseite; ab lg wechselt
            eine Segmentleiste zwischen den Abschnitten.
        -->
        <div class="min-h-screen bg-canvas">
            <!-- Kopf: Telefon im Abschnitt mit Zurück, sonst „Profil" -->
            <header v-if="sectionOpen" class="px-4 pb-2 pt-2 lg:hidden">
                <div v-if="requestedSection && navPreview" class="mb-1"><BackLink :href="cameFrom.href" :label="cameFrom.label" /></div>
                <button v-else type="button"
                    class="-ml-2 mb-1 inline-flex items-center gap-0.5 rounded-field px-2 py-1 text-[17px] text-accent transition-[opacity,transform] duration-150 ease-out-strong active:scale-[0.97]"
                    @click="requestedSection ? router.visit(cameFrom.href) : (sectionOpen = false)">
                    <svg class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.4"><path stroke-linecap="round" stroke-linejoin="round" d="M15.75 19.5 8.25 12l7.5-7.5" /></svg>
                    {{ requestedSection ? cameFrom.label : 'Profil' }}
                </button>
                <h1 class="text-[34px] font-extrabold leading-[41px] tracking-[-0.035em] text-ink">{{ activeTabLabel }}</h1>
            </header>
            <PageHeader width="max-w-3xl" title="Profil" :class="sectionOpen ? 'hidden lg:block' : ''" />

            <div class="mx-auto max-w-3xl space-y-7 px-4 pb-10 pt-3 lg:px-8">

                <!-- ══ Athlet ══ -->
                <section :class="sectionOpen ? 'hidden lg:block' : ''">
                    <div class="rounded-card bg-surface p-4">
                        <div class="flex items-center gap-4">
                            <button type="button" @click="triggerAvatarUpload"
                                class="group relative flex h-[72px] w-[72px] shrink-0 items-center justify-center overflow-hidden rounded-full bg-accent transition active:scale-[0.97]"
                                aria-label="Profilbild ändern">
                                <img v-if="avatarUrl" :src="avatarUrl" alt="" class="absolute inset-0 h-full w-full object-cover" @error="avatarImgError = true" />
                                <span v-else class="select-none text-[26px] font-bold text-white">{{ initials }}</span>
                                <span v-if="avatarUploading" class="absolute inset-0 flex items-center justify-center bg-black/50">
                                    <ZoneSpinner class="h-6 w-6 text-white" />
                                </span>
                            </button>
                            <input ref="avatarInput" type="file" accept="image/*" class="hidden" @change="onAvatarChange" />
                            <div class="min-w-0 flex-1">
                                <p class="truncate text-[22px] font-bold leading-7 text-ink">{{ user.name }}</p>
                                <p class="truncate text-[15px] text-ink-3">
                                    {{ [user.location, user.favorite_distance, user.birth_year ? `${new Date().getFullYear() - user.birth_year} Jahre` : null].filter(Boolean).join(' · ') || user.email }}
                                </p>
                                <button type="button" class="mt-0.5 text-[15px] text-accent active:opacity-60" @click="triggerAvatarUpload">Foto ändern</button>
                            </div>
                        </div>
                        <p v-if="user.bio" class="mt-3 text-[15px] leading-snug text-ink-2">{{ user.bio }}</p>
                    </div>

                    <div class="mt-3 grid grid-cols-2 gap-3 sm:grid-cols-4">
                        <div v-for="stat in heroStats" :key="stat.label" class="rounded-card bg-surface px-4 py-3">
                            <p class="text-[13px] text-ink-3">{{ stat.label }}</p>
                            <p class="mt-0.5 font-rounded text-[28px] font-bold leading-8 tracking-[-0.02em] text-ink">
                                {{ stat.value }}<span v-if="stat.unit" class="ml-1 text-[15px] font-semibold text-ink-3">{{ stat.unit }}</span>
                            </p>
                        </div>
                    </div>
                </section>

                <!-- ══ Bestzeiten ══ -->
                <FormGroup v-if="hasAnyPr" title="Bestzeiten" footer="Aus deinen Läufen. Tippe auf eine Zeit für den Lauf."
                    :class="sectionOpen ? 'hidden lg:block' : ''">
                    <Link v-for="dist in prDistances" :key="dist.key"
                        :href="`/activities/${dist.entries[0].activity_id}`"
                        class="flex items-center gap-3 px-4 py-3 transition-colors active:bg-surface-2">
                        <span class="min-w-0 flex-1">
                            <span class="block text-[17px] text-ink">{{ dist.label }}</span>
                            <span class="block truncate text-[13px] text-ink-3">
                                {{ dist.entries[0].pace }} /km · {{ dist.entries[0].date }}<template v-if="dist.entries.length > 1"> · danach {{ dist.entries.slice(1).map(e => e.time_formatted).join(', ') }}</template>
                            </span>
                        </span>
                        <span v-if="prTrend(dist.key)" class="hidden shrink-0 text-right sm:block">
                            <svg :viewBox="`0 0 ${prTrend(dist.key).w} ${prTrend(dist.key).h}`" class="h-6 w-20 text-accent" role="img"
                                :aria-label="`Verlauf der Bestzeit: ${prTrend(dist.key).label}`">
                                <path :d="prTrend(dist.key).path" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" />
                                <circle :cx="prTrend(dist.key).endX - 2" :cy="prTrend(dist.key).endY" r="2.25" fill="currentColor" />
                            </svg>
                            <span class="block text-[11px] tabular-nums" :class="prTrend(dist.key).gained > 0 ? 'text-success' : 'text-ink-3'">{{ prTrend(dist.key).label }}</span>
                        </span>
                        <span class="shrink-0 font-rounded text-[22px] font-bold text-ink">{{ dist.entries[0].time_formatted }}</span>
                        <svg class="h-4 w-4 shrink-0 text-ink-3/60" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.6" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="m8.25 4.5 7.5 7.5-7.5 7.5" /></svg>
                    </Link>
                </FormGroup>

                <!-- Das Training steht seit 19.12.2026 unter „Ich“; wer es hier sucht, findet den Weg. -->
                <FormGroup v-if="!sectionOpen" title="Training" footer="Woche, Laufen und Tempo, Kraft, Rad und Schwimmen stellst du unter Ich ein.">
                    <Link :href="route('more')"
                        class="flex min-h-[48px] w-full items-center gap-3 px-4 py-2 text-left transition-colors active:bg-surface-2">
                        <span class="min-w-0 flex-1 truncate text-[17px] text-ink">Dein Training</span>
                        <svg class="h-4 w-4 shrink-0 text-ink-3/60" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.6" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="m8.25 4.5 7.5 7.5-7.5 7.5" /></svg>
                    </Link>
                </FormGroup>

                <!-- ══ Abschnitte — Telefon: Liste ══ -->
                <FormGroup v-if="!sectionOpen" title="Einstellungen" class="lg:hidden">
                    <button v-for="tab in tabs" :key="tab.key" type="button"
                        class="flex min-h-[48px] w-full items-center gap-3 px-4 py-2 text-left transition-colors active:bg-surface-2"
                        @click="openSection(tab.key)">
                        <span class="min-w-0 flex-1 truncate text-[17px] text-ink">{{ tab.label }}</span>
                        <span v-if="tab.hint()" class="max-w-[45%] shrink-0 truncate text-[15px] text-ink-3">{{ tab.hint() }}</span>
                        <svg class="h-4 w-4 shrink-0 text-ink-3/60" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.6" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="m8.25 4.5 7.5 7.5-7.5 7.5" /></svg>
                    </button>
                </FormGroup>

<!--
                    ══ Abschnitte — ab lg: Reiter als Pillen ══
                    Sieben Abschnitte in einer Segmentleiste waren gequetscht
                    (Befund N19); als umbrechende Pillen stehen die vollen Namen.
                -->
                <div class="hidden flex-wrap gap-2 lg:flex" role="tablist" aria-label="Abschnitte">
                    <button v-for="tab in tabs" :key="tab.key" type="button" role="tab"
                        :aria-selected="activeTab === tab.key"
                        class="h-9 rounded-full px-4 text-[15px] font-semibold transition"
                        :class="activeTab === tab.key ? 'bg-accent text-on-accent' : 'bg-surface text-ink-2 hover:bg-surface-2'"
                        @click="activeTab = tab.key">
                        {{ tab.label }}
                    </button>
                </div>

                <!-- ══ Inhalt des Abschnitts ══ -->
                <div class="space-y-7" :class="sectionOpen ? 'block' : 'hidden lg:block'">

                    <!-- ── PERSÖNLICH ── -->
                    <form v-if="activeTab === 'personal'" class="space-y-7" @submit.prevent="profileForm.patch(route('profile.update'), { preserveScroll: true })">
                        <p v-if="props.status === 'profile-information-updated' || props.status === 'avatar-updated'"
                            class="rounded-card bg-success-soft px-4 py-3 text-[15px] text-success-ink">Profil gespeichert.</p>

                        <!-- Profilbild am Telefon: die Profil-Übersicht mit dem großen Bild
                             sieht dort niemand, weil jede Zeile direkt in einen Abschnitt führt. -->
                        <div class="flex flex-col items-center gap-2 lg:hidden">
                            <button type="button" @click="triggerAvatarUpload"
                                class="relative flex h-[88px] w-[88px] items-center justify-center overflow-hidden rounded-full bg-accent transition active:scale-[0.97]"
                                aria-label="Profilbild ändern">
                                <img v-if="avatarUrl" :src="avatarUrl" alt="" class="absolute inset-0 h-full w-full object-cover" @error="avatarImgError = true" />
                                <span v-else class="select-none text-[30px] font-bold text-white">{{ initials }}</span>
                                <span v-if="avatarUploading" class="absolute inset-0 flex items-center justify-center bg-black/50">
                                    <ZoneSpinner class="h-6 w-6 text-white" />
                                </span>
                            </button>
                            <button type="button" class="text-[15px] text-accent active:opacity-60" @click="triggerAvatarUpload">Foto ändern</button>
                        </div>

                        <FormGroup>
                            <FormRow as="label" label="Name">
                                <input v-model="profileForm.name" type="text" required autocomplete="name" class="z-inline w-1/2" />
                            </FormRow>
                            <FormRow as="label" label="E-Mail">
                                <input v-model="profileForm.email" type="email" required autocomplete="username" class="z-inline w-2/3" />
                            </FormRow>
                            <FormRow as="label" label="Wohnort">
                                <input v-model="profileForm.location" type="text" placeholder="München" class="z-inline w-1/2" />
                            </FormRow>
                            <FormRow as="label" label="Geburtsjahr">
                                <input v-model="profileForm.birth_year" type="number" inputmode="numeric" placeholder="1992" min="1940" :max="new Date().getFullYear() - 10" class="z-inline w-24" />
                            </FormRow>
                            <FormRow as="label" label="Lieblingsdistanz">
                                <select v-model="profileForm.favorite_distance" class="z-inline appearance-none text-ink-3">
                                    <option value="">Keine</option>
                                    <option v-for="d in distanceOptions" :key="d" :value="d">{{ d }}</option>
                                </select>
                            </FormRow>
                            <template #footer>
                                <InputError :message="profileForm.errors.name || profileForm.errors.email || profileForm.errors.location || profileForm.errors.birth_year" />
                            </template>
                        </FormGroup>

                        <FormGroup title="Über mich" :footer="`${(profileForm.bio ?? '').length} von 300 Zeichen`">
                            <textarea v-model="profileForm.bio" rows="3" maxlength="300" placeholder="Erzähl etwas über dich als Athlet …"
                                class="block w-full resize-none border-0 bg-transparent px-4 py-3 text-[17px] text-ink placeholder-ink-3 focus:outline-none focus:ring-0" />
                        </FormGroup>
                        <InputError :message="profileForm.errors.bio" />

                        <p v-if="mustVerifyEmail && user.email_verified_at === null" class="rounded-card bg-warn-soft px-4 py-3 text-[15px] text-warn-ink">
                            E-Mail noch nicht bestätigt.
                            <Link :href="route('verification.send')" method="post" as="button" class="font-semibold underline">Erneut senden</Link>
                        </p>

                        <AppButton type="submit" block :loading="profileForm.processing">Sichern</AppButton>
                    </form>

                    <!-- ── MEIN COACH ── -->
                    <template v-else-if="activeTab === 'coach'">
                        <FormGroup title="Dein Coach" :footer="[selectedCoach?.description, coachNote].filter(Boolean).join(' ')">
                            <button v-for="coach in coaches" :key="coach.id" type="button" role="radio"
                                :aria-checked="selectedCoachId === coach.id" :disabled="coachSaving"
                                class="flex w-full items-center gap-3 px-4 py-3 text-left transition-colors active:bg-surface-2"
                                @click="chooseCoach(coach.id)">
                                <CoachAvatar :coach="coach" class="h-[52px] w-[52px] text-[17px]" />
                                <span class="min-w-0 flex-1">
                                    <span class="block text-[17px] text-ink">{{ coach.name }} <span class="text-ink-3">· {{ specialtyLabels[coach.specialty] ?? coach.specialty }}</span></span>
                                    <span class="block text-[13px] leading-snug text-ink-3">„{{ coach.tagline }}“</span>
                                </span>
                                <svg class="h-5 w-5 shrink-0 text-accent" :class="selectedCoachId === coach.id ? '' : 'invisible'"
                                    fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.6" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="m4.5 12.75 6 6 9-13.5" /></svg>
                            </button>
                        </FormGroup>
                        <p v-if="coachSaved && savedCoachName" class="mx-4 -mt-5 text-[13px] text-success-ink">{{ savedCoachName }} ist jetzt dein Coach.</p>
                    </template>

                    <!-- ── BENACHRICHTIGUNGEN ── -->
                    <template v-else-if="activeTab === 'notifications'">
                        <FormGroup title="Auf diesem Gerät">
                            <FormRow v-if="!pushSupported" label="Push" :hint="androidApp ? 'Mitteilungen kommen mit einem der nächsten Updates der Android-App.' : nativeApp ? 'Mitteilungen kommen mit der neuesten App aus TestFlight. Bitte dort aktualisieren.' : 'Dieser Browser unterstützt keine Mitteilungen. Auf dem iPhone geht es nur aus der Homescreen-App.'" />
                            <template v-else>
                                <FormRow label="Mitteilungen" :hint="pushPermission === 'denied' ? (androidApp ? 'In den Android-Einstellungen aus (Apps → Zone3 → Benachrichtigungen)' : nativeApp ? 'In den iPhone-Einstellungen aus (Mitteilungen → Zone3)' : 'Im Browser blockiert') : (pushSubscribed ? 'Aktiv auf diesem Gerät' : 'Aus')">
                                    <ZoneSpinner v-if="pushLoading" class="h-5 w-5 text-ink-3" />
                                    <Toggle :model-value="pushSubscribed" label="Mitteilungen auf diesem Gerät" :disabled="pushLoading || pushPermission === 'denied'"
                                        @update:model-value="v => v ? subscribePush() : unsubscribePush()" />
                                </FormRow>
                                <button v-if="pushSubscribed" type="button" class="flex min-h-[48px] w-full items-center px-4 text-[17px] text-accent active:bg-surface-2" @click="sendTestPush">
                                    {{ pushTestSent ? 'Gesendet' : 'Test-Mitteilung senden' }}
                                </button>
                            </template>
                            <template v-if="pushError" #footer><span class="text-danger">{{ pushError }}</span></template>
                        </FormGroup>

                        <FormGroup title="Was Zone3 meldet" :footer="notifSaved ? 'Gespeichert.' : null">
                            <FormRow as="label" label="Tagesform-Erinnerung">
                                <input v-model="notifSettings.wellbeing_reminder_time" type="time" class="z-inline w-28" @change="saveNotifSettings" />
                            </FormRow>
                            <FormRow label="Schwellenpace neu berechnet">
                                <Toggle :model-value="notifSettings.notify_threshold_pace" label="Schwellenpace neu berechnet" @update:model-value="v => setNotif('notify_threshold_pace', v)" />
                            </FormRow>
                            <FormRow label="Plan aktualisiert">
                                <Toggle :model-value="notifSettings.notify_plan_updated" label="Plan aktualisiert" @update:model-value="v => setNotif('notify_plan_updated', v)" />
                            </FormRow>
                            <FormRow label="Monatsrückblick" hint="Am Monatsanfang per Push und E-Mail">
                                <Toggle :model-value="notifSettings.notify_monthly_review" label="Monatsrückblick" @update:model-value="v => setNotif('notify_monthly_review', v)" />
                            </FormRow>
                            <FormRow label="Coach meldet sich" hint="Nach drei Tagen ohne Training, zwei Tage vor einem Rennen und wenn eine harte Einheit ausgefallen ist">
                                <Toggle :model-value="notifSettings.notify_coach_checkins" label="Coach meldet sich" @update:model-value="v => setNotif('notify_coach_checkins', v)" />
                            </FormRow>
                        </FormGroup>

                        <FormGroup title="Newsletter" :footer="newsletterSaved ? 'Gespeichert.' : `Gelegentlich Neuigkeiten und Trainingstipps an ${user.email}.`">
                            <FormRow label="Newsletter">
                                <Toggle :model-value="newsletterOptIn" label="Newsletter" :disabled="newsletterSaving"
                                    @update:model-value="v => { newsletterOptIn = v; toggleNewsletter(); }" />
                            </FormRow>
                        </FormGroup>
                    </template>

                    <!-- ── VERBINDUNGEN ── -->
                    <template v-else-if="activeTab === 'connections'">
                        <FormGroup title="Dienste">
                            <!-- Garmin (Anker für die Kacheln auf der Mehr-Seite) -->
                            <div id="conn-garmin" class="flex min-h-[60px] scroll-mt-[calc(4.5rem+env(safe-area-inset-top))] items-center gap-3 px-4 py-2">
                                <span class="min-w-0 flex-1">
                                    <span class="flex min-h-[24px] items-center pb-0.5"><PartnerLogo brand="garmin" :height="18" /></span>
                                    <span class="block text-[13px] leading-snug"
                                        :class="garminOfficialConnection && !garminGranted ? 'text-warn-ink' : 'text-ink-3'">
                                        <template v-if="!props.garminOfficial.available">Auf diesem Server nicht eingerichtet</template>
                                        <template v-else-if="garminOfficialConnection && garminGranted">Verbunden · {{ garminGranted }}</template>
                                        <template v-else-if="garminOfficialConnection">Verbunden, aber keine Daten freigegeben</template>
                                        <template v-else>Nicht verbunden</template>
                                    </span>
                                </span>
                                <template v-if="props.garminOfficial.available">
                                    <button v-if="garminOfficialConnection" type="button" :disabled="garminOAuthBusy" class="shrink-0 text-[17px] text-danger active:opacity-60 disabled:opacity-40" @click="disconnectGarminOfficial">
                                        {{ garminOAuthBusy ? 'Trenne …' : 'Trennen' }}
                                    </button>
                                    <button v-else type="button" class="shrink-0 text-[17px] text-accent active:opacity-60" @click="showGarminForm = !showGarminForm">Verbinden</button>
                                </template>
                            </div>
                            <div v-if="props.garminOfficial.available && showGarminForm && !garminOfficialConnection" class="space-y-3 px-4 py-3">
                                <label class="flex items-start gap-3 text-[15px] leading-snug text-ink-2">
                                    <input v-model="garminConsent" type="checkbox" class="mt-0.5 h-5 w-5 shrink-0 rounded-md border-line-strong text-accent focus:ring-accent/40" />
                                    <span>
                                        Ich willige ein, dass Zone3 meine Garmin-Daten für Plan, Auswertungen und Coach an OpenAI übermittelt.
                                        Die Daten werden nicht zum Training von KI-Modellen verwendet. Widerruf jederzeit durch Trennen.
                                        <Link :href="route('privacy')" class="text-accent">Datenschutz</Link>
                                    </span>
                                </label>
                                <AppButton block :disabled="!garminConsent" :loading="garminOAuthBusy" @click="connectGarminOfficial">Weiter zu Garmin</AppButton>
                                <p class="text-[13px] leading-snug text-ink-3">
                                    Die Anmeldung läuft direkt bei Garmin, Zone3 sieht dein Passwort nie. Aktiviere dort alle Freigaben, sonst kommen keine Daten an.
                                </p>
                            </div>
                            <FormRow v-if="garminOfficialConnection?.workouts" label="Plan auf die Uhr"
                                hint="Die Läufe der nächsten 7 Tage stehen im Garmin-Kalender und ziehen nach, wenn sich der Plan ändert. Vereinstermine und Rad nicht.">
                                <Toggle :model-value="garminWorkoutSync" label="Plan automatisch auf die Uhr" @update:model-value="toggleGarminWorkoutSync" />
                            </FormRow>
                            <p v-if="garminOfficialConnection && (!garminGranted || garminOfficialConnection.refresh_error)" class="px-4 py-3 text-[13px] leading-snug"
                                :class="garminOfficialConnection.refresh_error ? 'text-danger' : 'text-ink-3'">
                                <template v-if="garminOfficialConnection.refresh_error">Garmin nimmt die Verbindung nicht mehr an. Bitte trennen und neu verbinden.</template>
                                <template v-else>Garmin hat Zone3 keine Daten freigegeben. In der Garmin Connect App unter Einstellungen → Verbundene Apps → Zone3 die Schalter einschalten, oder hier trennen und beim erneuten Verbinden alle Freigaben aktivieren.</template>
                            </p>
                            <p v-if="props.garminOfficial.status" class="px-4 py-3 text-[13px]"
                                :class="props.garminOfficial.status.type === 'error' ? 'text-danger' : 'text-success-ink'">{{ props.garminOfficial.status.message }}</p>

                            <!-- COROS (MCP): Workouts auf die Uhr, mit Einwilligung Erholungswerte. -->
                            <template v-if="props.coros.available">
                                <div id="conn-coros" class="flex min-h-[60px] scroll-mt-[calc(4.5rem+env(safe-area-inset-top))] items-center gap-3 px-4 py-2">
                                    <span class="min-w-0 flex-1">
                                        <span class="flex min-h-[24px] items-center pb-0.5"><PartnerLogo brand="coros" :height="18" /></span>
                                        <span class="block text-[13px] leading-snug" :class="corosConnection?.refresh_error ? 'text-danger' : 'text-ink-3'">
                                            <template v-if="corosConnection?.refresh_error">COROS nimmt die Verbindung nicht mehr an</template>
                                            <template v-else-if="corosConnection">Verbunden · Workouts auf die Uhr<template v-if="corosReadsData"> · Aktivitäten und Erholung</template></template>
                                            <template v-else>Nicht verbunden</template>
                                        </span>
                                    </span>
                                    <button v-if="corosConnection" type="button" :disabled="corosBusy" class="shrink-0 text-[17px] text-danger active:opacity-60 disabled:opacity-40" @click="disconnectCoros">
                                        {{ corosBusy ? 'Trenne …' : 'Trennen' }}
                                    </button>
                                    <button v-else type="button" :disabled="corosBusy" class="shrink-0 text-[17px] text-accent active:opacity-60 disabled:opacity-40" @click="connectCoros">Verbinden</button>
                                </div>
                                <FormRow v-if="corosConnection" label="Plan auf die Uhr"
                                    hint="Die Läufe von heute und morgen stehen im COROS-Trainingskalender. Ändert sich der Plan, zieht die Einheit nach; fällt sie weg, steht dort „Entfällt“ (löschen kann Zone3 in COROS nicht). Vereinstermine, Rad und Kraft nicht.">
                                    <Toggle :model-value="corosWorkoutSync" label="Plan automatisch auf die COROS-Uhr" @update:model-value="toggleCorosWorkoutSync" />
                                </FormRow>
                                <FormRow v-if="corosConnection" label="Daten übernehmen"
                                    hint="Aktivitäten (alle 15 Minuten) sowie Schlaf, HRV, Ruhepuls, Stress, Schritte und VO2max (stündlich) von COROS. Mit dem Einschalten willigst du ein, dass Zone3 diese Daten für Plan, Auswertungen und Coach an OpenAI übermittelt; sie werden nicht zum Training von KI-Modellen verwendet. Ausschalten widerruft und löscht die übernommenen Aktivitäten und Werte.">
                                    <Toggle :model-value="corosReadsData" label="Daten von COROS übernehmen" @update:model-value="toggleCorosDataImport" />
                                </FormRow>
                                <div v-if="!corosConnection" class="space-y-2 px-4 pb-3">
                                    <label class="flex items-start gap-3 text-[15px] leading-snug text-ink-2">
                                        <input v-model="corosConsent" type="checkbox" class="mt-0.5 h-5 w-5 shrink-0 rounded-md border-line-strong text-accent focus:ring-accent/40" />
                                        <span>
                                            Auch Daten übernehmen: Ich willige ein, dass Zone3 meine COROS-Daten (Aktivitäten, Schlaf, HRV, Ruhepuls) für Plan, Auswertungen und Coach an OpenAI übermittelt.
                                            Nicht zum Training von KI-Modellen. Widerruf jederzeit im Profil.
                                            <Link :href="route('privacy')" class="text-accent">Datenschutz</Link>
                                        </span>
                                    </label>
                                    <p class="text-[13px] leading-snug text-ink-3">Die Anmeldung läuft direkt bei COROS. Ohne Haken schreibt Zone3 nur deine Läufe in den COROS-Kalender.</p>
                                </div>
                                <p v-if="props.coros.status" class="px-4 py-3 text-[13px]"
                                    :class="props.coros.status.type === 'error' ? 'text-danger' : 'text-success-ink'">{{ props.coros.status.message }}</p>
                            </template>

                            <!-- Suunto: Trainings und Erholung lesen, Läufe als Guides auf die Uhr. -->
                            <SuuntoConnection v-if="props.suunto?.available" :connection="props.suunto.connection" :status="props.suunto.status" allow-disconnect />

                            <!-- Polar AccessLink: nur Lesen, nur mit Einwilligung. -->
                            <PolarConnection v-if="props.polar?.available" :connection="props.polar.connection" :status="props.polar.status" allow-disconnect />

                            <!-- WHOOP: nur Lesen, nur mit Einwilligung. -->
                            <WhoopConnection v-if="props.whoop?.available" :connection="props.whoop.connection" :status="props.whoop.status" allow-disconnect />

                            <!-- intervals.icu: nur die Brücke zu Zwift. -->
                            <IntervalsConnection v-if="props.intervals?.available" :connection="props.intervals.connection" :status="props.intervals.status" allow-disconnect />

                            <!-- ROUVY: Radeinheiten in die Bibliothek, Fahrten zurück. -->
                            <RouvyConnection v-if="props.rouvy?.available" :connection="props.rouvy.connection" :status="props.rouvy.status" allow-disconnect />

                            <!-- Apple Health: lesen nur in der iOS-App (HealthKit gibt es im
                                 Browser nicht); widerrufen geht auch hier. -->
                            <div id="conn-apple" class="scroll-mt-[calc(4.5rem+env(safe-area-inset-top))]" />
                            <AppleHealthCard v-if="iosApp || props.appleHealth?.consent_at" :state="props.appleHealth"
                                :activity-source="props.activitySource?.current" />

                            <!-- Health Connect: das Gegenstück in der Android-App (08.12.2026). -->
                            <div id="conn-health-connect" class="scroll-mt-[calc(4.5rem+env(safe-area-inset-top))]" />
                            <HealthConnectCard v-if="androidApp || props.healthConnect?.consent_at" :state="props.healthConnect"
                                :activity-source="props.activitySource?.current" />

                            <!-- Apple Watch per WorkoutKit: nur in der iOS-App, nicht mit Garmin. -->
                            <AppleWatchCard v-if="iosApp && props.appleWatch" :state="props.appleWatch" />

                            <!-- Strava: nur nach Freischaltung durch einen Admin (Jan, 03.11.2026). -->
                            <div v-if="stravaOffered" id="conn-strava" class="flex min-h-[60px] scroll-mt-[calc(4.5rem+env(safe-area-inset-top))] items-center gap-3 px-4 py-2">
                                <span class="flex h-[30px] w-[30px] shrink-0 items-center justify-center rounded-[8px] bg-warn text-white">
                                    <svg class="h-[18px] w-[18px]" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M15.387 17.944l-2.089-4.116h-3.065L15.387 24l5.15-10.172h-3.066m-7.008-5.599l2.836 5.598h4.172L10.463 0l-7 13.828h4.169" /></svg>
                                </span>
                                <span class="min-w-0 flex-1">
                                    <span class="block text-[17px] text-ink">Strava</span>
                                    <span class="block truncate text-[13px] text-ink-3">{{ props.stravaConnected ? `Verbunden als ${props.stravaAccount?.username ?? '–'}` : 'Nicht verbunden' }}</span>
                                </span>
                                <button v-if="props.stravaConnected" type="button" class="shrink-0 text-[17px] text-danger active:opacity-60" @click="confirmStravaDisconnect = true">Trennen</button>
                                <a v-else href="/strava/connect" class="shrink-0 text-[17px] text-accent active:opacity-60">Verbinden</a>
                            </div>

                            <!-- Telegram -->
                            <div v-if="props.telegram.available" class="flex min-h-[60px] items-center gap-3 px-4 py-2">
                                <span class="flex h-[30px] w-[30px] shrink-0 items-center justify-center rounded-[8px] bg-info text-white">
                                    <svg class="h-[18px] w-[18px]" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M21 4L3 11l6 2.5M21 4l-3.5 16-8.5-6.5M21 4L9 13.5v5.5l3-3.5" /></svg>
                                </span>
                                <span class="min-w-0 flex-1">
                                    <span class="block text-[17px] text-ink">Telegram</span>
                                    <span class="block text-[13px] leading-snug text-ink-3">{{ props.telegram.linked ? 'Verbunden · dein Coach schreibt dir dort' : 'Briefing, Reviews und Vorschläge im Chat' }}</span>
                                </span>
                                <button v-if="props.telegram.linked" type="button" :disabled="telegramForm.processing" class="shrink-0 text-[17px] text-danger active:opacity-60 disabled:opacity-40" @click="unlinkTelegram">Trennen</button>
                                <button v-else type="button" :disabled="telegramForm.processing" class="shrink-0 text-[17px] text-accent active:opacity-60 disabled:opacity-40" @click="linkTelegram">Verbinden</button>
                            </div>

                            <!-- Kalender-Abo -->
                            <div class="flex min-h-[60px] items-center gap-3 px-4 py-2">
                                <span class="flex h-[30px] w-[30px] shrink-0 items-center justify-center rounded-[8px] bg-danger text-white">
                                    <svg class="h-[18px] w-[18px]" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 6h16v14H4zM4 10h16M9 3v4M15 3v4" /></svg>
                                </span>
                                <span class="min-w-0 flex-1">
                                    <span class="block text-[17px] text-ink">Kalender-Abo</span>
                                    <span class="block text-[13px] leading-snug text-ink-3">{{ props.calendarFeed ? 'Aktiv · Einheiten und Rennen' : 'Plan und Rennen im iPhone- oder Google-Kalender' }}</span>
                                </span>
                                <button v-if="props.calendarFeed" type="button" :disabled="calendarForm.processing" class="shrink-0 text-[17px] text-danger active:opacity-60 disabled:opacity-40" @click="removeCalendarFeed">Abschalten</button>
                                <button v-else type="button" :disabled="calendarForm.processing" class="shrink-0 text-[17px] text-accent active:opacity-60 disabled:opacity-40" @click="createCalendarFeed">Einrichten</button>
                            </div>
                            <template v-if="props.calendarFeed">
                                <a :href="props.calendarFeed.webcal" class="flex min-h-[48px] items-center px-4 text-[17px] text-accent active:bg-surface-2">Im Kalender abonnieren</a>
                                <button type="button" class="flex min-h-[48px] w-full items-center px-4 text-[17px] text-accent active:bg-surface-2" @click="copyCalendarUrl">{{ calendarCopied ? 'Kopiert' : 'Adresse kopieren' }}</button>
                                <button v-if="!confirmCalendarRenew" type="button" class="flex min-h-[48px] w-full items-center px-4 text-[17px] text-accent active:bg-surface-2" @click="confirmCalendarRenew = true">Neue Adresse erzeugen</button>
                                <div v-else class="flex min-h-[48px] flex-wrap items-center gap-x-4 gap-y-1 px-4 py-2 text-[15px]">
                                    <span class="flex-1 text-ink-2">Die alte Adresse geht danach nicht mehr.</span>
                                    <button type="button" :disabled="calendarForm.processing" class="font-semibold text-danger active:opacity-60" @click="createCalendarFeed">Erzeugen</button>
                                    <button type="button" class="text-ink-3 active:opacity-60" @click="confirmCalendarRenew = false">Abbrechen</button>
                                </div>
                            </template>
                            <template v-if="props.calendarFeed" #footer>
                                Ganztägige Termine ohne Ruhetage. Google Kalender: „Andere Kalender → Per URL“ und die Adresse einfügen; Google aktualisiert nur alle paar Stunden. Wer die Adresse hat, sieht deinen Plan.
                            </template>
                        </FormGroup>

                        <FormGroup v-if="activitySourceChoosable" title="Aktivitäten kommen von" plain
                            footer="Neue Läufe kommen nur aus dieser Quelle, damit nichts doppelt im Plan steht. Lädt die Uhr zu beiden hoch, wird dieselbe Einheit zusammengeführt.">
                            <SegmentedControl v-model="activitySourceValue" :options="activitySourceOptions" />
                        </FormGroup>
                    </template>

                    <!-- ── SICHERHEIT ── -->
                    <form v-else-if="activeTab === 'security'" class="space-y-3" @submit.prevent="updatePassword">
                        <FormGroup title="Passwort ändern" footer="Nutze ein sicheres Passwort, das du nirgends sonst verwendest.">
                            <FormRow as="label" label="Aktuell">
                                <input ref="currentPasswordInput" v-model="passwordForm.current_password" type="password" autocomplete="current-password" placeholder="erforderlich" class="z-inline w-1/2" />
                            </FormRow>
                            <FormRow as="label" label="Neu">
                                <input ref="passwordInput" v-model="passwordForm.password" type="password" autocomplete="new-password" placeholder="mindestens 8 Zeichen" class="z-inline w-1/2" />
                            </FormRow>
                            <FormRow as="label" label="Bestätigen">
                                <input v-model="passwordForm.password_confirmation" type="password" autocomplete="new-password" placeholder="wiederholen" class="z-inline w-1/2" />
                            </FormRow>
                        </FormGroup>
                        <InputError class="mx-4" :message="passwordForm.errors.current_password || passwordForm.errors.password || passwordForm.errors.password_confirmation" />
                        <p v-if="passwordForm.recentlySuccessful" class="mx-4 text-[13px] text-success-ink">Passwort gespeichert.</p>
                        <AppButton type="submit" block :loading="passwordForm.processing">Passwort ändern</AppButton>
                    </form>

                    <!-- ── KONTO ── -->
                    <template v-else-if="activeTab === 'account'">
                        <FormGroup v-if="stravaOffered" title="Strava" :footer="props.stravaConnected ? 'Beim Trennen bleiben deine bisherigen Aktivitäten in Zone3. Neue kommen erst wieder, wenn du neu verbindest.' : 'Verbinde Strava, um deine Aktivitäten zu übernehmen.'">
                            <FormRow v-if="props.stravaConnected" :label="props.stravaAccount?.username ?? 'Verbunden'" :hint="`Zuletzt abgeglichen: ${props.stravaAccount?.last_synced_at ?? 'noch nie'}`">
                                <span class="text-[15px] text-success-ink">Aktiv</span>
                            </FormRow>
                            <a href="/strava/connect" class="flex min-h-[48px] items-center px-4 text-[17px] text-accent active:bg-surface-2">
                                {{ props.stravaConnected ? 'Konto wechseln' : 'Mit Strava verbinden' }}
                            </a>
                            <button v-if="props.stravaConnected" type="button" class="flex min-h-[48px] w-full items-center px-4 text-[17px] text-danger active:bg-surface-2" @click="confirmStravaDisconnect = true">Strava trennen</button>
                        </FormGroup>

                        <FormGroup footer="Athletenprofil und Ziel noch einmal Schritt für Schritt einrichten.">
                            <Link :href="route('onboarding.reset')" method="post" as="button" class="flex min-h-[48px] w-full items-center px-4 text-[17px] text-accent active:bg-surface-2">
                                Einrichtung neu starten
                            </Link>
                        </FormGroup>

                        <FormGroup footer="Alle Daten werden unwiderruflich gelöscht.">
                            <button type="button" class="flex min-h-[48px] w-full items-center justify-center px-4 text-[17px] text-danger active:bg-surface-2" @click="confirmDeletion">Konto löschen</button>
                        </FormGroup>
                    </template>
                </div>
            </div>
        </div>

        <!-- Strava trennen -->
        <ConfirmSheet
            :show="confirmStravaDisconnect"
            title="Strava wirklich trennen?"
            message="Die Verbindung wird entfernt. Deine bisherigen Aktivitäten bleiben in Zone3, deine Daten auf Strava bleiben unverändert."
            confirm-label="Ja, trennen"
            :loading="stravaDisconnectForm.processing"
            @confirm="disconnectStrava"
            @close="confirmStravaDisconnect = false"
        />

        <!-- Konto löschen -->
        <ConfirmSheet
            :show="confirmingDeletion"
            title="Konto wirklich löschen?"
            :message="hasPassword
                ? 'Dein Konto und alle Daten darin werden gelöscht. Das lässt sich nicht rückgängig machen. Gib zur Bestätigung dein Passwort ein.'
                : 'Dein Konto und alle Daten darin werden gelöscht. Das lässt sich nicht rückgängig machen. Gib zur Bestätigung LÖSCHEN ein.'"
            confirm-label="Ja, löschen"
            :loading="deleteForm.processing"
            @confirm="deleteAccount"
            @close="closeDeleteModal"
        >
            <div class="mt-4">
                <label class="mb-1.5 block text-[15px] text-ink-2" for="delete-reason">Warum gehst du? <span class="text-ink-3">(freiwillig)</span></label>
                <textarea
                    id="delete-reason"
                    v-model="deleteForm.reason"
                    rows="3"
                    maxlength="1000"
                    placeholder="Hilft uns, Zone3 besser zu machen"
                    class="z-input mb-3 focus:border-danger focus:ring-danger/20"
                />
                <input
                    v-if="hasPassword"
                    ref="deletePasswordInput"
                    v-model="deleteForm.password"
                    type="password"
                    autocomplete="current-password"
                    placeholder="Passwort eingeben"
                    class="z-input focus:border-danger focus:ring-danger/20"
                    @keyup.enter="deleteAccount"
                />
                <input
                    v-else
                    ref="deletePasswordInput"
                    v-model="deleteForm.confirm"
                    type="text"
                    autocapitalize="characters"
                    autocomplete="off"
                    placeholder="LÖSCHEN"
                    class="z-input focus:border-danger focus:ring-danger/20"
                    @keyup.enter="deleteAccount"
                />
                <InputError :message="deleteForm.errors.password || deleteForm.errors.confirm || deleteForm.errors.reason" class="mt-1.5" />
            </div>
        </ConfirmSheet>

    </AuthenticatedLayout>

    <!-- ══ PROFILBILD ZUSCHNEIDEN ══ -->
    <AppSheet dialog :show="showCropModal" title="Profilbild zuschneiden" @close="closeCropModal">
        <div class="-mx-5 bg-black" style="height: 340px;">
            <img
                ref="cropperEl"
                :src="cropImageSrc"
                alt="Bild zuschneiden"
                class="block max-w-full"
                style="max-height: 340px;"
            />
        </div>
        <p class="py-3 text-center text-[13px] text-ink-3">Verschieben und zoomen, um den Ausschnitt anzupassen</p>

        <template #footer>
            <div class="flex gap-3">
                <AppButton variant="secondary" block @click="closeCropModal">Abbrechen</AppButton>
                <AppButton block :loading="avatarUploading" @click="confirmCrop">
                    {{ avatarUploading ? 'Wird hochgeladen …' : 'Sichern' }}
                </AppButton>
            </div>
        </template>
    </AppSheet>
</template>
