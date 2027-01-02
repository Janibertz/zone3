// „Warum heute?“ (Schritt 6, Jan 02.01.2027): in den Details einer geplanten
// Einheit ein Block unter Ablauf und Verpflegung. Nur mit Vorschau, darum als
// `testpunkte`; ohne Vorschau (Testkonto) steht er nicht da.
import { test, expect } from '@playwright/test';

const IGNORED = [/openfreemap\.org/, /Failed to load resource: net::ERR_/];
const RUNS = ['easy_run', 'long_run', 'tempo_run', 'interval', 'recovery_run'];

let problems;

test.beforeEach(async ({ page }) => {
    problems = [];
    await page.addInitScript(() => localStorage.setItem('pwa_install_dismissed_at', String(Date.now())));
    page.on('pageerror', (e) => problems.push(`JS-Fehler: ${e.message}`));
    page.on('console', (msg) => {
        if (msg.type() !== 'error') return;
        if (IGNORED.some((re) => re.test(msg.text()))) return;
        problems.push(`Konsole: ${msg.text()}`);
    });
    page.on('response', (res) => {
        if (res.status() >= 500) problems.push(`HTTP ${res.status()}: ${res.url()}`);
    });
});

test.afterEach(() => {
    expect(problems, problems.join('\n')).toEqual([]);
});

async function noSideways(page) {
    const over = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
    expect(over, 'Die Seite läuft seitlich aus dem Bild').toBeLessThanOrEqual(1);
}

/** Die Planseite mit den Details des nächsten geplanten Laufs. */
async function openNextRun(page) {
    await page.goto('/plan');
    await page.waitForLoadState('networkidle');
    const sessions = await page.evaluate(() => JSON.parse(document.getElementById('app').dataset.page).props.sessions ?? []);
    const d = new Date();
    const today = `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
    const run = sessions.find((s) => s.status === 'planned' && RUNS.includes(s.type) && String(s.planned_date).slice(0, 10) >= today);
    expect(run, 'Im Plan steht kein kommender Lauf').toBeTruthy();
    // /plan leitet auf die Planseite des Rennens um und verliert dabei ?open.
    const planUrl = new URL(page.url());
    await page.goto(`${planUrl.pathname}?open=${run.id}`);
    await page.waitForLoadState('networkidle');
    return run;
}

test.describe('mit Vorschau', () => {
    test.use({ storageState: { cookies: [], origins: [] }, serviceWorkers: 'block' });

    test.beforeEach(async ({ page }) => {
        await page.addLocatorHandler(page.locator('[data-points-moment]'), async (card) => {
            await card.evaluate((el) => { el.style.display = 'none'; });
        });
        await page.goto('/login');
        await page.waitForLoadState('networkidle');
        await expect(async () => {
            if (!(await page.locator('#password').isVisible())) {
                await page.getByRole('button', { name: 'Anmelden', exact: true }).click({ timeout: 2_000 });
            }
            await expect(page.locator('#password')).toBeVisible({ timeout: 1_000 });
        }).toPass({ timeout: 20_000 });
        await page.locator('#email').fill('testpunkte@zone3.test');
        await page.locator('#password').fill('testpunkte-passwort');
        await page.locator('#password').press('Enter');
        await page.waitForURL(/\/dashboard/);
    });

    test('Die Details einer geplanten Einheit sagen, warum sie so aussieht', async ({ page }) => {
        await openNextRun(page);
        const why = page.locator('[data-why-today]').filter({ visible: true });
        await expect(why).toHaveCount(1);
        await expect(why.locator('h3')).toHaveText(/^Warum (heute|am \S+)\?$/);
        const rows = why.locator('[data-why-row]');
        expect(await rows.count()).toBeGreaterThanOrEqual(1);
        expect(await rows.count()).toBeLessThanOrEqual(4);
        await expect(why.locator('[data-why-row="week"]')).toHaveCount(1);
        await why.scrollIntoViewIfNeeded();
        await noSideways(page);

        // Nichts läuft aus dem Block, auch bei 320 px.
        const widths = [page.viewportSize()?.width ?? 0];
        if (widths[0] < 1024) widths.push(320);
        for (const width of widths) {
            const size = page.viewportSize();
            await page.setViewportSize({ width, height: size.height });
            await page.waitForTimeout(150);
            const over = await why.evaluate((el) => [...el.querySelectorAll('*')]
                .filter((n) => n.scrollWidth > n.clientWidth + 1 && getComputedStyle(n).overflow === 'visible' && n.clientWidth > 0)
                .map((n) => n.textContent.trim().slice(0, 40)));
            expect(over, `Text läuft bei ${width} px aus seiner Box`).toEqual([]);
            await noSideways(page);
        }
        await page.screenshot({ path: test.info().outputPath('warum-heute.png') });
    });
});

test.describe('ohne Vorschau', () => {
    test('Ohne Vorschau steht kein „Warum heute?“ in den Details', async ({ page }) => {
        let asked = false;
        page.on('request', (req) => { if (/\/training-sessions\/\d+\/why/.test(req.url())) asked = true; });
        await openNextRun(page);
        await expect(page.getByRole('dialog').filter({ visible: true }).first()).toBeVisible();
        await page.waitForTimeout(500);
        await expect(page.locator('[data-why-today]')).toHaveCount(0);
        expect(asked, 'Ohne Vorschau fragt die Seite nicht nach').toBe(false);
    });
});
