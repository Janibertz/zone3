// Regler je Tag (Jan, 01.01.2027: „Regler auch in Spätere Wochen und der
// Sonntagsfrage“, „Regler im Profil ebenfalls, dann ist es einheitlich.“).
// Nur mit Vorschau: dort als `testpunkte`, ohne Vorschau als Testkonto der
// alte Stand. iPhone und Desktop laufen gegen dieselbe Datenbank, darum wird
// unter „Deine Woche“ nichts gesichert und in „Spätere Wochen“ je Projekt eine
// eigene Woche benutzt, die am Ende wieder auf dem Wochenraster steht.
import { test, expect } from '@playwright/test';

const IGNORED = [/openfreemap\.org/, /Failed to load resource: net::ERR_/];
const DAYS = ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'];

let problems;

test.beforeEach(async ({ page }) => {
    problems = [];
    // Der Hinweis „Zone3 als App“ liegt am iPhone über der Leiste „Verwerfen“.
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

function nextMonday() {
    const d = new Date();
    d.setDate(d.getDate() + ((8 - d.getDay()) % 7 || 7));
    return d;
}
const iso = (d) => `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;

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

    test('Deine Woche hat einen Regler je Tag, das Tagesblatt bleibt für 75 Minuten', async ({ page }) => {
        await page.goto('/mehr/woche');
        const rows = page.locator('[data-week-sliders]').filter({ visible: true });
        await expect(rows).toBeVisible();
        await expect(rows.locator('[data-day-slider]')).toHaveCount(7);

        // Ein Tag mit Zeit: über den Namen das Blatt öffnen und mit ±15 auf 75.
        let key = null;
        for (const k of DAYS) {
            if (!(await rows.locator(`[data-day-slider="${k}"]`).isDisabled()) && (await rows.locator(`[data-day-value="${k}"]`).innerText()) !== 'frei') {
                key = k;
                break;
            }
        }
        expect(key, 'ein Tag mit Zeit').not.toBeNull();
        await rows.locator(`[data-day-name="${key}"]`).click();
        const sheet = page.getByRole('dialog').filter({ visible: true });
        await expect(sheet).toBeVisible();
        const shown = sheet.locator('span.font-rounded').first();
        const more = sheet.getByRole('button', { name: '15 Minuten mehr' });
        const less = sheet.getByRole('button', { name: '15 Minuten weniger' });
        for (let i = 0; i < 20 && (await shown.innerText()) !== '1:15 h'; i++) {
            const text = await shown.innerText();
            const min = text.endsWith('′') ? parseInt(text, 10)
                : text.includes(':') ? parseInt(text, 10) * 60 + parseInt(text.split(':')[1], 10)
                : Math.round(parseFloat(text.replace(',', '.')) * 60);
            await (min < 75 ? more : less).click();
        }
        await expect(shown).toHaveText('1:15 h');
        await page.keyboard.press('Escape');
        await expect(sheet).toBeHidden();

        // Die Zeile zeigt die 75 Minuten, der Regler bleibt nicht auf einer Stufe hängen.
        await expect(rows.locator(`[data-day-value="${key}"]`)).toHaveText('1:15 h');
        await page.screenshot({ path: test.info().outputPath('woche-regler.png') });

        await page.getByRole('button', { name: 'Verwerfen' }).filter({ visible: true }).first().click();
        await expect(rows.locator(`[data-day-value="${key}"]`)).not.toHaveText('1:15 h');
    });

    test('Spätere Wochen stehen als Regler da und lassen sich zurücksetzen', async ({ page }, testInfo) => {
        await page.goto('/plan');
        const header = page.locator('[data-later-weeks-header]').filter({ visible: true }).first();
        await expect(header).toBeVisible();
        await page.waitForLoadState('networkidle');
        await header.click();
        const sheet = page.getByRole('dialog').filter({ visible: true });
        const sliders = sheet.locator('[data-week-sliders]');
        await expect(sliders).toBeVisible();
        await expect(sliders.locator('[data-day-slider]')).toHaveCount(7);

        // Je Projekt eine eigene, weit entfernte Woche.
        const heading = sheet.locator('p.font-rounded').first();
        const forward = sheet.getByRole('button', { name: 'Woche danach' });
        const ahead = testInfo.project.name.toLowerCase().includes('iphone') ? 8 : 9;
        for (let i = 0; i < ahead; i++) {
            await expect(forward).toBeEnabled();
            const before = await heading.innerText();
            await forward.click();
            await expect(heading).not.toHaveText(before);
        }
        await expect(forward).toBeEnabled();

        // Einen Tag mit Zeit frei schieben, sichern, dann zurück aufs Raster.
        const slider = sliders.locator('[data-day-slider]');
        let index = -1;
        for (let i = 0; i < 7; i++) {
            if ((await slider.nth(i).inputValue()) !== '0') { index = i; break; }
        }
        expect(index, 'ein Tag mit Zeit').toBeGreaterThan(-1);
        await slider.nth(index).fill('0');
        await expect(sliders.locator('[data-day-value]').nth(index)).toHaveText('frei');
        await page.screenshot({ path: test.info().outputPath('spaetere-woche-regler.png') });
        await sheet.getByRole('button', { name: 'Woche speichern' }).click();
        await expect(sheet.getByText('Angepasst', { exact: true })).toBeVisible();

        await sheet.getByRole('button', { name: 'Zurück auf mein Wochenraster' }).click();
        await sheet.getByRole('button', { name: 'Woche speichern' }).click();
        await expect(sheet.getByText('Angepasst', { exact: true })).toBeHidden();
    });

    test('Ein langer Terminname steht bei 320 px unter der Reihe, nicht unter dem Regler', async ({ page }) => {
        // Befund des Testers (01.01.2027): „Lauftreff Eilenriede Hannover Dienstag
        // fällt diese Woche aus“ brach in der 34 px schmalen Namensspalte in acht
        // Zeilen und lief unter den Regler. Der Server liefert den Termin hier
        // nachgebaut, das Testkonto hat keinen.
        await page.setViewportSize({ width: 320, height: 640 });
        await page.route(/\/api\/week-availability(\?|$)/, async (route) => {
            if (route.request().method() !== 'GET') return route.continue();
            const res = await route.fetch();
            const data = await res.json();
            if (Array.isArray(data.days) && data.days[1]) {
                Object.assign(data.days[1], { fixed: 'Lauftreff Eilenriede Hannover Dienstag', fixed_kind: 'interval', available: false, minutes: 0 });
            }
            await route.fulfill({ response: res, json: data });
        });
        await page.goto('/plan');
        const header = page.locator('[data-later-weeks-header]').filter({ visible: true }).first();
        await expect(header).toBeVisible();
        await page.waitForLoadState('networkidle');
        await header.click();
        const sheet = page.getByRole('dialog').filter({ visible: true });
        const sliders = sheet.locator('[data-week-sliders]');
        await expect(sliders).toBeVisible();

        const note = sliders.locator('[data-day-note]').first();
        await expect(note).toContainText('fällt diese Woche aus');
        const row = sliders.locator('[data-day-row]').nth(1);
        const slider = row.locator('[data-day-slider]');
        const name = row.locator('[data-day-name]');
        const [n, s, r, nm] = await Promise.all([note.boundingBox(), slider.boundingBox(), row.boundingBox(), name.boundingBox()]);
        expect(n.y, 'Satz unter dem Regler').toBeGreaterThanOrEqual(s.y + s.height - 1);
        expect(n.width, 'Satz in voller Breite').toBeGreaterThan(r.width * 0.8);
        expect(n.height, 'höchstens zwei Zeilen').toBeLessThan(40);
        expect(nm.x + nm.width, 'Name endet vor dem Regler').toBeLessThanOrEqual(s.x + 1);
        // Auch die Marke „Termin“ bzw. „Lang“ (unter 360 px ein Punkt).
        const marks = sliders.locator('[data-day-mark]').filter({ visible: true });
        expect(await marks.count(), 'mindestens die Marke des Termins').toBeGreaterThan(0);
        for (const mark of await marks.all()) {
            const m = await mark.boundingBox();
            expect(m.x + m.width, 'Marke endet vor dem Regler').toBeLessThanOrEqual(s.x + 1);
        }
        await page.screenshot({ path: test.info().outputPath('termin-320.png') });
    });

    test('Die Sonntagsfrage öffnet die Woche mit Reglern', async ({ page }) => {
        // Die Frage kommt nur am Sonntag: sie wird mit den echten Tagen der
        // nächsten Woche in die Antwort des Servers gelegt, gesichert wird nichts.
        const week = iso(nextMonday());
        const res = await page.request.get(`/api/week-availability?week=${week}`, { headers: { Accept: 'application/json' } });
        expect(res.ok()).toBeTruthy();
        const { days } = await res.json();
        const value = { weekStart: week, days, adjusted: false, preview: null };
        const json = JSON.stringify(value);
        const html = json.replace(/&/g, '&amp;').replace(/"/g, '&quot;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
        await page.route(/\/dashboard(\?.*)?$/, async (route) => {
            const response = await route.fetch();
            const body = (await response.text())
                .replace('&quot;weekCheck&quot;:null', `&quot;weekCheck&quot;:${html}`)
                .replace('"weekCheck":null', `"weekCheck":${json}`);
            await route.fulfill({ response, body });
        });

        await page.goto('/dashboard');
        const ask = page.getByRole('button', { name: 'Anpassen' }).filter({ visible: true }).first();
        await expect(ask).toBeVisible();
        await ask.click();
        const sheet = page.getByRole('dialog').filter({ visible: true });
        await expect(sheet.locator('[data-week-sliders] [data-day-slider]')).toHaveCount(7);
        await page.screenshot({ path: test.info().outputPath('sonntagsfrage-regler.png') });
        // Kein Escape zum Schluss: die Punkte-Karte darunter ist nur versteckt und
        // hört auf Escape; geschlossen fehlte sie points.spec am Desktop.
    });
    test('Wie war deine Woche? zeigt nach einem Tipp, was die Antwort heißt', async ({ page }) => {
        // Die Sonntagsfrage wird mit der Zeile „Wie war deine Woche?“ in die
        // Antwort des Servers gelegt. Antworten nimmt der Server nur sonntags
        // und montags an; der Test beantwortet sie darum selbst mit dem Satz,
        // den WeekFeeling::effectFor() für eine Belastungswoche liefert
        // (geprüft in WeekFeelingTest). Gesichert wird nichts.
        const SENTENCES = { hard: 'Nächste Woche etwas weniger, eine harte Einheit wird locker.', ok: 'Dann bleibt es so.', easy: 'Nächste Woche darf etwas mehr kommen.' };
        await page.route(/\/api\/week-feel$/, async (route) => {
            const { answer } = route.request().postDataJSON();
            await route.fulfill({ json: { answer, sentence: SENTENCES[answer], replanning: false, limit: null } });
        });
        const week = iso(nextMonday());
        const value = {
            weekStart: week, days: [], adjusted: false, preview: null,
            feel: { week_start: week, done: 5, total: 5, run_km: 24.6, answer: null, sentence: null },
        };
        const json = JSON.stringify(value);
        const html = json.replace(/&/g, '&amp;').replace(/"/g, '&quot;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
        await page.route(/\/dashboard(\?.*)?$/, async (route) => {
            const response = await route.fetch();
            const body = (await response.text())
                .replace('&quot;weekCheck&quot;:null', `&quot;weekCheck&quot;:${html}`)
                .replace('"weekCheck":null', `"weekCheck":${json}`);
            await route.fulfill({ response, body });
        });

        await page.goto('/dashboard');
        const row = page.locator('[data-week-feel]').filter({ visible: true }).first();
        await expect(row).toBeVisible();
        await expect(row).toContainText('5 von 5 Einheiten');
        await row.locator('[data-week-feel-choice="hard"]').click();
        await expect(row.locator('[data-week-feel-choice="hard"]')).toHaveAttribute('aria-checked', 'true');
        await expect(row.locator('[data-week-feel-sentence]')).toHaveText(SENTENCES.hard);
        // Die gewählte Antwort trägt die neutrale Auswahlfarbe (dunkle Pille),
        // nie Grün — auch nicht bei „Zu hart“.
        // Der Knopf blendet die Farbe über, darum nachfragen statt einmal lesen.
        const ink = await row.locator('h2').evaluate((el) => getComputedStyle(el).color);
        await expect(row.locator('[data-week-feel-choice="hard"]')).toHaveCSS('background-color', ink);
        // Am Desktop derselbe Innenabstand wie die Karten darum herum.
        if ((page.viewportSize()?.width ?? 0) >= 1024) {
            const pad = await row.evaluate((el) => parseFloat(getComputedStyle(el).paddingLeft));
            expect(pad).toBeGreaterThanOrEqual(28);
        }
        const over = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
        expect(over).toBeLessThanOrEqual(1);
        await page.screenshot({ path: test.info().outputPath('wie-war-die-woche.png') });

        await row.locator('[data-week-feel-choice="ok"]').click();
        await expect(row.locator('[data-week-feel-sentence]')).toContainText('Dann bleibt es so.');
    });
});

test.describe('ohne Vorschau', () => {
    test('Deine Woche und Spätere Wochen bleiben beim alten Stand', async ({ page }) => {
        await page.goto('/mehr/woche');
        await expect(page).toHaveTitle(/Deine Woche/);
        await page.waitForLoadState('networkidle');
        await expect(page.locator('[data-feld]').first()).toBeAttached();
        await expect(page.locator('[data-week-sliders]')).toHaveCount(0);

        await page.goto('/plan');
        const header = page.locator('[data-later-weeks-header]').filter({ visible: true }).first();
        await expect(header).toBeVisible();
        await page.waitForLoadState('networkidle');
        await header.click();
        const sheet = page.getByRole('dialog').filter({ visible: true });
        await expect(sheet.getByText(/Wie im Wochenraster|Angepasst/)).toBeVisible();
        await expect(sheet.locator('[data-week-sliders]')).toHaveCount(0);
    });
});
