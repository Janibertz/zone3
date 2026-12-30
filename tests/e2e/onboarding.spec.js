// Das Onboarding in vier Schritten (seit 05.12.2026), mit dem leeren Konto aus
// `php artisan testdev:create` (testneu@zone3.test). Der Test geht Ziel, Zeit,
// Uhr und Coach durch und hört vor „Plan erstellen“ auf: iPhone und Desktop
// laufen nacheinander gegen dieselbe Datenbank, und ein abgeschlossenes
// Onboarding gäbe es nur einmal. Was der erste Lauf gespeichert hat, steht
// beim zweiten vorbelegt da — der Weg ist derselbe.
import { test, expect } from '@playwright/test';
import { boldOf } from './helpers.js';

// Ohne die gespeicherte Sitzung des Testkontos: hier meldet sich das neue an.
test.use({ storageState: { cookies: [], origins: [] } });

let problems;

test.beforeEach(async ({ page }) => {
    problems = [];
    page.on('pageerror', (e) => problems.push(`JS-Fehler: ${e.message}`));
    page.on('console', (msg) => {
        if (msg.type() !== 'error') return;
        if (/Failed to load resource: net::ERR_/.test(msg.text())) return;
        problems.push(`Konsole: ${msg.text()}`);
    });
    page.on('response', (res) => {
        if (res.status() >= 500) problems.push(`HTTP ${res.status()}: ${res.url()}`);
    });
});

test.afterEach(async () => {
    expect(problems, problems.join('\n')).toEqual([]);
});

/** Der Knopf unten in der festen Leiste. */
const barButton = (page, name) => page.getByRole('button', { name, exact: true }).filter({ visible: true });

/**
 * Die Wörter des Onboardings je Design. Am Telefon steht es im mutigen Design,
 * sobald `auth.bold` gilt (Konto mit Vorschau, nach dem großen Update jedes);
 * am Desktop bleibt der alte Stand. Der Weg ist in beiden derselbe.
 */
const WORDS = {
    old:  { goal: 'Worauf trainierst du hin?', time: 'Wann kannst du laufen?', watch: 'Woher kommen deine Läufe?', coach: 'Wer begleitet dich?' },
    bold: { goal: 'Worauf trainierst du?',     time: 'Wann hast du Zeit?',     watch: 'Welche Uhr trägst du?',     coach: 'Wer coacht dich?' },
};

/** Überschrift des Schritts und der Zähler im Fortschrittsbalken. */
async function expectStep(page, heading, n) {
    await expect(page.getByRole('heading', { level: 1, name: heading })).toBeVisible();
    await expect(page.getByRole('group', { name: `Schritt ${n} von 4` })).toBeVisible();
    await expect(page.getByText(`${n}/4`, { exact: true }).filter({ visible: true })).toBeVisible();
}

test('Onboarding: vier Schritte bis „Plan erstellen“', async ({ page, isMobile }) => {
    await page.goto('/login');
    await page.waitForLoadState('networkidle');
    await expect(async () => {
        if (!(await page.locator('#password').isVisible())) {
            await page.getByRole('button', { name: 'Anmelden', exact: true }).click({ timeout: 2_000 });
        }
        await expect(page.locator('#email')).toBeVisible({ timeout: 1_000 });
        await expect(page.locator('#password')).toBeVisible({ timeout: 1_000 });
    }).toPass({ timeout: 20_000 });
    await page.locator('#email').fill('testneu@zone3.test');
    await page.locator('#password').fill('testneu-passwort');
    await page.locator('#password').press('Enter');

    // Ein neues Konto landet im Onboarding, nicht auf Heute.
    await page.waitForURL(/\/onboarding/);
    await page.waitForLoadState('networkidle');
    const bold = isMobile && await boldOf(page);
    const words = bold ? WORDS.bold : WORDS.old;
    // Weiter geht es im alten Stand über den Knopf mit dem Namen des Schritts,
    // im mutigen über den einen Knopf unten (seine Beschriftung wechselt).
    const next = (name) => (bold ? page.locator('[data-bold-next]') : barButton(page, name));

    if (bold) {
        await expect(page.locator('[data-bold-onboarding="welcome"]')).toBeVisible();
        await expect(page.locator('[data-bold-onboarding="welcome"]')).toContainText('In vier Schritten');
    } else {
        await expect(page.locator('[data-bold-onboarding]')).toHaveCount(0);
        await expect(page.getByRole('heading', { level: 1, name: /Schön, dass du da bist, Lena/ })).toBeVisible();
        await expect(page.getByRole('group', { name: '4 Schritte' })).toBeVisible();
    }
    await page.getByRole('button', { name: 'Los geht’s' }).click();

    // 1 · Ziel: ohne Rennen geht es mit einem Tipp weiter.
    await expectStep(page, words.goal, 1);
    if (bold) await page.getByRole('radio', { name: 'Ohne Rennen' }).click();
    await page.getByRole('radio', { name: /Fit bleiben/ }).click();
    await expect(page.getByRole('radio', { name: /Fit bleiben/ })).toHaveAttribute('aria-checked', 'true');
    await next('Weiter').click();

    // 2 · Zeit: die Tage sind vorbelegt, gefragt wird nur der Umfang.
    await expectStep(page, words.time, 2);
    await expect(page.getByRole('button', { name: 'Montag', exact: true })).toHaveAttribute('aria-pressed', 'true');
    await page.getByRole('radio', { name: /10–25 km/ }).click();
    await next('Weiter').click();

    // 3 · Uhr: ohne Verbindung geht es trotzdem weiter.
    await expectStep(page, words.watch, 3);
    await next('Ohne Uhr weiter').click();

    // 4 · Coach: die Einwilligung steht über dem Knopf, der Plan ist einen Tipp entfernt.
    await expectStep(page, words.coach, 4);
    await expect(page.getByRole('radio').first()).toBeVisible();
    await expect(page.getByRole('checkbox').filter({ visible: true }).first()).toBeVisible();
    await expect(next('Plan erstellen')).toBeVisible();
    await expect(next('Plan erstellen')).toHaveText(/Plan erstellen/);

    // Zurück führt einen Schritt zurück, die Angaben bleiben.
    await page.getByRole('button', { name: 'Zurück', exact: true }).click();
    await expectStep(page, words.watch, 3);
});
