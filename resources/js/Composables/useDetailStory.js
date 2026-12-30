/**
 * Das Teilen-Bild „Mit Details“ (Jan, 30.12.2026, Mockup „Zone3 Teilen-Bild
 * mit Details“): bis zu vier Zahlen und zwei Grafiken (Runden, Zeit je Zone,
 * Strecke, Soll/Ist-Profil, Pace-Verlauf) in vier Looks (Typfarbe, Schwarz,
 * Sticker, eigenes Foto) und drei Formaten (Story 9:16, Post 4:5, Quadrat).
 *
 * Gezeichnet im Browser wie die anderen Bilder, ohne Server und ohne Modell;
 * die Daten kommen fertig aus `detailFacts()` (useActivityDetail). „Zone3.“
 * steht immer oben rechts, der Punkt blau — abwählen lässt es sich nicht
 * (Jan: „das Zone3 logo soll immer drauf bleiben“). Die Strecke ist nur eine
 * Linie, ohne Kartenkacheln, Start und Ziel um 200 m gekürzt (`trimRoute`).
 */
import { ACCENT, BOLD, FONT, chip, loadImage, text } from '@/Composables/useStoryImage';
import { ZONE_COLORS, trimRoute } from '@/Composables/useRunStory';
import { pace as fmtPace } from '@/Composables/useFormat';

export const W = 1080;
export const FORMATS = [
    { key: 'story', label: 'Story 9:16', h: 1920 },
    { key: 'post', label: 'Post 4:5', h: 1350 },
    { key: 'square', label: 'Quadrat', h: 1080 },
];
export const LOOKS = [
    { key: 'color', label: 'Typfarbe' },
    { key: 'black', label: 'Schwarz' },
    { key: 'sticker', label: 'Sticker' },
    { key: 'photo', label: 'Eigenes Foto' },
];

const P = 72;
const GAP = 44;
// Dieselben Zonenfarben wie „Lauf teilen“ (eine Tabelle, nicht zwei).
const ZONE = Object.fromEntries(ZONE_COLORS.map((c, i) => [i + 1, c]));
const MUTED = '#A1A1B0';
const SURF2 = '#2A2A35';

export function formatHeight(key) {
    return (FORMATS.find((f) => f.key === key) ?? FORMATS[0]).h;
}

async function fonts() {
    await Promise.all([
        document.fonts?.load(`900 100px ${FONT}`),
        document.fonts?.load(`800 100px ${FONT}`),
        document.fonts?.load(`700 40px ${FONT}`),
        document.fonts?.load(`600 40px ${FONT}`),
    ].filter(Boolean)).catch(() => {});
}

function measure(ctx, value, size, weight = 800, tracking = 0) {
    ctx.font = `${weight} ${size}px ${FONT}`;
    if ('letterSpacing' in ctx) ctx.letterSpacing = `${tracking * size}px`;
    const w = ctx.measureText(String(value)).width;
    if ('letterSpacing' in ctx) ctx.letterSpacing = '0px';
    return w;
}

/** Text auf `maxW` kürzen, mit „…“. */
function clip(ctx, value, maxW, size, weight = 800, tracking = 0) {
    let s = String(value ?? '');
    if (measure(ctx, s, size, weight, tracking) <= maxW) return s;
    while (s.length > 1 && measure(ctx, `${s}…`, size, weight, tracking) > maxW) s = s.slice(0, -1);
    return `${s.trimEnd()}…`;
}

function fill(ctx, color, x, y, w, h, r) {
    ctx.fillStyle = color;
    ctx.beginPath();
    ctx.roundRect ? ctx.roundRect(x, y, w, h, Math.min(r, h / 2, w / 2)) : ctx.rect(x, y, w, h);
    ctx.fill();
}

/** „Zone3.“ — Buchstaben in `color`, der Punkt immer blau. Gibt die Breite zurück. */
function markWidth(ctx, size) {
    return measure(ctx, 'Zone3', size, 900, -0.03) + measure(ctx, '.', size, 900);
}
function mark(ctx, xRight, y, size, color) {
    const w = markWidth(ctx, size);
    const x = xRight - w;
    const t = text(ctx, 'Zone3', x, y, { size, weight: 900, color, tracking: -0.03 });
    text(ctx, '.', x + t, y, { size, weight: 900, color: ACCENT });
}

