import { computed, ref } from 'vue';
import axios from 'axios';
import { router } from '@inertiajs/vue3';
import * as store from '@/offline/store';

/**
 * Ohne Netz weiter (Jan, 28.12.2026, Mockup „Zone3 Wartung und Offline“).
 *
 * - Ansehen: der Service Worker (`public/sw.js`) gibt Seiten zum Ansehen aus
 *   dem gespeicherten Stand zurück und sagt der Seite, von wann er ist.
 * - Eintragen: Tagesform, Kraft abhaken, „Wie lief’s?“ gehen über
 *   `submit()`. Kommt keine Antwort (kein Netz) oder läuft eine Wartung,
 *   landet der Eintrag in der Warteschlange (IndexedDB) und geht von selbst
 *   raus, sobald wieder Netz da ist. Alles mit Rückfragen oder KI (Coach,
 *   Plan ändern) braucht Internet und geht nicht über diesen Weg.
 * - Der Server prüft jeden Eintrag gegen den heutigen Stand: 409 = schon
 *   woanders eingetragen (Wahl), 404/422 = geht nicht mehr (Wahl).
 *
 * Einträge älter als sieben Tage schickt die Seite nicht mehr ab.
 */

const MAX_AGE_DAYS = 7;
export const QUEUED_HEADER = 'X-Zone3-Queued';

const online = ref(typeof navigator === 'undefined' ? true : navigator.onLine);
const savedAt = ref(null);       // Stand der gerade gezeigten Seite, wenn sie aus dem Speicher kommt
const savedReason = ref(null);   // 'offline' | 'maintenance'
const liveAt = ref(new Date().toISOString());
const entries = ref([]);
const toast = ref(null);
const sheetOpen = ref(false);
let userId = null;
let started = false;
let flushing = false;

const serverDown = ref(false); // Netz da, aber Zone3 antwortet nicht (Neustart, 502/521 von Cloudflare)
const offline = computed(() => !online.value || savedAt.value !== null || serverDown.value);
const mine = computed(() => entries.value.filter((e) => e.userId === userId));
const waiting = computed(() => mine.value.filter((e) => e.state === 'waiting'));
const open = computed(() => mine.value.filter((e) => e.state !== 'waiting'));

function newId() {
    return (crypto?.randomUUID?.() ?? `${Date.now()}-${Math.random().toString(16).slice(2)}`);
}

async function load() {
    try { entries.value = await store.all(); } catch { entries.value = []; }
    const limit = Date.now() - MAX_AGE_DAYS * 864e5;
    for (const e of entries.value) {
        if (e.state === 'waiting' && Date.parse(e.at) < limit) {
            await update(e, { state: 'failed', reason: 'Älter als sieben Tage, wir schicken ihn nicht mehr ab.' });
        }
    }
}

async function update(entry, patch) {
    Object.assign(entry, patch);
    try { await store.put(entry); } catch { /* bleibt nur im Speicher */ }
    entries.value = [...entries.value];
}

async function drop(entry) {
    entries.value = entries.value.filter((e) => e.id !== entry.id);
    try { await store.remove(entry.id); } catch { /* egal */ }
}

/**
 * Antwortet nicht Zone3, sondern die Strecke davor: 502/503/504 vom Proxy,
 * 520–527 von Cloudflare (521 = Server weg, beim Neustart, 29.12.2026).
 * Eine 500 von Laravel selbst ist ein echter Fehler und kein „später nochmal“.
 */
export function serverUnreachable(status) {
    return [502, 503, 504].includes(status) || (status >= 520 && status <= 530);
}

/** Keine Antwort, Server weg oder Wartung: das ist „später nochmal“, kein Fehler. */
export function isUnreachable(error) {
    if (!error?.response) return true;
    return serverUnreachable(error.response.status) || Boolean(error.response.headers?.['x-zone3-maintenance']);
}

/**
 * Schickt einen Eintrag ab oder legt ihn in die Warteschlange.
 * Gibt `{ data }` zurück, oder `{ queued: true }`. Andere Fehler wirft es.
 *
 * @param {{kind:string, method:string, url:string, data?:object, label:string, sub?:string, dedupe?:string, keep?:object}} job
 */
