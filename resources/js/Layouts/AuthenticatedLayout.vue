<script setup>
import { clearWidget } from '@/Composables/useWidget';
import { ref, computed, onMounted, onBeforeUnmount } from 'vue';

/**
 * `immersive`: am Telefon beginnt die Seite mit einem Foto bis unter die
 * Statusleiste (Heute, Mockup „Zone3 mit mehr Leben“). Die Kopfleiste ist
 * dann erst sichtbar, wenn das Foto weggescrollt ist.
 *
 * `dark`: Seiten auf Nacht-Grund (Punkte, Avatar, Shop, Raum, Platz) bekommen
 * am Telefon eine dunkle Kopfleiste und dunklen Grund, auch im hellen Modus.
 */
const layoutProps = defineProps({
    immersive: { type: Boolean, default: false },
    dark: { type: Boolean, default: false },
    /**
     * `wide`: die Seite ist für den Desktop in voller Breite gebaut (mutiges
     * Design, Runde 2, Jan 24.12.2026). Gilt mit `useBold()`: der Inhalt
     * wächst dann bis 1800 px statt bis 1280 px.
     */
    wide: { type: Boolean, default: false },
});
const scrolledPastHero = ref(false);
function onScroll() { scrolledPastHero.value = window.scrollY > 380; }
onMounted(() => { onScroll(); window.addEventListener('scroll', onScroll, { passive: true }); });
onBeforeUnmount(() => window.removeEventListener('scroll', onScroll));
import { startUsageReporting } from '@/Composables/useUsageBeacon';
import { startFreshOnReturn } from '@/Composables/useFreshOnReturn';
import { Link, router, usePage } from '@inertiajs/vue3';
import { useDarkMode } from '@/Composables/useDarkMode';
import { useCoachChat } from '@/Composables/useCoachChat';
import { useVersionCheck } from '@/Composables/useVersionCheck';
import { useInstallPrompt } from '@/Composables/useInstallPrompt';
import { usePullToRefresh } from '@/Composables/usePullToRefresh';
import UserAvatar from '@/Components/UserAvatar.vue';
import CoachSlideOver from '@/Components/CoachSlideOver.vue';
import SegmentedControl from '@/Components/UI/SegmentedControl.vue';
import Wordmark from '@/Components/Brand/Wordmark.vue';
import ZoneIcon from '@/Components/Brand/ZoneIcon.vue';
import NativePushPrompt from '@/Components/Native/NativePushPrompt.vue';
import AppleHealthSync from '@/Components/Native/AppleHealthSync.vue';
import HealthConnectSync from '@/Components/Native/HealthConnectSync.vue';
import WatchWorkoutSync from '@/Components/Native/WatchWorkoutSync.vue';
import WidgetSync from '@/Components/Native/WidgetSync.vue';
import AiConsentSheet from '@/Components/Consent/AiConsentSheet.vue';
import { isAndroidApp, isIosApp, isNativeApp, nativePlugin } from '@/Composables/useNativeApp';
import CoachAvatar from '@/Components/Coach/CoachAvatar.vue';
import AppLoader from '@/Components/Loader/AppLoader.vue';
import { useBold } from '@/Composables/useBold';
import { useNewNav } from '@/Composables/useNewNav';
import MaintenanceBanner from '@/Components/Offline/MaintenanceBanner.vue';
import OfflineLayer from '@/Components/Offline/OfflineLayer.vue';
import RunClashSheet from '@/Components/Plan/RunClashSheet.vue';
import { useOffline } from '@/Composables/useOffline';

/** Mutiges Design (`useBold()`): ab `lg` die Seitenleiste und Breite der Desktop-Boards. */
const newLook = useBold();

const { updateReady, startVersionPolling, reload } = useVersionCheck();
onMounted(() => { startVersionPolling(); startUsageReporting(); startFreshOnReturn(); });

/*
 * Hier stand ein schwebender Hilfe-Knopf. Er lag in jeder Scrollposition
 * auf Text, und iOS kennt das Muster nicht — eine schwebende Aktion ist
 * Android. „Hilfe & Feedback" steht jetzt auf der Mehr-Seite und in der
 * Seitenleiste, wie eine Zeile in den Einstellungen.
 */

