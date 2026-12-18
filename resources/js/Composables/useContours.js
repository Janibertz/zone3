/**
 * Die schillernden Höhenlinien des Rückblicks (seit 18.12.2026, Prototyp
 * „Zone3 Rückblick 2026“, von Jan abgenommen).
 *
 * Fünf Hügel je Szene ergeben ein Feld; Marching Squares zieht daraus
 * 14 Höhenlinien in den Farben des Systems. Die Hügel wandern langsam zur
 * Szene der nächsten Folie, pulsieren im Takt einer Laufkadenz (1,4 Hz) und
 * schwellen beim Folienwechsel kurz an. Eine Stelle für die Seite und das
 * Story-Bild zum Teilen.
 */

// [x, y, Radius, Gewicht] je Hügel, x/y als Anteil der Breite.
export const SCENES = {
    globe:   [[.5, .36, .34, 1.1], [.5, .36, .16, .5], [.3, .2, .1, .3], [.72, .55, .1, .3], [.5, .8, .1, 0]],
    ripple:  [[.25, .3, .3, 1], [.75, .22, .18, .5], [.5, .5, .12, .2], [.6, .75, .1, 0], [.2, .7, .1, 0]],
    three:   [[.2, .25, .2, .8], [.55, .18, .2, .8], [.85, .32, .2, .8], [.5, .7, .1, 0], [.5, .9, .1, 0]],
    fill:    [[.5, .25, .45, 1.2], [.2, .15, .2, .4], [.85, .35, .2, .4], [.5, .55, .2, .3], [.5, .9, .1, 0]],
    islands: [[.22, .2, .17, .9], [.72, .16, .2, .9], [.4, .38, .14, .7], [.85, .45, .12, .6], [.5, .9, .1, 0]],
    top:     [[.5, .2, .4, .7], [.2, .1, .15, .3], [.8, .12, .15, .3], [.5, .6, .15, .2], [.5, .9, .1, 0]],
    low:     [[.5, .12, .3, .8], [.15, .05, .2, .4], [.9, .1, .2, .4], [.5, .95, .25, .5], [.5, .6, .1, 0]],
    soft:    [[.5, .15, .2, .3], [.2, .3, .2, .2], [.8, .3, .2, .2], [.5, .5, .1, 0], [.5, .9, .1, 0]],
    book:    [[.5, .28, .3, .9], [.3, .15, .15, .3], [.7, .15, .15, .3], [.5, .8, .15, .2], [.5, .9, .1, 0]],
    rise:    [[.85, .15, .3, 1], [.6, .3, .2, .5], [.3, .45, .15, .3], [.1, .6, .1, .2], [.5, .9, .1, 0]],
    ring:    [[.22, .32, .32, 1], [.22, .32, .14, .4], [.8, .15, .15, .3], [.7, .7, .1, .1], [.5, .9, .1, 0]],
};

export const PALETTE = ['#0A84FF', '#5E5CE6', '#BF5AF2', '#FF375F', '#FF9F0A', '#30D158', '#64D2FF'];

const LEVELS = 14;

function field(blobs, t, w, h, cols, rows, burst) {
    const asp = h / w;
    const v = new Float32Array((cols + 1) * (rows + 1));
    const beat = Math.pow(Math.max(0, Math.sin(t * Math.PI * 2 * 1.4)), 10) * 0.08;
    for (let j = 0; j <= rows; j++) {
        for (let i = 0; i <= cols; i++) {
            const x = i / cols;
            const y = (j / rows) * asp;
            let s = 0;
            for (let k = 0; k < blobs.length; k++) {
                const b = blobs[k];
                if (b[3] < 0.01) continue;
                const bx = b[0] + Math.sin(t * 0.35 + k * 1.7) * 0.035;
                const by = (b[1] + Math.cos(t * 0.28 + k) * 0.03) * asp;
                const dx = x - bx;
                const dy = y - by;
                const r = b[2] * (1 + beat + burst * 0.4);
                s += b[3] * (1 + beat * 2) * Math.exp(-(dx * dx + dy * dy) / (r * r));
            }
            v[j * (cols + 1) + i] = s;
        }
    }
    return v;
}

/**
 * Zeichnet schwarzen Grund und die Linien auf `ctx` (w × h Pixel).
 * `blobs` sind die aktuellen Hügel, `t` die Zeit in Sekunden.
 */
export function drawContours(ctx, w, h, blobs, t, { burst = 0, dim = 1, grid = 46, lineWidth = null } = {}) {
    const cols = grid;
    const rows = Math.max(1, Math.round((grid * h) / w));
    const v = field(blobs, t, w, h, cols, rows, burst);
    const cw = w / cols;
    const ch = h / rows;

    ctx.globalCompositeOperation = 'source-over';
    ctx.globalAlpha = 1;
    ctx.fillStyle = '#000';
    ctx.fillRect(0, 0, w, h);
    ctx.globalCompositeOperation = 'lighter';
    ctx.lineWidth = lineWidth ?? Math.max(1.2, w / 300);

    for (let l = 0; l < LEVELS; l++) {
        const iso = 0.08 + l * 0.075;
        ctx.beginPath();
        for (let j = 0; j < rows; j++) {
            for (let i = 0; i < cols; i++) {
                const a = v[j * (cols + 1) + i];
                const b = v[j * (cols + 1) + i + 1];
                const c = v[(j + 1) * (cols + 1) + i + 1];
                const d = v[(j + 1) * (cols + 1) + i];
                const n = (a > iso) | ((b > iso) << 1) | ((c > iso) << 2) | ((d > iso) << 3);
                if (n === 0 || n === 15) continue;
                const x = i * cw;
                const y = j * ch;
                const e = (p, q) => (iso - p) / (q - p);
                const P = [];
                if ((a > iso) !== (b > iso)) P.push([x + e(a, b) * cw, y]);
                if ((b > iso) !== (c > iso)) P.push([x + cw, y + e(b, c) * ch]);
                if ((d > iso) !== (c > iso)) P.push([x + e(d, c) * cw, y + ch]);
                if ((a > iso) !== (d > iso)) P.push([x, y + e(a, d) * ch]);
                ctx.moveTo(P[0][0], P[0][1]);
                ctx.lineTo(P[1][0], P[1][1]);
                if (P.length === 4) {
                    ctx.moveTo(P[2][0], P[2][1]);
                    ctx.lineTo(P[3][0], P[3][1]);
                }
            }
        }
        ctx.strokeStyle = PALETTE[(l + Math.floor(t * 0.6)) % PALETTE.length];
        ctx.globalAlpha = (0.25 + 0.55 * (l / LEVELS)) * dim;
        ctx.stroke();
    }
    ctx.globalAlpha = 1;
    ctx.globalCompositeOperation = 'source-over';
}
