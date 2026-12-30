// „Mit Details“ beim Teilen (Jan, 30.12.2026): ein Bild in drei Schritten,
// nur in der Vorschau. Das Testkonto hat die Vorschau aus; der Test dreht
// `auth.preview` in der Antwort des Servers um und gibt dem Lauf Runden und
// eine Strecke, damit es Grafiken gibt. Konto und Datenbank bleiben, wie sie sind.
import { test, expect } from '@playwright/test';
import fs from 'node:fs';

const IGNORED = [/openfreemap\.org/, /Failed to load resource: net::ERR_/];
const SHOTS = process.env.SHOT_DETAIL || null;

test.use({ serviceWorkers: 'block' });

let problems;

test.beforeEach(async ({ page }) => {
    problems = [];
    page.on('pageerror', (e) => problems.push(`JS-Fehler: ${e.message}`));
    page.on('console', (msg) => {
        if (msg.type() !== 'error') return;
        if (IGNORED.some((re) => re.test(msg.text()))) return;
        problems.push(`Konsole: ${msg.text()}`);
    });
    page.on('response', (res) => {
        if (res.status() >= 500) problems.push(`HTTP ${res.status()}: ${res.url()}`);
    });
    await page.addInitScript(() => {
        localStorage.setItem('pwa_install_dismissed_at', String(Date.now()));
        localStorage.removeItem('zone3-detail-story');
    });
    if (SHOTS) fs.mkdirSync(SHOTS, { recursive: true });
});

test.afterEach(async () => {
    expect(problems, problems.join('\n')).toEqual([]);
});

async function tapUntil(page, target, done) {
    await page.waitForLoadState('networkidle');
    await expect(async () => {
        if (!(await done())) await target().click({ timeout: 2_000 });
        expect(await done()).toBe(true);
    }).toPass({ timeout: 20_000, intervals: [500, 1_000, 2_000] });
}

const LAPS = Array.from({ length: 9 }, (_, i) => ({
    index: i + 1,
    distance: 1000,
    moving_time: i % 2 ? 330 : 255,
    elapsed_time: i % 2 ? 330 : 255,
    average_speed: i % 2 ? 3.03 : 3.92,
    average_heartrate: 150,
}));
const POLYLINE = '_p~iF~ps|U_ulLnnqC_mqNvxq`@';

/** Antwort der Aktivitätsseite umschreiben: Vorschau an, Runden und Strecke dazu. */
async function rewrite(page, { preview }) {
    await page.route((u) => /^\/activities\/\d+$/.test(u.pathname), async (route) => {
        const response = await route.fetch();
        let body = await response.text();
        const swap = (from, to) => {
            body = body.replaceAll(from, to).replaceAll(from.replaceAll('"', '&quot;'), to.replaceAll('"', '&quot;'));
        };
        if (preview) swap('"preview":false', '"preview":true');
        const laps = JSON.stringify(LAPS);
        swap('"laps":null', `"laps":${laps}`);
        swap('"laps":[]', `"laps":${laps}`);
        swap('"polyline":null', `"polyline":${JSON.stringify(POLYLINE)}`);
        await route.fulfill({ response, body });
    });
}

async function openShare(page) {
    await page.goto('/activities');
    await page.waitForLoadState('networkidle');
    const link = page.locator('a[href*="/activities/"]').filter({ visible: true, hasText: 'Lockerer Lauf' }).first();
    await page.goto(await link.getAttribute('href'));
    await tapUntil(page, () => page.getByRole('button', { name: 'Teilen' }).filter({ visible: true }).first(),
        async () => await page.getByTestId('share-run-sheet').isVisible());
}

test('Ohne Vorschau gibt es „Mit Details“ nicht', async ({ page }) => {
    await rewrite(page, { preview: false });
    await openShare(page);
    await expect(page.getByAltText('Vorschau des Story-Bilds')).toBeVisible();
    await expect(page.getByTestId('detail-tile')).toHaveCount(0);
});

/** Das fertige Bild aus der Vorschau als Datei ablegen (nur mit SHOT_DETAIL). */
async function saveImage(page, name) {
    if (!SHOTS) return;
    const data = await page.getByTestId('detail-preview').evaluate(async (img) => {
        const blob = await (await fetch(img.src)).blob();
        return await new Promise((r) => { const fr = new FileReader(); fr.onload = () => r(fr.result); fr.readAsDataURL(blob); });
    });
    fs.writeFileSync(`${SHOTS}/${name}.png`, Buffer.from(data.split(',')[1], 'base64'));
}

