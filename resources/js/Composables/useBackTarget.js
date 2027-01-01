import { router } from '@inertiajs/vue3';
import { computed, ref } from 'vue';

/**
 * Zurück führt dorthin, woher man kam (Navigation, Teil 1, Jan 31.12.2026:
 * „Ich finde mich manchmal sehr schwer in meiner eigenen App zurecht.“).
 *
 * Vorher war jedes Zurück fest verdrahtet: wer die Statistik über Heute
 * öffnete, landete mit Zurück unter „Ich“, und der Knopf hieß mal „Zurück“,
 * mal „Ich“, mal war er nur ein Pfeil oder ein ✕. Jetzt:
 *
 *  - Jede Seite, die über einen Link der App geöffnet wurde, merkt sich die
 *    Seite davor (Adresse und Name), in `sessionStorage` je Pfad. Inertia
 *    schreibt den Verlauf bei jedem Scrollen und Nachladen neu, darum nicht
 *    in `history.state`.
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
    [/^\/mehr\/gedaechtnis$/, 'Gedächtnis'],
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
    [/^\/support\/tickets$/, 'Nachricht schreiben'],
    [/^\/livetrack$/, 'Live-Verfolgung'],
    [/^\/profile$/, 'Profil'],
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
        if (pattern.test(url.pathname)) return typeof name === 'function' ? name(url.searchParams) : name;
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

function read() {
    try {
        return JSON.parse(sessionStorage.getItem(KEY) || '{}') || {};
    } catch {
        return {};
    }
}

function write(store) {
    try {
        // Nicht unbegrenzt wachsen lassen: die letzten 60 Pfade reichen.
        const keys = Object.keys(store);
        if (keys.length > 60) keys.slice(0, keys.length - 60).forEach((k) => delete store[k]);
        sessionStorage.setItem(KEY, JSON.stringify(store));
        version.value++;
    } catch { /* privater Modus: dann gilt die feste Elternseite */ }
}

let started = false;

// Inertia meldet den Seitenwechsel erst, wenn die neue Seite schon steht;
// darum lesen die Knöpfe reaktiv und zeichnen sich dann neu.
const version = ref(0);

/**
 * Einmal beim Start (app.js, vor Inertia): merkt bei jedem Seitenwechsel,
 * woher man kam. Ein Schritt im Verlauf (Zurück, Vor) merkt nichts.
 */
export function startBackTracking() {
    if (started || typeof window === 'undefined') return;
    started = true;

    // Frisch geöffnet (Adresse, Lesezeichen, Kaltstart): kein Woher.
    const nav = window.performance?.getEntriesByType?.('navigation')?.[0];
    if (!nav || nav.type === 'navigate') {
        const store = read();
        delete store[window.location.pathname];
        write(store);
    }

    let pending = null;

    // Muss vor `startSheetHistory()` angemeldet sein: die setzt bei offenem
    // Blatt `replace`, hier zählt, was die Seite wollte.
    router.on('before', (event) => {
        const visit = event.detail.visit;
        pending = {
            path: window.location.pathname,
            url: window.location.pathname + window.location.search,
            name: currentName(),
            replace: Boolean(visit.replace),
        };
    });

    // „success“ statt „navigate“: Inertia meldet bei einem ersetzenden Besuch
    // kein „navigate“, und ein Schritt im Verlauf ist kein „success“.
    router.on('success', (event) => {
        const path = new URL(event.detail.page.url, window.location.origin).pathname;
        if (pending && pending.path !== path) {
            const store = read();
            if (pending.replace) {
                // Ersetzt statt angehängt: es gilt, woher die ersetzte Seite kam.
                if (store[pending.path]) store[path] = store[pending.path];
                else delete store[path];
            } else {
                store[path] = { url: pending.url, path: pending.path, name: pending.name };
            }
            write(store);
        }
        pending = null;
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
    const here = typeof window === 'undefined' ? null : window.location.pathname;

    const target = computed(() => {
        const fb = typeof fallback === 'function' ? fallback() : fallback;
        const fbHref = fb?.href ?? '/dashboard';
        const fbLabel = fb?.label || (fb?.href ? nameForUrl(fb.href) : null) || 'Zurück';
        if (here === null) return { href: fbHref, label: fbLabel, fromHistory: false };

        void version.value;
        const rec = read()[here];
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
