/**
 * Story-Bilder rund um Einheiten (Jan, 14.12.2026, Mockups „Zone3 Einheiten
 * teilen“, „baue alles“). Gezeichnet im Browser wie `useStoryImage` und
 * `useRunStory` — kein Server, kein Modell, ein eigenes Foto verlässt das
 * Gerät nicht.
 *
 *   drawPlannedStory   die geplante Einheit (Foto, Dunkel, Hell)
 *   drawPlanVsActual   nach dem Lauf: Plan gegen Gelaufen mit Wert
 *   drawWeekStory      die Woche als Rückblick oder Vorschau (Ideen A, B)
 *   drawCrewStory      das Wochenziel der Crew (Idee C)
 *   drawSessionBanner  der Kopf der Einheit-Details als Bild (Jan, 22.12.2026)
 */
import { W, H, ACCENT, FONT, loadImage, cover, text, BOLD, chip } from '@/Composables/useStoryImage';
import { sessionType, stepProfile } from '@/Composables/useSessionTypes';
import { heroPhoto } from '@/Composables/useMomentPhotos';
import { fmtNum } from '@/Composables/useFormat';
import { heroParts } from '@/Composables/useSessionHero';

export const STYLES = [
    { key: 'photo', label: 'Foto' },
    { key: 'dark',  label: 'Dunkel' },
    { key: 'light', label: 'Hell' },
];

const ZONE_COLORS = { 1: '#8E8E93', 2: '#34C759', 3: '#0A84FF', 4: '#FF9F0A', 5: '#FF3B30' };
const ACCENT_HEX  = { success: '#30D158', warn: '#FF9F0A', danger: '#FF453A', info: '#0A84FF', accent: '#2997ff', neutral: '#98989D' };
const NEUTRAL_HEX = sessionType('rest').hex;
const DAYS = ['SONNTAG', 'MONTAG', 'DIENSTAG', 'MITTWOCH', 'DONNERSTAG', 'FREITAG', 'SAMSTAG'];

async function fonts() {
    await Promise.all([
        document.fonts?.load(`800 100px ${FONT}`),
        document.fonts?.load(`700 40px ${FONT}`),
        document.fonts?.load(`500 40px ${FONT}`),
    ].filter(Boolean)).catch(() => {});
}

/** Waagrechter Ausschnitt aus `object-position` („center 35%“, „42% 60%“) als 0–1. */
function focusOf(pos = '') {
    const x = String(pos).trim().split(/\s+/)[0];
    return x.endsWith('%') ? Math.min(1, Math.max(0, parseFloat(x) / 100)) : 0.5;
}

function canvas() {
    const c = document.createElement('canvas');
    c.width = W;
    c.height = H;
    return [c, c.getContext('2d')];
}

const toBlob = (c) => new Promise((resolve) => c.toBlob(resolve, 'image/png'));

function wordmark(ctx, x, y, size, color = '#fff') {
    const w = text(ctx, 'Zone3', x, y, { size, color, tracking: -0.035 });
    text(ctx, '.', x + w, y, { size, color: ACCENT });
}

/** Text in höchstens `lines` Zeilen umbrechen; gibt die Zeilen zurück. */
function wrap(ctx, value, maxW, size, weight = 800, lines = 2) {
    ctx.font = `${weight} ${size}px ${FONT}`;
    const words = String(value ?? '').split(/\s+/);
    const out = [];
    let line = '';
    for (const word of words) {
        const next = line ? `${line} ${word}` : word;
        if (ctx.measureText(next).width > maxW && line) {
            out.push(line);
            line = word;
        } else {
            line = next;
        }
    }
    if (line) out.push(line);
    if (out.length > lines) {
        const kept = out.slice(0, lines);
        kept[lines - 1] = `${kept[lines - 1]}…`;
        return kept;
    }
    return out;
}

function roundRect(ctx, x, y, w, h, r) {
    ctx.beginPath();
    ctx.roundRect ? ctx.roundRect(x, y, w, h, r) : ctx.rect(x, y, w, h);
    ctx.fill();
}

/** Das Höhenprofil (Breite = Dauer, Höhe und Farbe = Zone), unten bündig. */
function profile(ctx, steps, x, y, w, h, { parts = null, mono = null } = {}) {
    const segs = parts ?? stepProfile(steps);
    const total = segs.reduce((t, s) => t + (Number(s.flex) || 0), 0);
    if (!total) return;
    const gap = 6;
    const usable = w - gap * (segs.length - 1);
    let cx = x;
    for (const s of segs) {
        const sw = Math.max(4, usable * (Number(s.flex) || 0) / total);
        const sh = Math.max(8, h * (s.height ?? 0.5));
        ctx.fillStyle = mono ?? ZONE_COLORS[s.zone] ?? ZONE_COLORS[2];
        roundRect(ctx, cx, y + h - sh, sw, sh, 8);
        cx += sw + gap;
    }
}

