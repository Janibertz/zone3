import { router, usePage } from '@inertiajs/vue3';
import { nativePlugin } from '@/Composables/useNativeApp';
import { useCoachChat } from '@/Composables/useCoachChat';
import { hideAppLoader, showAppLoader } from '@/Composables/useAppLoader';

/**
 * Lädt die Seite neu, wenn man in die App (oder den Tab) zurückkommt
 * und sie alt geworden ist.
 *
 * Gemeldet am 06.12.2026 (Jan): morgens die App geöffnet, und „Heute“
 * zeigte noch den Samstag. Die iOS-App ist eine WebView, und iOS hält sie
 * über Nacht im Speicher; ein Öffnen ist dann nur eine Rückkehr, die Seite
 * lädt nichts. Dasselbe gilt für die Homescreen-App und einen offenen Tab.
 *
 * - Neuer Tag (Berliner Datum) → die Seite wird neu aufgebaut, nach oben
 *   gescrollt: Heute holt dabei auch den Tagesvorschlag und das Wetter neu.
 * - Mindestens STALE_MINUTES weg → dasselbe, die Scrollposition bleibt.
 *   Dazwischen kann ein Lauf angekommen sein oder der Plan neu gerechnet.
 *
 * Nur auf Seiten zum Ansehen (READ_PAGES): auf einem Formular (Profil,
 * Builder, Interview) ginge sonst Eingegebenes verloren. Nicht bei offenem
 * Coach-Chat, und nicht, wenn die Rückkehr selbst schon eine Seite öffnet
 * (Tipp auf eine Mitteilung).
 */
export const STALE_MINUTES = 5;

export const READ_PAGES = [
    'Dashboard',
    'Events/Plan',
    'Events/Index',
    'Plan/Start',
    'Calendar',
    'Activities',
    'Activities/Show',
    'Statistics',
    'More',
    // Navigation, Teil 2: nach dem Verbinden in Telegram zurück, zeigt die
    // Seite den neuen Stand. Die Seite eines Geräts (`More/Device`) steht
    // nicht hier: dort wird eine Einwilligung angehakt, die Neuladen verlöre.
    'More/Devices',
    'More/DeviceTelegram',
];

function berlinDay() {
    // sv-SE schreibt JJJJ-MM-TT; toISOString() wäre der UTC-Tag.
    return new Date().toLocaleDateString('sv-SE', { timeZone: 'Europe/Berlin' });
}

let started = false;
let loadedDay = berlinDay();
let hiddenAt = null;
let lastVisitAt = 0;

function onHide() {
    if (hiddenAt === null) hiddenAt = Date.now();
}

function onReturn() {
    if (hiddenAt === null) return;
    const awayMs = Date.now() - hiddenAt;
    const returnedAt = Date.now();
    hiddenAt = null;

    const newDay = berlinDay() !== loadedDay;
    if (!newDay && awayMs < STALE_MINUTES * 60 * 1000) return;

    // Großer Loader (B) sofort über die alte Ansicht, bis die neue steht —
    // sonst sieht man bis zum Neuladen noch gestern (Jan, 06.12.2026:
    // „großen Loader“ beim Neuladen nach dem Öffnen).
    const reloadable = () => !useCoachChat().isOpen.value && READ_PAGES.includes(usePage().component);
    if (reloadable()) showAppLoader();

    // Kurz warten: öffnet die Rückkehr eine Seite (Mitteilung, Universal
    // Link), lädt die schon neu.
    setTimeout(() => {
        if (lastVisitAt >= returnedAt || !reloadable()) {
            hideAppLoader();
            return;
        }

        router.visit(window.location.href, {
            replace: true,
            preserveState: false,
            preserveScroll: !newDay,
            onFinish: hideAppLoader,
        });
    }, 400);
}

/** Einmal starten, aus AuthenticatedLayout. */
export function startFreshOnReturn() {
    if (started) return;
    started = true;

    // Jeder Besuch zählt als frisch geladen, auch ein Teil-Neuladen.
    router.on('start', () => { lastVisitAt = Date.now(); });
    router.on('success', () => { loadedDay = berlinDay(); });

    // In der App wie useUsageBeacon über appStateChange; visibilitychange
    // kommt in der WebView nicht zuverlässig. Sonst über den Tab, dazu
    // pageshow für Safaris Zurück-Cache.
    const app = nativePlugin('App');
    if (app) {
        app.addListener('appStateChange', ({ isActive }) => (isActive ? onReturn() : onHide()));
    } else {
        document.addEventListener('visibilitychange', () => {
            if (document.visibilityState === 'hidden') onHide();
            else onReturn();
        });
        window.addEventListener('pageshow', (e) => {
            if (e.persisted && hiddenAt === null) hiddenAt = 0;
            if (e.persisted) onReturn();
        });
    }
}