/** Titel in höchstens zwei Zeilen, so groß wie möglich (ab `start`, bis `min`). */
function titleLayout(ctx, value, maxW, start, min) {
    for (let size = start; size >= min; size -= 4) {
        const lines = wrapLines(ctx, value, maxW, size);
        if (lines.length <= 2 && lines.every((l) => measure(ctx, l, size, 900, -0.045) <= maxW)) return { size, lines };
    }
    const lines = wrapLines(ctx, value, maxW, min).slice(0, 2);
    if (lines.length === 2) lines[1] = clip(ctx, lines[1], maxW, min, 900, -0.045);
    else lines[0] = clip(ctx, lines[0], maxW, min, 900, -0.045);
    return { size: min, lines };
}
function wrapLines(ctx, value, maxW, size) {
    // Zahl und Einheit bleiben zusammen („10 min“, „3 × 10“ brechen nie auseinander).
    const glued = String(value ?? '').replace(/(\d)\s+(min|km|m|s|h|W|km\/h)(?=\s|$)/g, '$1\u00A0$2')
        .replace(/(\d)\s*×\s*(\d)/g, '$1\u00A0×\u00A0$2');
    const words = glued.split(/[ \t\n]+/).filter(Boolean);
    const out = [];
    let line = '';
    for (const word of words) {
        const next = line ? `${line} ${word}` : word;
        if (line && measure(ctx, next, size, 900, -0.045) > maxW) {
            out.push(line);
            line = word;
        } else line = next;
    }
    if (line) out.push(line);
    return out;
}

// ── Zahlen ───────────────────────────────────────────────────────────

function numberRow(ctx, items, maxW, start) {
    const gap = 56;
    for (let size = start; size >= 56; size -= 4) {
        const sub = Math.max(28, Math.round(size * 0.3));
        const widths = items.map((n) => Math.max(measure(ctx, n.value, size, 900, -0.045), measure(ctx, n.sub, sub, 700)));
        const total = widths.reduce((a, b) => a + b, 0) + gap * Math.max(0, items.length - 1);
        if (total <= maxW || size === 56) return { size, sub, widths, gap, h: size * 0.8 + 14 + sub };
    }
    return null;
}
function drawNumbers(ctx, items, x, y, layout, ink, subColor, maxW) {
    let cx = x;
    items.forEach((n, i) => {
        const base = y + layout.size * 0.8;
        text(ctx, n.value, cx, base, { size: layout.size, weight: 900, color: ink, tracking: -0.045 });
        text(ctx, clip(ctx, n.sub, Math.max(layout.widths[i], 60), layout.sub, 700), cx, base + 14 + layout.sub, { size: layout.sub, weight: 700, color: subColor });
        cx += layout.widths[i] + layout.gap;
        if (cx > x + maxW) return;
    });
}

// ── Grafiken ─────────────────────────────────────────────────────────
// Jede Grafik zeichnet sich in ein Rechteck; `min`/`nat` sagen, wie viel
// Höhe sie braucht bzw. gern hätte.

function cardHead(ctx, label, sub, x, y, w, pal) {
    text(ctx, label, x, y + 44, { size: 44, weight: 900, color: pal.cardInk });
    if (sub) {
        const sw = measure(ctx, sub, 30, 700);
        text(ctx, sub, x + w - sw, y + 42, { size: 30, weight: 700, color: pal.cardSub });
    }
    return 72;
}