// Pull-to-refresh (touch devices only)
const { pullDistance, refreshing, threshold: ptrThreshold } = usePullToRefresh();

const { isInstallable, isIOSHint, installApp, dismiss: dismissInstall } = useInstallPrompt();

// Apps: ein Tipp auf eine Mitteilung öffnet ihre Seite. Das Plugin hält
// das Ereignis fest, bis jemand zuhört — auch beim Kaltstart aus der
// Mitteilung heraus. Nur App-Pfade, nie eine fremde Adresse.
const nativeApp = isNativeApp();
// Apple Health, Apple Watch und das Widget gibt es nur in der iOS-App.
const iosApp = isIosApp();
// Health Connect nur in der Android-App.
const androidApp = isAndroidApp();
onMounted(() => {
    const pushPlugin = nativePlugin('PushNotifications');
    if (!pushPlugin || window.__zone3PushTapListener) return;
    window.__zone3PushTapListener = true;
    pushPlugin.addListener('pushNotificationActionPerformed', (action) => {
        const url = action?.notification?.data?.url;
        if (typeof url === 'string' && url.startsWith('/') && !url.startsWith('//')) {
            router.visit(url);
        }
    });
});

const page = usePage();
const user       = computed(() => page.props.auth.user);
const isAdmin    = computed(() => page.props.auth.isAdmin);
const activePlan = computed(() => page.props.activePlan);
const coach      = computed(() => page.props.coach);
const { theme, setTheme } = useDarkMode();
const { open: openChat } = useCoachChat();
// Ohne Netz ist der Coach-Knopf grau (Mockup „Wartung und Offline“, Board D).
const { offline: isOffline } = useOffline();
const coachOff = computed(() => (isOffline.value ? 'filter: grayscale(1); opacity: .45' : ''));

const themeOptions = [
    { value: 'system', label: 'System' },
    { value: 'light',  label: 'Hell' },
    { value: 'dark',   label: 'Dunkel' },
];

const navItems = [
    {
        label: 'Heute',
        routeName: 'dashboard',
        icon: `<path stroke-linecap="round" stroke-linejoin="round" d="M2.25 12l8.954-8.955c.44-.439 1.152-.439 1.591 0L21.75 12M4.5 9.75v10.125c0 .621.504 1.125 1.125 1.125H9.75v-4.875c0-.621.504-1.125 1.125-1.125h2.25c.621 0 1.125.504 1.125 1.125V21h4.125c.621 0 1.125-.504 1.125-1.125V9.75M8.25 21h8.25" />`,
    },
    {
        label: 'Aktivitäten',
        routeName: 'activities.index',
        icon: `<path stroke-linecap="round" stroke-linejoin="round" d="M3 13.125C3 12.504 3.504 12 4.125 12h2.25c.621 0 1.125.504 1.125 1.125v6.75C7.5 20.496 6.996 21 6.375 21h-2.25A1.125 1.125 0 013 19.875v-6.75zM9.75 8.625c0-.621.504-1.125 1.125-1.125h2.25c.621 0 1.125.504 1.125 1.125v11.25c0 .621-.504 1.125-1.125 1.125h-2.25a1.125 1.125 0 01-1.125-1.125V8.625zM16.5 4.125c0-.621.504-1.125 1.125-1.125h2.25C20.496 3 21 3.504 21 4.125v15.75c0 .621-.504 1.125-1.125 1.125h-2.25a1.125 1.125 0 01-1.125-1.125V4.125z" />`,
    },
];

// Tab-Leiste: Heute · Plan · Aktivitäten · Ich, daneben der Coach (Design-Prüfung
// Dezember 2026, Mockups „Plan Woche und Monat“ und „Tab Ich“). Der Kalender ist
// die Monatsansicht im Plan-Tab, „Mehr“ heißt „Ich“ und steht in der Leiste statt
// hinter dem Avatar oben rechts.
const planTabIcon = `<path stroke-linecap="round" stroke-linejoin="round" d="M9 12h3.75M9 15h3.75M9 18h3.75m3 .75H18a2.25 2.25 0 0 0 2.25-2.25V6.108c0-1.135-.845-2.098-1.976-2.192a48.424 48.424 0 0 0-1.123-.08m-5.801 0c-.065.21-.1.433-.1.664 0 .414.336.75.75.75h4.5a.75.75 0 0 0 .75-.75 2.25 2.25 0 0 0-.1-.664m-5.8 0A2.251 2.251 0 0 1 13.5 2.25H15c1.012 0 1.867.668 2.15 1.586m-5.8 0c-.376.023-.75.05-1.124.08C9.095 4.01 8.25 4.973 8.25 6.108V8.25m0 0H4.875c-.621 0-1.125.504-1.125 1.125v11.25c0 .621.504 1.125 1.125 1.125h9.75c.621 0 1.125-.504 1.125-1.125V9.375c0-.621-.504-1.125-1.125-1.125H8.25ZM6.75 12h.008v.008H6.75V12Zm0 3h.008v.008H6.75V15Zm0 3h.008v.008H6.75V18Z" />`;

