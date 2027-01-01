import { router } from '@inertiajs/vue3';

/**
 * Blätter stehen im Verlauf (Navigation, Teil 1, nur mit Vorschau).
 *
 * Vorher verließ Zurückwischen am iPhone (und die Zurück-Taste unter
 * Android) bei offenem Blatt die ganze Seite. Jetzt legt ein Blatt beim
 * Öffnen einen Eintrag in den Verlauf, und Zurück schließt nur das Blatt:
 *
 *  - Öffnen: `pushState` mit derselben Adresse. Inertia sieht davon nichts.
 *  - Zurück bei offenem Blatt: das `popstate` wird hier abgefangen (vor
 *    Inertia, darum beim Start vor `createInertiaApp` angemeldet) und
 *    schließt das oberste Blatt. Verschachtelte Blätter schließen einzeln.
 *  - Schließen per Knopf, Wischen oder Esc: der Eintrag wird mit
 *    `history.back()` wieder weggenommen; dieses `popstate` wird nur
 *    geschluckt.
 *  - Jeder Besuch bei offenem Blatt (Link im Blatt, „Zur Aktivität“, ein
 *    Formular) ersetzt den Blatt-Eintrag statt einen weiteren anzuhängen.
 *    Führt er auf eine andere Seite, führt Zurück dort zur Seite davor und
 *    nicht auf einen Geister-Eintrag; bleibt er auf derselben Seite, bleibt
 *    das Blatt im Verlauf.
 *  - Schließt ein Blatt, während so ein Besuch noch läuft (ein Weg schließt
 *    das Blatt und geht im selben Zug auf eine andere Seite), wird der
 *    Blatt-Eintrag erst danach weggenommen, und nur, wenn die Seite dieselbe
 *    geblieben ist. Sonst nähme das Zurück den Eintrag der Seite darunter,
 *    und der ersetzende Besuch überschriebe genau diese Seite im Verlauf.
 */

const stack = [];
const deferred = [];
// Blätter, die zugingen, während ein ersetzender Besuch noch lief: ihr
// Eintrag steht noch im Verlauf und wird erst nach dem Besuch weggenommen.
const closing = [];
// Besuche, die einen Blatt-Eintrag ersetzen und noch laufen.
const replacing = new Set();
let visitSeq = 0;
let ignorePops = 0;
let started = false;
let seq = 0;
// Der letzte Stand, den Inertia in den Blatt-Eintrag geschrieben hat
// (Formular im Blatt, Nachladen). Nach dem Zurück steht wieder der Eintrag
// von vor dem Öffnen oben, mit den Daten von damals; er bekommt diesen
// Stand, sonst zeigte ein späteres Zurück auf diese Seite den alten.
let sheetState = null;

function refreshEntry() {
    const latest = sheetState;
    sheetState = null;
    if (!latest?.page) return;
    const current = window.history.state;
    if (!current?.page || current.page.url !== latest.page.url) return;
    if (current.page === latest.page) return;
    // Nur die Seite, nicht die Scrollstände: unter dem Blatt steht der Körper fest.
    nativeReplace({ ...current, page: latest.page }, '', window.location.href);
}

let nativeReplace = null;

