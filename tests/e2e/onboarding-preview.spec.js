// Onboarding mit einer Frage je Seite (seit 01.01.2027, nur in der Vorschau).
// Jan: „pro Seite nicht viel … nicht alles auf einmal.“ Mockup „Onboarding mit
// einer Frage je Seite“. Das Konto testneu2@zone3.test aus `testdev:create` hat
// die Vorschau an und das Onboarding offen; der Test geht jede Seite bis vor
// „Plan erstellen“ und prüft, dass das gespeicherte Wochenraster genau den
// Reglern entspricht. iPhone und Desktop laufen nacheinander gegen dieselbe
// Datenbank: beim zweiten Lauf ist alles vorbelegt, der Weg ist derselbe.
// Ohne Vorschau bleibt das Onboarding wie bisher (onboarding.spec.js).
import { test, expect } from '@playwright/test';

test.use({ storageState: { cookies: [], origins: [] }, serviceWorkers: 'block' });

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

/** Überschrift der Seite, Abschnitt im Balken und der Zähler „n/4“. */
async function expectPage(page, heading, n) {
    await expect(page.getByRole('heading', { level: 1, name: heading })).toBeVisible();
    await expect(page.getByRole('group', { name: `Schritt ${n} von 4` })).toBeVisible();
    await expect(page.getByText(`${n}/4`, { exact: true }).filter({ visible: true })).toBeVisible();
}

/** Nichts läuft seitlich aus dem Bild. */
async function expectNoSideScroll(page) {
    const over = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
    expect(over).toBeLessThanOrEqual(1);
}

const next = (page) => page.locator('[data-onb-next]');

/** Frage im Abschnitt, ohne Nenner („Ziel · Frage 2“): der Nenner sprang (01.01.2027). */
async function expectQuestion(page, section, n) {
    const eyebrow = page.locator('[data-onb-eyebrow]');
    await expect(eyebrow).toHaveText(new RegExp(`^\\s*${section}\\s*·\\s*Frage ${n}\\s*$`));
}

/** Wie weit der Balken im Abschnitt ist (0 bis 1). */
const partOf = async (page) => Number(await page.locator('[data-onb-eyebrow]').getAttribute('data-onb-part'));

/** Grundfarbe eines Elements, wie der Browser sie malt. */
const background = (loc) => loc.evaluate((el) => getComputedStyle(el).backgroundColor);

/** Eine gewählte Kachel trägt ihre Farbe, nicht die der Karte daneben. */
async function expectPickedColour(picked, other) {
    const b = await background(other);
    // Die Farbe blendet über `transition` ein: abwarten, bis sie steht.
    await expect.poll(() => background(picked), { message: `nicht gewählt ${b}` }).not.toBe(b);
    expect(await background(picked)).not.toBe('rgba(0, 0, 0, 0)');
}

/** Ein Datum in 15 Wochen, als YYYY-MM-DD in Berliner Zeit. */
function raceDate() {
    const d = new Date();
    d.setDate(d.getDate() + 15 * 7);
    return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
}

