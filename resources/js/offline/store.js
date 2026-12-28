/**
 * Die Warteschlange für Einträge ohne Netz (28.12.2026), in IndexedDB statt
 * localStorage (Jan: ja): mehr Platz, nicht blockierend, und ein Service
 * Worker könnte sie lesen. Eine Zeile je Eintrag, Schlüssel `id`.
 */
const DB = 'zone3-offline';
const STORE = 'queue';

let opening = null;

function open() {
    if (typeof indexedDB === 'undefined') return Promise.reject(new Error('Kein IndexedDB'));
    opening ??= new Promise((resolve, reject) => {
        const req = indexedDB.open(DB, 1);
        req.onupgradeneeded = () => req.result.createObjectStore(STORE, { keyPath: 'id' });
        req.onsuccess = () => resolve(req.result);
        req.onerror = () => { opening = null; reject(req.error); };
    });
    return opening;
}

function run(mode, fn) {
    return open().then((db) => new Promise((resolve, reject) => {
        const tx = db.transaction(STORE, mode);
        const result = fn(tx.objectStore(STORE));
        tx.oncomplete = () => resolve(result?.result);
        tx.onerror = () => reject(tx.error);
    }));
}

export const all = () => run('readonly', (s) => s.getAll()).then((rows) => (rows ?? []).sort((a, b) => a.at.localeCompare(b.at)));
export const put = (entry) => run('readwrite', (s) => s.put(JSON.parse(JSON.stringify(entry))));
export const remove = (id) => run('readwrite', (s) => s.delete(id));
