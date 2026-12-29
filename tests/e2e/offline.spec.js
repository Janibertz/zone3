// Ohne Netz weiter (28.12.2026, Mockup „Zone3 Wartung und Offline“): Heute
// kommt aus dem gespeicherten Stand, die Tagesform wartet auf dem Gerät und
// geht von selbst raus, sobald wieder Netz da ist.
import { test, expect } from '@playwright/test';

// Eigenes Konto (testdev:create): die Tagesform von heute stört sonst die anderen Tests.
test.use({ storageState: { cookies: [], origins: [] } });

test.beforeEach(async ({ page }) => {
    await page.addInitScript(() => localStorage.setItem('pwa_install_dismissed_at', String(Date.now())));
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
    await page.locator('#email').fill('testoffline@zone3.test');
    await page.locator('#password').fill('testoffline-passwort');
    await page.locator('#password').press('Enter');
    await page.waitForURL(/\/dashboard/);
}

test('Ohne Netz: Heute aus dem Speicher, Tagesform wartet und geht danach raus', async ({ page, context }, testInfo) => {
    await login(page);
    await page.waitForFunction(() => navigator.serviceWorker?.controller, null, { timeout: 15_000 });
    await page.waitForLoadState('networkidle');
    // Jetzt kontrolliert der Service Worker die Seite und merkt sich Heute.
    await page.reload();
    await page.waitForLoadState('networkidle');

    await context.setOffline(true);
    await page.goto('/dashboard?tagesform=1');

    const chip = page.locator('[data-offline-chip], [data-offline-box]').filter({ visible: true });
    await expect(chip).toContainText('Offline');
    await expect(page.getByText(/Halbmarathon|Marathon|Rennen/).filter({ visible: true }).first()).toBeVisible();

    // Die Tagesform von heute trägt nur der erste Lauf ein (iPhone), der Desktop
    // sähe sie schon und bekäme den Check-in nicht mehr angeboten.
    if (testInfo.project.name !== 'iphone') {
        await context.setOffline(false);
        return;
    }

    for (const [scale, value] of [['Energie', '8'], ['Stimmung', '7'], ['Schlaf', '7'], ['Muskelkater', '3'], ['Stress', '4']]) {
        await page.getByRole('radiogroup', { name: scale }).getByRole('radio', { name: value, exact: true }).click();
    }
    await page.getByRole('button', { name: 'Speichern', exact: true }).click();
    await expect(page.locator('[data-wellbeing-queued]')).toBeVisible();
    await page.getByRole('button', { name: 'Fertig', exact: true }).click();
    await expect(chip).toBeVisible();

    // Der Coach braucht Internet.
    await context.setOffline(false);
    await expect(page.locator('[data-online-toast]')).toContainText('Wieder online');
    await expect(page.locator('[data-online-toast]')).toContainText('1 Eintrag übertragen');

    const res = await page.request.get('/api/wellbeing/today', { headers: { Accept: 'application/json' } });
    expect((await res.json()).energy_level).toBe(8);
});

// Flugmodus in der iOS-App (29.12.2026): `navigator.onLine` bleibt dort true,
// das Ereignis `offline` kommt nicht. Die Seite fragt selbst nach und meldet sich.
test('Keine Antwort mehr: die Seite sagt „Keine Verbindung“ und danach „Wieder online“', async ({ page }) => {
    await login(page);
    await page.waitForLoadState('networkidle');

    await page.route('**/wartung/status', (route) => route.abort('internetdisconnected'));
    await page.evaluate(() => document.dispatchEvent(new Event('visibilitychange')));
    await expect(page.locator('[data-online-toast]')).toContainText('Keine Verbindung');
    await expect(page.locator('[data-offline-chip], [data-offline-box]').filter({ visible: true })).toContainText('Offline');

    await page.unroute('**/wartung/status');
    await page.evaluate(() => document.dispatchEvent(new Event('visibilitychange')));
    await expect(page.locator('[data-online-toast]')).toContainText('Wieder online');
});

// Neustart des Webservers (29.12.2026): Cloudflare antwortet mit 521. Ohne
// Service Worker (iOS-App bis zum nächsten Build) legte Inertia die Fehlerseite
// als weißes Fenster über Heute. Jetzt gilt das wie kein Netz.
test.describe('Server nicht erreichbar', () => {
    test.use({ serviceWorkers: 'block' });

    test('Eine 521 von Cloudflare zeigt kein Fenster, sondern „Nicht erreichbar“', async ({ page }) => {
        await login(page);
        await page.waitForLoadState('networkidle');
        await page.route('**/plan', (route) => (route.request().headers()['x-inertia']
            ? route.fulfill({ status: 521, contentType: 'text/html', body: '<html><body><h1>Web server is down</h1>Error code 521</body></html>' })
            : route.continue()));

        await page.locator('a[href$="/plan"]').filter({ visible: true }).first().click();

        const chip = page.locator('[data-offline-chip], [data-offline-box]').filter({ visible: true });
        await expect(chip).toContainText('Nicht erreichbar');
        await expect(page.getByText('Web server is down')).toHaveCount(0);

        await page.unroute('**/plan');
        await page.locator('a[href$="/plan"]').filter({ visible: true }).first().click();
        await expect(chip).toHaveCount(0);
    });
});