test('Onboarding in der Vorschau: eine Frage je Seite bis „Plan erstellen“', async ({ page }) => {
    test.setTimeout(90_000);
    await page.goto('/login');
    await page.waitForLoadState('networkidle');
    await expect(async () => {
        if (!(await page.locator('#password').isVisible())) {
            await page.getByRole('button', { name: 'Anmelden', exact: true }).click({ timeout: 2_000 });
        }
        await expect(page.locator('#email')).toBeVisible({ timeout: 1_000 });
        await expect(page.locator('#password')).toBeVisible({ timeout: 1_000 });
    }).toPass({ timeout: 20_000 });
    // Regler je Tag: eine Zahl aus dem Profil, die keine Stufe ist, bleibt.
    // Die erste Seite /onboarding bekommt am Donnerstag 75 min. Einer
    // Weiterleitung nach dem Anmelden folgt Playwright ohne die Route, darum
    // lädt der Test die Seite danach einmal neu (HTML mit `data-page`).
    let seeded = false;
    const seed = (data) => {
        const prefill = data.props.prefill ?? (data.props.prefill = {});
        prefill.availability ??= {
            monday: { available: true, duration_min: 60 }, tuesday: { available: false, duration_min: 0 },
            wednesday: { available: true, duration_min: 45 }, thursday: { available: false, duration_min: 0 },
            friday: { available: true, duration_min: 60 }, saturday: { available: true, duration_min: 90 },
            sunday: { available: false, duration_min: 0 },
        };
        prefill.availability.thursday = { available: true, duration_min: 75 };
        seeded = true;
        return data;
    };
    const unescape = (t) => t.replace(/&quot;/g, '"').replace(/&#039;/g, "'").replace(/&lt;/g, '<').replace(/&gt;/g, '>').replace(/&amp;/g, '&');
    const escape = (t) => t.replace(/&/g, '&amp;').replace(/"/g, '&quot;').replace(/'/g, '&#039;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
    await page.route(/\/onboarding(\?.*)?$/, async (route) => {
        const request = route.request();
        if (seeded || request.method() !== 'GET') return route.fallback();
        const response = await route.fetch();
        if (request.headers()['x-inertia']) {
            return route.fulfill({ response, json: seed(await response.json()) });
        }
        const body = (await response.text()).replace(/data-page="([^"]*)"/, (_, raw) => `data-page="${escape(JSON.stringify(seed(JSON.parse(unescape(raw)))))}"`);
        await route.fulfill({ response, body });
    });
    await page.locator('#email').fill('testneu2@zone3.test');
    await page.locator('#password').fill('testneu2-passwort');
    await page.locator('#password').press('Enter');
    await page.waitForURL(/\/onboarding/);
    await page.waitForLoadState('networkidle');
    if (!seeded) {
        await page.reload();
        await page.waitForLoadState('networkidle');
    }
    expect(seeded, 'Donnerstag mit 75 min in der Antwort').toBe(true);

    // Start: vier Schritte, je eine Frage.
    const start = page.locator('[data-onb-one="start"]');
    await expect(start).toBeVisible();
    await expect(start).toContainText('Vier Schritte.');
    await expect(start).toContainText('Je eine Frage.');
    await page.getByRole('button', { name: 'Los geht’s' }).click();

    // ── Ziel ──
    await expectPage(page, 'Läufst du auf ein Rennen hin?', 1);
    await expectQuestion(page, 'Ziel', 1);
    let part = await partOf(page);
    expect(part).toBeGreaterThan(0);
    // Vorwärts wird der Balken nie kürzer.
    const forward = async () => {
        const now = await partOf(page);
        expect(now, 'der Balken springt nicht zurück').toBeGreaterThanOrEqual(part);
        part = now;
    };
    // Ein neues Konto startet ohne Auswahl (beim zweiten Lauf ist das Rennen gespeichert).
    // Die Anmeldung kam per Inertia-Besuch: die Props stehen im Verlauf, nicht im HTML.
    const fresh = await page.evaluate(() => !window.history.state?.page?.props?.prefill?.goal);
    if (fresh) await expect(page.getByRole('radio', { checked: true })).toHaveCount(0);
    await page.getByRole('radio', { name: /Ja, auf ein Rennen/ }).click();   // geht von selbst weiter

    // Backyard: Runden 1 bis 100, kein Weg ohne Runden (der Server verlangt sie).
    await expectPage(page, 'Welche Strecke?', 1);
    await expectQuestion(page, 'Ziel', 2);
    await forward();
    const other = page.getByRole('button', { name: 'Andere Strecke oder Backyard Ultra' });
    if (await other.isVisible()) await other.click();
    // Eine eigene Strecke startet leer, nicht mit der Länge des Halbmarathons.
    await page.getByRole('radio', { name: /Eigene Strecke/ }).click();
    await expect(page.locator('[data-onb-km]')).toHaveValue('');
    await page.getByRole('radio', { name: /Backyard Ultra/ }).click();
    await expectPage(page, /Wann ist dein Backyard Ultra\?/, 1);
    await forward();
    await page.locator('[data-onb-date]').fill(raceDate());
    await next(page).click();
    await expectPage(page, 'Wie viele Runden?', 1);
    await expectQuestion(page, 'Ziel', 4);
    await forward();
    expect(part).toBe(1);
    await expect(page.getByRole('button', { name: /Ohne Ziel/ })).toHaveCount(0);
    const more = page.getByRole('button', { name: 'Eine Runde mehr' });
    for (let i = 0; i < 95; i++) await more.click();
    await expect(page.getByText('100', { exact: true })).toBeVisible();
    await next(page).click();
    await expectPage(page, 'Wie viel Zeit hast du?', 2);
    // Zurück bis zur Strecke und den Halbmarathon nehmen.
    const back = page.getByRole('button', { name: 'Zurück', exact: true });
    await back.click();
    await expectPage(page, 'Wie viele Runden?', 1);
    await back.click();
    await expectPage(page, /Wann ist dein Backyard Ultra\?/, 1);
    await back.click();
    await expectPage(page, 'Welche Strecke?', 1);
    await expectQuestion(page, 'Ziel', 2);
    part = await partOf(page);
    await page.getByRole('radio', { name: /Halbmarathon/ }).click();

    await expectPage(page, /Wann ist dein Halbmarathon\?/, 1);
    await expectQuestion(page, 'Ziel', 3);
    await forward();
    await page.locator('[data-onb-date]').fill(raceDate());
    await expect(page.locator('[data-onb-reply]')).toContainText('Wochen bis zum Start');
    // Genau 15 Wochen voraus sind 15 Wochen, zu jeder Uhrzeit (vorher am Abend 14).
    await expect(page.locator('[data-onb-reply]')).toContainText('15 Wochen');
    await next(page).click();

    await expectPage(page, 'Hast du eine Zielzeit?', 1);
    await forward();
    await page.getByRole('button', { name: '5 Minuten schneller' }).click();
    await expect(page.locator('[data-onb-reply]')).toContainText('pro Kilometer');
    await next(page).click();

    // ── Zeit: ein Regler je Tag, ganz links heißt frei ──
    await expectPage(page, 'Wie viel Zeit hast du?', 2);
    const slider = (day) => page.getByRole('slider', { name: day, exact: true });
    // Stufen: 0 frei, 1 = 30, 2 = 45, 3 = 60, 4 = 90, 5 = 120, 6 = 180 min
    // (Donnerstag mit 75 min hat eine Stufe mehr und bleibt unberührt).
    await slider('Montag').fill('3');
    await slider('Dienstag').fill('0');
    await slider('Mittwoch').fill('2');
    await slider('Freitag').fill('0');
    await slider('Samstag').fill('4');
    await slider('Sonntag').fill('0');
    await expect(page.locator('[data-onb-sum]')).toContainText('4 Tage');
    await expect(page.locator('[data-day-value="tuesday"]')).toHaveText('frei');
    await expect(page.locator('[data-day-value="wednesday"]')).toHaveText('45 min');
    // 75 min aus dem Profil: eigene Stufe, nie auf 60 oder 90 gerundet.
    await expect(page.locator('[data-day-value="thursday"]')).toHaveText('1:15 h');
    expect(await slider('Donnerstag').getAttribute('max')).toBe('7');
    await expectNoSideScroll(page);
    await next(page).click();

    // Der lange Lauf bekommt seinen Tag: Mittwoch wird der längste.
    await expectPage(page, 'Wo passt der lange Lauf?', 2);
    await page.getByRole('radio', { name: /Mittwoch/ }).click();
    // Der Hinweis steht im Fuß und bleibt stehen, bis „Weiter“ getippt wird.
    await expect(page.locator('[data-onb-note]')).toContainText('Mittwoch');
    await expect(page.locator('[data-onb-note]')).toBeInViewport();
    await expectPickedColour(page.getByRole('radio', { name: /Mittwoch/ }), page.getByRole('radio', { name: /Montag/ }));
    await expect(page.getByRole('radio', { name: /Mittwoch/ })).toContainText('2 h');
    // Umentscheiden: jede Wahl rechnet vom Stand vor der ersten Wahl (01.01.2027).
    await page.getByRole('radio', { name: /Montag/ }).click();
    await expect(page.getByRole('radio', { name: /Mittwoch/ })).toContainText('45 min');
    await expect(page.getByRole('radio', { name: /Montag/ })).toContainText('2 h');
    // Zurück auf Samstag, den längsten Tag vor der ersten Wahl: alles wie auf
    // den Reglern, „Passt.“, und wie angesagt genügt das Antippen (Befund:
    // vorher stand „Antippen genügt“ da, aber es ging nicht weiter).
    await page.getByRole('radio', { name: /Samstag/ }).click();
    await expect(page.getByRole('radio', { name: /Montag/ })).toContainText('1 h');
    await expect(page.getByRole('radio', { name: /Samstag/ })).toContainText('1,5 h');
    await expect(page.locator('[data-onb-note]')).toContainText('Samstag');
    await expectPage(page, 'Hast du einen festen Termin?', 2);
    await page.getByRole('button', { name: 'Zurück', exact: true }).click();
    await expectPage(page, 'Wo passt der lange Lauf?', 2);
    await page.getByRole('radio', { name: /Mittwoch/ }).click();
    await expect(page.getByRole('radio', { name: /Mittwoch/ })).toContainText('2 h');
    await expect(page.getByRole('radio', { name: /Samstag/ })).toContainText('1,5 h');
    await page.waitForTimeout(900);
    await expectPage(page, 'Wo passt der lange Lauf?', 2);
    await next(page).click();

    await expectPage(page, 'Hast du einen festen Termin?', 2);
    await page.getByRole('radio', { name: /Ja, jede Woche/ }).click();
    await expectPickedColour(page.getByRole('radio', { name: /Ja, jede Woche/ }), page.getByRole('radio', { name: /^Nein/ }));
    await page.getByRole('radio', { name: 'Montag', exact: true }).click();
    await page.getByRole('radio', { name: 'Intervalle', exact: true }).click();
    await page.getByLabel('Name, freiwillig').fill('Laufclub');
    await next(page).click();

    await expectPage(page, 'Wie viel läufst du zurzeit?', 2);
    await page.getByRole('radio', { name: /10–25 km/ }).click();

    await expectPage(page, 'So sieht deine Woche aus.', 2);
    await expect(page.locator('[data-onb-reply]')).toContainText('4 Tage');
    await next(page).click();   // „Passt so“ speichert

    // ── Uhr ──
    await expectPage(page, 'Welche Uhr trägst du?', 3);
    await page.getByRole('button', { name: 'Ich laufe ohne Uhr' }).click();
    await expectPage(page, 'Kennst du eine Bestzeit?', 3);
    await expectQuestion(page, 'Uhr', 2);
    // Das Alter ist Pflicht (der Server verlangt es): ohne kein „Weiter“,
    // ein falsches steht direkt am Feld.
    const age = page.getByLabel('Dein Alter');
    await expect(age).toHaveAttribute('aria-required', 'true');
    // Bei 320 × 640 lag das Alter unter der festen Leiste, und das graue
    // „Weiter“ sagte nicht, warum (Tester, 01.01.2027). Jetzt holt ein Tipp
    // das erste fehlende Feld mit seinem Fehler über die Leiste.
    const visibleOverBar = (loc) => loc.evaluate((el) => {
        const r = el.getBoundingClientRect();
        return [[r.left + 8, r.top + 4], [r.right - 8, r.bottom - 4]]
            .every(([x, y]) => el.contains(document.elementFromPoint(x, y)));
    });
    const sizeBefore = page.viewportSize();
    await page.setViewportSize({ width: 320, height: 640 });
    await page.evaluate(() => window.scrollTo(0, 0));
    await expect(next(page)).toHaveAttribute('data-onb-dim', '');
    // Grau heißt hier nicht gesperrt: der Tipp geht durch, den Grund nennt
    // der Knopf über aria-describedby.
    await expect(next(page)).toHaveAccessibleDescription('Es fehlt noch deine Zeit.');
    await next(page).click();
    await expect(page.locator('[data-onb-race-error]')).toContainText('Trag deine Zeit ein');
    await page.getByLabel('Deine Zeit').fill('2430');
    await page.evaluate(() => window.scrollTo(0, 0));
    await expect(next(page)).toHaveAccessibleDescription('Es fehlt noch dein Alter.');
    await next(page).click();
    const ageMissing = page.locator('[data-onb-age-error]');
    await expect(ageMissing).toHaveText('Bitte trag dein Alter ein.');
    await expect(age).toBeFocused();
    await expect.poll(() => visibleOverBar(page.locator('[data-onb-age]'))).toBe(true);
    await page.setViewportSize(sizeBefore);
    await expect(next(page)).toHaveAttribute('data-onb-dim', '');
    await age.fill('12');
    await expect(next(page)).toHaveAttribute('data-onb-dim', '');
    const ageError = page.locator('[data-onb-age-error]');
    await expect(ageError).toBeVisible();
    await expect(ageError).toBeInViewport();
    await age.fill('35');
    await expect(ageError).toHaveCount(0);
    await expect(next(page)).not.toHaveAttribute('data-onb-dim', '');
    // Eine Zahl sind Minuten (Jan, 01.01.2027: „55“ bei 10 km wurde abgelehnt,
    // „Das versteht ein User auch nicht.“). Das Feld sagt, wie es liest, das
    // Beispiel passt zur Strecke, ein Fehler steht am Feld.
    const time = page.getByLabel('Deine Zeit');
    const line = page.locator('[data-onb-race-line]');
    const raceError = page.locator('[data-onb-race-error]');
    await page.getByRole('radio', { name: 'Halbmarathon' }).click();
    await expect(time).toHaveAttribute('placeholder', '1:55:00');
    await time.fill('');
    await time.pressSequentially('105');
    await expect(time).toHaveValue('105');
    await expect(line).toHaveText('Gilt als 1:45:00 Std.');
    await time.fill('55:75');
    await time.blur();
    await expect(raceError).toBeVisible();
    await expect(raceError).toBeInViewport();
    await expect(next(page)).toHaveAttribute('data-onb-dim', '');
    await page.getByRole('radio', { name: '10 km' }).click();
    await expect(time).toHaveAttribute('placeholder', '55:00');
    await time.fill('');
    await time.pressSequentially('55');
    await expect(raceError).toHaveCount(0);
    await expect(line).toHaveText('Gilt als 55:00 Min.');
    await expect(next(page)).not.toHaveAttribute('data-onb-dim', '');
    // Der Server nimmt es an: weiter zum Coach.
    await next(page).click();

    // ── Coach ──
    await expectPage(page, 'Wer coacht dich?', 4);
    await expect(page.getByRole('radio').first()).toBeVisible();
    await next(page).click();
    await expectPage(page, 'Ein Haken noch.', 4);
    await expect(next(page)).toHaveText(/Plan erstellen/);
    await expect(next(page)).toBeDisabled();
    // Bei 320 px steht der Haken über dem Knopf in der festen Leiste, nicht
    // unter dem Text außerhalb des Bilds (Jan, 05.12.2026).
    const size = page.viewportSize();
    await page.setViewportSize({ width: 320, height: 568 });
    await page.evaluate(() => window.scrollTo(0, 0));
    const consent = page.locator('label').filter({ has: page.getByRole('checkbox') });
    await expect(consent).toBeInViewport({ ratio: 1 });
    // Ganz zu sehen, nicht unter der festen Leiste versteckt.
    expect(await consent.evaluate((el) => {
        const r = el.getBoundingClientRect();
        return [[r.left + 8, r.top + 8], [r.right - 8, r.bottom - 8]]
            .every(([x, y]) => el.contains(document.elementFromPoint(x, y)));
    })).toBe(true);
    await expect(next(page)).toBeInViewport();
    await page.setViewportSize(size);
    await page.locator('label').filter({ has: page.getByRole('checkbox') }).click({ position: { x: 24, y: 24 } });
    await expect(page.getByRole('checkbox')).toBeChecked();
    await expect(next(page)).toBeEnabled();

    // Zurück führt eine Seite zurück.
    await page.getByRole('button', { name: 'Zurück', exact: true }).click();
    await expectPage(page, 'Wer coacht dich?', 4);

    // Gespeichert ist genau, was die Regler zeigten.
    await page.reload();
    await page.waitForLoadState('networkidle');
    const prefill = await page.evaluate(() => JSON.parse(document.getElementById('app').dataset.page).props.prefill);
    const grid = prefill.availability;
    expect(grid.monday).toMatchObject({ available: true, duration_min: 60, fixed: { type: 'interval', label: 'Laufclub' } });
    expect(grid.tuesday.available).toBe(false);
    expect(grid.wednesday).toMatchObject({ available: true, duration_min: 120 });
    expect(grid.wednesday.fixed ?? null).toBeNull();
    expect(grid.thursday).toMatchObject({ available: true, duration_min: 75 });
    expect(grid.friday.available).toBe(false);
    expect(grid.saturday).toMatchObject({ available: true, duration_min: 90 });
    expect(grid.sunday.available).toBe(false);
    expect(prefill.starting_volume).toBe('10to25');
    expect(prefill.goal.race_distance).toBe('half_marathon');
    expect(prefill.goal.race_date).toBe(raceDate());
});