async function runWizard(page, info, suffix) {
    const shot = async (name) => {
        if (SHOTS && info.project.name === 'iphone') await page.screenshot({ path: `${SHOTS}/${name}${suffix}.png` });
    };
    await rewrite(page, { preview: true });
    await openShare(page);
    await page.getByTestId('detail-tile').click();

    const wizard = page.getByTestId('detail-wizard');
    await expect(wizard).toHaveAttribute('data-step', '1');
    await expect(wizard.getByText('Was soll drauf?')).toBeVisible();
    await expect(wizard.getByTestId('detail-preview')).toBeVisible();
    // Vorgabe: Distanz, Zeit, Pace an, Ø Puls aus; Runden und Zeit je Zone an.
    for (const k of ['distance', 'time', 'pace']) await expect(wizard.locator(`[data-number="${k}"]`)).toHaveAttribute('aria-pressed', 'true');
    await expect(wizard.locator('[data-number="hr"]')).toHaveAttribute('aria-pressed', 'false');
    await expect(wizard.locator('[data-graphic="laps"]')).toHaveAttribute('aria-pressed', 'true');
    await expect(wizard.locator('[data-graphic="zones"]')).toHaveAttribute('aria-pressed', 'true');
    // Höchstens zwei Grafiken: die Strecke geht erst, wenn eine andere weg ist.
    await expect(wizard.locator('[data-graphic="route"]')).toBeDisabled();
    await wizard.locator('[data-number="hr"]').click();
    await expect(wizard.locator('[data-number="hr"]')).toHaveAttribute('aria-pressed', 'true');
    await expect(wizard.locator('[data-number="start"]')).toBeDisabled();
    await wizard.evaluate((el) => el.querySelector('.overflow-y-auto')?.scrollTo(0, 0));
    await shot('1-inhalt');

    await wizard.getByTestId('detail-next').click();
    await expect(wizard).toHaveAttribute('data-step', '2');
    await expect(wizard.getByText('Wie soll es aussehen?')).toBeVisible();
    // Die Marke lässt sich nicht abwählen (Jan, 30.12.2026).
    await expect(wizard.getByText('Zone3.-Marke')).toHaveCount(0);
    await wizard.locator('[data-format="post"]').click();
    await expect(wizard.locator('[data-format="post"]')).toHaveAttribute('aria-checked', 'true');
    await wizard.locator('[data-format="story"]').click();
    await wizard.evaluate((el) => el.querySelector('.overflow-y-auto')?.scrollTo(0, 0));
    await expect(wizard.locator('[data-look="black"] img')).toBeVisible();
    await shot('2-look');

    // Je Look die Vorschau, dazu das eigene Foto über den Dateiwähler.
    const looks = ['color', 'black', 'sticker', 'photo'];
    for (const look of looks) {
        if (look === 'photo') {
            await wizard.locator('input[type=file]').setInputFiles('public/images/moments/feld.jpg');
        } else {
            await wizard.locator(`[data-look="${look}"]`).click();
        }
        await expect(wizard.locator(`[data-look="${look}"]`)).toHaveAttribute('aria-checked', 'true');
        await wizard.getByTestId('detail-next').click();
        await expect(wizard).toHaveAttribute('data-step', '3');
        await expect(wizard.getByText(/1080 × 1920/)).toBeVisible();
        await expect(wizard.getByTestId('detail-save')).toBeEnabled();
        await expect(wizard.getByTestId('detail-share')).toBeEnabled();
        if (look === 'color') await shot('3-vorschau');
        if (info.project.name === 'iphone') await saveImage(page, `bild-${look}${suffix}`);
        await wizard.getByRole('button', { name: 'Zurück' }).click();
        await expect(wizard).toHaveAttribute('data-step', '2');
    }

    // Nichts läuft seitlich aus dem Bild.
    const overflow = await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
    expect(overflow).toBeLessThanOrEqual(0);

    // Zurück bis zum Blatt.
    await wizard.getByRole('button', { name: 'Zurück' }).click();
    await wizard.getByRole('button', { name: 'Zurück' }).click();
    await expect(page.getByTestId('detail-wizard')).toHaveCount(0);
    await expect(page.getByTestId('share-run-sheet')).toBeVisible();
}

test('„Mit Details“ baut das Bild in drei Schritten', async ({ page }, info) => {
    await runWizard(page, info, '-hell');
});

test('„Mit Details“ im Dunkeln', async ({ page }, info) => {
    await page.emulateMedia({ colorScheme: 'dark' });
    await runWizard(page, info, '');
});

test('„Auswahl merken“ startet das nächste Bild so', async ({ page }) => {
    await rewrite(page, { preview: true });
    await openShare(page);
    await page.getByTestId('detail-tile').click();
    const wizard = page.getByTestId('detail-wizard');
    await wizard.locator('[data-graphic="laps"]').click();
    await wizard.locator('[data-graphic="route"]').click();
    await wizard.getByTestId('detail-next').click();
    await wizard.locator('[data-look="black"]').click();
    const stored = await page.evaluate(() => JSON.parse(localStorage.getItem('zone3-detail-story')));
    expect(stored.graphics).toEqual(['zones', 'route']);
    expect(stored.look).toBe('black');
});