function stats(ctx, items, x, y, { color = '#fff', sub = 'rgba(255,255,255,0.75)' } = {}) {
    let cx = x;
    for (const s of items) {
        const w1 = text(ctx, s.value, cx, y, { size: 84, color, tracking: -0.035 });
        const w2 = text(ctx, s.label.toUpperCase(), cx, y + 46, { size: 30, weight: 600, color: sub, tracking: 0.04 });
        cx += Math.max(w1, w2) + 64;
    }
}

export function typeColor(card) {
    const t = sessionType(card.type, card.sport_type);
    return t.hex ?? ACCENT;
}

/** Wochentag der Einheit in Großbuchstaben, „HEUTE“/„MORGEN“ wo es passt. */
function dayWord(date) {
    if (!date) return null;
    const d = new Date(`${date}T12:00:00`);
    const today = new Date();
    today.setHours(12, 0, 0, 0);
    const diff = Math.round((d - today) / 86400000);
    if (diff === 0) return 'HEUTE';
    if (diff === 1) return 'MORGEN';
    return DAYS[d.getDay()];
}

/** Die harte Pace einer Einheit und wie sie heißt („SCHWELLE“, „INTERVALL“ …). */
function hardPace(card) {
    const work = (card.steps ?? []).filter(s => s.type === 'work' && s.pace_target);
    const pick = work.sort((a, b) => (b.zone ?? 0) - (a.zone ?? 0))[0];
    const raw = pick?.pace_target ?? card.pace_target;
    if (!raw) return null;
    const value = String(raw).replace(/\s*(min)?\/km.*/, '').split(/[–-]/)[0].trim();
    const zone = Number(pick?.zone ?? 0);
    const label = { 5: 'Intervall', 4: 'Schwelle', 3: 'Tempo' }[zone] ?? 'Pace';
    return { value, label };
}

/**
 * Die geplante Einheit.
 *
 * @param {object} card   aus `SessionShares::card()` (mit Tempi, falls `showPace`)
 * @param {{style?: string, photo?: string|null, showPace?: boolean, countdown?: string|null}} o
 */
export async function drawPlannedStory(card, { style = 'photo', photo = null, showPace = true, countdown = null, bold = false } = {}) {
    await fonts();
    const [c, ctx] = canvas();
    const light = style === 'light';
    const ink = light ? (bold ? BOLD.ink : '#000') : '#fff';
    const sub = light ? 'rgba(0,0,0,0.6)' : 'rgba(255,255,255,0.8)';

    ctx.fillStyle = bold ? (light ? BOLD.paper : BOLD.night) : (light ? '#F2F2F7' : '#0B0B0F');
    ctx.fillRect(0, 0, W, H);
    if (style === 'photo') {
        // heroPhoto() liefert { src, pos } — nicht die Adresse selbst (14.12.2026:
        // „Foto“ zeichnete nie, die Knöpfe blieben ohne Bild).
        const hero = heroPhoto(card.type, card.sport_type);
        cover(ctx, await loadImage(photo || hero.src), photo ? 0.5 : focusOf(hero.pos));
        const shade = ctx.createLinearGradient(0, 0, 0, H);
        shade.addColorStop(0, 'rgba(0,0,0,0.35)');
        shade.addColorStop(0.3, 'rgba(0,0,0,0)');
        shade.addColorStop(0.62, 'rgba(0,0,0,0.85)');
        shade.addColorStop(1, '#000');
        ctx.fillStyle = shade;
        ctx.fillRect(0, 0, W, H);
    }

    wordmark(ctx, 76, 150, 72, ink);

    const left = 76;
    const maxW = W - 152;
    let y = H - 130;

    if (countdown) {
        text(ctx, countdown, left, y, { size: 40, weight: 500, color: sub });
        y -= 110;
    } else {
        y -= 40;
    }

    const items = [];
    if (card.distance_km) items.push({ value: fmtNum(card.distance_km, 1), label: 'km' });
    if (card.duration_min) items.push({ value: String(Math.round(card.duration_min)), label: 'min' });
    const hard = showPace ? hardPace(card) : null;
    if (hard) items.push(hard);
    stats(ctx, items, left, y, { color: ink, sub });
    y -= 150;

    profile(ctx, card.steps, left, y - 140, maxW, 140, { mono: light ? null : null });
    y -= 200;

    const lines = wrap(ctx, card.title, maxW, 104);
    for (let i = lines.length - 1; i >= 0; i--) {
        text(ctx, lines[i], left, y, { size: 104, color: ink, tracking: -0.035 });
        y -= 112;
    }

    const eyebrow = [dayWord(card.planned_date), (card.type_label ?? sessionType(card.type).label).toUpperCase()].filter(Boolean).join(' · ');
    if (bold) {
        // Auf Papier wäre Gelbgrün als Schrift nicht lesbar: die Typfarbe ist die Fläche.
        const fill = typeColor(card);
        chip(ctx, eyebrow, left, y + 4, { size: 38, fill, color: fill === NEUTRAL_HEX ? '#fff' : BOLD.ink, tilt: -3 });
    } else {
        text(ctx, eyebrow, left, y + 10, { size: 44, weight: 700, color: typeColor(card), tracking: 0.08 });
    }

    return toBlob(c);
}