export function startSheetHistory() {
    if (started || typeof window === 'undefined') return;
    started = true;

    nativeReplace = window.history.replaceState.bind(window.history);
    window.history.replaceState = (state, title, url) => {
        if (stack.length && state?.page) sheetState = state;
        return nativeReplace(state, title, url);
    };

    window.addEventListener('popstate', (event) => {
        if (ignorePops > 0) {
            ignorePops--;
            event.stopImmediatePropagation();
            if (ignorePops === 0) {
                refreshEntry();
                flushDeferred();
            }
            return;
        }
        if (stack.length) {
            event.stopImmediatePropagation();
            const top = stack.pop();
            refreshEntry();
            top.close();
            return;
        }
    }, true);

    // Ein Besuch bei offenem Blatt nimmt den Platz des Blatt-Eintrags ein
    // (auch ein Formular, das danach auf eine andere Seite führt).
    router.on('before', (event) => {
        const visit = event.detail.visit;
        if (visit.prefetch || (!stack.length && !closing.length)) return;
        visit.replace = true;
        visit.zone3SheetVisit = ++visitSeq;
        replacing.add(visit.zone3SheetVisit);
    });

    // Der ersetzende Besuch ist vorbei (geschafft, Fehler oder abgebrochen):
    // jetzt erst die Einträge der inzwischen geschlossenen Blätter wegnehmen,
    // und nur, wenn die Seite noch dieselbe ist.
    router.on('finish', (event) => {
        const id = event.detail.visit?.zone3SheetVisit;
        if (!id || !replacing.delete(id) || replacing.size) return;
        const here = closing.filter((s) => s.path === window.location.pathname);
        closing.length = 0;
        if (!here.length) return;
        ignorePops += here.length;
        window.history.go(-here.length);
    });

    // Steht danach eine andere Seite da, gehören die Blätter nicht mehr
    // in den Verlauf: ihre Einträge sind schon die neue Seite.
    // („success“, weil Inertia bei einem ersetzenden Besuch kein „navigate“
    // meldet.)
    router.on('success', () => {
        for (let i = stack.length - 1; i >= 0; i--) {
            if (stack[i].path !== window.location.pathname) stack.splice(i, 1);
        }
    });
}

/**
 * Ein Blatt öffnet sich. Gibt die Kennung zurück, mit der es sich später
 * wieder abmeldet. `close` schließt es, wenn Zurück gedrückt wird.
 */
export function openSheet(close) {
    if (!started || typeof window === 'undefined') return null;
    const token = ++seq;
    stack.push({ token, close, path: window.location.pathname });
    // Läuft gerade noch ein Zurück vom vorigen Blatt, erst danach eintragen,
    // sonst nähme dieses Zurück den neuen Eintrag weg.
    if (ignorePops > 0) deferred.push(token);
    else push(token);

    return token;
}

function push(token) {
    sheetState = null;
    window.history.pushState({ ...(window.history.state ?? {}), zone3Sheet: token }, '', window.location.href);
}

function flushDeferred() {
    while (deferred.length) {
        const token = deferred.shift();
        if (stack.some((s) => s.token === token)) push(token);
    }
}

/** Das Blatt ist zu (Knopf, Wischen, Esc, oder die Seite hat es zugemacht). */
export function closeSheet(token) {
    if (token == null) return;
    const i = stack.findIndex((s) => s.token === token);
    if (i === -1) return; // schon über Zurück geschlossen
    const waiting = deferred.indexOf(token);
    if (waiting !== -1) {
        // Noch gar nicht im Verlauf.
        deferred.splice(waiting, 1);
        stack.splice(i, 1);
        return;
    }
    if (stack[i].path !== window.location.pathname) {
        // Die Seite ist schon eine andere: nichts zurücknehmen.
        stack.splice(i, 1);
        return;
    }
    if (replacing.size) {
        // Ein Besuch ersetzt gerade den Blatt-Eintrag. Jetzt zurückzugehen
        // hieße, er überschriebe den Eintrag der Seite darunter. Erst nach
        // dem Besuch entscheiden (`finish`).
        const above = stack.splice(i);
        closing.push(...above);
        above.slice(1).reverse().forEach((s) => s.close());
        return;
    }
    // Nur das oberste Blatt kann seinen Eintrag sauber wegnehmen. Schließt
    // ein unteres zuerst, nehmen wir so viele Einträge weg, wie darüber
    // liegen — die oberen schließen mit.
    const above = stack.splice(i);
    ignorePops += above.length;
    window.history.go(-above.length);
    above.slice(1).reverse().forEach((s) => s.close());
}

/** Nur für Tests: wie viele Blätter im Verlauf stehen. */
export function openSheetCount() {
    return stack.length;
}
