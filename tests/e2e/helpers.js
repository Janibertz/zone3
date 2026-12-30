// Gemeinsames für die Browser-Tests.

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