/** Nach Routennamen statt nach Index — sonst verschiebt jeder neue
 *  Menuepunkt die Tab-Leiste. */
const nav = (routeName) => navItems.find(i => i.routeName === routeName);

// Der zweite Tab heißt immer „Plan“ (Entscheidung von Jan, 03.11.2026).
// Vorher wechselte er zwischen „Rennen“ und „Plan“; Rennen stehen unter Mehr.
// Der Kalender gehört dazu: er ist „Monat“ im Plan-Tab (`PlanViewSwitch`).
const planTab = { label: 'Plan', routeName: 'plan.home', icon: planTabIcon, also: ['events.plan.*', 'plan-interview.*', 'plan.first', 'calendar'] };

/** Was über „Ich" erreicht wird, lässt den Tab aktiv — wie in iOS. */
const ME_ROUTES = ['more', 'more.*', 'profile.edit', 'workouts.*', 'statistics.index', 'live.*', 'wrapped.index', 'support.*', 'admin.*', 'events.index'];

const meIcon = `<path stroke-linecap="round" stroke-linejoin="round" d="M15.75 6a3.75 3.75 0 1 1-7.5 0 3.75 3.75 0 0 1 7.5 0ZM4.501 20.118a7.5 7.5 0 0 1 14.998 0A17.933 17.933 0 0 1 12 21.75c-2.676 0-5.216-.584-7.499-1.632Z" />`;
const meTab = { label: 'Ich', routeName: 'more', icon: meIcon, also: ME_ROUTES };

// Navigation, Teil 1 (Vorschau, Jan 31.12.2026: „Ich finde mich manchmal
// sehr schwer in meiner eigenen App zurecht“): jede Seite gehört zu genau
// einem Tab. Rennen sind eine Ansicht des Plans, Statistik und eine
// Aktivität gehören zu den Aktivitäten, die Erholung (über „Körper“
// geöffnet, `von=heute`) zu Heute.
const navPreview = useNewNav();
const PREVIEW_ALSO = {
    dashboard: ['friends.*'],
    'plan.home': [...planTab.also, 'events.index'],
    'activities.index': ['activities.show', 'statistics.index'],
    more: ME_ROUTES.filter(r => r !== 'statistics.index' && r !== 'events.index'),
};

const mobileNavItems = computed(() => {
    const items = [
        // Freunde erreicht man von Heute aus; der Tab bleibt dort aktiv.
        { ...nav('dashboard'), also: ['friends.*'] },
        planTab,
        nav('activities.index'),
        meTab,
    ];
    if (!navPreview.value) return items;
    return items.map(i => ({ ...i, also: PREVIEW_ALSO[i.routeName] ?? i.also }));
});

/** Die Erholung, über „Körper“ auf Heute geöffnet. */
function isRecoveryFromToday() {
    if (!navPreview.value || !route().current('statistics.index')) return false;
    const q = new URLSearchParams(window.location.search);
    return q.get('von') === 'heute' && q.get('tab') === 'erholung';
}

/** Ist dieser Tab gerade aktiv? Der Plan-Tab auch auf Planseite und Kalender. */
const isCurrent = (item) => {
    if (isRecoveryFromToday()) return item.routeName === 'dashboard';
    return route().current(item.routeName) || (item.also ?? []).some(r => route().current(r));
};

const sideNavItems = computed(() => mobileNavItems.value.map(i => ({ ...i, active: isCurrent(i) })));
</script>

