<script setup>
import { isIosApp, isNativeApp } from '@/Composables/useNativeApp';
import { DONATE_URL } from '@/donate';
import { RepDbCredit } from '@/credits';
import { computed } from 'vue';
import { Head, Link, usePage } from '@inertiajs/vue3';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import PageHeader from '@/Components/UI/PageHeader.vue';
import RowGroup from '@/Components/More/RowGroup.vue';
import UserAvatar from '@/Components/UserAvatar.vue';
import { fmtNum } from '@/Composables/useFormat';
import { useDeviceStatus } from '@/Composables/useDeviceStatus';
import WeekRing from '@/Components/Training/WeekRing.vue';
import SportCards from '@/Components/Training/SportCards.vue';
import SettingsSearch from '@/Components/Training/SettingsSearch.vue';
import MeTop from '@/Components/More/Bold/MeTop.vue';
import MeTopDesk from '@/Components/More/Bold/MeTopDesk.vue';
import { useBold } from '@/Composables/useBold';
import { useBelowLg } from '@/Composables/useBelowLg';
import { useNewNav } from '@/Composables/useNewNav';

// App Store (Guideline 2.2): in der iOS-App ist von keiner Beta die Rede.
const inApp = isIosApp();
// Spenden nur im Browser: Apple und Google erlauben sie in Apps nur Gemeinnützigen.
const showDonate = !isNativeApp();

/**
 * Der Tab „Ich“ (Design-Prüfung Dezember 2026, Mockup „Ich“).
 *
 * Vorher „Mehr“: 22 Zeilen in sechs Gruppen hinter dem Avatar oben rechts.
 * Jetzt steht oben, was der Athlet über sich wissen will (Form, Rennen,
 * Monat), darunter Coach und Workouts. Was man einmal einstellt, liegt eine
 * Ebene tiefer unter „Einstellungen“, Rechtliches unter „Hilfe & Feedback“.
 */
const props = defineProps({
    summary:  { type: Object, required: true },
    // Konzept 3 (19.12.2026): Wochenring, Sportarten, Stand für die Suche.
    overview: { type: Object, required: true },
    sports:   { type: Object, required: true },
    search:   { type: Object, default: () => ({}) },
});

const today = new Date().toLocaleDateString('de-DE', { weekday: 'long', day: 'numeric', month: 'long' });

const page = usePage();
const user = computed(() => page.props.auth.user);
const isAdmin = computed(() => page.props.auth.isAdmin);
const s = computed(() => props.summary);

/** „Form: Halbmarathon in 1:34:54 · Schwelle 4:21 /km“ — ohne VDOT bleibt nur, wohin die Karte führt. */
const formLine = computed(() => {
    const parts = [];
    if (s.value.form) parts.push(`Form: ${s.value.form.label} in ${s.value.form.time}`);
    if (s.value.threshold) parts.push(`Schwelle ${s.value.threshold} /km`);
    return parts.length ? parts.join(' · ') : 'Athletenprofil';
});

/**
 * Mutiges Design, Paket 5 (nur in der Vorschau, nur am Telefon): der Kopf
 * der Seite kommt aus `MeTop`, der alte Stand steht im anderen Zweig.
 */
const newLook = useBold();
const belowLg = useBelowLg();
const bold = computed(() => newLook.value && belowLg.value);
// Runde 2 (Board „Ich · Desktop“): ab `lg` in voller Breite, nur in der Vorschau.
const desk = computed(() => newLook.value && !belowLg.value);
const formLines = computed(() => {
    const lines = [];
    if (s.value.form) lines.push(`Form: ${s.value.form.label} in ${s.value.form.time}`);
    if (s.value.threshold) lines.push(`Schwelle ${s.value.threshold} /km`);
    return lines.length ? lines : ['Tempo, Puls und Zonen'];
});
const badge = computed(() => (s.value.beta_badge ? (inApp ? 'Pionier' : 'Beta-Tester') : null));

const monthLine = computed(() => {
    const n = s.value.month.runs;
    return `${s.value.month.label} · ${n === 1 ? '1 Lauf' : `${n} Läufe`}`;
});

