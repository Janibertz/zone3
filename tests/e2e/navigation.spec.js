// Navigation, Teil 1 (01.01.2027, nur in der Vorschau). Jan: „Ich finde mich
// manchmal sehr schwer in meiner eigenen App zurecht.“ Jede Seite gehört zu
// einem Tab, der Zurück-Knopf nennt die Seite, zu der er führt, und ein
// offenes Blatt schließt mit „Zurück“ des Geräts.
//
// Mit Vorschau: `testpunkte` (hat sie). Ohne Vorschau: das Testkonto, dort
// bleibt alles wie vorher. Beide Zustände der Suite (vor und nach dem großen
// Update) sind gleich: die Navigation fragt `auth.preview`, nicht `auth.bold`.
import { test, expect } from '@playwright/test';

const IGNORED = [/openfreemap\.org/, /Failed to load resource: net::ERR_/];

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

/** Der aktive Tab: Leiste am Telefon, Seitenleiste am Desktop. */
function activeTab(page) {
    return page.getByRole('navigation', { name: 'Hauptnavigation' }).locator('a[aria-current="page"]').filter({ visible: true });
}

function backLink(page) {
    return page.locator('[data-back-link]').filter({ visible: true }).first();
}

test.describe('mit Vorschau', () => {
    test.use({ storageState: { cookies: [], origins: [] } });

    test.beforeEach(async ({ page }) => {
        // Die Karte „Punkte für deine Einheit“ nur ausblenden, nicht schließen:
        // schließen verbraucht sie, und points.spec braucht sie danach noch.
        await page.addLocatorHandler(page.locator('[data-points-moment]'), async (card) => {
            await card.evaluate((el) => { el.style.display = 'none'; });
        });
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
    });

    test('Rennen steht im Plan-Tab, Zurück führt zum Plan', async ({ page }) => {
        await page.goto('/plan');
        const switcher = page.getByRole('navigation', { name: 'Ansicht des Plans' }).filter({ visible: true }).first();
        await expect(switcher.getByRole('link', { name: 'Rennen' })).toBeVisible();
        await tapUntil(page, () => switcher.getByRole('link', { name: 'Rennen' }), async () => /\/events$/.test(new URL(page.url()).pathname));
        await expect(activeTab(page)).toHaveText('Plan');
        await page.screenshot({ path: test.info().outputPath('rennen-im-plan.png') });

        await page.goBack();
        await expect(page).toHaveURL(/\/(plan|events\/\d+\/plan)$/);
        await expect(activeTab(page)).toHaveText('Plan');
    });

    test('Körper auf Heute führt zur Erholung, Tab bleibt Heute, Zurück nennt Heute', async ({ page }) => {
        const tile = page.locator('[data-testid="bold-body"], [data-testid="bold-body-desk"]').filter({ visible: true })
            .getByRole('button').filter({ hasText: /Ruhepuls|HRV|Schlaf/ }).first();
        await tapUntil(page, () => tile, async () => /tab=erholung/.test(page.url()));
        await expect(page).toHaveURL(/von=heute/);
        await expect(page.getByRole('heading', { name: 'Erholung', level: 1 }).filter({ visible: true })).toBeVisible();
        await expect(activeTab(page)).toHaveText('Heute');
        await expect(backLink(page)).toHaveText(/Heute/);
        await page.screenshot({ path: test.info().outputPath('erholung.png') });

        await backLink(page).click();
        await expect(page).toHaveURL(/\/dashboard/);
    });

    test('Statistik steht im Tab Aktivitäten', async ({ page }) => {
        await page.goto('/activities');
        const switcher = page.getByTestId('activities-switch').filter({ visible: true }).first();
        await tapUntil(page, () => switcher.getByRole('link', { name: 'Statistik' }), async () => /\/statistics/.test(page.url()));
        await expect(activeTab(page)).toHaveText('Aktivitäten');
        await expect(page.getByTestId('activities-switch').filter({ visible: true }).first()).toBeVisible();
        await page.screenshot({ path: test.info().outputPath('statistik-in-aktivitaeten.png') });
    });

    test('Liste und Statistik tragen denselben Kopf, Titel und Schalter springen nicht', async ({ page }) => {
        await page.goto('/activities');
        const head = page.getByTestId('activities-tab-header').filter({ visible: true }).first();
        await expect(head).toHaveAttribute('data-active', 'list');
        const title = () => head.getByRole('heading', { name: 'Aktivitäten', level: 1 });
        const switcher = () => head.getByTestId('activities-switch');
        await page.waitForLoadState('networkidle');
        const listTitle = await title().boundingBox();
        const listSwitch = await switcher().boundingBox();
        const listSize = await title().evaluate((el) => getComputedStyle(el).fontSize);
        await page.screenshot({ path: test.info().outputPath('aktivitaeten-liste.png') });

        await tapUntil(page, () => switcher().getByRole('link', { name: 'Statistik' }), async () => /\/statistics/.test(page.url()));
        await expect(head).toHaveAttribute('data-active', 'stats');
        await page.waitForLoadState('networkidle');
        const statsTitle = await title().boundingBox();
        const statsSwitch = await switcher().boundingBox();
        expect(await title().evaluate((el) => getComputedStyle(el).fontSize)).toBe(listSize);
        expect(Math.abs(statsTitle.x - listTitle.x)).toBeLessThanOrEqual(1);
        expect(Math.abs(statsSwitch.x - listSwitch.x)).toBeLessThanOrEqual(1);
        expect(Math.abs(statsSwitch.width - listSwitch.width)).toBeLessThanOrEqual(1);
        expect(Math.abs(statsTitle.y - listTitle.y)).toBeLessThanOrEqual(1);
        expect(Math.abs(statsSwitch.y - listSwitch.y)).toBeLessThanOrEqual(1);
        await expect(head.getByRole('link', { name: 'Rückblick' })).toBeVisible();
        await page.screenshot({ path: test.info().outputPath('aktivitaeten-statistik.png') });
    });

    test('Bei 320 px läuft der Titel nicht unter „Rückblick“', async ({ page }) => {
        await page.setViewportSize({ width: 320, height: 700 });
        await page.goto('/statistics');
        const head = page.getByTestId('activities-tab-header').filter({ visible: true }).first();
        await expect(head).toBeVisible();
        // Rechte Kante des Texts, nicht der Box: die Box schrumpft, der Text läuft darüber hinaus.
        const titleRight = await head.getByRole('heading', { name: 'Aktivitäten', level: 1 }).evaluate((el) => {
            const range = document.createRange();
            range.selectNodeContents(el);
            return range.getBoundingClientRect().right;
        });
        const action = await head.getByRole('link', { name: 'Rückblick' }).boundingBox();
        expect(titleRight).toBeLessThanOrEqual(action.x);
        await page.screenshot({ path: test.info().outputPath('statistik-320.png') });
        const overflow = await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
        expect(overflow).toBeLessThanOrEqual(1);
    });

    test('Nach Sprüngen im Verlauf nennt Zurück die Seite, zu der es führt', async ({ page }) => {
        // Heute → Aktivität (von Heute) → Tab Aktivitäten → dieselbe Aktivität
        // (von der Liste) → zweimal Zurück: wir stehen auf dem ersten Eintrag
        // der Aktivität, und der kam von Heute.
        await page.waitForLoadState('networkidle');
        const last = page.locator('a[href*="/activities/"]').filter({ visible: true }).first();
        const href = await last.getAttribute('href');
        const id = href.match(/\/activities\/(\d+)/)[1];
        const onActivity = async () => new RegExp(`/activities/${id}(\\?|$)`).test(page.url());
        await tapUntil(page, () => last, onActivity);
        await expect(backLink(page)).toHaveText(/Heute/);

        const tab = page.getByRole('navigation', { name: 'Hauptnavigation' }).getByRole('link', { name: 'Aktivitäten' }).filter({ visible: true }).first();
        await tapUntil(page, () => tab, async () => new URL(page.url()).pathname === '/activities');
        const row = page.locator(`a[href*="/activities/${id}"]`).filter({ visible: true }).first();
        await tapUntil(page, () => row, onActivity);
        await expect(backLink(page)).toHaveText(/Aktivitäten/);

        await page.goBack();
        await expect(page).toHaveURL(/\/activities(\?|$)/);
        await page.goBack();
        await expect(page).toHaveURL(new RegExp(`/activities/${id}(\\?|$)`));
        await expect(backLink(page)).toHaveText(/Heute/);
        await backLink(page).click();
        await expect(page).toHaveURL(/\/dashboard/);
    });

    test('Ein Blatt schließen und im selben Augenblick wechseln lässt die Seite darunter im Verlauf', async ({ page }) => {
        await page.goto('/plan');
        await page.waitForLoadState('networkidle');
        const plan = page.url();
        await tapUntil(page, () => page.locator('[data-later-weeks-header]').filter({ visible: true }).first(),
            () => page.getByRole('dialog').filter({ visible: true }).first().isVisible());

        // Schließen und Wechsel im selben Takt, wie ein Knopf im Blatt, der beides tut.
        await page.evaluate(() => {
            const visible = (el) => el.getClientRects().length > 0;
            const close = [...document.querySelectorAll('[role="dialog"] [aria-label="Schließen"]')].find(visible);
            const nav = [...document.querySelectorAll('nav[aria-label="Hauptnavigation"] a[href$="/activities"]')].find(visible);
            close.click();
            nav.click();
        });
        await expect(page).toHaveURL(/\/activities$/);
        await expect(page.getByRole('dialog').filter({ visible: true })).toHaveCount(0);
        await expect(activeTab(page)).toHaveText('Aktivitäten');

        await page.goBack();
        await expect(page).toHaveURL(plan);
        await expect(activeTab(page)).toHaveText('Plan');
    });

    test('Rennen im Plan-Tab: „Rennen eintragen“ steht rechts', async ({ page }) => {
        await page.goto('/events');
        const top = page.locator('[data-race-hero-top]').filter({ visible: true }).first();
        if (!(await top.count())) return; // kein Rennen im Aufmacher
        await expect(top).toHaveClass(/justify-end/);
        await expect(top).not.toHaveClass(/justify-between/);
    });

    test('Ich hat keine Zeile Freunde mehr, Freunde gehören zu Heute', async ({ page }) => {
        await page.goto('/mehr');
        await page.waitForLoadState('networkidle');
        await expect(page.locator('a[href$="/freunde"]').filter({ visible: true })).toHaveCount(0);

        await page.goto('/freunde');
        await expect(activeTab(page)).toHaveText('Heute');
    });

    test('Zurück des Geräts schließt ein offenes Blatt, die Seite bleibt', async ({ page }) => {
        await page.goto('/plan');
        await page.waitForLoadState('networkidle');
        const url = page.url();
        await tapUntil(page, () => page.locator('[data-later-weeks-header]').filter({ visible: true }).first(),
            () => page.getByRole('dialog').filter({ visible: true }).first().isVisible());

        await page.goBack();
        await expect(page.getByRole('dialog').filter({ visible: true })).toHaveCount(0);
        expect(page.url()).toBe(url);
        await expect(activeTab(page)).toHaveText('Plan');

        // Noch einmal auf und mit dem Knopf zu: das Zurück danach verlässt die Seite.
        await tapUntil(page, () => page.locator('[data-later-weeks-header]').filter({ visible: true }).first(),
            () => page.getByRole('dialog').filter({ visible: true }).first().isVisible());
        await page.keyboard.press('Escape');
        await expect(page.getByRole('dialog').filter({ visible: true })).toHaveCount(0);
        expect(page.url()).toBe(url);
    });

    test('Nachricht schreiben führt mit „‹ Hilfe & Feedback“ zurück', async ({ page }) => {
        await page.goto('/mehr/hilfe');
        await tapUntil(page, () => page.getByRole('link', { name: /Nachricht schreiben/ }).filter({ visible: true }).first(),
            async () => /\/support\/tickets/.test(page.url()));
        await expect(page.getByRole('heading', { name: 'Nachricht schreiben', level: 1 }).filter({ visible: true })).toBeVisible();
        await expect(backLink(page)).toHaveText(/Hilfe & Feedback/);
        await expect(activeTab(page)).toHaveText('Ich');
        await page.screenshot({ path: test.info().outputPath('nachricht-schreiben.png') });

        await backLink(page).click();
        await expect(page).toHaveURL(/\/mehr\/hilfe$/);
    });

    test('Unterseiten unter Ich nennen ihre Elternseite', async ({ page }) => {
        await page.goto('/mehr/laufen');
        await expect(backLink(page)).toHaveText(/Ich/);
        await page.goto('/workouts');
        await expect(backLink(page)).toHaveText(/Ich/);
        await page.goto('/mehr/shop');
        await expect(backLink(page)).toHaveText(/Punkte/);
    });
});

