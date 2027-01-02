// Wochenkurve bis zum Rennen (Jan, 02.01.2027): Säulen je Woche, darunter die
// Stufe Vorsichtig · Normal · Mutig. Nur mit Vorschau: dort als `testpunkte`,
// ohne Vorschau als Testkonto (keine Karte). iPhone und Desktop laufen gegen
// dieselbe Datenbank; der Test stellt die Stufe am Ende wieder zurück.
import { test, expect } from '@playwright/test';

const IGNORED = [/openfreemap\.org/, /Failed to load resource: net::ERR_/];

let problems;

test.beforeEach(async ({ page }) => {
    problems = [];
    await page.addInitScript(() => localStorage.setItem('pwa_install_dismissed_at', String(Date.now())));
    page.on('pageerror', (e) => problems.push(`JS-Fehler: ${e.message}`));
    page.on('console', (msg) => {
        if (msg.type() !== 'error') return;
        if (IGNORED.some((re) => re.test(msg.text()))) return;
        problems.push(`Konsole: ${msg.text()}`);
    });
});

test.afterEach(() => {
    expect(problems, problems.join('\n')).toEqual([]);
});

/**
 * Am Telefon steht genau eine Kopfkarte über der Woche (Ring-Karte mit
 * Vorschau, sonst die schmale Karte). Am Desktop sind beide ausgeblendet.
 */
async function oneHeaderCard(page) {
    const phone = (page.viewportSize()?.width ?? 0) < 1024;
    await expect(page.locator('[aria-controls="plan-summary-more"]').filter({ visible: true })).toHaveCount(phone ? 1 : 0);
}

async function noSideways(page) {
    const over = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
    expect(over, 'Die Seite läuft seitlich aus dem Bild').toBeLessThanOrEqual(1);
}

/**
 * Jeder Name steht unter seinem Streifen: er beginnt, wo der Streifen
 * beginnt, oder endet, wo er endet (Tester, 02.01.2027: „Taper“ stand unter
 * der Spitze).
 */
async function labelsUnderTheirStripes(card) {
    const boxes = await card.evaluate((el) => {
        const r = (n) => { const b = n.getBoundingClientRect(); return { l: b.left, r: b.right }; };
        return {
            stripes: [...el.querySelectorAll('[data-volume-phase]')].map(r),
            labels: [...el.querySelectorAll('[data-volume-phase-label]')].map((n) => ({ ...r(n), name: n.textContent })),
        };
    });
    boxes.labels.forEach((label, i) => {
        const stripe = boxes.stripes[i];
        const starts = Math.abs(label.l - stripe.l) <= 1.5;
        const ends   = Math.abs(label.r - stripe.r) <= 1.5 || (label.r <= stripe.r + 1.5 && label.l >= stripe.l - 1.5);
        expect(starts || ends, `„${label.name}“ steht nicht unter seinem Streifen`).toBe(true);
    });
    // Die Kachel meint die höchste Woche; „Woche N“ bricht nicht um.
    const peak = card.locator('[data-volume-peak] small');
    await expect(peak.first()).toHaveText('Höchste Woche');
    // „Woche N“ steht in einer eigenen Zeile unter der Zahl und bricht nicht um.
    const week = await peak.last().evaluate((n) => n.getClientRects().length);
    expect(week).toBe(1);
    await expect(peak.last()).toHaveText(/^Woche\s\d+$/);
}

