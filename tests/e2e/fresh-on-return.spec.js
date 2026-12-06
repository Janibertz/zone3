// Zurück in die App (06.12.2026, Jan: morgens stand noch „Heute“ vom Vortag).
// Die iOS-App hält die Seite über Nacht im Speicher; useFreshOnReturn lädt sie
// beim Zurückkommen neu, wenn ein neuer Tag ist oder man länger weg war.
import { test, expect } from '@playwright/test';

/** Tab verstecken bzw. zeigen, wie es iOS beim Wechsel der App tut. */
async function setHidden(page, hidden) {
    await page.evaluate((h) => {
        Object.defineProperty(document, 'visibilityState', { configurable: true, get: () => (h ? 'hidden' : 'visible') });
        Object.defineProperty(document, 'hidden', { configurable: true, get: () => h });
        document.dispatchEvent(new Event('visibilitychange'));
    }, hidden);
}

/** Zählt Inertia-Besuche auf die Seite selbst (nicht die API-Abrufe). */
function countVisits(page, path) {
    const visits = [];
    page.on('request', (req) => {
        if (req.headers()['x-inertia'] && new URL(req.url()).pathname === path) visits.push(req.url());
    });
    return visits;
}

test.beforeEach(async ({ page }) => {
    await page.addInitScript(() => localStorage.setItem('pwa_install_dismissed_at', String(Date.now())));
});

test('Heute lädt nach einem neuen Tag beim Zurückkommen neu', async ({ page }) => {
    await page.clock.install({ time: new Date('2026-12-05T21:00:00+01:00') });
    await page.goto('/dashboard');
    await page.waitForLoadState('networkidle');
    const visits = countVisits(page, '/dashboard');

    await setHidden(page, true);
    await page.clock.fastForward('10:00:00'); // über Nacht
    await setHidden(page, false);
    await page.clock.runFor(1000);

    await expect.poll(() => visits.length, { timeout: 10_000 }).toBe(1);
});

test('Kurz weg lädt nichts neu, länger weg schon', async ({ page }) => {
    await page.clock.install({ time: new Date('2026-12-06T10:00:00+01:00') });
    await page.goto('/events');
    await page.waitForLoadState('networkidle');
    const visits = countVisits(page, '/events');

    await setHidden(page, true);
    await page.clock.fastForward('01:00'); // eine Minute
    await setHidden(page, false);
    await page.clock.runFor(1000);
    await page.waitForTimeout(500);
    expect(visits.length).toBe(0);

    await setHidden(page, true);
    await page.clock.fastForward('06:00'); // sechs Minuten
    await setHidden(page, false);
    await page.clock.runFor(1000);
    await expect.poll(() => visits.length, { timeout: 10_000 }).toBe(1);
});

test('Ein Formular lädt nie von selbst neu', async ({ page }) => {
    await page.clock.install({ time: new Date('2026-12-05T21:00:00+01:00') });
    await page.goto('/profile');
    await page.waitForLoadState('networkidle');
    const visits = countVisits(page, '/profile');

    await setHidden(page, true);
    await page.clock.fastForward('10:00:00');
    await setHidden(page, false);
    await page.clock.runFor(1000);
    await page.waitForTimeout(500);
    expect(visits.length).toBe(0);
});

test('Beim Neuladen steht der große Loader über der alten Ansicht', async ({ page }) => {
    await page.clock.install({ time: new Date('2026-12-05T21:00:00+01:00') });
    await page.goto('/dashboard');
    await page.waitForLoadState('networkidle');
    // Neuladen künstlich verlangsamen, damit der Loader sichtbar bleibt.
    await page.route('**/dashboard', async (route) => {
        if (route.request().headers()['x-inertia']) await new Promise((r) => setTimeout(r, 1500));
        await route.continue();
    });

    await setHidden(page, true);
    await page.clock.fastForward('10:00:00');
    await setHidden(page, false);

    const loader = page.getByRole('status').filter({ hasText: 'Dein Tag wird geladen' });
    await expect(loader).toBeVisible();
    await page.clock.runFor(1000);
    await page.clock.resume();
    await expect(loader).toBeHidden({ timeout: 10_000 });
});
