// Die Startseite hat zwei Fassungen (Jan, 29.12.2026): den alten Stand
// (schwarz, Blau) und die mutige (Papier/Nacht, folgt dem Gerät). Welche ein
// Besucher sieht, sagt die Route über `BigUpdate` als Prop `bold`. In der
// Testdatenbank ist kein Zeitpunkt gesetzt, ein Gast bekommt also den alten
// Stand; für die neue Fassung dreht der Test `bold` in der Antwort des Servers
// um, wie `preview.spec.js`. Die Datenbank bleibt, wie sie ist.
//
// Im Lauf „nach dem Update“ (`E2E_BIG_UPDATE=1`, siehe helpers.js) ist der
// Zeitpunkt erreicht: ein Gast bekommt die mutige Fassung ohne Umdrehen, der
// alte Stand bleibt über `/?mutig=0` erreichbar.
import { test, expect } from '@playwright/test';
import { BIG_UPDATE } from './helpers.js';

const IGNORED = [/openfreemap\.org/, /Failed to load resource: net::ERR_/];

// Als Gast, und am Service Worker vorbei (sonst sieht `page.route` nichts).
test.use({ storageState: { cookies: [], origins: [] }, serviceWorkers: 'block' });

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

async function turnBoldOn(page) {
    await page.route(/127\.0\.0\.1:8123\/(\?.*)?$/, async (route) => {
        const response = await route.fetch();
        const body = (await response.text())
            .replaceAll('&quot;bold&quot;:false', '&quot;bold&quot;:true')
            .replaceAll('"bold":false', '"bold":true');
        await route.fulfill({ response, body });
    });
}

/** Die Breiten je Projekt: am Telefon 320 und 390, am Desktop 1440. */
function widths(isMobile) {
    return isMobile ? [320, 390] : [1440];
}

async function expectNoSidewaysScroll(page, label) {
    const wide = await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
    expect(wide, `${label}: nichts läuft seitlich aus dem Bild`).toBeLessThanOrEqual(1);
}

async function expectEssentials(page) {
    await expect(page.getByRole('heading', { level: 1 })).toContainText('Halbmarathon');
    await expect(page.getByRole('link', { name: 'Jetzt kostenlos starten' }).filter({ visible: true }).first()).toBeVisible();
    await expect(page.getByRole('img', { name: 'Laden im App Store' }).filter({ visible: true }).first()).toBeVisible();

    const footer = page.locator('footer');
    await footer.scrollIntoViewIfNeeded();
    for (const name of ['Ratgeber', 'Neu in Zone3', 'FAQ', 'Datenschutz', 'Nutzungsbedingungen', 'Impressum', 'Anmelden']) {
        await expect(footer.getByRole('link', { name, exact: true })).toBeVisible();
    }
    await expect(footer.getByRole('link', { name: /RepDB/ })).toBeVisible();
    await expect(page.locator('#freunde')).toHaveCount(1);
}

test('Die Startseite zeigt einem Gast vor dem Zeitpunkt den alten Stand, danach die mutige Fassung', async ({ page, isMobile }) => {
    for (const width of widths(isMobile)) {
        await page.setViewportSize({ width, height: isMobile ? 760 : 900 });

        // Was der Zeitpunkt sagt: vorher alt, danach mutig, ohne Zutun des Gasts.
        await page.goto('/');
        await expect(page.locator('[data-landing-bold]')).toHaveCount(BIG_UPDATE ? 1 : 0);
        await expect(page.locator('.lp.dark')).toHaveCount(BIG_UPDATE ? 0 : 1);

        // Der alte Stand selbst: vor dem Zeitpunkt die Seite, wie sie kam,
        // danach über `/?mutig=0` (das zeigt ihn immer).
        if (BIG_UPDATE) await page.goto('/?mutig=0');
        await expect(page.locator('[data-landing-bold]')).toHaveCount(0);
        await expect(page.locator('.lp.dark')).toHaveCount(1);
        // Der alte Stand behält seine Kapitelmarke.
        await expect(page.getByText('km 15 · Neu im Dezember')).toHaveCount(1);
        await expectEssentials(page);
        await expectNoSidewaysScroll(page, `alt ${width}`);
    }
});

test('Ein Gast erzwingt die mutige Startseite nicht über die Adresse', async ({ page }) => {
    // Prüft den Stand vor dem Zeitpunkt: danach bekommt jeder Gast die mutige
    // Fassung, und über die Adresse ist nichts mehr zu erzwingen.
    test.skip(BIG_UPDATE, 'Nach dem großen Update sieht jeder Gast die mutige Startseite; die Sperre von /?mutig=1 gilt nur davor.');
    await page.goto('/?mutig=1');

    await expect(page.locator('[data-landing-bold]')).toHaveCount(0);
    await expect(page.locator('.lp.dark')).toHaveCount(1);
});

for (const scheme of ['light', 'dark']) {
    const name = scheme === 'light' ? 'Papier' : 'Nacht';
    const ground = scheme === 'light' ? 'rgb(245, 241, 234)' : 'rgb(11, 11, 18)';

    test(`Die mutige Startseite steht in ${name}, wenn das Gerät es so will`, async ({ page, isMobile }) => {
        await page.emulateMedia({ colorScheme: scheme });
        await turnBoldOn(page);

        for (const width of widths(isMobile)) {
            await page.setViewportSize({ width, height: isMobile ? 760 : 900 });
            await page.goto('/');

            const bold = page.locator('[data-landing-bold]');
            await expect(bold).toHaveCount(1);
            await expect(page.locator('.lp.dark')).toHaveCount(0);
            // Die Seite folgt dem Gerät: Papier hell, Nacht dunkel.
            await expect(bold).toHaveCSS('background-color', ground);
            expect(await page.evaluate(() => document.documentElement.classList.contains('dark'))).toBe(scheme === 'dark');

            await expect(page.getByRole('heading', { level: 1 })).toContainText('2:00');
            // Aktion ist Orange mit dunkler Schrift, „Anmelden“ bleibt neutral.
            const cta = page.locator('[data-landing-cta]');
            await expect(cta).toBeVisible();
            await expect(cta).toHaveCSS('background-color', 'rgb(255, 122, 26)');
            await expect(cta).toHaveCSS('color', 'rgb(11, 11, 18)');
            await expect(page.locator('header').getByRole('link', { name: 'Anmelden' })).toBeVisible();

            await expect(page.getByText('14,5 von 42,5 km')).toBeAttached();
            await expect(page.getByText('Bereit: niedrig')).toBeAttached();
            // Die Kapitelmarke nennt das Kapitel, keinen Monat (Jan, 30.12.2026).
            await expect(bold.getByText('km 15 · Dein Training', { exact: true })).toHaveCount(1);
            await expect(bold.getByText('Neu im Dezember')).toHaveCount(0);

            await expectEssentials(page);
            await expectNoSidewaysScroll(page, `${name} ${width}`);

            // Der Weg zum Anmelden geht.
            const start = page.locator('#mitmachen').getByRole('link', { name: 'Jetzt kostenlos starten' });
            await start.scrollIntoViewIfNeeded();
            await expect(start).toBeVisible();
            await expect(start).toHaveAttribute('href', /\/login$/);
        }
    });
}
