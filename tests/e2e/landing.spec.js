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

/** Wartet, bis das weiche Scrollen der Reihe steht. */
async function settled(row) {
    let before = -1;
    await expect.poll(async () => {
        const now = await row.evaluate((el) => el.scrollLeft);
        const still = now === before;
        before = now;
        return still;
    }, { intervals: [150] }).toBe(true);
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

test('Die App-Bilder der mutigen Startseite lassen sich am Desktop mit Pfeilen durchblättern', async ({ page, isMobile }) => {
    await turnBoldOn(page);

    // Am Desktop auch die Ränder: 900 px (ein Bild je Schritt) und 2800 px,
    // wo nur ein kleiner Rest zu blättern bleibt (dort tat der Pfeil nichts).
    const all = isMobile ? widths(isMobile) : [...new Set([900, ...widths(isMobile), 2800])];
    for (const width of all) {
        await page.setViewportSize({ width, height: isMobile ? 760 : 900 });
        await page.goto('/');
        await expect(page.locator('[data-landing-bold]')).toHaveCount(1);

        const row = page.locator('[data-landing-shots]');
        await row.scrollIntoViewIfNeeded();
        await expect(row.locator('img')).toHaveCount(6);
        const prev = page.locator('[data-landing-shots-prev]');
        const next = page.locator('[data-landing-shots-next]');

        if (isMobile) {
            // Am Telefon wird gewischt: keine Pfeile, der Hinweis bleibt.
            await expect(prev).toBeHidden();
            await expect(next).toBeHidden();
            await expect(page.getByText('Wischen für mehr')).toBeVisible();
            await expectNoSidewaysScroll(page, `App-Bilder ${width}`);
            continue;
        }

        await expect(prev).toBeVisible();
        await expect(next).toBeVisible();
        await expect(prev).toHaveAccessibleName('Vorheriges Bild');
        await expect(next).toHaveAccessibleName('Nächstes Bild');
        for (const button of [prev, next]) {
            const box = await button.boundingBox();
            expect(Math.min(box.width, box.height), 'Pfeil mindestens 44 px').toBeGreaterThanOrEqual(44);
        }
        // Am Anfang geht es nur vorwärts.
        await expect(prev).toBeDisabled();
        await expect(next).toBeEnabled();

        // Das erste Bild steht ganz in der Reihe, auch seine gedrehten Ecken.
        const cut = await row.evaluate((el) => {
            const r = el.getBoundingClientRect();
            const first = el.querySelector('li').getBoundingClientRect();
            return Math.max(r.left - first.left, r.top - first.top, first.bottom - r.bottom);
        });
        expect(cut, 'das erste Bild wird nicht angeschnitten').toBeLessThanOrEqual(0);

        // „Weiter“ bis zum Ende: das letzte Bild steht ganz im sichtbaren Bereich.
        const last = row.locator('li').last();
        await expect(last).not.toBeInViewport({ ratio: 0.99 });
        for (let i = 0; i < 6 && await next.isEnabled(); i++) {
            await next.click();
            await settled(row);
        }
        await expect(next).toBeDisabled();
        await expect(prev).toBeEnabled();
        const hidden = await row.evaluate((el) => {
            const r = el.getBoundingClientRect();
            const l = el.querySelector('li:last-child').getBoundingClientRect();
            return Math.max(l.right - r.right, r.left - l.left);
        });
        expect(hidden, 'das letzte Bild steht ganz in der Reihe').toBeLessThanOrEqual(0);
        await expect(last).toBeInViewport({ ratio: 0.5 });

        // Und zurück an den Anfang.
        for (let i = 0; i < 6 && await prev.isEnabled(); i++) {
            await prev.click();
            await settled(row);
        }
        await expect(prev).toBeDisabled();
        expect(await row.evaluate((el) => el.scrollLeft)).toBeLessThanOrEqual(2);

        await expectNoSidewaysScroll(page, `App-Bilder ${width}`);
    }
});

// Halbmarathon-Rechner oben (Jan, 31.12.2026): erst nur für Konten mit
// Vorschau. `testpunkte` hat die Vorschau, ein Gast sieht ihn nie.
async function loginWithPreview(page) {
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
}

test('Der Rechner oben rechnet aus einer Bestzeit den Halbmarathon, nur mit Vorschau', async ({ page, isMobile }) => {
    await loginWithPreview(page);

    for (const width of widths(isMobile)) {
        await page.setViewportSize({ width, height: isMobile ? 844 : 900 });
        await page.goto('/');
        const calc = page.locator('[data-landing-calc]');
        await expect(calc).toBeVisible();
        await expect(page.locator('.prognose')).toHaveCount(0);

        await calc.locator('[data-calc-distance="10km"]').click();
        await calc.locator('[data-calc-h]').fill('0');
        await calc.locator('[data-calc-m]').fill('50');
        await calc.locator('[data-calc-s]').fill('00');
        await expect(calc.locator('[data-calc-result]')).toHaveText('1:50:52');
        await expect(calc.locator('[data-calc-verdict]')).toHaveText('Unter 2:00 · passt');

        // Eine Zeit, die zur Strecke nicht passt, gibt einen Hinweis statt einer Zahl.
        await calc.locator('[data-calc-m]').fill('2');
        await expect(calc.locator('[data-calc-result]')).toHaveText('–');
        await expect(calc).toContainText('Diese Zeit passt nicht zur Strecke');

        await expectNoSidewaysScroll(page, `Rechner bei ${width} px`);
    }
});

test('Ein Gast sieht den Rechner nicht', async ({ page }) => {
    await turnBoldOn(page);
    await page.goto('/');
    await expect(page.locator('[data-landing-bold]')).toBeVisible();
    await expect(page.locator('[data-landing-calc]')).toHaveCount(0);
});