<template>
    <div class="min-h-screen" :class="layoutProps.dark ? 'bg-[#0B0B12]' : 'bg-canvas'" :data-layout-dark="layoutProps.dark ? '' : null">

        <!-- ══════════════════════════════════════
             ÜBERNAHME LÄUFT
             ═══════════════════════════════════════
             Wer als jemand anderes unterwegs ist, muss das auf JEDER Seite
             sehen. Sonst hält man fremde Daten für die eigenen und ändert
             im Zweifel etwas am falschen Account. -->
        <div
            v-if="$page.props.auth?.impersonating"
            data-impersonating
            class="sticky top-0 z-50 flex items-center justify-center gap-3 bg-warn px-4 py-2 text-xs font-semibold text-warn-ink pt-safe-banner"
        >
            <span>Du siehst Zone3 als {{ $page.props.auth.user?.name }}</span>
            <button
                class="rounded-field bg-warn-ink/15 px-2 py-1 underline"
                @click="router.post(route('impersonate.stop'))"
            >Zurück zu meinem Account</button>
        </div>

        <!-- ══════════════════════════════════════
             PULL-TO-REFRESH INDICATOR (mobile)
             ══════════════════════════════════════ -->
        <div
            v-if="pullDistance > 0 || refreshing"
            class="pointer-events-none fixed inset-x-0 z-40 flex justify-center lg:hidden"
            :style="{ top: 'calc(3.5rem + env(safe-area-inset-top) - 1.5rem)', transform: `translateY(${Math.min(pullDistance, ptrThreshold) + 8}px)` }"
        >
            <div class="flex h-9 w-9 items-center justify-center rounded-full border border-line bg-surface shadow-card">
                <svg
                    class="h-5 w-5 text-accent"
                    :class="refreshing ? 'animate-spin' : ''"
                    :style="refreshing ? '' : { transform: `rotate(${pullDistance / ptrThreshold * 270}deg)` }"
                    fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"
                >
                    <path stroke-linecap="round" stroke-linejoin="round" d="M16.023 9.348h4.992v-.001M2.985 19.644v-4.992m0 0h4.992m-4.993 0 3.181 3.183a8.25 8.25 0 0 0 13.803-3.7M4.031 9.865a8.25 8.25 0 0 1 13.803-3.7l3.181 3.182m0-4.991v4.99" />
                </svg>
            </div>
        </div>

        <!-- ══════════════════════════════════════
             UPDATE BANNER
             ══════════════════════════════════════ -->
        <!--
            Der ganze Banner ist die Schaltflaeche, nicht nur der Knopf darin.
            Auf dem iPhone lag er unter der Dynamic Island und war nicht
            antippbar; ein 24 Pixel hoher Knopf am rechten Rand war auch ohne
            Insel schon knapp fuer einen Daumen.
        -->
        <button
            v-if="updateReady"
            type="button"
            @click="reload"
            class="fixed inset-x-0 top-0 z-50 flex w-full items-center justify-between gap-3 bg-accent px-4 pb-3 pt-safe-banner text-left text-sm text-on-accent shadow-card transition-colors active:bg-accent/80"
        >
            <span class="flex items-center gap-2">
                <svg class="h-4 w-4 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M9.813 15.904 9 18.75l-.813-2.846a4.5 4.5 0 0 0-3.09-3.09L2.25 12l2.846-.813a4.5 4.5 0 0 0 3.09-3.09L9 5.25l.813 2.846a4.5 4.5 0 0 0 3.09 3.09L15.75 12l-2.846.813a4.5 4.5 0 0 0-3.09 3.09Z" />
                </svg>
                <span class="font-medium">Neue Version verfügbar</span>
            </span>
            <span class="shrink-0 rounded-field bg-surface/20 px-3 py-2 text-xs font-semibold">
                Jetzt aktualisieren
            </span>
        </button>

        <!-- ══════════════════════════════════════
             PWA INSTALL-HINWEIS (mobil, schliessbar)
             ══════════════════════════════════════ -->
        <!--
            Als Karte ueber der Tab-Leiste, nicht als Leiste oben: oben lag
            der Hinweis ueber der Kopfzeile und verdeckte den Avatar, also
            Coach und Profil. Unten sitzt er ausserdem dort, wo Safari den
            Teilen-Knopf hat, auf den er zeigt.
        -->
        <Transition
            enter-active-class="transition duration-300 ease-out-strong"
            enter-from-class="translate-y-4 opacity-0"
            enter-to-class="translate-y-0 opacity-100"
            leave-active-class="transition duration-200 ease-out-strong"
            leave-from-class="translate-y-0 opacity-100"
            leave-to-class="translate-y-4 opacity-0"
        >
            <div
                v-if="isInstallable || isIOSHint"
                class="fixed inset-x-3 z-40 flex items-center gap-3 rounded-2xl bg-surface px-3 py-3 shadow-[0_8px_30px_rgba(0,0,0,0.18)] ring-1 ring-line lg:hidden"
                style="bottom: calc(4.75rem + env(safe-area-inset-bottom))"
            >
                <ZoneIcon class="h-10 w-10 rounded-[9px]" />
                <div class="min-w-0 flex-1">
                    <p class="text-[15px] font-semibold leading-tight">Zone3 als App</p>
                    <p v-if="isInstallable" class="mt-0.5 text-[13px] leading-snug text-ink-3">Kostenlos, direkt auf dem Homescreen</p>
                    <p v-else class="mt-0.5 text-[13px] leading-snug text-ink-3">
                        Tippe auf
                        <svg class="mx-0.5 -mt-0.5 inline h-4 w-4 text-accent" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-label="Teilen">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M9 8.25H7.5a2.25 2.25 0 0 0-2.25 2.25v9a2.25 2.25 0 0 0 2.25 2.25h9a2.25 2.25 0 0 0 2.25-2.25v-9a2.25 2.25 0 0 0-2.25-2.25H15m0-3-3-3m0 0-3 3m3-3V15" />
                        </svg>
                        und dann „Zum Home-Bildschirm“.
                    </p>
                </div>
                <button
                    v-if="isInstallable"
                    @click="installApp"
                    class="shrink-0 rounded-full bg-accent px-4 py-2 text-[15px] font-semibold text-on-accent transition active:opacity-80"
                >
                    Installieren
                </button>
                <button @click="dismissInstall" class="-mr-1 flex h-9 w-9 shrink-0 items-center justify-center rounded-full text-ink-3 transition active:bg-surface-2" aria-label="Schließen">
                    <svg class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M6 18 18 6M6 6l12 12" />
                    </svg>
                </button>
            </div>
        </Transition>

        <NativePushPrompt v-if="nativeApp" />
        <AppLoader />
        <AppleHealthSync v-if="iosApp && $page.props.auth?.appleHealth" />
        <HealthConnectSync v-if="androidApp && $page.props.auth?.healthConnect" />
        <WatchWorkoutSync v-if="iosApp && $page.props.auth?.appleWatch?.sync" />
        <WidgetSync v-if="iosApp" />
        <!-- Eine Übernahme willigt nie im Namen des Athleten ein. -->
        <AiConsentSheet v-if="$page.props.auth?.aiConsent === false && !$page.props.auth?.impersonating" />

        <!-- ══════════════════════════════════════
             DESKTOP SIDEBAR (hidden on mobile)
             ══════════════════════════════════════ -->
        <!--
            Seitenleiste wie auf dem iPad: grauer Grund, die aktive Zeile in
            der Akzentfarbe gefuellt, Abschnittsnamen klein und grau statt
            gesperrter Versalien.
        -->
        <!--
            Vorschau (mutiges Design, Desktop-Boards vom 24.12.2026): schmale
            Leiste nur mit Text, der aktive Punkt als dunkle Pille, unten der
            Coach in Orange. Darstellung, Konto und Abmelden stehen unter
            Ich → Einstellungen.
        -->
        <aside v-if="newLook" data-testid="bold-sidebar"
            class="hidden flex-col border-r border-line bg-canvas px-4 py-7 xl:fixed xl:inset-y-0 xl:left-0 xl:z-30 xl:flex xl:w-[216px]">
            <Link :href="route('dashboard')" aria-label="Zone3, zu Heute" class="mb-7 block px-3 text-[26px] font-black leading-none tracking-[-0.04em] text-ink">
                Zone3<span class="text-brand">.</span>
            </Link>
            <nav class="flex flex-1 flex-col gap-1.5 overflow-y-auto" aria-label="Hauptnavigation">
                <Link
                    v-for="item in sideNavItems"
                    :key="item.routeName"
                    :href="route(item.routeName)"
                    :aria-current="item.active ? 'page' : undefined"
                    class="flex h-12 shrink-0 items-center rounded-full px-[18px] text-[16px] font-extrabold transition duration-150 ease-out-strong active:scale-[0.98]"
                    :class="item.active ? 'bg-ink text-canvas' : 'text-ink-2 hover:bg-surface'"
                >{{ item.label }}</Link>
                <Link v-if="isAdmin" :href="route('admin.dashboard')"
                    class="mt-4 flex h-12 shrink-0 items-center rounded-full px-[18px] text-[14px] font-extrabold text-danger transition duration-150 ease-out-strong hover:bg-danger-soft">
                    Admin-Bereich
                </Link>
            </nav>
            <button v-if="coach" type="button" @click="openChat()" :style="coachOff"
                class="flex h-14 shrink-0 items-center justify-center gap-2.5 rounded-full bg-accent px-4 text-[16px] font-black text-on-accent transition duration-150 ease-out-strong active:scale-[0.98]">
                <svg class="h-5 w-5 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21 11.5a8.4 8.4 0 0 1-8.5 8.3 8.7 8.7 0 0 1-3.6-.8L3 20.5l1.6-4.6A8.1 8.1 0 0 1 4 11.5 8.4 8.4 0 0 1 12.5 3 8.4 8.4 0 0 1 21 11.5Z" /></svg>
                <span class="truncate">Frag {{ coach.name }}</span>
            </button>
        </aside>
        <aside v-else class="hidden flex-col border-r border-line bg-canvas lg:fixed lg:inset-y-0 lg:left-0 lg:z-30 lg:flex lg:w-64">
            <!-- Logo -->
            <div class="flex h-16 shrink-0 items-center gap-3 px-5">
                <ZoneIcon class="h-8 w-8" />
                <Wordmark class="h-5 text-ink" />
            </div>

            <!-- Navigation -->
            <nav class="flex-1 space-y-0.5 overflow-y-auto px-3 pb-5 pt-2">
                <!--
                    Dieselben vier Ziele wie die Tab-Leiste (Befund N4, Jan 03.11.2026;
                    seit Dezember 2026 Heute · Plan · Aktivitäten · Ich).
                -->
                <Link
                    v-for="item in sideNavItems"
                    :key="item.routeName"
                    :href="route(item.routeName)"
                    :aria-current="item.active ? 'page' : undefined"
                    class="flex items-center gap-3 rounded-[10px] px-3 py-2 text-[15px] transition duration-150 ease-out-strong"
                    :class="item.active
                        ? 'bg-accent font-semibold text-on-accent'
                        : 'text-ink hover:bg-surface-2'"
                >
                    <svg class="h-5 w-5 shrink-0" :class="item.active ? '' : 'text-accent'" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8" v-html="item.icon" />
                    {{ item.label }}
                </Link>

                <!-- Admin link -->
                <div v-if="isAdmin" class="pt-5">
                    <p class="mb-1 px-3 text-[13px] font-semibold text-ink-3">System</p>
                    <Link
                        :href="route('admin.dashboard')"
                        class="flex items-center gap-3 rounded-[10px] px-3 py-2 text-[15px] text-danger transition duration-150 ease-out-strong hover:bg-danger-soft"
                    >
                        <svg class="h-5 w-5 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M9 12.75L11.25 15 15 9.75m-3-7.036A11.959 11.959 0 013.598 6 11.99 11.99 0 003 9.749c0 5.592 3.824 10.29 9 11.623 5.176-1.332 9-6.03 9-11.622 0-1.31-.21-2.571-.598-3.751h-.152c-3.196 0-6.1-1.248-8.25-3.285z" />
                        </svg>
                        Admin-Bereich
                    </Link>
                </div>
            </nav>

            <!-- Coach Chat Button -->
            <div v-if="coach" class="shrink-0 px-3 pb-3">
                <button
                    @click="openChat()" :style="coachOff"
                    class="flex w-full items-center gap-3 rounded-[10px] px-3 py-2 text-[15px] font-medium text-accent transition duration-150 ease-out-strong hover:bg-accent-soft active:scale-[0.98]"
                >
                    <CoachAvatar :coach="coach" class="h-7 w-7 text-[10px]" />
                    Chat mit {{ coach.name }}
                    <span class="ml-auto h-2 w-2 shrink-0 rounded-full bg-success" title="Online" />
                </button>
            </div>

            <!-- Theme + user -->
            <div class="shrink-0 space-y-3 border-t border-line p-4">
                <div>
                    <p class="mb-1.5 text-[13px] font-semibold text-ink-3">Darstellung</p>
                    <SegmentedControl :model-value="theme" :options="themeOptions" @update:model-value="setTheme" />
                </div>
                <Link :href="navPreview ? route('more.settings') : route('profile.edit')" class="flex items-center gap-3 rounded-[10px] px-2 py-1.5 transition-colors hover:bg-surface-2">
                    <UserAvatar :user="user" size="md" />
                    <div class="min-w-0 flex-1">
                        <p class="truncate text-sm font-semibold text-ink">{{ user.name }}</p>
                        <p class="truncate text-xs text-ink-3">{{ user.email }}</p>
                    </div>
                </Link>
                <Link
                    :href="route('logout')"
                    method="post"
                    as="button"
                    @click="clearWidget"
                    class="flex w-full items-center gap-2.5 rounded-field px-3 py-2 text-sm text-ink-3 transition-colors hover:bg-danger-soft hover:text-danger"
                >
                    <svg class="h-4 w-4 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M15.75 9V5.25A2.25 2.25 0 0013.5 3h-6a2.25 2.25 0 00-2.25 2.25v13.5A2.25 2.25 0 007.5 21h6a2.25 2.25 0 002.25-2.25V15m3 0l3-3m0 0l-3-3m3 3H9" />
                    </svg>
                    Abmelden
                </Link>
            </div>
        </aside>

        <!-- ══════════════════════════════════════
             MOBILE TOP BAR
             ══════════════════════════════════════ -->
        <!--
            Kopfleiste als iOS-Material: durchscheinend und unscharf, der
            Inhalt scrollt sichtbar darunter weg. Kein Logo-Kachel-Branding —
            der grosse Seitentitel darunter sagt, wo man ist. Der Avatar
            rechts ist seit Dezember 2026 weg: „Ich“ steht in der Tab-Leiste.
            Der Coach sitzt seit 10.11.2026 unten neben der Tab-Leiste.
        -->
        <header class="fixed inset-x-0 top-0 z-20 flex h-mobile-header items-end justify-between border-b px-4 pb-2 pt-safe backdrop-blur-xl backdrop-saturate-150 transition-opacity duration-200 ease-out-strong lg:hidden"
            :class="[
                layoutProps.immersive && !scrolledPastHero ? 'pointer-events-none opacity-0' : '',
                layoutProps.dark ? 'border-white/10 bg-[#0B0B12]/85' : 'border-line/70 bg-canvas/80',
            ]">
            <Wordmark class="mb-2 h-[17px]" :class="layoutProps.dark ? 'text-white' : 'text-ink'" />
        </header>

        <!-- ══════════════════════════════════════
             MAIN CONTENT
             ══════════════════════════════════════ -->
        <div class="flex min-h-screen flex-col" :class="newLook ? 'xl:pl-[216px]' : 'lg:pl-64'">
            <!-- Wartung angekündigt: am Desktop als Band über Heute (Mockup, Board 4). -->
            <MaintenanceBanner v-if="route().current('dashboard')" band class="max-lg:!hidden" />

            <!-- Desktop page header slot -->
            <header v-if="$slots.header" class="hidden border-b border-line bg-surface lg:block">
                <div class="px-6 py-4">
                    <slot name="header" />
                </div>
            </header>

            <!-- Page content — top padding for mobile header (safe area aware), bottom for tab bar.
                 overflow-x-clip faengt ein einzelnes zu breites Element ab, statt die ganze
                 Seite seitlich scrollen zu lassen (clip statt hidden, damit sticky weiter geht). -->
            <!--
                Lesebreite. Ohne Deckel verteilten sich Distanz, Dauer und Tempo
                auf breiten Schirmen ueber 1300px, und der Wochenrueckblick brach
                rechts mitten im Satz ab. 1280px ist weit genug fuer die
                dreispaltigen Bloecke und schmal genug, dass eine Zeile noch
                lesbar bleibt. Auf dem Telefon aendert sich dadurch nichts.
            -->
            <main class="mx-auto w-full min-w-0 flex-1 overflow-x-clip pb-mobile-tabbar lg:pt-0"
                :class="[layoutProps.immersive ? '' : 'pt-mobile-header', newLook ? 'lg:pb-28 xl:pb-0' : 'lg:pb-0', newLook && layoutProps.wide ? 'max-w-[1800px]' : 'max-w-[1280px]']">
                <slot />
            </main>
        </div>

        <!-- Ohne Netz: Chip, Warteschlange, „Wieder online“ -->
        <OfflineLayer />
        <RunClashSheet />

        <!-- Coach Chat Slide-Over -->
        <CoachSlideOver />

        <!-- ══════════════════════════════════════
             MOBILE BOTTOM TAB BAR
             ══════════════════════════════════════ -->
        <!--
            Schwebende Leiste (Jan, 10.11.2026, nach dem Vorbild einer anderen
            Lauf-App): vier Tabs in einer Pille aus Material, daneben ein
            eigener runder Knopf für den Coach — von jeder Seite einen Tipp
            entfernt. Seit 23.12.2026 („Zone3 mutig“): nur Wörter, der aktive
            Tab ist eine umgekehrte Pille (Schrift auf Grund), der Coach-Knopf
            orange mit dunklem Zeichen.
        -->
        <!-- Vorschau, Tablet-Breite (Board „iPad quer“): die Leiste bleibt, mittig; die Seitenleiste kommt erst ab xl. -->
        <div class="pointer-events-none fixed inset-x-3 z-30 flex items-center gap-2.5 bottom-floating-tabbar"
            :class="newLook ? 'lg:inset-x-auto lg:left-1/2 lg:w-[520px] lg:-translate-x-1/2 xl:hidden' : 'lg:hidden'">
            <nav class="pointer-events-auto flex h-[60px] min-w-0 flex-1 items-center justify-around rounded-full bg-surface px-1.5 shadow-[0_10px_32px_rgba(0,0,0,0.45)] ring-1 ring-ink/20" aria-label="Hauptnavigation">
                <Link
                    v-for="item in mobileNavItems"
                    :key="item.routeName"
                    :href="route(item.routeName)"
                    :aria-current="isCurrent(item) ? 'page' : undefined"
                    class="flex h-11 min-w-0 shrink-0 items-center justify-center rounded-full transition-colors"
                    :class="isCurrent(item) ? 'bg-ink px-4 text-canvas' : 'grow px-1 text-ink'"
                >
                    <span class="max-w-full truncate text-[13px] font-extrabold leading-none max-[359px]:text-[11px]">{{ item.label }}</span>
                </Link>
            </nav>

            <!-- Coach -->
            <button
                v-if="coach"
                type="button"
                @click="openChat()" :style="coachOff"
                :aria-label="`Chat mit ${coach.name}`"
                class="pointer-events-auto flex h-[60px] w-[60px] shrink-0 items-center justify-center rounded-full bg-accent text-on-accent shadow-[0_8px_24px_rgb(var(--z-accent)/0.35)] transition-transform duration-150 ease-out-strong active:scale-[0.94]"
            >
                <svg class="h-[26px] w-[26px]" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.3">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M8.625 12a.375.375 0 1 1-.75 0 .375.375 0 0 1 .75 0Zm0 0H8.25m4.125 0a.375.375 0 1 1-.75 0 .375.375 0 0 1 .75 0Zm0 0H12m4.125 0a.375.375 0 1 1-.75 0 .375.375 0 0 1 .75 0Zm0 0h-.375M21 12c0 4.556-4.03 8.25-9 8.25a9.764 9.764 0 0 1-2.555-.337A5.972 5.972 0 0 1 5.41 20.97a5.969 5.969 0 0 1-.474-.065 4.48 4.48 0 0 0 .978-2.025c.09-.457-.133-.901-.467-1.226C3.93 16.178 3 14.189 3 12c0-4.556 4.03-8.25 9-8.25s9 3.694 9 8.25Z" />
                </svg>
            </button>
        </div>


    </div>
</template>
