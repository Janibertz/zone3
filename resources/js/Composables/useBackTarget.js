import { router } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import { newNavOn } from '@/Composables/useNewNav';

/**
 * Zurück führt dorthin, woher man kam (Navigation, Teil 1, Jan 31.12.2026:
 * „Ich finde mich manchmal sehr schwer in meiner eigenen App zurecht.“).
 *
 * Vorher war jedes Zurück fest verdrahtet: wer die Statistik über Heute
 * öffnete, landete mit Zurück unter „Ich“, und der Knopf hieß mal „Zurück“,
 * mal „Ich“, mal war er nur ein Pfeil oder ein ✕. Jetzt:
 *
 *  - Jeder Eintrag im Verlauf, der über einen Link der App entstand, merkt
 *    sich die Seite davor (Adresse und Name). Der Eintrag trägt dafür eine
 *    Kennung in `history.state` (`zone3Entry`), die Angabe selbst steht in
 *    `sessionStorage` unter dieser Kennung. Je Eintrag, nicht je Pfad: wer
 *    dieselbe Seite zweimal auf verschiedenen Wegen öffnet und im Verlauf
 *    zurückspringt, bekommt den Knopf, der zu diesem Eintrag gehört.
 *    Inertia schreibt den Zustand bei jedem Scrollen und Nachladen neu;
 *    `replaceState` behält die Kennung darum bei.
 *  - `useBackTarget(elternseite)` gibt den Knopf: gibt es die Seite davor,
 *    heißt er wie sie und geht im Verlauf zurück; sonst (frisch geöffnet,
 *    aus einer Mitteilung mit neuem Laden) die feste Elternseite.
 *  - Beschriftet wird immer mit dem Namen der Zielseite („‹ Heute“), nie
 *    „Zurück“ allein.
 *
 * Nur mit Vorschau benutzt; ohne Vorschau bleiben die festen Links.
 */

const KEY = 'zone3-back';

/**
 * Die Namen der Seiten, so wie sie im Knopf stehen. Eine Stelle für alle
 * Köpfe. Was hier fehlt, heißt wie sein `<Head title>`.
 */
// Navigation, Teil 2: eine Seite je Gerät und je Abschnitt des Profils,
// benannt wie die Zeile, die sie öffnet.
const DEVICE_NAMES = {
    garmin: 'Garmin', coros: 'COROS', suunto: 'Suunto', polar: 'Polar', whoop: 'WHOOP',
    apple: 'Apple Watch', 'health-connect': 'Health Connect', strava: 'Strava',
    intervals: 'intervals.icu', rouvy: 'ROUVY', telegram: 'Telegram', kalender: 'Kalender-Abo', fit: 'FIT-Datei',
};
const PROFILE_NAMES = {
    personal: 'Persönliche Daten', coach: 'Coach', notifications: 'Mitteilungen',
    connections: 'Verbindungen', security: 'Sicherheit', account: 'Konto',
};

const PAGE_NAMES = [
    [/^\/dashboard$/, 'Heute'],
    [/^\/plan$/, 'Plan'],
    [/^\/events\/\d+\/plan$/, 'Plan'],
    [/^\/calendar$/, 'Plan'],
    [/^\/events$/, 'Rennen'],
    [/^\/activities$/, 'Aktivitäten'],
    [/^\/activities\/\d+$/, 'Aktivität'],
    [/^\/statistics$/, (q) => (q.get('von') === 'heute' ? 'Erholung' : 'Statistik')],
    [/^\/mehr$/, 'Ich'],
    [/^\/mehr\/einstellungen$/, 'Einstellungen'],
    [/^\/mehr\/hilfe$/, 'Hilfe & Feedback'],
    [/^\/mehr\/geraete$/, 'Geräte & Apps'],
    [/^\/mehr\/geraete\/[a-z-]+$/, (q, path) => DEVICE_NAMES[path.split('/').pop()] ?? 'Geräte & Apps'],
    // Heißt wie die Zeile unter „Ich“: mit dem Namen des eigenen Coaches.
    [/^\/mehr\/gedaechtnis$/, () => `Was ${coachName ?? 'der Coach'} sich merkt`],
    [/^\/mehr\/einladen$/, 'Freunde einladen'],
    [/^\/mehr\/punkte$/, 'Punkte'],
    [/^\/mehr\/avatar$/, 'Studio'],
    [/^\/mehr\/shop$/, 'Shop'],
    [/^\/mehr\/raum$/, 'Raum'],
    [/^\/mehr\/platz$/, 'Platz'],
    [/^\/mehr\/woche$/, 'Deine Woche'],
    [/^\/mehr\/laufen$/, 'Laufen'],
    [/^\/mehr\/kraft$/, 'Kraft'],
    [/^\/mehr\/rad$/, 'Rad'],
    [/^\/mehr\/schwimmen$/, 'Schwimmen'],
    [/^\/mehr\/triathlon$/, 'Drei Motoren'],
    [/^\/workouts$/, 'Workouts'],
    [/^\/freunde$/, 'Freunde'],
    [/^\/freunde\/einstellungen$/, 'Sichtbarkeit'],
    [/^\/freunde\/crew\/\d+$/, 'Crew'],
    [/^\/support\/tickets$/, 'Nachricht schreiben'],
    [/^\/livetrack$/, 'Live-Verfolgung'],
    [/^\/profile$/, (q) => PROFILE_NAMES[q.get('section')] ?? 'Profil'],
];

