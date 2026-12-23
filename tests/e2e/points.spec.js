// Punkte, Paket P1 (23.12.2026): nur hinter der Vorschau. Das Testkonto
// bleibt ohne; `testdev:create` legt dafür ein eigenes Konto mit Vorschau und
// zwei erledigten Planeinheiten an — iPhone und Desktop sehen je eine Karte.
import { test, expect } from '@playwright/test';

const IGNORED = [/openfreemap\.org/, /Failed to load resource: net::ERR_/];

test.use({ storageState: { cookies: [], origins: [] } });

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
    await page.addInitScript(() => localStorage.setItem('pwa_install_dismissed_at', String(Date.now())));
});

test.afterEach(async () => {
    expect(problems, problems.join('\n')).toEqual([]);
});

async function login(page) {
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
}

test('Punkte: Karte nach der Einheit auf Heute, dann „So gibt es Punkte“', async ({ page }) => {
    await login(page);

    const moment = page.locator('[data-points-moment]');
    await expect(moment).toBeVisible();
    await expect(moment.locator('[data-points-total]')).toHaveText(/^\+\d+$/);
    await expect(moment.getByText('Einheit aus deinem Plan')).toBeVisible();
    await page.waitForTimeout(1500);
    await page.screenshot({ path: test.info().outputPath('punkte-karte.png'), fullPage: false });

    const seen = page.waitForResponse((r) => r.url().includes('/punkte/gesehen') && r.status() === 200);
    await moment.locator('[data-points-close]').click();
    await seen;
    await expect(moment).toBeHidden();

    await page.goto('/mehr/punkte');
    const pageEl = page.locator('[data-points-page]');
    await expect(pageEl.getByRole('heading', { name: 'So gibt es Punkte' })).toBeVisible();
    await expect(pageEl.getByText('Krank oder Pause?')).toBeVisible();
    await expect(pageEl.locator('[data-points-lifetime]')).toHaveText(/\d/);
    await page.screenshot({ path: test.info().outputPath('punkte-seite.png'), fullPage: true });
});

test('Punkte: ohne Vorschau gibt es weder Seite noch Zeile unter „Ich“', async ({ browser }) => {
    const context = await browser.newContext({ storageState: 'test-results/.auth/testdev.json' });
    const page = await context.newPage();
    const response = await page.goto('/mehr/punkte');
    expect(response.status()).toBe(404);
    await page.goto('/mehr');
    await expect(page.getByRole('link', { name: /^Punkte/ })).toHaveCount(0);
    await context.close();
});