/** Namen wie auf den Kacheln unter „Geräte & Apps“. */
const DEVICE_NAMES = {
    garmin: 'Garmin', coros: 'COROS', polar: 'Polar', whoop: 'WHOOP', suunto: 'Suunto',
    intervals: 'intervals.icu', rouvy: 'ROUVY', strava: 'Strava', apple: 'Apple',
};
const devices = useDeviceStatus(computed(() => s.value.devices));
/** Eine Verbindung steht mit Namen da, mehrere als Zahl. */
const devicesValue = computed(() => {
    const on = Object.keys(DEVICE_NAMES).filter(k => devices.value.tiles[k] === true);
    if (on.length === 0) return 'keine';
    return on.length === 1 ? DEVICE_NAMES[on[0]] : `${on.length} verbunden`;
});

const count = (n) => (n ? String(n) : '');

// Navigation, Teil 1 (Vorschau): Freunde erreicht man nur über Heute.
const navPreview = useNewNav();
const trainingTitle = computed(() => (navPreview.value ? 'Dein Training' : 'Training'));

const training = computed(() => [
    // Navigation, Teil 2 (Vorschau, Jan: „Training nur unter Ich“): die Woche steht hier statt unter Einstellungen.
    ...(navPreview.value ? [{ name: 'Deine Woche', href: route('more.week') }] : []),
    { name: 'Coach', href: route('profile.edit', { section: 'coach' }), value: s.value.coach ?? '' },
    // null = Notausgang (altes Textfeld), dann gibt es die Seite nicht.
    ...(s.value.memories !== null && s.value.memories !== undefined
        ? [{ name: `Was ${s.value.coach ?? 'der Coach'} sich merkt`, href: route('more.memory'), value: count(s.value.memories) }]
        : []),
    { name: 'Workouts', href: route('workouts.index'), value: count(s.value.workouts) },
    // Punkte, Paket P1 (23.12.2026): mit Vorschau, ab dem großen Update für alle (auth.points).
    ...(page.props.auth?.points ? [{ name: 'Punkte', href: route('more.points'), foot: 'So gibt es Punkte' }] : []),
]);


const zone3 = computed(() => [
    ...(page.props.auth?.friends && !navPreview.value ? [{ name: 'Freunde', href: route('friends.index'), foot: 'Timeline, Anfeuern, Bestenliste' }] : []),
    { name: 'Freunde einladen', href: route('more.invite'), foot: page.props.auth?.friends ? 'Neue Leute zu Zone3 holen' : undefined },
    ...(showDonate ? [{ name: 'Zone3 unterstützen', href: DONATE_URL, value: 'Ko-fi', foot: 'Hilft bei KI- und Serverkosten', external: true, newTab: true }] : []),
    { name: 'Rückblick', href: route('wrapped.index', { jahr: s.value.wrapped_year }), value: String(s.value.wrapped_year) },
]);

const app = computed(() => [
    { name: 'Geräte & Apps', href: route('more.devices'), value: devicesValue.value },
    { name: 'Einstellungen', href: route('more.settings'), foot: 'Mitteilungen, Konto, Darstellung' },
    { name: 'Hilfe & Feedback', href: route('more.help') },
]);

const admin = [{ name: 'Admin-Bereich', href: route('admin.dashboard') }];
</script>