function lapsGraphic(laps, pal, showPace) {
    const head = pal.card ? 72 : 0;
    const pad = pal.card ? 44 : 0;
    return {
        min: head + pad * 2 + Math.min(laps.length, 6) * 18,
        nat: head + pad * 2 + laps.length * 64,
        draw(ctx, x, y, w, h) {
            let top = y;
            let left = x;
            let width = w;
            if (pal.card) {
                fill(ctx, pal.card, x, y, w, h, 64);
                left = x + pad; width = w - pad * 2; top = y + pad;
                top += cardHead(ctx, 'Runden', `${laps.length} Runden`, left, top - 8, width, pal);
            }
            const avail = y + h - (pal.card ? pad : 0) - top;
            // Lieber alle Runden dünn als ein Teil der Runden: abgeschnitten sähe es nach weniger aus.
            const rows = avail / laps.length >= 6 ? laps : laps.slice(0, Math.max(1, Math.floor(avail / 6)));
            const rowH = Math.min(72, avail / rows.length);
            const font = Math.max(18, Math.min(36, Math.round(rowH * 0.56)));
            const labels = rowH >= 20;
            const values = labels && showPace && rows.some((r) => r.value);
            const numW = labels ? measure(ctx, String(rows.at(-1).n), font, 700) + 20 : 0;
            const valW = values ? Math.max(...rows.map((r) => measure(ctx, r.value ?? '', font, 800))) + 20 : 0;
            const barX = left + numW;
            const barW = width - numW - valW;
            rows.forEach((r, i) => {
                const cy = top + i * rowH;
                const bh = Math.max(6, Math.min(36, rowH * 0.58));
                const by = cy + (rowH - bh) / 2;
                if (labels) text(ctx, String(r.n), left, by + bh / 2 + font * 0.36, { size: font, weight: 700, color: pal.cardSub });
                fill(ctx, pal.track, barX, by, barW, bh, bh / 2);
                fill(ctx, r.zone ? ZONE[r.zone] : pal.accent, barX, by, Math.max(bh, barW * r.width), bh, bh / 2);
                if (values && r.value) {
                    const vw = measure(ctx, r.value, font, 800);
                    text(ctx, r.value, left + width - vw, by + bh / 2 + font * 0.36, { size: font, weight: 800, color: pal.cardInk });
                }
            });
        },
    };
}

function zonesGraphic(zones, pal) {
    // Auf der Typfarbe steht das Band in einer dunklen Fläche, sonst verschwindet
    // die Zone in derselben Farbe (Z2 grün auf dem grünen lockeren Lauf).
    const frame = pal.frameZones ? 14 : 0;
    return {
        min: 40 + frame * 2, nat: 64 + frame * 2, fixed: true,
        draw(ctx, x0, y0, w0, h0) {
            if (frame) fill(ctx, pal.card, x0, y0, w0, h0, (h0) / 2);
            const x = x0 + frame;
            const y = y0 + frame;
            const w = w0 - frame * 2;
            const h = h0 - frame * 2;
            const bh = Math.min(h, 64);
            const gap = 8;
            const usable = w - gap * (zones.length - 1);
            const total = zones.reduce((a, z) => a + z.pct, 0) || 1;
            ctx.save();
            ctx.beginPath();
            ctx.roundRect ? ctx.roundRect(x, y, w, bh, bh / 2) : ctx.rect(x, y, w, bh);
            ctx.clip();
            let cx = x;
            const font = Math.round(bh * 0.5);
            zones.forEach((z) => {
                const sw = usable * z.pct / total;
                ctx.fillStyle = ZONE[z.zone];
                ctx.fillRect(cx, y, sw, bh);
                const long = `Z${z.zone} · ${z.minutes} min`;
                const short = `Z${z.zone}`;
                const label = measure(ctx, long, font, 800) + 24 <= sw ? long : (measure(ctx, short, font, 800) + 16 <= sw ? short : null);
                if (label) {
                    const lw = measure(ctx, label, font, 800);
                    text(ctx, label, cx + (sw - lw) / 2, y + bh / 2 + font * 0.36, { size: font, weight: 800, color: BOLD.ink });
                }
                cx += sw + gap;
            });
            ctx.restore();
        },
    };
}

function project(coords, box) {
    const lat0 = coords.reduce((a, c) => a + c[0], 0) / coords.length;
    const k = Math.cos(lat0 * Math.PI / 180);
    const pts = coords.map(([lat, lng]) => [lng * k, -lat]);
    const xs = pts.map((p) => p[0]);
    const ys = pts.map((p) => p[1]);
    const [minX, maxX, minY, maxY] = [Math.min(...xs), Math.max(...xs), Math.min(...ys), Math.max(...ys)];
    const scale = Math.min(box.w / (maxX - minX || 1e-9), box.h / (maxY - minY || 1e-9));
    const offX = box.x + (box.w - (maxX - minX) * scale) / 2;
    const offY = box.y + (box.h - (maxY - minY) * scale) / 2;
    return pts.map(([px, py]) => [offX + (px - minX) * scale, offY + (py - minY) * scale]);
}

