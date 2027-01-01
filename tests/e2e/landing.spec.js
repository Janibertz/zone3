// Die Startseite hat zwei Fassungen: den alten Stand (schwarz, Blau) und die
// neue (seit 01.01.2027 die ruhige Seite `LandingCalm`, Papier/Nacht, folgt
// dem Gerät; Jan: „Wir sollten es einfach und intuitiv bauen.“). Welche ein
// Besucher sieht, sagt die Route über `BigUpdate` als Prop `bold`. In der
// Testdatenbank ist kein Zeitpunkt gesetzt, ein Gast bekommt also den alten
// Stand; für die neue Fassung dreht der Test `bold` in der Antwort des Servers
// um, wie `preview.spec.js`. Die Datenbank bleibt, wie sie ist.
//
// Im Lauf „nach dem Update“ (`E2E_BIG_UPDATE=1`, siehe helpers.js) ist der
// Zeitpunkt erreicht: ein Gast bekommt die neue Fassung ohne Umdrehen, der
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

test('Die Startseite zeigt einem Gast vor dem Zeitpunkt den alten Stand, danach die neue Fassung', async ({ page, isMobile }) => {
    for (const width of widths(isMobile)) {
        await page.setViewportSize({ width, height: isMobile ? 760 : 900 });

        // Was der Zeitpunkt sagt: vorher alt, danach neu, ohne Zutun des Gasts.
        await page.goto('/');
        await expect(page.locator('[data-landing-calm]')).toHaveCount(BIG_UPDATE ? 1 : 0);
        await expect(page.locator('.lp.dark')).toHaveCount(BIG_UPDATE ? 0 : 1);

        // Der alte Stand selbst: vor dem Zeitpunkt die Seite, wie sie kam,
        // danach über `/?mutig=0` (das zeigt ihn immer).
        if (BIG_UPDATE) await page.goto('/?mutig=0');
        await expect(page.locator('[data-landing-calm]')).toHaveCount(0);
        await expect(page.locator('.lp.dark')).toHaveCount(1);
        // Der alte Stand behält seine Kapitelmarke.
        await expect(page.getByText('km 15 · Neu im Dezember')).toHaveCount(1);
        await expectEssentials(page);
        await expectNoSidewaysScroll(page, `alt ${width}`);
    }
});

test('Ein Gast erzwingt die neue Startseite nicht über die Adresse', async ({ page }) => {
    // Prüft den Stand vor dem Zeitpunkt: danach bekommt jeder Gast die neue
    // Fassung, und über die Adresse ist nichts mehr zu erzwingen.
    test.skip(BIG_UPDATE, 'Nach dem großen Update sieht jeder Gast die neue Startseite; die Sperre von /?mutig=1 gilt nur davor.');
    await page.goto('/?mutig=1');

    await expect(page.locator('[data-landing-calm]')).toHaveCount(0);
    await expect(page.locator('.lp.dark')).toHaveCount(1);
});

/** Was die neue Seite immer hat (Jan: App-Store-Abzeichen und die Links im Fuß sind Pflicht). */
async function expectCalmEssentials(page) {
    await expect(page.getByRole('heading', { level: 1 })).toContainText('Lauf los');
    await expect(page.getByRole('img', { name: 'Laden im App Store' }).filter({ visible: true }).first()).toBeVisible();

    const footer = page.locator('footer');
    await footer.scrollIntoViewIfNeeded();
    for (const name of ['Ratgeber', 'Neu in Zone3', 'FAQ', 'Zone3 unterstützen', 'Datenschutz', 'Nutzungsbedingungen', 'Impressum', 'Anmelden']) {
        await expect(footer.getByRole('link', { name, exact: true })).toBeVisible();
    }
    await expect(footer.getByRole('link', { name: /RepDB/ })).toBeVisible();
    await expect(footer.getByRole('img', { name: 'Laden im App Store' })).toBeVisible();

    // Werbung nennt Strava und WHOOP nicht; die Laufleiste ist weg.
    const text = await page.locator('[data-landing-calm]').innerText();
    expect(text).not.toMatch(/strava/i);
    expect(text).not.toMatch(/whoop/i);
    expect(text).not.toContain('/ 21,1');
}

