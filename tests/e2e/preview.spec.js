// Vorschau je Konto (Jan, 23.12.2026): Umbauten hinter `usePreview()` sieht
// das Testkonto nicht. Dieser Test schaltet die Vorschau für die Seite ein,
// indem er `auth.preview` in der Antwort des Servers umdreht — das Konto und
// die Datenbank bleiben, wie sie sind, die übrigen Tests prüfen weiter den
// Stand ohne Vorschau.
import { test, expect } from '@playwright/test';

const IGNORED = [/openfreemap\.org/, /Failed to load resource: net::ERR_/];

// Der Service Worker lädt die erste Seite neu und holt sie dann selbst: an
// ihm vorbei sieht `page.route` die Antwort nicht.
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

    // Erste Seite (HTML mit eingebetteten Props) und Inertia-Antworten (JSON).
    await page.route('**/dashboard', async (route) => {
        const response = await route.fetch();
        const body = (await response.text())
            .replace('&quot;preview&quot;:false', '&quot;preview&quot;:true')
            .replace('"preview":false', '"preview":true');
        await route.fulfill({ response, body });
    });
});

test.afterEach(async () => {
    expect(problems, problems.join('\n')).toEqual([]);
});

test('Vorschau: Heute zeigt unten das mutige Design am Telefon, am Desktop den alten Stand', async ({ page, isMobile }) => {
    await page.goto('/dashboard');

    const week = page.getByTestId('bold-week');
    const next = page.getByTestId('bold-next');
    const last = page.getByTestId('bold-last').first();
    const body = page.getByTestId('bold-body');

    if (!isMobile) {
        // Der Desktop bekommt seine eigene Mockup-Runde: bis dahin unverändert.
        await expect(week).toBeHidden();
        await expect(next).toBeHidden();
        await expect(page.getByRole('region', { name: 'Deine Woche' }).filter({ visible: true })).toHaveCount(1);
        return;
    }

    // Körper schweigt beim Testkonto: dort fragt die Checkliste nach der Tagesform.
    expect(await body.count()).toBeLessThanOrEqual(1);
    await expect(week).toBeVisible();
    await expect(week.getByRole('listitem')).toHaveCount(7);
    await expect(week.getByText('Testdev-Halbmarathon')).toBeVisible();
    await expect(next).toBeVisible();
    await expect(next.getByRole('listitem').first()).toBeVisible();
    await expect(last).toBeVisible();
    // Der alte Stand steht am Telefon nicht daneben.
    await expect(page.getByRole('region', { name: 'Deine Woche' }).filter({ visible: true })).toHaveCount(1);

    // Nichts läuft aus dem Bildschirm.
    const wide = await page.evaluate(() => document.documentElement.scrollWidth > window.innerWidth + 1);
    expect(wide).toBe(false);

    // Eine Kachel führt in die Details der Einheit.
    await next.getByRole('listitem').first().click();
    await expect(page).toHaveURL(/\/events\/\d+\/plan\?open=\d+/);
});
