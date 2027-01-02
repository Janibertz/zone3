// Wochenkurve bis zum Rennen (Jan, 02.01.2027): Säulen je Woche, darunter die
// Stufe Vorsichtig · Normal · Mutig. Nur mit Vorschau: dort als `testpunkte`,
// ohne Vorschau als Testkonto (keine Karte). iPhone und Desktop laufen gegen
// dieselbe Datenbank; der Test stellt die Stufe am Ende wieder zurück.
import { test, expect } from '@playwright/test';

const IGNORED = [/openfreemap\.org/, /Failed to load resource: net::ERR_/];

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
});

test.afterEach(() => {
    expect(problems, problems.join('\n')).toEqual([]);
});

async function noSideways(page) {
    const over = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
    expect(over, 'Die Seite läuft seitlich aus dem Bild').toBeLessThanOrEqual(1);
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

    test('Die Wochenkurve wechselt die Stufe im Browser und merkt sie sich', async ({ page }) => {
        await page.goto('/plan');
        const card = page.locator('[data-volume-curve]').filter({ visible: true });
        await expect(card).toHaveCount(1);
        await card.scrollIntoViewIfNeeded();
        await noSideways(page);

        // Säulen bis zur Rennwoche, die Rennwoche mit Datum, die laufende Woche markiert.
        await expect(card.locator('[data-volume-week="race_week"]')).toHaveCount(1);
        await expect(card.locator('[data-volume-now]')).toHaveCount(1);

        const saved = await card.getAttribute('data-volume-step');
        const other = saved === 'bold' ? 'normal' : 'bold';
        const peak  = card.locator('[data-volume-peak]');
        const sentence = card.locator('[data-volume-sentence]');
        const before = (await peak.innerText()) + (await sentence.innerText());

        await card.locator(`[data-volume-choice="${other}"]`).click();
        await expect(card.locator(`[data-volume-choice="${other}"]`)).toHaveAttribute('aria-checked', 'true');
        await expect.poll(async () => (await peak.innerText()) + (await sentence.innerText())).not.toBe(before);

        // km | Std.
        await card.locator('[data-volume-unit="h"]').click();
        await expect(peak).toContainText('h');
        await card.locator('[data-volume-unit="km"]').click();
        await expect(peak).toContainText('km');

        await card.locator('[data-volume-save]').click();
        await expect(card.locator('[data-volume-note]')).toBeVisible();
        await expect(card).toHaveAttribute('data-volume-step', other);

        await page.reload();
        const again = page.locator('[data-volume-curve]').filter({ visible: true });
        await expect(again).toHaveAttribute('data-volume-step', other);
        await expect(again.locator(`[data-volume-choice="${other}"]`)).toHaveAttribute('aria-checked', 'true');
        await noSideways(page);

        // Zurück auf den Stand davor, damit das zweite Projekt dasselbe vorfindet.
        await again.locator(`[data-volume-choice="${saved}"]`).click();
        await again.locator('[data-volume-save]').click();
        await expect(again).toHaveAttribute('data-volume-step', saved);
    });
});

test.describe('ohne Vorschau', () => {
    test('Ohne Vorschau gibt es keine Wochenkurve', async ({ page }) => {
        await page.goto('/plan');
        await page.waitForLoadState('networkidle');
        await expect(page).toHaveURL(/\/(plan|events)/);
        await expect(page.locator('[data-volume-curve]')).toHaveCount(0);
    });
});
