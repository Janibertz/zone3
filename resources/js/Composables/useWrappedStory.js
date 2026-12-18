/**
 * Das Story-Bild des Rückblicks (1080 × 1920): dieselben Höhenlinien wie
 * auf der Seite, darauf die Karte der letzten Folie. Im Browser gezeichnet,
 * kein Server, kein Modell. Teilen über `shareStory()`.
 */
import { SCENES, drawContours } from '@/Composables/useContours';
import { FONT, H, W, text } from '@/Composables/useStoryImage';

const COLORS = ['#0A84FF', '#FF375F', '#BF5AF2', '#30D158'];

function roundRect(ctx, x, y, w, h, r) {
    ctx.beginPath();
    ctx.moveTo(x + r, y);
    ctx.arcTo(x + w, y, x + w, y + h, r);
    ctx.arcTo(x + w, y + h, x, y + h, r);
    ctx.arcTo(x, y + h, x, y, r);
    ctx.arcTo(x, y, x + w, y, r);
    ctx.closePath();
}

/** Text auf eine Breite bringen: erst kleiner, dann zwei Zeilen. */
function fitted(ctx, value, maxWidth, size, weight) {
    let s = size;
    ctx.font = `${weight} ${s}px ${FONT}`;
    while (ctx.measureText(value).width > maxWidth && s > size * 0.6) {
        s -= 2;
        ctx.font = `${weight} ${s}px ${FONT}`;
    }
    return s;
}

/**
 * @param {{ name: string, label: string, cells: Array<{ value: string, label: string }> }} d
 * @returns {Promise<Blob>}
 */
export async function drawWrappedStory(d) {
    await Promise.all([
        document.fonts?.load(`900 100px ${FONT}`),
        document.fonts?.load(`700 40px ${FONT}`),
    ].filter(Boolean)).catch(() => {});

    const canvas = document.createElement('canvas');
    canvas.width = W;
    canvas.height = H;
    const ctx = canvas.getContext('2d');

    drawContours(ctx, W, H, SCENES.globe.map((b) => b.slice()), 2.2, { grid: 60, lineWidth: 3.2 });

    // Oben: Jahr groß, schillernd.
    const grad = ctx.createLinearGradient(80, 0, 1000, 0);
    ['#0A84FF', '#BF5AF2', '#FF375F', '#30D158'].forEach((c, i) => grad.addColorStop(i / 3, c));
    ctx.font = `900 ${fitted(ctx, d.big, 920, 260, 900)}px ${FONT}`;
    ctx.fillStyle = grad;
    if ('letterSpacing' in ctx) ctx.letterSpacing = '-14px';
    ctx.fillText(d.big, 80, 520);
    if ('letterSpacing' in ctx) ctx.letterSpacing = '0px';

    // Die Karte mit schillerndem Rand.
    const x = 70;
    const y = 900;
    const w = W - 140;
    const h = 860;
    const border = typeof ctx.createConicGradient === 'function'
        ? ctx.createConicGradient(0.8, x + w / 2, y + h / 2)
        : ctx.createLinearGradient(x, y, x + w, y + h);
    ['#0A84FF', '#BF5AF2', '#FF375F', '#30D158', '#0A84FF'].forEach((c, i) => border.addColorStop(i / 4, c));
    roundRect(ctx, x, y, w, h, 64);
    ctx.fillStyle = border;
    ctx.fill();
    roundRect(ctx, x + 7, y + 7, w - 14, h - 14, 58);
    ctx.fillStyle = '#0c0c0f';
    ctx.fill();

    const px = x + 60;
    const zw = text(ctx, 'Zone3', px, y + 120, { size: 52, weight: 800, tracking: -0.02 });
    text(ctx, '.', px + zw, y + 120, { size: 52, weight: 800, color: '#0A84FF' });
    text(ctx, `${d.name} · Rückblick ${d.label}`, px, y + 200, { size: 36, weight: 700, color: 'rgba(255,255,255,.7)' });

    const colW = (w - 120) / 2;
    d.cells.slice(0, 4).forEach((c, i) => {
        const cx = px + (i % 2) * colW;
        const cy = y + 360 + Math.floor(i / 2) * 260;
        const size = fitted(ctx, c.value, colW - 30, 92, 900);
        text(ctx, c.value, cx, cy, { size, weight: 900, tracking: -0.05 });
        text(ctx, c.label, cx, cy + 62, { size: 34, weight: 700, color: COLORS[i] });
    });

    text(ctx, 'zone3.run', px, H - 90, { size: 36, weight: 700, color: 'rgba(255,255,255,.6)' });

    return new Promise((resolve) => canvas.toBlob(resolve, 'image/png'));
}