async function submit(job) {
    const at = new Date().toISOString();
    const data = { ...(job.data ?? {}), recorded_at: at };
    if (online.value || typeof navigator === 'undefined') {
        try {
            const res = await axios({ method: job.method, url: job.url, data });
            return { data: res.data };
        } catch (error) {
            if (!isUnreachable(error)) throw error;
            if (error?.response) serverDown.value = true;
        }
    }
    const old = job.dedupe ? mine.value.find((e) => e.dedupe === job.dedupe) : null;
    if (old) await drop(old);
    const entry = {
        id: newId(), userId, at, state: 'waiting',
        kind: job.kind, method: job.method, url: job.url, data,
        label: job.label, sub: job.sub ?? null, dedupe: job.dedupe ?? null, keep: job.keep ?? null,
    };
    entries.value = [...entries.value, entry];
    try { await store.put(entry); } catch { /* ohne IndexedDB bleibt er bis zum Neuladen */ }
    if (typeof navigator !== 'undefined' && !navigator.onLine) online.value = false;
    probe();

    return { queued: true };
}

async function send(entry, extra = {}) {
    const res = await axios({ method: entry.method, url: entry.url, data: { ...entry.data, ...extra }, headers: { [QUEUED_HEADER]: '1' } });

    return res.data;
}

/** Alles Wartende abschicken. Gibt die Zahl der übertragenen zurück. */
async function flush() {
    if (flushing || !userId || !waiting.value.length) return 0;
    flushing = true;
    let sent = 0;
    try {
        for (const entry of [...waiting.value]) {
            try {
                await send(entry);
                await drop(entry);
                sent++;
            } catch (error) {
                if (isUnreachable(error)) break;
                const status = error.response.status;
                if (status === 409) {
                    await update(entry, { state: 'conflict', conflict: error.response.data?.conflict ?? null });
                } else if (status === 419) {
                    break; // Sitzung abgelaufen: nach dem Neuladen weiter
                } else {
                    await update(entry, {
                        state: 'failed',
                        reason: status === 404
                            ? 'Die Einheit gibt es nicht mehr: dein Plan wurde inzwischen neu berechnet.'
                            : (error.response.data?.message || 'Das ging nicht mehr.'),
                    });
                }
            }
        }
    } finally {
        flushing = false;
    }
    if (sent) {
        toast.value = { title: 'Wieder online', sub: sent === 1 ? '1 Eintrag übertragen' : `${sent} Einträge übertragen` };
        setTimeout(() => { toast.value = null; }, 4000);
        router.reload();
    }

    return sent;
}

/** Wahl bei „schon woanders eingetragen“: mine = vom Handy, theirs = der andere. */
async function resolveConflict(entry, keepMine) {
    if (!keepMine) return drop(entry);
    try {
        await send(entry, { force: true });
        await drop(entry);
        router.reload();
    } catch (error) {
        await update(entry, { state: isUnreachable(error) ? 'waiting' : 'failed', reason: error.response?.data?.message ?? null });
    }
}

/** „Als eigene Einheit behalten“ für eine Krafteinheit, die es nicht mehr gibt. */
async function keepAsOwn(entry) {
    try {
        await axios.post(route('training-sessions.offline-keep'), { ...entry.keep, recorded_at: entry.at });
        await drop(entry);
        router.reload();
    } catch (error) {
        await update(entry, { reason: error.response?.data?.message ?? 'Das ging leider nicht.' });
    }
}

/** Ein kurzer Hinweis oben, z. B. „Der Coach braucht Internet“. */
function say(title, sub) {
    toast.value = { title, sub, info: true };
    setTimeout(() => { if (toast.value?.title === title) toast.value = null; }, 3500);
}

/**
 * In der iOS-App bleibt `navigator.onLine` im Flugmodus oft auf true, und das
 * Ereignis `offline` kommt nicht (Jan, 29.12.2026: Flugmodus an, nichts zu
 * sehen). Darum fragt die Seite selbst nach: jede halbe Minute, beim Zurückkommen
 * und nach einem Netzfehler. Keine Antwort in 6 s = keine Verbindung.
 */
const PROBE_MS = 30000;
let probing = false;

function wentOffline() {
    // Kein Netz geht vor „nicht erreichbar“: sonst sagt der Chip „Nicht erreichbar“, der Hinweis „Keine Verbindung“.
    serverDown.value = false;
    if (!online.value) return;
    online.value = false;
    say('Keine Verbindung', 'Einträge warten, bis das Netz zurück ist. Coach und Plan ändern brauchen Internet.');
}

async function probe() {
    if (probing || typeof window === 'undefined') return;
    probing = true;
    const ctrl = typeof AbortController === 'undefined' ? null : new AbortController();
    const timer = ctrl ? setTimeout(() => ctrl.abort(), 6000) : null;
    try {
        await fetch('/wartung/status', { cache: 'no-store', headers: { Accept: 'application/json' }, signal: ctrl?.signal });
        if (!online.value) wentOnline();
    } catch {
        wentOffline();
    } finally {
        if (timer) clearTimeout(timer);
        probing = false;
    }
}

