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

/**
 * Am Telefon steht genau eine Kopfkarte über der Woche (Ring-Karte mit
 * Vorschau, sonst die schmale Karte). Am Desktop sind beide ausgeblendet.
 */
async function oneHeaderCard(page) {
    const phone = (page.viewportSize()?.width ?? 0) < 1024;
    await expect(page.locator('[aria-controls="plan-summary-more"]').filter({ visible: true })).toHaveCount(phone ? 1 : 0);
}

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
        await oneHeaderCard(page);

        // Alle Namen unter dem Phasenstreifen, auch Taper und Rennen.
        const names = await card.locator('[data-volume-phase-label]').allInnerTexts();
        expect(names.length).toBe(await card.locator('[data-volume-phase]').count());
        expect(names.at(-1)).toBe('Rennen');
        await expect(card.locator('[data-volume-forecast]')).toBeVisible();

        // Der Taper rechnet von der Spitze, die die Zeit hergibt: die Woche vor
        // dem Rennen ist kleiner als die Spitze, auch bei knapper Zeit.
        const km = async (sel) => Number((await card.locator(sel).locator('b').innerText()).replace(/[^\d,]/g, '').replace(',', '.'));
        expect(await km('[data-volume-before]')).toBeLessThan(await km('[data-volume-peak]'));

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
        await oneHeaderCard(page);
    });
});

// Mit dem mutigen Design (ab dem großen Update für alle), aber ohne Vorschau:
// keine Kurve und trotzdem genau eine Kopfkarte. Die Karte hing einmal in der
// v-if-Kette zwischen Ring-Karte und schmaler Karte, dann standen beide da.
test.describe('mutiges Design ohne Vorschau', () => {
    test.use({ serviceWorkers: 'block' });

    test('Ohne Vorschau steht am Telefon genau eine Kopfkarte, auch im mutigen Design', async ({ page }) => {
        await page.route(/\/(plan|events\/\d+\/plan)(\?.*)?$/, async (route) => {
            const response = await route.fetch();
            const body = (await response.text())
                .replace('&quot;bold&quot;:false', '&quot;bold&quot;:true')
                .replace('"bold":false', '"bold":true');
            await route.fulfill({ response, body });
        });
        await page.goto('/plan');
        await page.waitForLoadState('networkidle');
        await expect(page.locator('[data-volume-curve]')).toHaveCount(0);
        await oneHeaderCard(page);
    });
});
