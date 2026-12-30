// Gemeinsames für die Browser-Tests.

/**
 * Läuft die Suite im Zustand „nach dem großen Update“? Dann hat
 * `tests/e2e/setup.sh` (mit `E2E_BIG_UPDATE=1`, `npm run e2e:nach-update`) den
 * Zeitpunkt in `BigUpdate` in die Vergangenheit gesetzt: mutiges Design
 * (`auth.bold`) und Punkte (`auth.points`) gelten für jedes Konto und für
 * Gäste. `auth.setup.js` prüft, dass Variable und Datenbank dasselbe sagen.
 */
export const BIG_UPDATE = process.env.E2E_BIG_UPDATE === '1';

/** `auth.bold` der gerade geladenen Inertia-Seite. */
export async function boldOf(page) {
    return page.evaluate(() => {
        const raw = document.getElementById('app')?.dataset.page;
        return raw ? JSON.parse(raw).props?.auth?.bold === true : false;
    });
}

/**
 * Räumt die Karte „Punkte für deine Einheit“ weg, sobald sie einem Tipp oder
 * einer Prüfung im Weg liegt. Sie kommt auf Heute einmal je erledigter Einheit
 * für Konten mit Punkten: vor dem großen Update nur mit Vorschau, danach für
 * jedes, also auch für das Testkonto (und nach der Fahrt in ride.spec noch
 * einmal). Was die Karte zeigt, prüft points.spec.
 */
export async function dismissPointsMoment(page) {
    await page.addLocatorHandler(page.locator('[data-points-moment]'), async (card) => {
        await card.locator('[data-points-close]').click();
    });
}

/**
 * Zahl und Einheit, die getrennt umbrechen („3 × 10“ / „min“): jede Stelle
 * im sichtbaren Text unter `scope`, deren Zeichen auf mehr als einer Zeile
 * stehen. Geschützte Leerzeichen zählen wie gewöhnliche.
 */
export async function splitUnits(scope) {
    return scope.evaluate((root) => {
        const found = [];
        const walker = document.createTreeWalker(root, NodeFilter.SHOW_TEXT);
        for (let node = walker.nextNode(); node; node = walker.nextNode()) {
            if (!node.parentElement || node.parentElement.getClientRects().length === 0) continue;
            for (const m of node.textContent.matchAll(/\d[\d,.]*(?:\s×\s\d+)?\s(?:min|km)(?![\p{L}\d])/gu)) {
                const range = document.createRange();
                range.setStart(node, m.index);
                range.setEnd(node, m.index + m[0].length);
                const tops = new Set([...range.getClientRects()].map((r) => Math.round(r.top)));
                if (tops.size > 1) found.push(m[0]);
            }
        }
        return found;
    });
}