test.describe('ohne Vorschau', () => {
    test('bleibt alles wie vorher', async ({ page }, testInfo) => {
        await page.goto('/plan');
        await page.waitForLoadState('networkidle');
        await expect(page.getByRole('navigation', { name: 'Ansicht des Plans' }).filter({ visible: true }).first()
            .getByRole('link', { name: 'Rennen' })).toHaveCount(0);
        await expect(page.locator('[data-back-link]')).toHaveCount(0);

        await page.goto('/statistics');
        // Am Telefon gehört die Statistik ohne Vorschau weiter zu „Ich“; die
        // alte Seitenleiste am Desktop markiert dort keinen Tab.
        if (testInfo.project.name === 'iphone') await expect(activeTab(page)).toHaveText('Ich');
        await expect(page.getByTestId('activities-switch')).toHaveCount(0);

        await page.goto('/mehr/hilfe');
        await page.waitForLoadState('networkidle');
        await expect(page.locator('[data-back-link]')).toHaveCount(0);

        // Ohne Vorschau schreibt die Navigation nichts mit: keine Kennung im
        // Verlauf, nichts in sessionStorage.
        await tapUntil(page, () => page.getByRole('link', { name: /Nachricht schreiben/ }).filter({ visible: true }).first(),
            async () => /\/support\/tickets/.test(page.url()));
        expect(await page.evaluate(() => window.history.state?.zone3Entry ?? null)).toBeNull();
        expect(await page.evaluate(() => sessionStorage.getItem('zone3-back'))).toBeNull();
    });
});