for (const scheme of ['light', 'dark']) {
    const name = scheme === 'light' ? 'Papier' : 'Nacht';
    const ground = scheme === 'light' ? 'rgb(245, 241, 234)' : 'rgb(11, 11, 18)';

    test(`Die ruhige Startseite steht in ${name}, wenn das Gerät es so will`, async ({ page, isMobile }) => {
        await page.emulateMedia({ colorScheme: scheme });
        await turnBoldOn(page);

        for (const width of widths(isMobile)) {
            await page.setViewportSize({ width, height: isMobile ? 760 : 900 });
            await page.goto('/');

            const calm = page.locator('[data-landing-calm]');
            await expect(calm).toHaveCount(1);
            await expect(page.locator('.lp.dark')).toHaveCount(0);
            await expect(calm).toHaveCSS('background-color', ground);
            expect(await page.evaluate(() => document.documentElement.classList.contains('dark'))).toBe(scheme === 'dark');

            // Ein Knopf oben, Orange mit dunkler Schrift, direkt zur Anmeldung.
            const cta = page.locator('[data-landing-cta]');
            await expect(cta).toBeVisible();
            await expect(cta).toHaveText('Kostenlos starten');
            await expect(cta).toHaveCSS('background-color', 'rgb(255, 122, 26)');
            await expect(cta).toHaveCSS('color', 'rgb(11, 11, 18)');
            await expect(cta).toHaveAttribute('href', /\/login$/);
            await expect(page.locator('header').getByRole('link', { name: 'Anmelden' })).toBeVisible();

            // Alles andere steht zugeklappt.
            await expect(page.locator('[data-landing-more] details[open]')).toHaveCount(0);

            await expectCalmEssentials(page);
            await expectNoSidewaysScroll(page, `${name} ${width}`);
        }
    });
}

test('Die vier Kacheln wechseln die Antwort, die Wahl geht als Quelle an die Anmeldung', async ({ page, isMobile }) => {
    await turnBoldOn(page);

    for (const width of widths(isMobile)) {
        await page.setViewportSize({ width, height: isMobile ? 760 : 900 });
        await page.goto('/');
        const picker = page.locator('[data-landing-goal]');
        await picker.scrollIntoViewIfNeeded();

        // Anfangs steht „Anfangen“, der Knopf oben trägt noch keine Quelle.
        await expect(picker.locator('[data-goal-answer]')).toHaveAttribute('data-goal-answer', 'anfangen');
        await expect(page.locator('[data-landing-cta]')).toHaveAttribute('href', /\/login$/);

        const answers = {
            anfangen: 'Erst locker. Dann mehr.',
            schneller: 'Dein Tempo, nicht ein Tempo.',
            marathon: 'Vom Renntag rückwärts.',
            ultra: 'Zeit auf den Beinen.',
        };
        for (const [goal, headline] of Object.entries(answers)) {
            await picker.locator(`[data-goal="${goal}"]`).click();
            await expect(picker.locator(`[data-goal="${goal}"]`)).toHaveAttribute('aria-pressed', 'true');
            const answer = picker.locator('[data-goal-answer]');
            await expect(answer).toHaveAttribute('data-goal-answer', goal);
            await expect(answer.getByRole('heading')).toHaveText(headline);
            await expect(answer.locator('[data-goal-cta]')).toHaveAttribute('href', new RegExp(`/login\\?ref=start-${goal}$`));
            // Der Rechner steht nur in „Schneller werden“.
            await expect(picker.locator('[data-landing-calc]')).toHaveCount(goal === 'schneller' ? 1 : 0);
            await expect(page.locator('[data-landing-cta]')).toHaveAttribute('href', new RegExp(`/login\\?ref=start-${goal}$`));
            await expectNoSidewaysScroll(page, `Kachel ${goal} bei ${width}`);
        }

        // Der Knopf unter der Antwort führt zur Anmeldung, und die Quelle kommt dort an.
        await picker.locator('[data-goal="marathon"]').click();
        await picker.locator('[data-goal-cta]').click();
        await page.waitForURL(/\/login\?ref=start-marathon$/);
    }
});