/**
 * Nach dem Lauf: Plan gegen Gelaufen.
 *
 * @param {{title: string, planned_steps?: array, planned_parts?: array|null, actual_parts: array|null, score: number|null,
 *          verdict: string|null, stats: Array<{value: string}>}} d
 */
export async function drawPlanVsActual(d) {
    await fonts();
    const [c, ctx] = canvas();
    ctx.fillStyle = d.bold ? BOLD.night : '#0B0B0F';
    ctx.fillRect(0, 0, W, H);
    wordmark(ctx, 76, 150, 72);

    const left = 76;
    const maxW = W - 152;
    let y = H - 150;

    text(ctx, d.stats.map(s => s.value).join('   '), left, y, { size: 52, weight: 700, tracking: -0.01 });
    y -= 110;

    if (d.score != null) {
        let w;
        if (d.bold) {
            // Der Wert als schräger Sticker, Farbe nach Wert wie auf der Aktivitätsseite.
            const fill = d.score >= 80 ? BOLD.lime : (d.score >= 60 ? BOLD.yellow : BOLD.red);
            ctx.font = `800 230px ${FONT}`;
            const tw = ctx.measureText(String(d.score)).width - 230 * 0.05 * String(d.score).length;
            w = tw + 72;
            ctx.save();
            ctx.translate(left, y);
            ctx.rotate(-3 * Math.PI / 180);
            ctx.fillStyle = fill;
            roundRect(ctx, 0, -206, w, 250, 36);
            text(ctx, String(d.score), 36, 0, { size: 230, tracking: -0.05, color: BOLD.ink });
            ctx.restore();
            w += 16;
        } else {
            w = text(ctx, String(d.score), left, y, { size: 230, tracking: -0.05 });
        }
        text(ctx, `von 100${d.verdict ? ` · ${d.verdict}` : ''}`, left + w + 24, y, { size: 44, weight: 600, color: 'rgba(255,255,255,0.8)' });
        y -= 270;
    }

    if (d.actual_parts?.length) {
        profile(ctx, null, left, y - 130, maxW, 130, { parts: d.actual_parts });
        text(ctx, 'GELAUFEN', left, y - 160, { size: 30, weight: 700, color: 'rgba(255,255,255,0.7)', tracking: 0.08 });
        y -= 230;
    }
    profile(ctx, d.planned_steps ?? null, left, y - 130, maxW, 130, { parts: d.planned_parts ?? null });
    text(ctx, 'PLAN', left, y - 160, { size: 30, weight: 700, color: 'rgba(255,255,255,0.7)', tracking: 0.08 });
    y -= 250;

    const lines = wrap(ctx, d.title, maxW, 104);
    for (let i = lines.length - 1; i >= 0; i--) {
        text(ctx, lines[i], left, y, { size: 104, tracking: -0.035 });
        y -= 112;
    }
    if (d.bold) chip(ctx, 'GEPLANT UND GELAUFEN', left, y + 4, { size: 38, fill: d.color ?? BOLD.lime, tilt: -3 });
    else text(ctx, 'GEPLANT UND GELAUFEN', left, y + 10, { size: 44, weight: 700, color: '#30D158', tracking: 0.08 });

    return toBlob(c);
}

