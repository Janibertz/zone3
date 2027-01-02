// „Dein Plan steht“ mit Passt und Ändern (Schritt 6, Jan 02.01.2027): drei
// Karten statt der Zeilen, nur mit Vorschau. Als `testpunkte`: sein erster Plan
// ist so frisch wie die Datenbank der Browser-Tests. „Passt“ geht an den
// Server (schreibt nur den Haken); Startumfang und Schwelle beantwortet der
// Test selbst, weil sie den Plan bzw. die Tempi für alle anderen Tests ändern
// würden (das prüft FirstPlanReadingsTest). Ohne Vorschau: die alten Zeilen.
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

/** Die Seite „Dein Plan steht“ des aktiven Rennens. */
async function firstPlanPage(page) {
    await page.goto('/plan');
    await page.waitForLoadState('networkidle');
    const id = new URL(page.url()).pathname.match(/\/events\/(\d+)\/plan/)?.[1];
    expect(id, 'Kein aktiver Plan').toBeTruthy();
    await page.goto(`/plan/erster/${id}`);
    await page.waitForLoadState('networkidle');
    return id;
}

test.describe('mit Vorschau', () => {
    test.use({ storageState: { cookies: [], origins: [] }, serviceWorkers: 'block' });

    test.beforeEach(async ({ page }) => {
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

    test('Die drei Karten lassen sich bestätigen und ändern', async ({ page }) => {
        await firstPlanPage(page);
        await expect(page).toHaveURL(/\/plan\/erster\/\d+/);
        const cards = page.locator('[data-first-readings]').filter({ visible: true });
        await expect(cards).toHaveCount(1);
        await expect(cards.locator('[data-reading="runs"]')).toHaveCount(1);
        await expect(cards.locator('[data-reading="start"]')).toHaveCount(1);
        await expect(cards.locator('[data-reading="threshold"]')).toHaveCount(1);
        await noSideways(page);

        // Passt: die Karte trägt danach den Haken (iPhone und Desktop teilen
        // sich die Datenbank, beim zweiten Projekt steht er schon da).
        const runs = cards.locator('[data-reading="runs"]');
        if ((await runs.getAttribute('data-reading-state')) === 'open') {
            await runs.locator('[data-reading-ok]').click();
        }
        await expect(runs).toHaveAttribute('data-reading-state', 'ok');
        await expect(runs.locator('[data-reading-ok]')).toHaveCount(0);

        // Startumfang: −15 min, Übernehmen, die Seite wartet auf den Plan.
        await page.route(/\/plan\/erster\/\d+\/start$/, async (route) => {
            const readings = JSON.parse(await page.evaluate(() => JSON.stringify(JSON.parse(document.getElementById('app').dataset.page).props.readings)));
            const start = readings.find((r) => r.key === 'start');
            start.state = 'changed';
            await route.fulfill({ json: { replanning: true, readings } });
        });
        let polled = 0;
        await page.route(/\/events\/\d+\/plan\/generate-status/, async (route) => {
            polled += 1;
            await route.fulfill({ json: polled < 2 ? { status: 'generating', progress: null } : { status: 'ready', outcome: 'changed' } });
        });
        const start = cards.locator('[data-reading="start"]');
        await start.locator('[data-reading-change]').click();
        const shown = start.locator('[data-reading-minutes]');
        if (await shown.count()) {
            const before = await shown.innerText();
            // Ohne Änderung gibt es nichts zu übernehmen.
            await expect(start.locator('[data-reading-save]')).toBeDisabled();
            await start.getByRole('button', { name: '15 Minuten weniger' }).click();
            await expect(shown).not.toHaveText(before);
        } else {
            await start.locator('[data-reading-level]').first().click();
        }
        await start.locator('[data-reading-save]').click();
        await expect(page.locator('[data-reading-updating]')).toBeVisible();
        await expect(start).toHaveAttribute('data-reading-state', /changed|open|ok/);

        // Schwelle: eine schnellere Bestzeit gilt weiter, die Karte sagt es.
        await page.route(/\/plan\/erster\/\d+\/schwelle$/, async (route) => {
            const readings = JSON.parse(await page.evaluate(() => JSON.stringify(JSON.parse(document.getElementById('app').dataset.page).props.readings)));
            readings.find((r) => r.key === 'threshold').state = 'changed';
            await route.fulfill({ json: { readings, still_applies: { source: 'best_effort', message: 'Deine Bestzeit gilt weiter, weil sie schneller ist (aus 5 km in 20:00 am 20.12.). Deine Tempi bleiben bei 4:05 /km.' } } });
        });
        const threshold = cards.locator('[data-reading="threshold"]');
        await threshold.locator('[data-reading-change]').click();
        await threshold.locator('[data-reading-pace]').fill('4:40');
        await threshold.locator('[data-reading-save]').click();
        await expect(threshold.locator('[data-reading-note]')).toContainText('Deine Bestzeit gilt weiter');

        // Nichts läuft seitlich heraus, auch bei 320 px.
        if ((page.viewportSize()?.width ?? 0) < 1024) {
            const size = page.viewportSize();
            await page.setViewportSize({ width: 320, height: size.height });
            await page.waitForTimeout(150);
            await noSideways(page);
            await page.screenshot({ path: test.info().outputPath('plan-steht-karten-320.png'), fullPage: true });
            await page.setViewportSize(size);
        }
        await page.screenshot({ path: test.info().outputPath('plan-steht-karten.png'), fullPage: true });

        // „Zum ersten Lauf“ bzw. „Zu Heute“ geht ohne Bestätigen.
        await expect(page.getByRole('link', { name: /Zum ersten Lauf|Zu Heute/ }).filter({ visible: true })).toHaveCount(1);
    });
});

test.describe('ohne Vorschau', () => {
    test('Ohne Vorschau steht „Dein Plan steht“ ohne Karten', async ({ page }) => {
        await firstPlanPage(page);
        await expect(page.locator('[data-first-readings]')).toHaveCount(0);
        await expect(page.getByRole('heading', { name: /Dein Plan\s*steht/ }).filter({ visible: true })).toHaveCount(1);
    });
});
