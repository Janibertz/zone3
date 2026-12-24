// Teilen auf der Aktivitätsseite richtet sich nach der Sportart (Jan,
// 24.12.2026: eine Radeinheit hieß „Lauf teilen“ und stand vor dem
// Läuferfeld). Das Testkonto hat nur Läufe, darum schreibt der Test die Antwort
// des Servers auf die Sportart um; Konto und Datenbank bleiben, wie sie sind.
import { test, expect } from '@playwright/test';

const IGNORED = [/openfreemap\.org/, /Failed to load resource: net::ERR_/];

// An einem Service Worker vorbei sieht `page.route` die Antwort nicht.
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
    await page.addInitScript(() => localStorage.setItem('pwa_install_dismissed_at', String(Date.now())));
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

for (const [type, title, photo] of [
    ['Run', 'Lauf teilen', 'rennen.jpg'],
    ['VirtualRide', 'Fahrt teilen', 'rad.jpg'],
    ['Swim', 'Schwimmen teilen', 'schwimmen.jpg'],
    ['Hike', 'Aktivität teilen', null],
]) {
    test(`Teilen einer Aktivität kennt die Sportart: ${type}`, async ({ page }) => {
        await page.route((u) => /^\/activities\/\d+$/.test(u.pathname), async (route) => {
            const response = await route.fetch();
            const body = (await response.text())
                .replaceAll('&quot;type&quot;:&quot;Run&quot;', `&quot;type&quot;:&quot;${type}&quot;`)
                .replaceAll('"type":"Run"', `"type":"${type}"`);
            await route.fulfill({ response, body });
        });
        await page.goto('/activities');
        await page.waitForLoadState('networkidle');
        const link = page.locator('a[href*="/activities/"]').filter({ visible: true, hasText: 'Lockerer Lauf' }).first();
        const href = await link.getAttribute('href');
        await page.goto(href);
        await tapUntil(page, () => page.getByRole('button', { name: 'Teilen' }).filter({ visible: true }).first(),
            async () => await page.getByTestId('share-run-sheet').isVisible());
        const sheet = page.getByTestId('share-run-sheet');
        await expect(page.getByText(title, { exact: true })).toBeVisible();
        await expect(sheet.getByAltText('Vorschau des Story-Bilds')).toBeVisible();
        if (photo) {
            await expect(sheet).toHaveAttribute('data-photo', new RegExp(photo));
            await expect(page.getByRole('radio', { name: 'Foto', exact: true })).toBeVisible();
        } else {
            await expect(page.getByRole('radio', { name: 'Foto', exact: true })).toHaveCount(0);
        }
        if (process.env.SHOT_SHARE) await page.screenshot({ path: `/tmp/shots/share_${type}.png` });
    });
}
