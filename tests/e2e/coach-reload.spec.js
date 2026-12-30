// Ändert der Coach den Plan, zieht die Seite dahinter sofort nach (Jan,
// 15.12.2026: im Browser stand der alte Plan, bis man von Hand neu lud).
// Der Chat bleibt dabei offen. Die Antwort des Coaches ist hier nachgebaut,
// es läuft kein Modell.
import { test, expect } from '@playwright/test';
import { dismissPointsMoment } from './helpers.js';

const visible = (page, text) => page.getByText(text).filter({ visible: true }).first();

async function tapUntil(page, target, done) {
    await page.waitForLoadState('networkidle');
    await expect(async () => {
        if (!(await done())) await target().click({ timeout: 2_000 });
        expect(await done()).toBe(true);
    }).toPass({ timeout: 20_000, intervals: [500, 1_000, 2_000] });
}

test.beforeEach(async ({ page }) => {
    await page.addInitScript(() => localStorage.setItem('pwa_install_dismissed_at', String(Date.now())));
    await dismissPointsMoment(page);
});

/** Zählt Inertia-Besuche auf die Seite selbst (nicht die API-Abrufe). */
function countVisits(page, path) {
    const visits = [];
    page.on('request', (req) => {
        if (req.headers()['x-inertia'] && new URL(req.url()).pathname === path) visits.push(req.url());
    });
    return visits;
}

async function fakeCoach(page, actions) {
    await page.route('**/api/coach/chat', (route) => route.fulfill({ json: { message_id: 999999 } }));
    await page.route('**/api/coach/chat/999999/reply', (route) => route.fulfill({
        json: { pending: false, response: 'Erledigt, der Lauf steht jetzt am Donnerstag.', actions_taken: actions, timestamp: new Date().toISOString() },
    }));
}

async function ask(page) {
    await page.goto('/dashboard');
    await page.waitForLoadState('networkidle');
    await tapUntil(page, () => page.getByRole('button', { name: /Chat mit|Frag/ }).filter({ visible: true }).first(),
        () => visible(page, /Willkommen im Testkonto/).isVisible());
    const visits = countVisits(page, '/dashboard');
    const input = page.locator('textarea').filter({ visible: true }).first();
    await input.fill('Leg den Lauf bitte auf Donnerstag');
    await page.getByRole('button', { name: 'Senden' }).filter({ visible: true }).first().click();
    await expect(visible(page, /der Lauf steht jetzt am Donnerstag/)).toBeVisible({ timeout: 10_000 });
    return visits;
}

test('Nach einer Planänderung des Coaches lädt die Seite neu, der Chat bleibt offen', async ({ page }) => {
    await fakeCoach(page, [{ type: 'plan_change', label: 'Verschoben auf Donnerstag: Lockerer Lauf', reload: true }]);
    const visits = await ask(page);

    await expect.poll(() => visits.length, { timeout: 10_000 }).toBeGreaterThanOrEqual(1);
    await page.waitForLoadState('networkidle');
    await expect(visible(page, /der Lauf steht jetzt am Donnerstag/)).toBeVisible();
});

test('Eine Antwort ohne Änderung lädt nichts neu', async ({ page }) => {
    await fakeCoach(page, []);
    const visits = await ask(page);
    await page.waitForTimeout(1000);
    expect(visits.length).toBe(0);
});