/** Name einer App-Seite aus ihrer Adresse, sonst null. */
export function nameForUrl(href) {
    let url;
    try {
        url = new URL(href, window.location.origin);
    } catch {
        return null;
    }
    if (url.origin !== window.location.origin) return null;
    for (const [pattern, name] of PAGE_NAMES) {
        if (pattern.test(url.pathname)) return typeof name === 'function' ? name(url.searchParams, url.pathname) : name;
    }

    return null;
}

/** Name der Seite, die gerade offen ist (Tabelle, sonst ihr Titel). */
function currentName() {
    const known = nameForUrl(window.location.href);
    if (known) return known;
    const title = (document.title || '').replace(/\s+[-–]\s+Zone3.*$/u, '').trim();

    return title || null;
}

const ENTRY = 'zone3Entry';

function read() {
    try {
        return JSON.parse(sessionStorage.getItem(KEY) || '{}') || {};
    } catch {
        return {};
    }
}

function write(store) {
    try {
        // Nicht unbegrenzt wachsen lassen: die letzten 80 Einträge reichen.
        const keys = Object.keys(store);
        if (keys.length > 80) keys.slice(0, keys.length - 80).forEach((k) => delete store[k]);
        sessionStorage.setItem(KEY, JSON.stringify(store));
    } catch { /* privater Modus: dann gilt die feste Elternseite */ }
    version.value++;
}

/** Kennung des Verlaufseintrags, der gerade oben steht. */
function currentEntry() {
    return typeof window === 'undefined' ? null : (window.history.state?.[ENTRY] ?? null);
}

function newEntry() {
    return `${Date.now().toString(36)}${Math.random().toString(36).slice(2, 8)}`;
}

let started = false;
// Nur mit Vorschau mitschreiben (siehe startBackTracking).
let enabled = false;
// Der Name des eigenen Coaches (geteilter Prop `coach`) für „Was … sich merkt“.
let coachName = null;

/** Die erste Seite, wie Inertia sie aus dem DOM liest. */
function initialPage() {
    try {
        const el = document.getElementById('app');
        if (el?.dataset.page) return JSON.parse(el.dataset.page);
        const script = document.querySelector('script[data-page="app"][type="application/json"]');
        return script?.textContent ? JSON.parse(script.textContent) : null;
    } catch {
        return null;
    }
}

// Inertia meldet den Seitenwechsel erst, wenn die neue Seite schon steht;
// darum lesen die Knöpfe reaktiv und zeichnen sich dann neu.
const version = ref(0);

/**
 * Einmal beim Start (app.js, vor Inertia und vor `startSheetHistory()`):
 * gibt jedem Verlaufseintrag eine Kennung und merkt bei jedem Seitenwechsel,
 * woher man kam. Ein Schritt im Verlauf (Zurück, Vor) merkt nichts, liest
 * aber den Eintrag neu.
 *
 * Nur für Konten mit Vorschau (`newNavOn()` aus `useNewNav.js`): ohne
 * gehen `pushState`/`replaceState` unverändert durch, und in
 * `sessionStorage` wird nichts geschrieben. Der Schalter folgt der Seite
 * (erste Seite aus dem DOM, danach jeder Seitenwechsel).
 */