/**
 * Die Woche (Ideen A und B). `days` sind sieben Tage aus `TrainingWeek`
 * (`state`, `items` mit `type`, `zone`, `minutes`).
 *
 * @param {{mode: 'review'|'preview', eyebrow: string, headline: string, days: array,
 *          stats: Array<{value: string, label: string}>, footer?: string|null}} d
 */
export async function drawWeekStory(d) {
    await fonts();
    const [c, ctx] = canvas();
    ctx.fillStyle = d.bold ? BOLD.night : '#0B0B0F';
    ctx.fillRect(0, 0, W, H);
    wordmark(ctx, 76, 150, 72);

    const left = 76;
    const maxW = W - 152;
    let y = H - 130;
    if (d.footer) {
        text(ctx, d.footer, left, y, { size: 40, weight: 500, color: 'rgba(255,255,255,0.8)' });
        y -= 120;
    }
    stats(ctx, d.stats, left, y);
    y -= 170;

    // Säulen je Tag: Höhe = Minuten, voll = erledigt, blass = geplant.
    const barsH = 440;
    const gap = 22;
    const colW = (maxW - gap * 6) / 7;
    const max = Math.max(30, ...d.days.map(day => day.minutes ?? 0));
    d.days.forEach((day, i) => {
        const x = left + i * (colW + gap);
        if (day.minutes) {
            const h = Math.max(24, (barsH - 60) * day.minutes / max);
            ctx.globalAlpha = day.done ? 1 : 0.35;
            if (day.pause) {
                ctx.fillStyle = 'rgba(255,255,255,0.25)';
            } else {
                // Mutig: die Farbe der Laufart wie in der Wochenkarte, sonst die Zone.
                ctx.fillStyle = (d.bold && day.color) || ZONE_COLORS[day.zone] || ZONE_COLORS[2];
            }
            roundRect(ctx, x, y - 60 - h, colW, h, 12);
            ctx.globalAlpha = 1;
        }
        ctx.textAlign = 'center';
        text(ctx, day.letter, x + colW / 2, y - 10, { size: 32, weight: 600, color: 'rgba(255,255,255,0.75)' });
        ctx.textAlign = 'left';
    });
    y -= barsH + 70;

    const lines = wrap(ctx, d.headline, maxW, 108);
    for (let i = lines.length - 1; i >= 0; i--) {
        text(ctx, lines[i], left, y, { size: 108, tracking: -0.035 });
        y -= 116;
    }
    if (d.bold) chip(ctx, d.eyebrow.toUpperCase(), left, y + 4, { size: 38, tilt: -3 });
    else text(ctx, d.eyebrow.toUpperCase(), left, y + 10, { size: 44, weight: 700, color: '#0A84FF', tracking: 0.08 });

    return toBlob(c);
}

/**
 * Das Wochenziel der Crew (Idee C).
 *
 * @param {{name: string, pct: number, target: number, reached: boolean, members: number, week: string}} d
 */
export async function drawCrewStory(d) {
    await fonts();
    const [c, ctx] = canvas();
    // Mutig: die Crew ist lila wie ihre Karte in der App, geschafft gelbgrün.
    const tone = d.bold ? (d.reached ? BOLD.lime : BOLD.crew) : (d.reached ? '#30D158' : '#0A84FF');
    ctx.fillStyle = d.bold ? BOLD.night : '#0B0B0F';
    ctx.fillRect(0, 0, W, H);
    wordmark(ctx, 76, 150, 72);

    const left = 76;
    const maxW = W - 152;
    let y = H - 150;
    text(ctx, `${d.members} Leute · ${d.week}`, left, y, { size: 42, weight: 500, color: 'rgba(255,255,255,0.8)' });
    y -= 110;

    // Balken mit Zielmarke.
    ctx.fillStyle = 'rgba(255,255,255,0.15)';
    roundRect(ctx, left, y - 44, maxW, 44, 22);
    ctx.fillStyle = tone;
    roundRect(ctx, left, y - 44, Math.max(44, maxW * Math.min(100, d.pct) / 100), 44, 22);
    ctx.fillStyle = '#fff';
    ctx.fillRect(left + maxW * d.target / 100 - 3, y - 64, 6, 84);
    y -= 120;

    const w = text(ctx, `${d.pct} %`, left, y, { size: 260, tracking: -0.05 });
    text(ctx, `Ziel ${d.target} %`, left + w + 24, y, { size: 44, weight: 600, color: 'rgba(255,255,255,0.8)' });
    y -= 300;

    const headline = d.reached ? 'Wochenziel geschafft.' : 'Gemeinsam dran.';
    text(ctx, headline, left, y, { size: 104, tracking: -0.035 });
    y -= 130;
    const name = wrap(ctx, `CREW ${d.name.toUpperCase()}`, maxW, 44, 700, 1)[0];
    if (d.bold) chip(ctx, name, left, y - 6, { size: 38, fill: tone, color: d.reached ? BOLD.ink : '#fff', tilt: -3 });
    else text(ctx, name, left, y, { size: 44, weight: 700, color: tone, tracking: 0.08 });

    return toBlob(c);
}

