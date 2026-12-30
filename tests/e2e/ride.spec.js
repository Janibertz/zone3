// Zone3 Ride (Paket R1, 23.12.2026): eine Radeinheit mit dem Simulator im
// Zeitraffer fahren. Kein Bluetooth, kein Trainer: der Simulator hat dieselbe
// Form wie der Bluetooth-Treiber und folgt dem Ziel. Geprüft wird der Weg
// Start → Bühne → Pause → Auswertung → Aktivität.
import { test, expect } from '@playwright/test';
import { dismissPointsMoment } from './helpers.js';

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
    await dismissPointsMoment(page);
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

    // Töne lassen sich in der Fahrt aus- und einschalten.
    await expect(page.locator('[data-ride-sound]')).toHaveAttribute('aria-pressed', 'true');
    await page.locator('[data-ride-sound]').click();
    await expect(page.locator('[data-ride-sound]')).toHaveAttribute('aria-pressed', 'false');
    await page.locator('[data-ride-sound]').click();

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

    // Live-Ansicht am iPhone: dasselbe Konto sieht die Fahrt auf Heute und steuert sie.
    await page.keyboard.press('Space');
    await expect(page.locator('[data-ride-paused]')).toBeVisible();
    const phone = await page.context().newPage();
    await phone.goto('/dashboard');
    await expect(phone.locator('[data-ride-live-card]')).toContainText('Sweet Spot', { timeout: 15_000 });
    await phone.locator('[data-ride-live-open]').click();
    await expect(phone.locator('[data-ride-live]')).toHaveAttribute('data-phase', 'paused', { timeout: 15_000 });
    await expect(phone.locator('[data-ride-live-power]')).toHaveText(/\d+\s*W/);
    await phone.screenshot({ path: 'test-results/ride-live-pause-' + test.info().project.name + '.png' });
    // „Weiter“ am iPhone lässt den Laptop weiterfahren, „Schwerer“ stellt ihn 5 % höher.
    await phone.locator('[data-ride-live-pause]').click();
    await expect(page.locator('[data-ride-paused]')).toBeHidden({ timeout: 10_000 });
    await expect(phone.locator('[data-ride-live]')).toHaveAttribute('data-phase', 'riding', { timeout: 10_000 });
    await expect(phone.locator('[data-ride-live-harder]')).toBeEnabled();
    await phone.locator('[data-ride-live-harder]').click();
    await expect(page.locator('[data-ride-erg]')).toContainText('105 %', { timeout: 10_000 });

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

    // Am iPhone steht jetzt die Auswertung.
    await expect(phone.locator('[data-ride-live-done]')).toBeVisible({ timeout: 15_000 });
    await expect(phone.locator('[data-ride-live-score]')).toHaveText(/Soll\/Ist \d+/);
    await phone.screenshot({ path: 'test-results/ride-live-fertig-' + test.info().project.name + '.png' });
    await phone.close();

    await expect(page.locator('[data-ride-fit]')).toBeVisible();
    await page.locator('[data-ride-finish]').click();
    await expect(page).toHaveURL(/\/activities\/\d+/);
    // Soll und Ist der Fahrt: im mutigen Design klappt ein Tipp auf den Wert
    // sie auf (Telefon: Sticker, Desktop: Wert im Kopf), im alten Stand stehen sie offen da.
    const done = page.getByText('gefahren').filter({ visible: true }).first();
    const score = page.getByTestId('bold-score').getByRole('button')
        .or(page.getByTestId('bold-score-desk')).filter({ visible: true }).first();
    await expect(done.or(score).first()).toBeVisible();
    if (!await done.isVisible() && await score.getAttribute('aria-expanded') === 'false') await score.click();
    await expect(page.getByText('gefahren').filter({ visible: true }).first()).toBeVisible();
    // Der Verlauf einer Fahrt zeigt Watt, Puls und Trittfrequenz.
    for (const name of ['Watt', 'Puls', 'Tritt']) {
        await expect(page.getByRole('tab', { name, exact: true }).filter({ visible: true }).first()).toBeVisible();
    }
    await page.screenshot({ path: 'test-results/ride-aktivitaet-' + test.info().project.name + '.png', fullPage: true });

    // In der App lädt die WebView keine Dateien: dort geht die FIT-Datei an das Teilen-Menü.
    await page.evaluate(() => {
        window.Capacitor = { isNativePlatform: () => true, getPlatform: () => 'ios', Plugins: {} };
        window.__shared = null;
        navigator.canShare = () => true;
        navigator.share = async ({ files }) => { window.__shared = { name: files[0].name, size: files[0].size }; };
    });
    await page.locator('[data-ride-fit]').filter({ visible: true }).first().click();
    await expect.poll(() => page.evaluate(() => window.__shared?.name ?? '')).toMatch(/\.fit$/);
    expect(await page.evaluate(() => window.__shared.size)).toBeGreaterThan(500);
});

