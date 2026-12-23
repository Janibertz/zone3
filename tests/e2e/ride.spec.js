// Zone3 Ride (Paket R1, 23.12.2026): eine Radeinheit mit dem Simulator im
// Zeitraffer fahren. Kein Bluetooth, kein Trainer: der Simulator hat dieselbe
// Form wie der Bluetooth-Treiber und folgt dem Ziel. Geprüft wird der Weg
// Start → Bühne → Pause → Auswertung → Aktivität.
import { test, expect } from '@playwright/test';

let problems;

test.beforeEach(async ({ page }) => {
    problems = [];
    page.on('pageerror', (e) => problems.push(`JS-Fehler: ${e.message}`));
    page.on('console', (msg) => {
        if (msg.type() !== 'error') return;
        if (/Failed to load resource: net::ERR_|openfreemap/.test(msg.text())) return;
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

/**
 * Der Weg des Athleten: Kachel unter „Als Nächstes“ → Details → „Jetzt fahren“.
 * Liefert die Adresse der Fahrseite.
 */
async function rideUrl(page) {
    // Die Fahrt erledigt die Einheit, und beide Projekte teilen sich die Datenbank: je Projekt eine eigene.
    const title = test.info().project.name === 'desktop' ? 'Sweet Spot am Abend' : 'Sweet Spot 2 × 3';
    await page.goto('/dashboard');
    await page.waitForLoadState('networkidle');
    const start = page.locator('[data-ride-start]').filter({ visible: true }).first();
    await expect(async () => {
        if (!(await start.isVisible())) {
            await page.getByRole('list', { name: 'Nächste Einheiten' }).getByRole('listitem')
                .filter({ hasText: title }).first().click({ timeout: 2_000 });
        }
        await expect(start).toBeVisible({ timeout: 2_000 });
    }).toPass({ timeout: 20_000, intervals: [500, 1_000, 2_000] });
    const href = await start.getAttribute('href');
    expect(href).toMatch(/\/ride\/\d+$/);
    return new URL(href, 'http://127.0.0.1:8123').pathname;
}

test('Zone3 Ride: Start zeigt Einheit und Geräte', async ({ page }) => {
    await page.goto(await rideUrl(page));
    await expect(page.locator('[data-ride-card]')).toContainText('Sweet Spot');
    await expect(page.locator('[data-ride-devices]')).toBeVisible();
    // Ohne Trainer kein Start.
    await expect(page.locator('[data-ride-go]')).toBeDisabled();
});

test('Zone3 Ride: eine Fahrt mit dem Simulator endet in der Auswertung', async ({ page }) => {
    test.setTimeout(90_000);
    await page.goto(`${await rideUrl(page)}?sim=1&speed=60`);
    await expect(page.locator('[data-ride-go]')).toBeEnabled();
    await page.locator('[data-ride-go]').click();

    await expect(page.locator('[data-ride]')).toHaveAttribute('data-phase', 'riding');
    await expect(page.locator('[data-ride-watts]')).toBeVisible();
    await expect(page.locator('[data-ride-target]')).toHaveText(/\d+ W/);

    // Pause von Hand und weiter.
    await page.locator('[data-ride-pause]').click();
    await expect(page.locator('[data-ride-paused]')).toBeVisible();
    await page.locator('[data-ride-resume]').click();

    // Tasten (Fernbedienung, BikeControl mit Zwift Click): Pfeil hoch = 5 % schwerer, runter = zurück, Leertaste = Pause.
    await expect(page.locator('[data-ride]')).toHaveAttribute('data-phase', 'riding');
    await page.keyboard.press('ArrowUp');
    await expect(page.locator('[data-ride-erg]')).toContainText('105 %');
    await page.keyboard.press('ArrowDown');
    await expect(page.locator('[data-ride-erg]')).not.toContainText('%');
    await page.keyboard.press('Space');
    await expect(page.locator('[data-ride-paused]')).toBeVisible();
    await page.keyboard.press('Space');
    await expect(page.locator('[data-ride-paused]')).toBeHidden();

    // Schwebendes Werte-Fenster, wo der Browser es kann: öffnet mit den Werten der Fahrt und schließt wieder.
    if (await page.evaluate(() => 'documentPictureInPicture' in window)) {
        await page.locator('[data-ride-float]').click();
        await expect.poll(() => page.evaluate(() => window.documentPictureInPicture.window?.document.querySelector('[data-f="target"]')?.textContent ?? '')).toMatch(/\d+ W/);
        await page.locator('[data-ride-float]').click();
        await expect.poll(() => page.evaluate(() => window.documentPictureInPicture.window === null)).toBe(true);
    }
    await expect(page.locator('[data-ride]')).toHaveAttribute('data-phase', 'riding');

    // 11 Minuten im Zeitraffer: gut 11 Sekunden.
    await expect(page.locator('[data-ride-done]')).toBeVisible({ timeout: 40_000 });
    await expect(page.locator('[data-ride-score]')).toHaveText(/\d+/);

    await page.locator('[data-ride-finish]').click();
    await expect(page).toHaveURL(/\/activities\/\d+/);
    await expect(page.getByText('gefahren').filter({ visible: true }).first()).toBeVisible();
});