/**
 * Der Kopf der Einheit-Details (`SessionHero.vue`) als Bild, 1080 px breit,
 * Ecken durchsichtig — taugt als Bild im Chat und als Sticker in der Story.
 * Gezeichnet in CSS-Pixeln der App (360 breit) mal 3, mit denselben Teilen
 * aus `heroParts()`, damit es aussieht wie in der App.
 *
 * @param {object} session  Einheit wie für `SessionHero`
 * @param {{steps?: Array|null, badge?: string|null, mark?: boolean}} o
 * @returns {Promise<Blob>}
 */
export async function drawSessionBanner(session, { steps = null, badge = null, mark = true } = {}) {
    await Promise.all([
        document.fonts?.load(`900 90px ${FONT}`),
        document.fonts?.load(`800 40px ${FONT}`),
        document.fonts?.load(`700 40px ${FONT}`),
    ].filter(Boolean)).catch(() => {});
    const S = 3;
    const CSS_W = 360;
    const PAD = 20;
    const inner = CSS_W - PAD * 2;
    const p = heroParts(session, steps);
    const INK = p.ink;
    const darkInk = INK !== '#FFFFFF';

    // Erst messen (Höhe hängt an Titelzeilen und Zahlenreihen), dann zeichnen.
    const probe = document.createElement('canvas').getContext('2d');
    const measure = (ctx, value, size, weight, tracking = 0) => {
        ctx.font = `${weight} ${size * S}px ${FONT}`;
        if ('letterSpacing' in ctx) ctx.letterSpacing = `${tracking * size * S}px`;
        const w = ctx.measureText(value).width / S;
        if ('letterSpacing' in ctx) ctx.letterSpacing = '0px';
        return w;
    };
    const lines = [];
    let line = '';
    for (const word of String(session.title ?? '').split(/\s+/).filter(Boolean)) {
        const next = line ? `${line} ${word}` : word;
        if (line && measure(probe, next, 30, 900, -0.04) > inner) {
            lines.push(line);
            line = word;
        } else line = next;
    }
    if (line) lines.push(line);
    const title = lines.slice(0, 3);
    if (lines.length > 3) title[2] += '…';

    // Zahlen wie `flex-wrap gap-x-[18px] gap-y-3`.
    const cells = p.numbers.map((n) => {
        const size = n.small ? 22 : 30;
        const vw = measure(probe, n.value, size, 900, -0.045);
        const uw = n.unit ? 3 + measure(probe, n.unit, 14, 700) : 0;
        const lw = measure(probe, n.label, 12, 700);
        return { ...n, size, vw, width: Math.max(lw, vw + uw) };
    });
    const rows = [];
    let x = 0;
    for (const c of cells) {
        if (rows.length && x + c.width > inner) x = 0;
        if (x === 0) rows.push([]);
        rows[rows.length - 1].push({ ...c, x });
        x += c.width + 18;
    }

    const CHIP_H = 13 * 1.5 + 10;
    const TITLE_LH = 30 * 1.04;
    const ROW_H = 16 + 34;
    let h = PAD + CHIP_H + 12 + title.length * TITLE_LH + 16;
    if (rows.length) h += rows.length * ROW_H + (rows.length - 1) * 12;
    if (p.bars.length) h += 18 + 58;
    h += 18;

    const c = document.createElement('canvas');
    c.width = CSS_W * S;
    c.height = Math.round(h * S);
    const ctx = c.getContext('2d');
    const T = (value, cx, cy, size, weight, { color = INK, tracking = 0, alpha = 1 } = {}) => {
        ctx.globalAlpha = alpha;
        ctx.font = `${weight} ${size * S}px ${FONT}`;
        ctx.fillStyle = color;
        if ('letterSpacing' in ctx) ctx.letterSpacing = `${tracking * size * S}px`;
        ctx.fillText(value, cx * S, cy * S);
        if ('letterSpacing' in ctx) ctx.letterSpacing = '0px';
        ctx.globalAlpha = 1;
    };

    // Fläche mit runden Ecken, darin der helle Schwung wie im SVG der App.
    ctx.save();
    ctx.beginPath();
    ctx.roundRect ? ctx.roundRect(0, 0, c.width, c.height, 30 * S) : ctx.rect(0, 0, c.width, c.height);
    ctx.clip();
    ctx.fillStyle = p.color;
    ctx.fillRect(0, 0, c.width, c.height);
    ctx.save();
    ctx.scale(c.width / 300, c.height / 200);
    ctx.globalAlpha = 0.22;
    ctx.strokeStyle = '#fff';
    ctx.lineWidth = 40;
    ctx.lineCap = 'round';
    ctx.beginPath();
    ctx.moveTo(-20, 160);
    ctx.bezierCurveTo(60, 60, 140, 220, 320, 40);
    ctx.stroke();
    ctx.restore();

    ctx.textBaseline = 'middle';
    let y = PAD;
    // Chip(s)
    let cx = PAD;
    for (const [label, bg, fg] of [[p.chip, darkInk ? 'rgba(0,0,0,0.12)' : 'rgba(255,255,255,0.2)', INK], [badge, 'rgba(0,0,0,0.8)', '#fff']]) {
        if (!label) continue;
        const w = measure(ctx, label, 13, 800) + 22;
        ctx.fillStyle = bg;
        ctx.beginPath();
        ctx.roundRect ? ctx.roundRect(cx * S, y * S, w * S, CHIP_H * S, 20 * S) : ctx.rect(cx * S, y * S, w * S, CHIP_H * S);
        ctx.fill();
        T(label, cx + 11, y + CHIP_H / 2 + 0.5, 13, 800, { color: fg });
        cx += w + 6;
    }
    if (mark) {
        const mw = measure(ctx, 'Zone3', 15, 800, -0.035);
        const mx = CSS_W - PAD - mw - measure(ctx, '.', 15, 800);
        T('Zone3', mx, y + CHIP_H / 2, 15, 800, { tracking: -0.035, alpha: 0.9 });
        T('.', mx + mw, y + CHIP_H / 2, 15, 800, { alpha: 0.9 });
    }
    y += CHIP_H + 12;

    ctx.textBaseline = 'alphabetic';
    for (const t of title) {
        T(t, PAD, y + TITLE_LH * 0.8, 30, 900, { tracking: -0.04 });
        y += TITLE_LH;
    }
    y += 16;

    rows.forEach((row, i) => {
        if (i) y += 12;
        for (const n of row) {
            T(n.label, PAD + n.x, y + 12, 12, 700, { alpha: 0.8 });
            const base = y + 16 + 34 * 0.78;
            T(n.value, PAD + n.x, base, n.size, 900, { tracking: -0.045 });
            if (n.unit) T(n.unit, PAD + n.x + n.vw + 3, base, 14, 700, { alpha: 0.75 });
        }
        y += ROW_H;
    });

    if (p.bars.length) {
        y += 18;
        const gap = p.bars.length > 30 ? 1 : 3;
        const total = p.bars.reduce((t, b) => t + (Number(b.flex) || 0), 0) || 1;
        const free = inner - gap * (p.bars.length - 1);
        let bx = PAD;
        for (const b of p.bars) {
            const w = Math.max(1, free * (Number(b.flex) || 0) / total);
            const bh = 58 * b.height;
            ctx.fillStyle = darkInk
                ? (b.zone <= 2 ? 'rgba(11,11,18,0.32)' : 'rgba(11,11,18,0.82)')
                : (b.zone <= 2 ? 'rgba(255,255,255,0.45)' : 'rgba(255,255,255,0.85)');
            ctx.beginPath();
            const r = Math.min(7, w / 2);
            ctx.roundRect
                ? ctx.roundRect(bx * S, (y + 58 - bh) * S, w * S, bh * S, [r * S, r * S, Math.min(3, w / 2) * S, Math.min(3, w / 2) * S])
                : ctx.rect(bx * S, (y + 58 - bh) * S, w * S, bh * S);
            ctx.fill();
            bx += w + gap;
        }
    }
    ctx.restore();

    return toBlob(c);
}

/** Ein Bild sichern: in der App über das Teilen-Menü („Bild sichern“), sonst herunterladen. */
export function downloadBlob(blob, filename) {
    const url = URL.createObjectURL(blob);
    const a = document.createElement('a');
    a.href = url;
    a.download = filename;
    document.body.appendChild(a);
    a.click();
    a.remove();
    setTimeout(() => URL.revokeObjectURL(url), 10_000);
}
