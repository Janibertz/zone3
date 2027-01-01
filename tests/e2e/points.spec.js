// Punkte, Paket P1 (23.12.2026): nur hinter der Vorschau. Das Testkonto
// bleibt ohne; `testdev:create` legt dafür ein eigenes Konto mit Vorschau und
// zwei erledigten Planeinheiten an — iPhone und Desktop sehen je eine Karte.
import { test, expect } from '@playwright/test';
import { BIG_UPDATE } from './helpers.js';

const IGNORED = [/openfreemap\.org/, /Failed to load resource: net::ERR_/];

test.use({ storageState: { cookies: [], origins: [] } });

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

async function login(page) {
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

test('Punkte: Karte nach der Einheit auf Heute, dann „So gibt es Punkte“', async ({ page }) => {
    await login(page);

    const moment = page.locator('[data-points-moment]');
    await expect(moment).toBeVisible();
    await expect(moment.locator('[data-points-total]')).toHaveText(/^\+\d+$/);
    await expect(moment.getByText('Einheit aus deinem Plan')).toBeVisible();
    await page.waitForTimeout(1500);
    await page.screenshot({ path: test.info().outputPath('punkte-karte.png'), fullPage: false });

    const seen = page.waitForResponse((r) => r.url().includes('/punkte/gesehen') && r.status() === 200);
    await moment.locator('[data-points-close]').click();
    await seen;
    await expect(moment).toBeHidden();

    await page.goto('/mehr/punkte');
    const pageEl = page.locator('[data-points-page]');
    // Mit der neuen Navigation (testpunkte hat Vorschau) heißt die Seite „Punkte“, sonst „So gibt es Punkte“.
    await expect(pageEl.getByRole('heading', { level: 1, name: /^(Punkte|So gibt es Punkte)$/ })).toBeVisible();
    await expect(pageEl.getByText('Krank oder Pause?')).toBeVisible();
    await expect(pageEl.locator('[data-points-lifetime]')).toHaveText(/\d/);
    await page.screenshot({ path: test.info().outputPath('punkte-seite.png'), fullPage: true });
});

// Das Testkonto hat keine Vorschau. Vor dem großen Update hat es darum keine
// Punkte (404, keine Zeile); danach gelten sie für jedes Konto, also auch hier.
test('Punkte: ohne Vorschau gibt es vor dem großen Update weder Seite noch Zeile unter „Ich“, danach beides', async ({ browser }) => {
    const context = await browser.newContext({ storageState: 'test-results/.auth/testdev.json' });
    const page = await context.newPage();
    const response = await page.goto('/mehr/punkte');
    expect(response.status()).toBe(BIG_UPDATE ? 200 : 404);
    if (BIG_UPDATE) await expect(page.locator('[data-points-page]')).toBeVisible();
    await page.goto('/mehr');
    const row = page.getByRole('link', { name: /^Punkte/ });
    if (BIG_UPDATE) await expect(row.filter({ visible: true }).first()).toHaveAttribute('href', /\/mehr\/punkte$/);
    else await expect(row).toHaveCount(0);
    await context.close();
});

// Paket P2: Avatar-Studio und Shop. iPhone und Desktop laufen nacheinander
// gegen dieselbe Datenbank, darum kauft jeder Lauf das billigste Teil, das
// ihm noch nicht gehört.
test('Punkte: Shop verkauft für Punkte, die Stufe bleibt', async ({ page }) => {
    await login(page);
    await page.goto('/mehr/shop');
    const shop = page.locator('[data-avatar-shop]');
    await expect(shop.getByRole('heading', { name: 'Shop' })).toBeVisible();
    await expect(shop.locator('[data-shop-hero]')).toBeVisible();
    await expect(shop.locator('[data-earn]').first()).toBeVisible();
    await page.waitForTimeout(800);
    await page.screenshot({ path: test.info().outputPath('shop.png'), fullPage: true });

    const before = Number((await shop.locator('[data-shop-balance]').innerText()).replace(/\D/g, ''));
    const offer = shop.locator('[data-offer]').filter({ has: page.getByRole('button', { name: /· Holen$/ }) }).first();
    await expect(offer).toBeVisible();
    const bought = page.waitForResponse((r) => r.url().includes('/avatar/kaufen') && r.status() === 200);
    await offer.getByRole('button').click();
    await bought;
    await expect(shop.getByText(/^Gekauft:/)).toBeVisible();
    await expect(async () => {
        const after = Number((await shop.locator('[data-shop-balance]').innerText()).replace(/\D/g, ''));
        expect(after).toBeLessThan(before);
    }).toPass({ timeout: 5_000 });

    await shop.locator('[data-shop-sport="swim"]').click();
    await expect(shop.locator('[data-offer^="swim."]').first()).toBeVisible();
});

test('Punkte: im Avatar-Studio je Sportart anziehen, was dir gehört', async ({ page }) => {
    await login(page);
    await page.goto('/mehr/avatar');
    const studio = page.locator('[data-avatar-studio]');
    await expect(studio.getByText('Ausrüstung')).toBeVisible();
    await page.waitForTimeout(800);
    await page.screenshot({ path: test.info().outputPath('studio-laufen.png'), fullPage: true });

    await studio.locator('[data-sport="bike"]').click();
    await expect(page).toHaveURL(/sport=bike/);
    const green = studio.locator('[data-item="bike.frame.gruen"]');
    const worn = page.waitForResponse((r) => r.url().includes('/avatar/anziehen') && r.status() === 200);
    await green.click();
    await worn;
    await expect(green).toHaveAttribute('data-worn', '');
    await page.waitForTimeout(800);
    await page.screenshot({ path: test.info().outputPath('studio-rad.png'), fullPage: true });

    await studio.locator('[data-item="bike.frame.alu"]').click();
    await expect(studio.locator('[data-item="bike.frame.alu"]')).toHaveAttribute('data-worn', '');

    await studio.locator('[data-sport="swim"]').click();
    await expect(studio.locator('[data-slot="suit"]')).toBeVisible();
    await page.screenshot({ path: test.info().outputPath('studio-schwimmen.png'), fullPage: true });
});

// Paket P3: Trainingsraum und -platz. iPhone und Desktop laufen gegen
// dieselbe Datenbank: was der erste kauft, wählt der zweite nur noch.
test('Punkte: Trainingsraum je Sportart, ein Teil kaufen oder wählen', async ({ page }) => {
    await login(page);
    await page.goto('/mehr/avatar');
    await page.locator('[data-to-room]').click();
    const room = page.locator('[data-room-page]');
    await expect(room.getByRole('heading', { name: 'Laufkeller' })).toBeVisible();
    await expect(page.locator('[data-layout-dark]')).toHaveCount(1);
    await page.waitForTimeout(600);
    await page.screenshot({ path: test.info().outputPath('raum-laufen.png'), fullPage: true });

    const wall = room.locator('[data-item="raum.run.wall.nachtblau"]');
    if (await wall.getAttribute('data-active') !== null) {
        const back = room.locator('[data-item="raum.run.wall.beton"]');
        const reset = page.waitForResponse((r) => r.url().includes('/avatar/anziehen') && r.status() === 200);
        await back.click();
        await reset;
        await expect(back).toHaveAttribute('data-active', '');
    }
    const done = page.waitForResponse((r) => /\/avatar\/(kaufen|anziehen)/.test(r.url()) && r.status() === 200);
    await wall.click();
    await done;
    await expect(wall).toHaveAttribute('data-active', '');

    await room.locator('[data-sport="bike"]').click();
    await expect(room.getByRole('heading', { name: 'Schmerzhöhle' })).toBeVisible();
    await page.waitForTimeout(400);
    await page.screenshot({ path: test.info().outputPath('raum-rad.png'), fullPage: true });
    await room.locator('[data-sport="swim"]').click();
    await expect(room.getByRole('heading', { name: 'Beckenrand' })).toBeVisible();
    await page.screenshot({ path: test.info().outputPath('raum-schwimmen.png'), fullPage: true });
});

test('Punkte: Trainingsplatz steht hinter dem Avatar', async ({ page }) => {
    await login(page);
    await page.goto('/mehr/raum');
    await page.locator('[data-to-place]').click();
    const place = page.locator('[data-place-page]');
    await expect(place.getByText('Dein Trainingsplatz')).toBeVisible();
    await expect(place.locator('[data-place-title]')).toHaveText('Bahn');
    await expect(place.locator('[data-place-scene="track"]')).toBeVisible();
    await page.waitForTimeout(600);
    await page.screenshot({ path: test.info().outputPath('platz-laufen.png'), fullPage: true });

    const forest = place.locator('[data-item="platz.run.wald"]');
    const done = page.waitForResponse((r) => /\/avatar\/(kaufen|anziehen)/.test(r.url()) && r.status() === 200);
    await forest.click();
    await done;
    await expect(place.locator('[data-place-scene="forest"]')).toBeVisible();
    await expect(place.locator('[data-place-title]')).toHaveText('Wald');
    await place.locator('[data-item="platz.run.bahn"]').click();
    await expect(place.locator('[data-place-scene="track"]')).toBeVisible();

    await place.locator('[data-sport="bike"]').click();
    await expect(place.locator('[data-place-scene="road"]')).toBeVisible();
    await page.waitForTimeout(400);
    await page.screenshot({ path: test.info().outputPath('platz-rad.png'), fullPage: true });
    await place.locator('[data-sport="swim"]').click();
    await expect(place.locator('[data-place-scene="pool"]')).toBeVisible();
    await page.screenshot({ path: test.info().outputPath('platz-schwimmen.png'), fullPage: true });
});

// Paket P3: ein Teil verbessern. Der erste Lauf kauft „Amateur“, der zweite
// sieht es schon als „hast du“.
test('Punkte: Schuhe vom Einsteiger zum Amateur verbessern', async ({ page }) => {
    await login(page);
    await page.goto('/mehr/avatar');
    await page.locator('[data-upgrade-link]').first().click();
    const item = page.locator('[data-item-page]');
    await expect(item.getByText('Vom Einsteiger zum Profi')).toBeVisible();
    await expect(item.locator('[data-growth]')).toHaveCount(4);

    const amateur = item.locator('[data-stage="2"]');
    if (await amateur.getAttribute('data-state') === 'buyable') {
        const done = page.waitForResponse((r) => r.url().includes('/avatar/verbessern') && r.status() === 200);
        await amateur.click();
        await done;
    }
    await expect(amateur).toHaveAttribute('data-state', 'owned');
    await expect(item.locator('[data-item-title]')).toContainText('Amateur');
    await page.waitForTimeout(600);
    await page.screenshot({ path: test.info().outputPath('teil-verbessern.png'), fullPage: true });
});

// Paket P3: Freunde und Crew sehen Avatar, Raum und Platz, nie Punkte.
test('Punkte: die Crew zeigt Avatare und was neu ist', async ({ page }) => {
    await login(page);
    await page.goto('/freunde?tab=crew');
    await page.locator('a', { hasText: 'Punkteläufer' }).first().click();
    const crew = page.locator('[data-crew-avatars]');
    await expect(crew).toBeVisible();
    await expect(crew.locator('[data-crew-avatar]')).toHaveCount(3);
    await expect(crew.locator('[data-crew-news]')).toContainText('Ole');
    await expect(crew.getByText('Was andere sehen')).toBeVisible();
    await expect(crew).not.toContainText(/\d\s?P\b/);
    await page.waitForTimeout(600);
    await page.screenshot({ path: test.info().outputPath('crew-avatare.png'), fullPage: true });
});

test('Punkte: die Seite eines Freunds zeigt Avatar, Platz und Raum', async ({ page }) => {
    await login(page);
    await page.goto('/freunde?tab=freunde');
    await page.locator('a', { hasText: 'Ole Punktefreund' }).first().click();
    const avatar = page.locator('[data-friend-avatar]');
    await expect(avatar).toBeVisible();
    await expect(avatar.locator('[data-friend-place]')).toBeVisible();
    await page.waitForTimeout(400);
    await page.screenshot({ path: test.info().outputPath('freund-avatar.png'), fullPage: true });
    await avatar.locator('[data-friend-room-tab]').click();
    await expect(avatar.locator('[data-friend-room]')).toBeVisible();
    await avatar.getByRole('button', { name: 'Rad' }).click();
    await expect(avatar.locator('[data-friend-room]')).toBeVisible();
});
