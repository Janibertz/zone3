// Das Onboarding in vier Schritten (seit 05.12.2026), mit dem leeren Konto aus
// `php artisan testdev:create` (testneu@zone3.test). Der Test geht Ziel, Zeit,
// Uhr und Coach durch und hört vor „Plan erstellen“ auf: iPhone und Desktop
// laufen nacheinander gegen dieselbe Datenbank, und ein abgeschlossenes
// Onboarding gäbe es nur einmal. Was der erste Lauf gespeichert hat, steht
// beim zweiten vorbelegt da — der Weg ist derselbe.
import { test, expect } from '@playwright/test';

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

/** Überschrift des Schritts und der Zähler im Fortschrittsbalken. */
async function expectStep(page, heading, n) {
    await expect(page.getByRole('heading', { level: 1, name: heading })).toBeVisible();
    await expect(page.getByRole('group', { name: `Schritt ${n} von 4` })).toBeVisible();
    await expect(page.getByText(`${n}/4`, { exact: true }).filter({ visible: true })).toBeVisible();
}

test('Onboarding: vier Schritte bis „Plan erstellen“', async ({ page }) => {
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
    await expect(page.getByRole('heading', { level: 1, name: /Schön, dass du da bist, Lena/ })).toBeVisible();
    await expect(page.getByRole('group', { name: '4 Schritte' })).toBeVisible();
    await page.getByRole('button', { name: 'Los geht’s' }).click();

    // 1 · Ziel: ohne Rennen geht es mit einem Tipp weiter.
    await expectStep(page, 'Worauf trainierst du hin?', 1);
    await page.getByRole('radio', { name: /Fit bleiben/ }).click();
    await expect(page.getByRole('radio', { name: /Fit bleiben/ })).toHaveAttribute('aria-checked', 'true');
    await barButton(page, 'Weiter').click();

    // 2 · Zeit: die Tage sind vorbelegt, gefragt wird nur der Umfang.
    await expectStep(page, 'Wann kannst du laufen?', 2);
    await expect(page.getByRole('button', { name: 'Montag', exact: true })).toHaveAttribute('aria-pressed', 'true');
    await page.getByRole('radio', { name: '10–25 km' }).click();
    await barButton(page, 'Weiter').click();

    // 3 · Uhr: ohne Verbindung geht es trotzdem weiter.
    await expectStep(page, 'Woher kommen deine Läufe?', 3);
    await barButton(page, 'Ohne Uhr weiter').click();

    // 4 · Coach: die Einwilligung steht über dem Knopf, der Plan ist einen Tipp entfernt.
    await expectStep(page, 'Wer begleitet dich?', 4);
    await expect(page.getByRole('radio').first()).toBeVisible();
    await expect(page.getByRole('checkbox').filter({ visible: true }).first()).toBeVisible();
    await expect(barButton(page, 'Plan erstellen')).toBeVisible();

    // Zurück führt einen Schritt zurück, die Angaben bleiben.
    await page.getByRole('button', { name: 'Zurück', exact: true }).click();
    await expectStep(page, 'Woher kommen deine Läufe?', 3);
});