export function startBackTracking() {
    if (started || typeof window === 'undefined') return;
    started = true;
    const first = initialPage();
    enabled = newNavOn(first);
    coachName = first?.props?.coach?.name ?? null;

    const history = window.history;
    const nativePush = history.pushState.bind(history);
    const nativeReplace = history.replaceState.bind(history);

    // Ein neuer Eintrag bekommt eine neue Kennung. Ist er eine Kopie des
    // aktuellen (ein Blatt legt sich mit derselben Adresse darüber), erbt er
    // dessen Woher.
    history.pushState = (state, title, url) => {
        if (enabled && state && typeof state === 'object') {
            const from = state[ENTRY];
            const id = newEntry();
            state = { ...state, [ENTRY]: id };
            if (from) {
                const store = read();
                if (store[from]) {
                    store[id] = store[from];
                    write(store);
                }
            }
        }
        return nativePush(state, title, url);
    };
    // Ersetzen behält die Kennung des Eintrags (Inertia schreibt sie nicht mit).
    history.replaceState = (state, title, url) => {
        if (enabled && state && typeof state === 'object' && !state[ENTRY]) {
            state = { ...state, [ENTRY]: history.state?.[ENTRY] ?? newEntry() };
        }
        return nativeReplace(state, title, url);
    };

    // Zurück oder Vor: ein anderer Eintrag steht oben, der Knopf liest neu.
    window.addEventListener('popstate', () => { version.value++; }, true);

    let pending = null;

    // Muss vor `startSheetHistory()` angemeldet sein: die setzt bei offenem
    // Blatt `replace`, hier zählt, was die Seite wollte.
    router.on('before', (event) => {
        const visit = event.detail.visit;
        if (!enabled || visit.prefetch) return;
        pending = {
            entry: currentEntry(),
            sheet: Boolean(window.history.state?.zone3Sheet),
            path: window.location.pathname,
            url: window.location.pathname + window.location.search,
            name: currentName(),
            replace: Boolean(visit.replace),
        };
    });

    // „success“ statt „navigate“: Inertia meldet bei einem ersetzenden Besuch
    // kein „navigate“, und ein Schritt im Verlauf ist kein „success“.
    router.on('success', (event) => {
        const from = pending;
        pending = null;
        enabled = newNavOn(event.detail.page);
        coachName = event.detail.page?.props?.coach?.name ?? coachName;
        if (!from || !enabled) return;
        const path = new URL(event.detail.page.url, window.location.origin).pathname;
        const entry = currentEntry();
        if (!entry) return;
        const store = read();
        if (from.path === path) {
            // Dieselbe Seite ersetzt sich (anderer Reiter, Formular): der
            // Eintrag bleibt und mit ihm das Woher.
            if (entry === from.entry) return;
            // Dieselbe Seite als neuer Eintrag: Zurück im Verlauf führte auf
            // dieselbe Seite, darum gilt hier die feste Elternseite.
            store[entry] = { url: from.url, path: from.path, name: from.name };
        } else if (from.replace && !from.sheet) {
            // Die Seite hat sich selbst ersetzt: der Eintrag behält seine
            // Kennung und damit, woher die ersetzte Seite kam.
            return;
        } else {
            // Neu angehängt, oder ein Blatt-Eintrag wurde ersetzt: davor
            // steht die Seite, von der aus man kam.
            store[entry] = { url: from.url, path: from.path, name: from.name };
        }
        write(store);
    });
}

/**
 * Der Zurück-Knopf einer Seite.
 *
 *     const back = useBackTarget({ href: route('more'), label: 'Ich' });
 *     <a :href="back.target.value.href" @click="back.go">‹ {{ back.target.value.label }}</a>
 *
 * Meist reicht `<BackLink>` (Components/UI/BackLink.vue).
 *
 * `fallback` ist die feste Elternseite, die gilt, wenn es keine Seite davor
 * gibt. `label` darf fehlen, dann kommt der Name aus der Tabelle.
 */
export function useBackTarget(fallback) {
    const target = computed(() => {
        const fb = typeof fallback === 'function' ? fallback() : fallback;
        const fbHref = fb?.href ?? '/dashboard';
        const fbLabel = fb?.label || (fb?.href ? nameForUrl(fb.href) : null) || 'Zurück';
        if (typeof window === 'undefined') return { href: fbHref, label: fbLabel, fromHistory: false };

        void version.value;
        const here = window.location.pathname;
        const entry = currentEntry();
        const rec = entry ? read()[entry] : null;
        const usable = Boolean(rec && rec.url && rec.path !== here && window.history.length > 1);

        return {
            href: usable ? rec.url : fbHref,
            label: usable ? (rec.name || fbLabel) : fbLabel,
            fromHistory: usable,
        };
    });

    return {
        target,
        /** Im Verlauf zurück, sonst zur Elternseite. */
        go(event) {
            if (event?.metaKey || event?.ctrlKey || event?.shiftKey) return;
            event?.preventDefault?.();
            if (target.value.fromHistory) window.history.back();
            else router.visit(target.value.href);
        },
    };
}