function routeGraphic(coords, pal) {
    const trimmed = trimRoute(coords);
    return {
        min: 220, nat: 720, route: true,
        draw(ctx, x, y, w, h) {
            let box = { x, y, w, h };
            if (pal.routeCard) {
                fill(ctx, pal.routeCard, x, y, w, h, 64);
                box = { x: x + 56, y: y + 56, w: w - 112, h: h - 112 };
            } else {
                box = { x: x + 30, y: y + 30, w: w - 60, h: h - 60 };
            }
            if (box.h < 40 || trimmed.length < 2) return;
            const pts = project(trimmed, box);
            ctx.save();
            ctx.lineCap = 'round';
            ctx.lineJoin = 'round';
            ctx.lineWidth = Math.max(8, Math.min(20, box.h / 28));
            if (pal.glow) {
                ctx.shadowColor = pal.route;
                ctx.shadowBlur = 28;
            }
            ctx.strokeStyle = pal.route;
            ctx.beginPath();
            pts.forEach(([px, py], i) => (i ? ctx.lineTo(px, py) : ctx.moveTo(px, py)));
            ctx.stroke();
            ctx.shadowBlur = 0;
            ctx.fillStyle = '#FFFFFF';
            ctx.beginPath();
            ctx.arc(pts[0][0], pts[0][1], ctx.lineWidth, 0, Math.PI * 2);
            ctx.fill();
            ctx.restore();
        },
    };
}

function bars(ctx, parts, x, y, w, h, total) {
    const sum = total || parts.reduce((t, p) => t + (Number(p.flex) || 0), 0);
    if (!sum) return;
    const gap = 6;
    let cx = x;
    parts.forEach((p) => {
        const sw = Math.max(4, (w - gap * (parts.length - 1)) * (Number(p.flex) || 0) / sum);
        const sh = Math.max(8, h * (p.height ?? 0.5));
        fill(ctx, ZONE[p.zone] ?? ZONE[2], cx, y + h - sh, sw, sh, 8);
        cx += sw + gap;
    });
}

function planGraphic(plan, pal) {
    const head = pal.card ? 72 : 0;
    const pad = pal.card ? 44 : 0;
    return {
        min: head + pad * 2 + 180, nat: head + pad * 2 + 300,
        draw(ctx, x, y, w, h) {
            let top = y, left = x, width = w;
            if (pal.card) {
                fill(ctx, pal.card, x, y, w, h, 64);
                left = x + pad; width = w - pad * 2; top = y + pad;
                top += cardHead(ctx, 'Soll und Ist', null, left, top - 8, width, pal);
            }
            const avail = y + h - (pal.card ? pad : 0) - top;
            const label = 30;
            const rowH = avail / 2;
            const barH = Math.max(16, rowH - label - 26);
            [['Geplant', plan.planned], ['Gelaufen', plan.actual]].forEach(([name, parts], i) => {
                const ry = top + i * rowH;
                text(ctx, name, left, ry + label, { size: label, weight: 700, color: pal.cardSub });
                bars(ctx, parts, left, ry + label + 14, width, barH, plan.total);
            });
        },
    };
}

function paceGraphic(series, pal, showPace) {
    const head = pal.card ? 72 : 0;
    const pad = pal.card ? 44 : 0;
    return {
        min: head + pad * 2 + 140, nat: head + pad * 2 + 260,
        draw(ctx, x, y, w, h) {
            let top = y, left = x, width = w;
            if (pal.card) {
                fill(ctx, pal.card, x, y, w, h, 64);
                left = x + pad; width = w - pad * 2; top = y + pad;
                top += cardHead(ctx, 'Pace-Verlauf', null, left, top - 8, width, pal);
            }
            const bottom = y + h - (pal.card ? pad : 0);
            // Glätten (20 Punkte) und auf höchstens 240 Punkte ausdünnen.
            const vals = series.map((v, i) => {
                let s = 0, n = 0;
                for (let k = Math.max(0, i - 10); k <= Math.min(series.length - 1, i + 10); k++) if (series[k] != null) { s += series[k]; n++; }
                return series[i] == null || !n ? null : s / n;
            });
            const step = Math.max(1, Math.ceil(vals.length / 240));
            const pts = [];
            for (let i = 0; i < vals.length; i += step) pts.push([i, vals[i]]);
            const known = pts.filter((p) => p[1] != null).map((p) => p[1]);
            if (known.length < 2) return;
            const lo = Math.min(...known);
            const hi = Math.max(...known);
            const span = hi - lo || 1;
            const labelW = showPace ? measure(ctx, fmtPace(hi) ?? '', 28, 700) + 18 : 0;
            const gx = left + labelW;
            const gw = width - labelW;
            const gy = top + 10;
            const gh = Math.max(20, bottom - gy - 10);
            const px = (i) => gx + gw * i / (vals.length - 1 || 1);
            const py = (v) => gy + gh * (v - lo) / span; // schneller = oben
            if (showPace) {
                text(ctx, fmtPace(lo) ?? '', left, gy + 22, { size: 28, weight: 700, color: pal.cardSub });
                text(ctx, fmtPace(hi) ?? '', left, gy + gh, { size: 28, weight: 700, color: pal.cardSub });
            }
            ctx.save();
            ctx.strokeStyle = pal.line;
            ctx.lineWidth = 10;
            ctx.lineJoin = 'round';
            ctx.lineCap = 'round';
            ctx.beginPath();
            let open = false;
            pts.forEach(([i, v]) => {
                if (v == null) { open = false; return; }
                if (!open) { ctx.moveTo(px(i), py(v)); open = true; } else ctx.lineTo(px(i), py(v));
            });
            ctx.stroke();
            ctx.restore();
        },
    };
}