<template>
    <Head title="Ich" />

    <AuthenticatedLayout :wide="desk">
        <div class="min-h-screen bg-canvas">
            <PageHeader v-if="!bold && !desk" width="max-w-2xl" title="Ich" :eyebrow="today" />

            <div class="mx-auto px-4 pb-8 lg:px-8" :class="[desk ? 'max-w-none space-y-6 overflow-x-clip pt-8' : 'max-w-2xl space-y-[18px]', bold ? 'overflow-x-clip pt-2' : (desk ? '' : 'pt-3')]">
                <template v-if="desk">
                    <MeTopDesk :user="user" :summary="summary" :sports="sports" :overview="overview" :search="search" :form-lines="formLines" :badge="badge" />
                    <Link v-if="page.props.auth?.triathlon" :href="route('more.triathlon')"
                        class="flex items-center gap-3.5 rounded-[22px] bg-[#0B0B12] px-5 py-4 text-white ring-1 ring-white/10 active:scale-[0.99]">
                        <span class="flex gap-1">
                            <span class="h-3.5 w-3.5 rounded-full bg-[#00B4D8]" />
                            <span class="h-3.5 w-3.5 rounded-full bg-[#7B5CFF]" />
                            <span class="h-3.5 w-3.5 rounded-full bg-[#2BD67B]" />
                        </span>
                        <span class="flex-1">
                            <span class="block text-[17px] font-black tracking-[-0.02em]">Deine drei Motoren</span>
                            <span class="block text-[13px] text-[#A1A1AA]">Schwimmen, Rad, Laufen · Triathlon-Beta</span>
                        </span>
                        <span class="text-xl text-[#FF7A1A]">›</span>
                    </Link>
                    <div data-testid="bold-me-rows-desk" class="grid grid-cols-3 items-stretch gap-4">
                        <RowGroup inset :title="trainingTitle" :rows="training" />
                        <RowGroup inset title="Zone3" :rows="zone3" />
                        <RowGroup inset title="App" :rows="isAdmin ? [...app, ...admin] : app" />
                    </div>
                </template>
                <template v-else-if="bold">
                    <MeTop :user="user" :summary="summary" :sports="sports" :search="search" :form-lines="formLines" :badge="badge" />
                    <div v-if="page.props.auth?.triathlon">
                    <!-- Triathlon-Beta (T1): die drei Schwellen auf einer Seite. -->
                    <Link v-if="page.props.auth?.triathlon" :href="route('more.triathlon')"
                        class="mt-3 flex items-center gap-3.5 rounded-[22px] bg-[#0B0B12] px-4 py-3.5 text-white active:scale-[0.99]">
                        <span class="flex gap-1">
                            <span class="h-3.5 w-3.5 rounded-full bg-[#00B4D8]" />
                            <span class="h-3.5 w-3.5 rounded-full bg-[#7B5CFF]" />
                            <span class="h-3.5 w-3.5 rounded-full bg-[#2BD67B]" />
                        </span>
                        <span class="flex-1">
                            <span class="block text-[17px] font-black tracking-[-0.02em]">Deine drei Motoren</span>
                            <span class="block text-[13px] text-[#A1A1AA]">Schwimmen, Rad, Laufen · Triathlon-Beta</span>
                        </span>
                        <span class="text-xl text-[#FF7A1A]">›</span>
                    </Link>
                    </div>
                    <WeekRing :overview="overview" />
                </template>
                <template v-else>
                <!-- Konzept 3: alles, was den Plan formt, oben — Suche, Woche, Sportarten -->
                <SettingsSearch :values="search" />
                <WeekRing :overview="overview" />

                <section>
                    <h2 class="mb-3 text-[22px] font-extrabold text-ink">Deine Sportarten</h2>
                    <SportCards :sports="sports" variant="stack" />
                    <!-- Triathlon-Beta (T1): die drei Schwellen auf einer Seite. -->
                    <Link v-if="page.props.auth?.triathlon" :href="route('more.triathlon')"
                        class="mt-3 flex items-center gap-3.5 rounded-[22px] bg-[#0B0B12] px-4 py-3.5 text-white active:scale-[0.99]">
                        <span class="flex gap-1">
                            <span class="h-3.5 w-3.5 rounded-full bg-[#00B4D8]" />
                            <span class="h-3.5 w-3.5 rounded-full bg-[#7B5CFF]" />
                            <span class="h-3.5 w-3.5 rounded-full bg-[#2BD67B]" />
                        </span>
                        <span class="flex-1">
                            <span class="block text-[17px] font-black tracking-[-0.02em]">Deine drei Motoren</span>
                            <span class="block text-[13px] text-[#A1A1AA]">Schwimmen, Rad, Laufen · Triathlon-Beta</span>
                        </span>
                        <span class="text-xl text-[#FF7A1A]">›</span>
                    </Link>
                </section>

                <!-- Wer ich bin und wie ich in Form bin. Das Bild führt zu den persönlichen
                     Daten (Profilbild ändern), der Rest zu Laufen (Schwelle, Puls, Modell). -->
                <div class="flex min-h-[76px] items-center rounded-card bg-surface">
                    <Link :href="route('profile.edit', { section: 'personal' })"
                        class="relative shrink-0 py-3.5 pl-4 pr-1.5 active:opacity-70" aria-label="Profilbild ändern">
                        <UserAvatar :user="user" size="lg" class="!h-[60px] !w-[60px] !text-[22px]" />
                        <span class="absolute bottom-3 right-0.5 flex h-6 w-6 items-center justify-center rounded-full bg-surface-2 ring-2 ring-surface" aria-hidden="true">
                            <svg class="h-3.5 w-3.5 text-ink-2" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.2"><path stroke-linecap="round" stroke-linejoin="round" d="M6.827 6.175A2.31 2.31 0 0 1 5.186 7.23c-.38.054-.757.112-1.134.175C2.999 7.58 2.25 8.507 2.25 9.574V18a2.25 2.25 0 0 0 2.25 2.25h15A2.25 2.25 0 0 0 21.75 18V9.574c0-1.067-.75-1.994-1.802-2.169a47.865 47.865 0 0 0-1.134-.175 2.31 2.31 0 0 1-1.64-1.055l-.822-1.316a2.192 2.192 0 0 0-1.736-1.039 48.774 48.774 0 0 0-5.232 0 2.192 2.192 0 0 0-1.736 1.039l-.821 1.316Z" /><path stroke-linecap="round" stroke-linejoin="round" d="M16.5 12.75a4.5 4.5 0 1 1-9 0 4.5 4.5 0 0 1 9 0Z" /></svg>
                        </span>
                    </Link>
                <Link :href="route('more.run')"
                    class="flex min-h-[76px] min-w-0 flex-1 items-center gap-3.5 rounded-r-card py-3.5 pl-2 pr-4 transition-colors active:bg-surface-2">
                    <span class="min-w-0 flex-1">
                        <span class="flex items-center gap-2">
                            <span class="truncate text-[20px] font-extrabold text-ink">{{ user.name }}</span>
                            <span v-if="s.beta_badge" class="inline-flex shrink-0 items-center gap-1 rounded-full bg-accent px-2 py-0.5 text-[12px] font-semibold text-on-accent">
                                <svg class="h-3 w-3" fill="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path d="M12 3l2.6 5.3 5.9.9-4.3 4.1 1 5.8L12 16.4l-5.2 2.7 1-5.8L3.5 9.2l5.9-.9L12 3z" /></svg>
                                {{ inApp ? 'Pionier' : 'Beta-Tester' }}
                            </span>
                        </span>
                        <span class="block text-[14px] leading-5 text-ink-3">{{ formLine }}</span>
                    </span>
                    <svg class="h-4 w-4 shrink-0 text-ink-3/60" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.6" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="m8.25 4.5 7.5 7.5-7.5 7.5" /></svg>
                </Link>
                </div>

                <!-- Rennen und Monat: die zwei Zahlen, nach denen man sonst sucht -->
                <div class="grid grid-cols-2 gap-2.5">
                    <Link :href="route('events.index')" class="rounded-card bg-surface p-3.5 transition-colors active:bg-surface-2">
                        <span class="block text-[13px] font-bold text-danger">{{ s.goal?.open ? 'Ziel' : 'Rennen' }}</span>
                        <template v-if="s.goal">
                            <span class="mt-1 block font-rounded text-[26px] font-extrabold leading-8 text-ink">
                                <template v-if="s.goal.days === 0">Heute</template>
                                <template v-else>{{ fmtNum(s.goal.days) }} <span class="text-[14px] font-normal text-ink-3">{{ s.goal.days === 1 ? 'Tag' : 'Tage' }}</span></template>
                            </span>
                            <span class="block text-[13px] leading-[18px] text-ink-3">{{ s.goal.line }}</span>
                        </template>
                        <template v-else>
                            <span class="mt-1 block text-[20px] font-extrabold leading-8 text-ink">Kein Ziel</span>
                            <span class="block text-[13px] leading-[18px] text-ink-3">Ziel eintragen</span>
                        </template>
                    </Link>
                    <Link :href="route('statistics.index')" class="rounded-card bg-surface p-3.5 transition-colors active:bg-surface-2">
                        <span class="block text-[13px] font-bold text-accent-ink">Statistik</span>
                        <span class="mt-1 block font-rounded text-[26px] font-extrabold leading-8 text-ink">
                            {{ fmtNum(s.month.km) }} <span class="text-[14px] font-normal text-ink-3">km</span>
                        </span>
                        <span class="block text-[13px] leading-[18px] text-ink-3">{{ monthLine }}</span>
                    </Link>
                </div>

                </template>

                <template v-if="!desk">
                <RowGroup :title="trainingTitle" :rows="training" />
                <RowGroup title="Zone3" :rows="zone3" />
                <RowGroup :rows="app" />
                <RowGroup v-if="isAdmin" :rows="admin" />
                </template>

                <!-- Quellenangabe, die die RepDB-Lizenz verlangt (Kraftübungen) -->
                <p class="mx-4 text-center text-[13px] text-ink-3">
                    Kraftübungen: <a :href="RepDbCredit.url" target="_blank" rel="noopener noreferrer" class="text-accent-ink">{{ RepDbCredit.text }}</a>
                </p>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