test.describe('mit Vorschau', () => {
    test.use({ storageState: { cookies: [], origins: [] }, serviceWorkers: 'block' });

    test.beforeEach(async ({ page }) => {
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

    test('Die Wochenkurve wechselt die Stufe im Browser und merkt sie sich', async ({ page }) => {
        await page.goto('/plan');
        const card = page.locator('[data-volume-curve]').filter({ visible: true });
        await expect(card).toHaveCount(1);
        await card.scrollIntoViewIfNeeded();
        await noSideways(page);
        await oneHeaderCard(page);

        // Alle Namen unter dem Phasenstreifen, auch Taper und Rennen.
        const names = await card.locator('[data-volume-phase-label]').allInnerTexts();
        expect(names.length).toBe(await card.locator('[data-volume-phase]').count());
        expect(names.at(-1)).toBe('Rennen');
        await labelsUnderTheirStripes(card);
        await expect(card.locator('[data-volume-forecast]')).toBeVisible();

        // Der Taper rechnet von der Spitze, die die Zeit hergibt: die Woche vor
        // dem Rennen ist kleiner als die Spitze, auch bei knapper Zeit.
        const km = async (sel) => Number((await card.locator(sel).locator('b').innerText()).replace(/[^\d,]/g, '').replace(',', '.'));
        expect(await km('[data-volume-before]')).toBeLessThan(await km('[data-volume-peak]'));

        // Bei 320 px dasselbe.
        if ((page.viewportSize()?.width ?? 0) < 1024) {
            const size = page.viewportSize();
            await page.setViewportSize({ width: 320, height: size.height });
            await page.waitForTimeout(150);
            await labelsUnderTheirStripes(card);
            await noSideways(page);
            await page.setViewportSize(size);
            await page.waitForTimeout(150);
        }

        // Säulen bis zur Rennwoche, die Rennwoche mit Datum, die laufende Woche markiert.
        await expect(card.locator('[data-volume-week="race_week"]')).toHaveCount(1);
        await expect(card.locator('[data-volume-now]')).toHaveCount(1);

        const saved = await card.getAttribute('data-volume-step');
        const other = saved === 'bold' ? 'normal' : 'bold';
        const peak  = card.locator('[data-volume-peak]');
        const sentence = card.locator('[data-volume-sentence]');
        const before = (await peak.innerText()) + (await sentence.innerText());

        await card.locator(`[data-volume-choice="${other}"]`).click();
        await expect(card.locator(`[data-volume-choice="${other}"]`)).toHaveAttribute('aria-checked', 'true');
        await expect.poll(async () => (await peak.innerText()) + (await sentence.innerText())).not.toBe(before);

        // km | Std.
        await card.locator('[data-volume-unit="h"]').click();
        await expect(peak).toContainText('h');

        // Ein Maßstab für alle Stufen: Mutig hat nie niedrigere Säulen als Vorsichtig.
        const tallest = () => card.locator('[data-volume-week] i').evaluateAll(
            (els) => Math.max(...els.map(e => e.getBoundingClientRect().height)));
        await card.locator('[data-volume-choice="careful"]').click();
        await page.waitForTimeout(400);
        const careful = await tallest();
        const carefulPeak = await peak.locator('b').innerText();
        await card.locator('[data-volume-choice="bold"]').click();
        await page.waitForTimeout(400);
        const bold = await tallest();
        if ((await peak.locator('b').innerText()) !== carefulPeak) {
            expect(bold).toBeGreaterThan(careful * 1.05);
        } else {
            expect(bold).toBeGreaterThanOrEqual(careful);
        }
        await card.locator(`[data-volume-choice="${other}"]`).click();
        await card.locator('[data-volume-unit="km"]').click();
        await expect(peak).toContainText('km');

        await card.locator('[data-volume-save]').click();
        await expect(card.locator('[data-volume-note]')).toBeVisible();
        await expect(card).toHaveAttribute('data-volume-step', other);

        await page.reload();
        const again = page.locator('[data-volume-curve]').filter({ visible: true });
        await expect(again).toHaveAttribute('data-volume-step', other);
        await expect(again.locator(`[data-volume-choice="${other}"]`)).toHaveAttribute('aria-checked', 'true');
        await noSideways(page);

        // Zurück auf den Stand davor, damit das zweite Projekt dasselbe vorfindet.
        await again.locator(`[data-volume-choice="${saved}"]`).click();
        await again.locator('[data-volume-save]').click();
        await expect(again).toHaveAttribute('data-volume-step', saved);
    });
});

test.describe('ohne Vorschau', () => {
    test('Ohne Vorschau gibt es keine Wochenkurve', async ({ page }) => {
        await page.goto('/plan');
        await page.waitForLoadState('networkidle');
        await expect(page).toHaveURL(/\/(plan|events)/);
        await expect(page.locator('[data-volume-curve]')).toHaveCount(0);
        await oneHeaderCard(page);
    });
});

// Mit dem mutigen Design (ab dem großen Update für alle), aber ohne Vorschau:
// keine Kurve und trotzdem genau eine Kopfkarte. Die Karte hing einmal in der
// v-if-Kette zwischen Ring-Karte und schmaler Karte, dann standen beide da.
test.describe('mutiges Design ohne Vorschau', () => {
    test.use({ serviceWorkers: 'block' });

    test('Ohne Vorschau steht am Telefon genau eine Kopfkarte, auch im mutigen Design', async ({ page }) => {
        await page.route(/\/(plan|events\/\d+\/plan)(\?.*)?$/, async (route) => {
            const response = await route.fetch();
            const body = (await response.text())
                .replace('&quot;bold&quot;:false', '&quot;bold&quot;:true')
                .replace('"bold":false', '"bold":true');
            await route.fulfill({ response, body });
        });
        await page.goto('/plan');
        await page.waitForLoadState('networkidle');
        await expect(page.locator('[data-volume-curve]')).toHaveCount(0);
        await oneHeaderCard(page);
    });
});