// FTP-Test (24.12.2026): Ich → Rad → Rampentest. Der Simulator schafft höchstens
// 260 W, die Rampe endet deshalb von selbst; das Ergebnis ist ein Vorschlag.
test('Zone3 Ride: der Rampentest endet von selbst und schlägt eine FTP vor', async ({ page }) => {
    test.setTimeout(120_000);
    await page.goto('/mehr/rad');
    await page.waitForLoadState('networkidle');
    await expect(async () => {
        if (!/\/ride\/\d+/.test(page.url())) await page.locator('[data-ftp-test="ftp_ramp"]').click({ timeout: 2_000 });
        await expect(page).toHaveURL(/\/ride\/\d+$/, { timeout: 4_000 });
    }).toPass({ timeout: 20_000 });

    await expect(page.locator('[data-ride-card]')).toContainText('FTP-Rampentest');
    await expect(page.locator('[data-ride-test-text]')).toContainText('75 %');

    await page.goto(`${new URL(page.url()).pathname}?sim=1&speed=60&max=260`);
    await expect(page.locator('[data-ride-go]')).toBeEnabled();
    await page.locator('[data-ride-go]').click();
    await expect(page.locator('[data-ride]')).toHaveAttribute('data-phase', 'riding');

    // In der Rampe: feste Watt, statt der Feinstellung der Knopf zum Aufhören.
    await expect(page.locator('[data-ride-headline]')).toContainText('Stufe', { timeout: 20_000 });
    await expect(page.locator('[data-ride-end-test]')).toBeVisible();
    await expect(page.locator('[data-ride-less]')).toBeHidden();

    await expect(page.locator('[data-ride-done]')).toBeVisible({ timeout: 60_000 });
    const ftp = Number((await page.locator('[data-ride-ftp-new]').innerText()).replace(/\D/g, ''));
    // Beste Minute knapp 260 W, davon 75 %.
    expect(ftp).toBeGreaterThan(185);
    expect(ftp).toBeLessThan(200);

    await page.locator('[data-ride-ftp-accept]').click();
    await expect(page.locator('[data-ride-ftp-accepted]')).toContainText(`${ftp} W`);
});

// Rad-Katalog (24.12.2026): die Vorlagen stehen im Wizard nach Kategorie.
test('Workouts: der Rad-Katalog steht nach Kategorien im Wizard', async ({ page }) => {
    await page.goto('/workouts/new');
    await page.waitForLoadState('networkidle');
    await expect(async () => {
        await page.getByRole('button', { name: /Rad/ }).first().click({ timeout: 2_000 });
        await expect(page.locator('[data-template-group]').first()).toBeVisible({ timeout: 2_000 });
    }).toPass({ timeout: 20_000 });
    await expect(page.locator('[data-template-group]')).toHaveText(['Locker und Grundlage', 'Tempo', 'Sweet Spot', 'Schwelle', 'Over-Under', 'VO2max', 'Kurz und hart', 'Sprints', 'Gemischt']);
    await expect(page.getByText('Schwellen-Treppe')).toBeVisible();
});

// Schalter „Ohne ERG fahren“ im Builder (25.12.2026): nur mit Zone3 Ride und nur an Belastung und Pause.
test('Workouts: ein Radabschnitt lässt sich im Builder auf „Ohne ERG“ stellen', async ({ page }) => {
    await page.goto('/workouts');
    await page.waitForLoadState('networkidle');
    const id = await page.evaluate(() => {
        const props = JSON.parse(document.getElementById('app').dataset.page).props;
        return (props.workouts.data ?? props.workouts).find((w) => w.type === 'bike')?.id;
    });
    expect(id).toBeTruthy();
    await page.goto(`/workouts/${id}/edit`);
    await page.waitForLoadState('networkidle');
    await expect(async () => {
        await page.getByText('Intervalle', { exact: false }).filter({ visible: true }).first().click({ timeout: 2_000 });
        await expect(page.locator('[data-bike-free]').first()).toBeVisible({ timeout: 2_000 });
    }).toPass({ timeout: 20_000 });
    const box = page.locator('[data-bike-free] input').first();
    await box.check();
    await expect(box).toBeChecked();
});