test('Der Rechner in „Schneller werden“ rechnet aus einer Bestzeit die drei anderen Strecken', async ({ page, isMobile }) => {
    await turnBoldOn(page);

    for (const width of widths(isMobile)) {
        await page.setViewportSize({ width, height: isMobile ? 760 : 900 });
        await page.goto('/');
        const picker = page.locator('[data-landing-goal]');
        await picker.locator('[data-goal="schneller"]').click();

        const calc = picker.locator('[data-landing-calc]');
        await expect(calc).toBeVisible();
        // Vorausgefüllt: je Strecke eine ungefähre Durchschnittszeit (Jan, 01.01.2027).
        const time = calc.locator('[data-calc-time]');
        await expect(time).toHaveValue('1:02:00');
        await expect(calc.locator('[data-calc-row="half_marathon"] [data-calc-result]')).not.toHaveText('–');
        await calc.locator('[data-calc-distance="marathon"]').click();
        await expect(time).toHaveValue('4:20:00');
        await expect(calc.locator('[data-calc-row="10km"] [data-calc-result]')).not.toHaveText('–');
        await calc.locator('[data-calc-distance="10km"]').click();
        await expect(time).toHaveValue('1:02:00');
        // Die Vorgabe zählt wie vom Feld gesetzt: eine Ziffer dazu oder weg
        // ergibt eine lesbare Zeit (Prüfer, 01.01.2027: „1:02:005“, „1:02“ = 62 s).
        await time.press('End');
        await time.press('Backspace');
        await expect(time).toHaveValue('10:20');
        // Was dasteht, gilt: keine Zeile „Gilt als …“, kein Hinweis.
        await expect(calc.locator('[data-calc-meant]')).toHaveCount(0);
        await calc.locator('[data-calc-distance="5km"]').click();
        await calc.locator('[data-calc-distance="10km"]').click();
        await time.press('End');
        await time.pressSequentially('5');
        await expect(time).toHaveValue('10:20:05');
        await expect(calc.locator('[data-calc-meant]')).toHaveCount(0);
        // Mitten in der Zeit ändern (Prüfer, 01.01.2027: aus „2:05:00“ die 0
        // löschen ergab „25:00“): der Wert bleibt, der Cursor steht still.
        await calc.locator('[data-calc-distance="half_marathon"]').click();
        await expect(time).toHaveValue('2:05:00');
        await time.focus();
        await time.evaluate((el) => el.setSelectionRange(3, 3));
        await time.press('Backspace');
        await expect(time).toHaveValue('2:5:00');
        await time.pressSequentially('1');
        await expect(time).toHaveValue('2:15:00');
        await expect(time).toHaveJSProperty('selectionStart', 3);
        await expect(calc.locator('[data-calc-meant]')).toHaveCount(0);
        await calc.locator('[data-calc-distance="10km"]').click();
        await calc.locator('[data-calc-distance="5km"]').click();
        await calc.locator('[data-calc-distance="10km"]').click();
        await time.fill('');
        await time.pressSequentially('5000');
        await expect(time).toHaveValue('50:00');
        // Die drei anderen Strecken, nie die eingegebene (Jan, 01.01.2027).
        await expect(calc.locator('[data-calc-row="5km"] [data-calc-result]')).toHaveText('24:06');
        await expect(calc.locator('[data-calc-row="half_marathon"] [data-calc-result]')).toHaveText('1:50:52');
        await expect(calc.locator('[data-calc-row="marathon"] [data-calc-result]')).toHaveText('3:49:34');
        await expect(calc.locator('[data-calc-row="10km"]')).toHaveCount(0);
        // Eine Zahl sind Minuten, nicht Sekunden (Prüfer, 01.01.2027: „55“ galt
        // als 55 Sekunden), und das Feld sagt, wie es liest.
        await time.fill('');
        await time.pressSequentially('55');
        await expect(time).toHaveValue('55');
        await expect(calc.locator('[data-calc-meant]')).toHaveText('Gilt als 55:00 Min.');
        await expect(calc.locator('[data-calc-row="5km"] [data-calc-result]')).toHaveText('26:29');

        // Mit einer Halbmarathon-Zeit steht der Halbmarathon nicht als Ergebnis da.
        await calc.locator('[data-calc-distance="half_marathon"]').click();
        await time.fill('');
        await time.pressSequentially('15000');
        await expect(time).toHaveValue('1:50:00');
        await expect(calc.locator('[data-calc-row="half_marathon"]')).toHaveCount(0);
        await expect(calc.locator('[data-calc-row="10km"] [data-calc-result]')).toHaveText('49:37');
        await expect(calc.locator('[data-calc-row="marathon"] [data-calc-result]')).toHaveText('3:47:50');
        await calc.locator('[data-calc-distance="10km"]').click();

        // Eine Zeit, die zur Strecke nicht passt, gibt einen Hinweis statt einer Zahl.
        await time.fill('');
        await time.pressSequentially('200');
        await expect(calc.locator('[data-calc-result]').first()).toHaveText('–');
        await expect(calc).toContainText('Diese Zeit passt nicht zur Strecke');

        await expectNoSidewaysScroll(page, `Rechner bei ${width} px`);
    }
});

// Jan, 01.01.2027: „Ich möchte Zoom auf der Startseite weg haben.“ Am iPhone
// zoomte Safari beim Tipp ins Zeitfeld des Rechners. Die Grenze gilt nur auf der
// Startseite, auch wenn man per Seitenwechsel hinkommt oder sie verlässt.
test('Am iPhone zoomt die Startseite nicht, die Anmeldung behält den Zoom', async ({ page }) => {
    const ua = await page.evaluate(() => navigator.userAgent);
    test.skip(!/iPhone|iPad/.test(ua), 'nur mit iPhone-Kennung');
    test.skip(!BIG_UPDATE, 'Die Sperre gilt nur auf der ruhigen Startseite, die Gäste erst nach dem großen Update sehen.');
    const viewport = () => page.locator('meta[name="viewport"]').getAttribute('content');

    await page.goto('/login');
    expect(await viewport()).not.toContain('maximum-scale');

    await page.locator('a[aria-label="Zone3"]').first().click();
    await page.waitForURL((url) => url.pathname === '/');
    await expect.poll(viewport).toContain('maximum-scale=1');

    await page.goto('/');
    expect(await viewport()).toContain('maximum-scale=1, minimum-scale=1');
    // Kein Pinch und kein Doppeltipp-Zoom auf der Seite selbst.
    expect(await page.locator('[data-landing-calm]').evaluate((el) => getComputedStyle(el).touchAction)).toBe('pan-x pan-y');
    await page.locator('a[href$="/login"]').first().click();
    await page.waitForURL((url) => url.pathname === '/login');
    await expect.poll(viewport).not.toContain('maximum-scale');
});