/** Dateien dieser Seite dem Service Worker zum Merken geben (erster Start lud sie an ihm vorbei). */
function shareAssets() {
    const urls = (performance?.getEntriesByType?.('resource') ?? [])
        .map((e) => e.name)
        .filter((u) => /\/build\/.+\.(js|css|woff2?)(\?|$)/.test(u));
    if (!urls.length) return;
    navigator.serviceWorker?.ready?.then((reg) => reg.active?.postMessage({ type: 'zone3-assets', urls })).catch(() => {});
}

function wentOnline() {
    const wasOffline = !online.value || serverDown.value || savedAt.value !== null;
    const stale = savedAt.value !== null || serverDown.value;
    online.value = true;
    serverDown.value = false;
    savedAt.value = null;
    savedReason.value = null;
    flush().then((sent) => {
        if (wasOffline && !sent) say('Wieder online', 'Zone3 ist wieder verbunden.');
        // Eine Seite aus dem Speicher trägt alte Zahlen: frisch holen (sonst stehen sie ohne Chip da).
        if (stale) router.reload();
    });
}

/** Einmal aus dem Layout: Zustand lesen, auf Netz und Service Worker hören. */
function start(id) {
    userId = id;
    if (started || typeof window === 'undefined') return;
    started = true;

    const meta = document.querySelector('meta[name="zone3-saved"]');
    if (meta) {
        savedAt.value = meta.getAttribute('content') || new Date().toISOString();
        savedReason.value = meta.dataset.reason || 'offline';
    }

    window.addEventListener('online', wentOnline);
    window.addEventListener('offline', wentOffline);
    document.addEventListener('visibilitychange', () => { if (document.visibilityState === 'visible') probe(); });
    setInterval(() => { if (document.visibilityState === 'visible') probe(); }, PROBE_MS);
    shareAssets();
    navigator.serviceWorker?.addEventListener('message', (event) => {
        const msg = event.data || {};
        if (msg.type === 'zone3-saved') {
            savedAt.value = msg.at || savedAt.value || liveAt.value;
            savedReason.value = msg.reason;
        }
        if (msg.type === 'zone3-live') {
            serverDown.value = false;
            savedAt.value = null;
            savedReason.value = null;
            liveAt.value = new Date().toISOString();
            if (waiting.value.length) flush();
        }
    });
    /*
     * Ohne Service Worker (iOS-App bis zum nächsten Build) kommt die Fehlerseite
     * von Cloudflare bei Inertia an, und Inertia legt sie als weißes Fenster über
     * die Seite (Jan, 29.12.2026, Neustart des Webservers). Stattdessen bleibt die
     * Seite stehen und gilt als „nicht erreichbar“, wie ohne Netz.
     */
    router.on('invalid', (event) => {
        const status = event.detail?.response?.status;
        if (serverUnreachable(status)) {
            event.preventDefault();
            serverDown.value = true;
        }
    });
    router.on('exception', (event) => {
        const err = event.detail?.exception;
        if (err?.isAxiosError && !err.response) {
            event.preventDefault();
            if (navigator.onLine && online.value) serverDown.value = true;
            probe();
        }
    });
    router.on('success', () => {
        shareAssets();
        if (serverDown.value) {
            serverDown.value = false;
            if (waiting.value.length) flush();
        }
    });

    if (!meta) {
        navigator.serviceWorker?.ready?.then((reg) => reg.active?.postMessage({ type: 'zone3-user', id })).catch(() => {});
    }

    load().then(() => { if (online.value && !meta) flush(); });

    // Ohne Ereignis weiter versuchen: Wartung vorbei, Funkloch vorbei.
    setInterval(() => {
        if (waiting.value.length) flush();
        if ((savedAt.value || serverDown.value) && navigator.onLine) {
            fetch('/wartung/status', { cache: 'no-store', headers: { Accept: 'application/json' } })
                .then((r) => (r.ok ? r.json() : Promise.reject(r)))
                .then((s) => {
                    if (s.active) return;
                    serverDown.value = false;
                    router.reload();
                })
                .catch(() => {});
        }
    }, 60000);
}

export function useOffline() {
    return {
        online, offline, serverDown, savedAt, savedReason, liveAt, entries: mine, waiting, open, toast, sheetOpen,
        start, submit, flush, resolveConflict, keepAsOwn, drop, say,
        stand: computed(() => savedAt.value ?? liveAt.value),
    };
}