/** Die Höhen verteilen: gern `nat`, mindestens `min`, sonst anteilig kleiner. */
function allocate(items, avail) {
    const nat = items.reduce((a, g) => a + g.nat, 0);
    if (nat <= avail) return items.map((g) => g.nat);
    const min = items.reduce((a, g) => a + g.min, 0);
    if (min <= avail) {
        const f = (avail - min) / (nat - min || 1);
        return items.map((g) => g.min + (g.nat - g.min) * f);
    }
    return items.map((g) => g.min * Math.max(0, avail) / min);
}

function cover(ctx, img, w, h) {
    const scale = Math.max(w / img.width, h / img.height);
    const iw = img.width * scale;
    const ih = img.height * scale;
    ctx.drawImage(img, (w - iw) / 2, (h - ih) / 2, iw, ih);
}

function scoreTone(n) {
    return n >= 80 ? BOLD.lime : (n >= 60 ? BOLD.yellow : BOLD.red);
}

/**
 * @param {object} facts   aus `detailFacts()`
 * @param {{numbers: string[], graphics: string[], look: string, format: string, showPace: boolean, photo?: string|null}} opts
 * @returns {Promise<Blob>}
 */
export async function drawDetailStory(facts, { numbers = [], graphics = [], look = 'color', format = 'story', showPace = true, photo = null } = {}) {
    await fonts();
    const H = formatHeight(format);
    const c = document.createElement('canvas');
    c.width = W;
    c.height = H;
    const ctx = c.getContext('2d');
    ctx.textBaseline = 'alphabetic';

    const ink = look === 'color' ? facts.ink : '#FFFFFF';
    const sub = look === 'color' ? (facts.ink === '#FFFFFF' ? 'rgba(255,255,255,0.75)' : 'rgba(11,11,18,0.7)') : (look === 'black' ? MUTED : 'rgba(255,255,255,0.85)');
    const pal = {
        color: { card: BOLD.ink, cardInk: '#FFFFFF', cardSub: MUTED, track: SURF2, accent: facts.color === '#2A2A35' ? '#FFFFFF' : facts.color, route: facts.ink, routeCard: null, glow: false, line: facts.color === '#2A2A35' ? '#FFFFFF' : facts.color },
        black: { card: BOLD.card, cardInk: '#FFFFFF', cardSub: MUTED, track: SURF2, accent: facts.color, route: facts.color, routeCard: null, glow: true, line: facts.color },
        sticker: { card: null, cardInk: '#FFFFFF', cardSub: '#FFFFFF', track: 'rgba(255,255,255,0.22)', accent: '#FFFFFF', route: facts.color, routeCard: null, glow: true, line: '#FFFFFF' },
        photo: { card: null, cardInk: '#FFFFFF', cardSub: 'rgba(255,255,255,0.85)', track: 'rgba(255,255,255,0.22)', accent: facts.color, route: facts.color, routeCard: null, glow: true, line: '#FFFFFF' },
    }[look] ?? {};
    if (look === 'color') { pal.routeCard = 'rgba(11,11,18,0.12)'; pal.frameZones = true; }

    // Hintergrund
    if (look === 'color') {
        ctx.fillStyle = facts.color;
        ctx.fillRect(0, 0, W, H);
    } else if (look === 'black') {
        ctx.fillStyle = BOLD.night;
        ctx.fillRect(0, 0, W, H);
    } else if (look === 'photo') {
        ctx.fillStyle = '#14201A';
        ctx.fillRect(0, 0, W, H);
        const src = photo || facts.photo;
        if (src) {
            try { cover(ctx, await loadImage(src), W, H); } catch { /* ohne Foto weiter */ }
        }
        const shade = ctx.createLinearGradient(0, 0, 0, H);
        shade.addColorStop(0, 'rgba(0,0,0,0.35)');
        shade.addColorStop(0.18, 'rgba(0,0,0,0)');
        shade.addColorStop(0.35, 'rgba(0,0,0,0)');
        shade.addColorStop(1, 'rgba(0,0,0,0.82)');
        ctx.fillStyle = shade;
        ctx.fillRect(0, 0, W, H);
    }
    if (look === 'sticker') {
        ctx.shadowColor = 'rgba(0,0,0,0.35)';
        ctx.shadowBlur = 24;
        ctx.shadowOffsetY = 4;
    }

    // Kopf: Marke der Einheit links, „Zone3.“ rechts — immer.
    const markSize = 52;
    const headY = 112;
    const mw = markWidth(ctx, markSize);
    if (look !== 'sticker') {
        const eyebrow = clip(ctx, facts.eyebrow.toUpperCase(), W - 2 * P - mw - 64 - 32, 32, 800, 0.06);
        const chipFill = look === 'color' ? (facts.ink === '#FFFFFF' ? 'rgba(255,255,255,0.18)' : 'rgba(11,11,18,0.14)') : facts.color;
        const chipInk = look === 'color' ? facts.ink : (facts.color === '#2A2A35' ? '#FFFFFF' : BOLD.ink);
        chip(ctx, eyebrow, P, headY, { size: 32, fill: chipFill, color: chipInk, tracking: 0.06 });
    }
    if (look !== 'sticker') mark(ctx, W - P, headY + 6, markSize, ink);

    const inner = W - 2 * P;
    const nums = numbers.map((k) => facts.numbers[k] ? { key: k, ...facts.numbers[k] } : null).filter(Boolean)
        .filter((n) => showPace || !n.tempo);
    const score = look === 'photo' ? nums.find((n) => n.key === 'score') : null;
    const rowNums = score ? nums.filter((n) => n.key !== 'score') : nums;

    const graphicsOf = (keys) => keys.map((k) => {
        const g = facts.graphics[k];
        if (!g) return null;
        if (k === 'laps') return lapsGraphic(g, pal, showPace);
        if (k === 'zones') return zonesGraphic(g, pal);
        if (k === 'route') return routeGraphic(g, pal);
        if (k === 'plan') return planGraphic(g, pal);
        if (k === 'pace') return paceGraphic(g, pal, showPace);
        return null;
    }).filter(Boolean);

    // ── Schwarz: Strecke groß in der Mitte, Zahlen als Liste ─────────
    if (look === 'black') {
        const routeKey = graphics.includes('route') ? 'route' : null;
        const rest = graphicsOf(graphics.filter((k) => k !== 'route'));
        const t = titleLayout(ctx, facts.title, inner, 96, 64);
        const titleH = t.lines.length * t.size * 1.02;
        // Zahlenliste: 72 px je Zeile, enger, wenn die Grafiken sonst nicht passen (Quadrat).
        const needMin = rest.reduce((a, g) => a + g.min, 0) + rest.length * GAP + (graphics.includes('route') ? 160 + GAP : 0);
        const room = H - P - (headY + 64) - titleH - 40 - needMin;
        const listRow = nums.length ? Math.max(52, Math.min(72, room / nums.length)) : 72;
        const listFont = Math.round(listRow * 0.61);
        const listH = nums.length * listRow;
        const restGaps = rest.length * GAP;
        const bottom = H - P;
        const fixedBottom = titleH + (nums.length ? 40 + listH : 0);
        const topY = headY + 64;
        const avail = bottom - topY - fixedBottom - restGaps - (routeKey ? GAP : 0);
        // Die Strecke nimmt, was übrig bleibt; die andere Grafik bekommt ihre Höhe zuerst.
        const restH = allocate(rest, routeKey ? Math.max(0, avail - 260) : avail);
        const routeH = routeKey ? Math.max(0, avail - restH.reduce((a, b) => a + b, 0)) : 0;
        let y = topY;
        if (routeKey && routeH >= 160) {
            routeGraphic(facts.graphics.route, pal).draw(ctx, P, y, inner, routeH);
            y += routeH + GAP;
        } else if (!routeKey) {
            y = topY + 24;
        }
        t.lines.forEach((line, i) => text(ctx, line, P, y + t.size * 0.82 + i * t.size * 1.02, { size: t.size, weight: 900, color: '#FFFFFF', tracking: -0.045 }));
        y += titleH + 40;
        nums.forEach((n, i) => {
            const base = y + i * listRow + listFont;
            const value = n.listValue ?? (n.unit ? `${n.value} ${n.unit}` : n.value);
            const vw = measure(ctx, value, listFont, 800);
            const lw = text(ctx, n.label, P, base, { size: listFont, weight: 600, color: MUTED });
            text(ctx, value, W - P - vw, base, { size: listFont, weight: 800, color: '#FFFFFF' });
            ctx.save();
            ctx.strokeStyle = '#3A3A48';
            ctx.lineWidth = 6;
            ctx.setLineDash([2, 12]);
            ctx.lineCap = 'round';
            ctx.beginPath();
            ctx.moveTo(P + lw + 24, base - 10);
            ctx.lineTo(W - P - vw - 24, base - 10);
            ctx.stroke();
            ctx.restore();
        });
        y += listH;
        // Ohne Strecke stehen die Grafiken unten, wie bei der Typfarbe.
        if (!routeKey && rest.length) {
            y = Math.max(y, bottom - restH.reduce((a, b) => a + b, 0) - rest.length * GAP);
        }
        rest.forEach((g, i) => {
            y += GAP;
            g.draw(ctx, P, y, inner, restH[i]);
            y += restH[i];
        });
        return new Promise((resolve) => c.toBlob(resolve, 'image/png'));
    }

    // ── Typfarbe, Sticker, Foto: Titel, Zahlen, Grafiken untereinander ─
    const t = look === 'sticker'
        ? titleLayout(ctx, facts.title, inner - mw - 40, 72, 48)
        : titleLayout(ctx, facts.title, inner, look === 'photo' ? 100 : 112, 64);
    const titleH = t.lines.length * t.size * 1.02;
    const scoreH = score ? 76 : 0;
    const row = rowNums.length ? numberRow(ctx, rowNums, inner, look === 'sticker' ? 104 : 120) : null;
    const gs = graphicsOf(graphics);
    const headBlock = look === 'sticker' ? 0 : headY + 56;
    const content = titleH + scoreH + (row ? 48 + row.h : 0);
    const avail = H - P - (look === 'sticker' ? P : headBlock + 48) - content - gs.length * GAP;
    const hs = allocate(gs, avail);
    const total = content + hs.reduce((a, b) => a + b, 0) + gs.length * GAP;

    let y;
    if (look === 'photo') y = H - P - total;
    else if (look === 'sticker') y = Math.max(P + 40, (H - total) / 2);
    else y = headBlock + 48;

    // Sticker: Titel und „Zone3.“ in einer Zeile.
    if (look === 'sticker') mark(ctx, W - P, y + t.size * 0.82, markSize, '#FFFFFF');
    t.lines.forEach((line, i) => text(ctx, line, P, y + t.size * 0.82 + i * t.size * 1.02, { size: t.size, weight: 900, color: ink, tracking: -0.045 }));
    y += titleH;
    if (score) {
        y += 20;
        chip(ctx, `Soll/Ist ${score.value}`, P, y + 36, { size: 34, fill: scoreTone(Number(score.value)), color: BOLD.ink, weight: 900, tracking: 0 });
        y += 56;
    }
    if (row) {
        y += 48;
        drawNumbers(ctx, rowNums, P, y, row, ink, sub, inner);
        y += row.h;
    }
    // Typfarbe: bleibt Platz, stehen die Grafiken unten (Kopf oben, Grafik unten).
    if (look === 'color' && gs.length) {
        const gTotal = hs.reduce((a, b) => a + b, 0) + gs.length * GAP;
        y = Math.max(y, H - P - gTotal);
    }
    gs.forEach((g, i) => {
        y += GAP;
        g.draw(ctx, P, y, inner, hs[i]);
        y += hs[i];
    });

    return new Promise((resolve) => c.toBlob(resolve, 'image/png'));
}
