// Das mutige Design steht hinter `useBold()` (`auth.bold`): Konten mit Vorschau
// sehen es, ab dem großen Update (29.12.2026, `BigUpdate`) alle. Das Testkonto
// hat keine Vorschau, und in der Testdatenbank ist kein Zeitpunkt gesetzt.
// Dieser Test schaltet das Design für die Seite ein, indem er `auth.bold` in
// der Antwort des Servers umdreht — `auth.preview` bleibt aus, das Konto und
// die Datenbank bleiben, wie sie sind, die übrigen Tests prüfen weiter den
// alten Stand. Im Lauf „nach dem Update“ (`E2E_BIG_UPDATE=1`) liefert der
// Server `auth.bold` schon selbst, das Umdrehen ändert dann nichts.
import { test, expect } from '@playwright/test';
import { dismissPointsMoment, splitUnits } from './helpers.js';

const IGNORED = [/openfreemap\.org/, /Failed to load resource: net::ERR_/];

// Der Service Worker lädt die erste Seite neu und holt sie dann selbst: an
// ihm vorbei sieht `page.route` die Antwort nicht.
test.use({ serviceWorkers: 'block' });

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
    // Nach dem großen Update hat auch das Testkonto Punkte, und ihre Karte liegt einmal über Heute.
    await dismissPointsMoment(page);

    // Erste Seite (HTML mit eingebetteten Props) und Inertia-Antworten (JSON).
    await page.route(/\/(dashboard|plan|calendar|events|statistics|workouts|freunde(\/crew\/\d+)?|onboarding|plan\/erster\/\d+|events\/\d+\/plan|activities(\/\d+)?|mehr(\/(kraft|rad|schwimmen))?)(\?.*)?$/, async (route) => {
        const response = await route.fetch();
        const body = (await response.text())
            .replace('&quot;bold&quot;:false', '&quot;bold&quot;:true')
            .replace('"bold":false', '"bold":true');
        await route.fulfill({ response, body });
    });
});

test.afterEach(async () => {
    expect(problems, problems.join('\n')).toEqual([]);
});

test('Vorschau: Heute zeigt unten das mutige Design am Telefon, am Desktop in voller Breite', async ({ page, isMobile }) => {
    await page.goto('/dashboard');

    const week = page.getByTestId('bold-week');
    const next = page.getByTestId('bold-next');
    const last = page.getByTestId('bold-last').first();
    const body = page.getByTestId('bold-body');

    if (!isMobile) {
        // Ab lg steht der Desktop aus der zweiten Mockup-Runde, in voller Breite.
        await expect(week).toBeHidden();
        await expect(page.getByTestId('bold-hero-desk').filter({ visible: true }).first()).toBeVisible();
        await expect(page.getByTestId('bold-race-desk')).toContainText('Testdev-Halbmarathon');
        await expect(page.getByTestId('bold-week-desk')).toBeVisible();
        await expect(page.getByTestId('bold-next-desk')).toBeVisible();
        const wideDesk = await page.evaluate(() => document.documentElement.scrollWidth > window.innerWidth + 1);
        expect(wideDesk).toBe(false);
        return;
    }

    // Körper schweigt beim Testkonto: dort fragt die Checkliste nach der Tagesform.
    expect(await body.count()).toBeLessThanOrEqual(1);
    await expect(week).toBeVisible();
    await expect(week.getByRole('listitem')).toHaveCount(7);
    await expect(week.getByText('Testdev-Halbmarathon')).toBeVisible();
    await expect(next).toBeVisible();
    await expect(next.getByRole('listitem').first()).toBeVisible();
    await expect(last).toBeVisible();
    // Der alte Stand steht am Telefon nicht daneben.
    await expect(page.getByRole('region', { name: 'Deine Woche' }).filter({ visible: true })).toHaveCount(1);

    // Nichts läuft aus dem Bildschirm.
    const wide = await page.evaluate(() => document.documentElement.scrollWidth > window.innerWidth + 1);
    expect(wide).toBe(false);

    // Eine Kachel führt in die Details der Einheit.
    await next.getByRole('listitem').first().click();
    await expect(page).toHaveURL(/\/events\/\d+\/plan\?open=\d+/);
});

test('Vorschau: der Plan zeigt am Telefon Ring-Karte und Tagesbalken, am Desktop in voller Breite', async ({ page, isMobile }) => {
    await page.goto('/plan');
    await expect(page).toHaveURL(/\/events\/\d+\/plan/);

    const header = page.getByTestId('bold-plan-header');
    const card = page.getByTestId('bold-plan-card');
    const weeks = page.getByTestId('bold-plan-weeks');

    if (!isMobile) {
        await expect(card).toBeHidden();
        await expect(weeks).toBeHidden();
        await expect(page.getByTestId('bold-plan-card-desk')).toContainText('Prognose');
        await expect(page.getByTestId('bold-plan-week-desk')).toBeVisible();
        await expect(page.getByRole('heading', { name: 'Alle Einheiten' })).toBeVisible();
        const wideDesk = await page.evaluate(() => document.documentElement.scrollWidth > window.innerWidth + 1);
        expect(wideDesk).toBe(false);
        return;
    }

    await expect(header.getByRole('heading', { name: 'Plan' })).toBeVisible();
    await expect(header.getByRole('link', { name: 'Rennen' })).toBeVisible();
    await expect(card).toContainText('Woche 1 von');
    await expect(card).toContainText('Prognose');

    // Die laufende Woche steht ganz da, Montag bis Sonntag.
    const thisWeek = weeks.locator('[data-bold-week]').first();
    await expect(thisWeek.getByRole('heading', { name: 'Diese Woche' })).toBeVisible();
    await expect(thisWeek.getByRole('listitem')).toHaveCount(7);
    // Die alte Liste steht nicht daneben.
    await expect(page.getByRole('heading', { name: 'Diese Woche' }).filter({ visible: true })).toHaveCount(1);

    const wide = await page.evaluate(() => document.documentElement.scrollWidth > window.innerWidth + 1);
    expect(wide).toBe(false);

    // Die Karte klappt auf, ein Balken öffnet die Details.
    await card.getByRole('button').first().click();
    await expect(card.getByRole('button', { name: 'Als Story teilen' })).toBeVisible();
    await weeks.locator('[data-bold-bar="open"]').first().click();
    await expect(page.getByText('Ablauf').filter({ visible: true }).first()).toBeVisible();

    // Monat trägt denselben Kopf.
    await page.keyboard.press('Escape');
    await page.goto('/calendar');
    await expect(page.getByTestId('bold-plan-header')).toBeVisible();
    await expect(page.getByTestId('bold-plan-switch').getByRole('link', { name: 'Monat' })).toHaveAttribute('aria-current', 'page');
});

test('Vorschau: eine Aktivität zeigt am Telefon den farbigen Kopf, am Desktop in voller Breite', async ({ page, isMobile }) => {
    await page.goto('/activities');
    await page.waitForLoadState('networkidle');

    // Die Liste trägt die Farbe der Sportart statt Orange.
    await expect(page.getByTestId('activity-icon').first()).toHaveClass(/bg-sport-/);

    const href = await page.locator('a[href*="/activities/"]').first().getAttribute('href');
    await page.goto(href);

    const hero = page.getByTestId('bold-activity-hero');
    if (isMobile) {
        await expect(hero).toBeVisible();
        await expect(hero.getByRole('button', { name: 'Teilen' })).toBeVisible();
        // Der Kopf passt in die Breite: nichts läuft aus dem Bild.
        const wider = await page.evaluate(() => document.documentElement.scrollWidth > window.innerWidth + 1);
        expect(wider).toBe(false);
    } else {
        await expect(hero).toHaveCount(0);
        await expect(page.getByTestId('bold-activity-hero-desk')).toBeVisible();
        await expect(page.getByTestId('bold-activity-hero-desk').getByRole('button', { name: 'Teilen' })).toBeVisible();
        const wideDesk = await page.evaluate(() => document.documentElement.scrollWidth > window.innerWidth + 1);
        expect(wideDesk).toBe(false);
    }
});

test('Vorschau: Ich zeigt am Telefon die farbigen Karten, am Desktop in voller Breite', async ({ page, isMobile }) => {
    await page.goto('/mehr');
    await page.waitForLoadState('networkidle');

    const top = page.getByTestId('bold-me');
    if (!isMobile) {
        await expect(top).toHaveCount(0);
        await expect(page.getByTestId('bold-me-desk')).toBeVisible();
        await expect(page.getByTestId('bold-sports-desk').getByRole('link', { name: /Laufen/ })).toBeVisible();
        await expect(page.getByTestId('bold-me-rows-desk')).toBeVisible();
        const wideDesk = await page.evaluate(() => document.documentElement.scrollWidth > window.innerWidth + 1);
        expect(wideDesk).toBe(false);
        return;
    }

    await expect(top).toBeVisible();
    await expect(top.getByRole('link', { name: 'Einstellungen' })).toBeVisible();
    await expect(top.getByText('Statistik')).toBeVisible();
    // Laufen ist immer an und steht als Karte im Stapel.
    await expect(page.getByTestId('bold-sports').getByRole('link', { name: /Laufen/ })).toBeVisible();
    const wider = await page.evaluate(() => document.documentElement.scrollWidth > window.innerWidth + 1);
    expect(wider).toBe(false);

    // Die Suche öffnet sich wie bisher über der Seite.
    await page.getByTestId('bold-search').click();
    await expect(page.getByRole('searchbox', { name: 'Einstellungen suchen' })).toBeVisible();
});

test('Vorschau: die Unterseiten Kraft, Rad und Schwimmen tragen am Telefon die Sportfarbe', async ({ page, isMobile }) => {
    for (const [path, color] of [['kraft', 'bg-sport-strength'], ['rad', 'bg-sport-bike'], ['schwimmen', 'bg-sport-swim']]) {
        await page.goto(`/mehr/${path}`);
        await page.waitForLoadState('networkidle');
        const hero = page.getByTestId('bold-sport-hero');
        if (isMobile) await expect(hero).toHaveClass(new RegExp(color));
        else await expect(hero).toHaveCount(0);
    }
});

test('Vorschau: der Monat zeigt am Telefon Farbfelder je Tag, am Desktop in voller Breite', async ({ page, isMobile }) => {
    await page.goto('/calendar');

    const month = page.getByTestId('bold-month');

    if (!isMobile) {
        // Am Desktop dasselbe Raster in breiten Feldern, der Tag steht rechts daneben.
        await expect(month).toBeVisible();
        await expect(page.getByTestId('bold-month-day').first()).toBeVisible();
        const wideDesk = await page.evaluate(() => document.documentElement.scrollWidth > window.innerWidth + 1);
        expect(wideDesk).toBe(false);
        return;
    }

    await expect(page.getByTestId('bold-plan-header').getByRole('heading', { name: 'Plan' })).toBeVisible();
    await expect(month).toBeVisible();
    // Heute ist gewählt. Steht heute eine Einheit an, ist das Feld ganz in ihrer Farbe; am Ruhetag
    // des Testplans (freitags, 25.12.2026 rot in der CI) ist es leer. Farbfelder gibt es im Monat immer.
    await expect(month.locator('button[aria-pressed="true"]')).toHaveAttribute('data-state', /^(done|empty)$/);
    // Am Monatsende gibt es keinen kommenden Tag mehr, am Monatsanfang keinen erledigten (31.12.2026 rot).
    await expect(month.locator('button[data-state="done"], button[data-state="open"]').first()).toBeVisible();
    await expect(page.getByTestId('bold-month-day').first()).toBeVisible();

    // Ein anderer Tag des Monats lässt sich antippen, die Ansicht darunter wechselt zu ihm.
    // Nur Tage mit Farbe: am Monatsende gibt es keinen kommenden mehr, am Anfang keinen erledigten.
    const dayTitle = page.locator('section h2').filter({ visible: true }).last();
    const before = await dayTitle.textContent();
    const other = month.locator('button:is([data-state="done"], [data-state="open"]):not([aria-pressed="true"])').first();
    const label = await other.getAttribute('aria-label');
    await other.click();
    await expect(month.getByRole('button', { name: label, exact: true })).toHaveAttribute('aria-pressed', 'true');
    await expect(dayTitle).not.toHaveText(before);
});

test('Vorschau: Rennen zeigt am Telefon die blaue Fläche mit Countdown, am Desktop in voller Breite', async ({ page, isMobile }) => {
    await page.goto('/events');

    const hero = page.getByTestId('bold-race-hero');

    if (!isMobile) {
        await expect(hero).toBeVisible();
        await expect(hero.getByText('Testdev-Halbmarathon')).toBeVisible();
        await expect(page.getByRole('button', { name: 'Rennen eintragen' })).toBeVisible();
        const wideDesk = await page.evaluate(() => document.documentElement.scrollWidth > window.innerWidth + 1);
        expect(wideDesk).toBe(false);
        return;
    }

    await expect(hero).toBeVisible();
    await expect(hero.getByText('Testdev-Halbmarathon')).toBeVisible();
    await expect(hero.getByText(/Dein Zielrennen/)).toBeVisible();
    await expect(hero.getByText('Ziel', { exact: true })).toBeVisible();
    await expect(page.getByRole('button', { name: 'Rennen eintragen' })).toBeVisible();

    // Ein Tipp auf die Fläche öffnet die Details mit dem Weg zum Plan.
    await hero.getByText('Testdev-Halbmarathon').click();
    await expect(page.getByText('Zum Plan').filter({ visible: true }).first()).toBeVisible();
});

// Die Triathlon-Zielwahl im Blatt „Rennen eintragen“ (geschlossene Beta): in der
// Vorschau am Telefon auf den Tokens, am Desktop im festen Dunkel aus T1.
test('Vorschau: die Triathlon-Zielwahl auf der Rennen-Seite ist am Telefon mutig', async ({ page, isMobile }) => {
    await page.route(/\/events(\?.*)?$/, async (route) => {
        const response = await route.fetch();
        const body = (await response.text())
            .replace('&quot;bold&quot;:false', '&quot;bold&quot;:true').replace('"bold":false', '"bold":true')
            .replace('&quot;triathlon&quot;:false', '&quot;triathlon&quot;:true').replace('"triathlon":false', '"triathlon":true');
        await route.fulfill({ response, body });
    });
    await page.goto('/events');

    await page.getByRole('button', { name: /Rennen eintragen|Neues Rennen|Rennen hinzufügen/ }).filter({ visible: true }).first().click();
    await page.getByText('Triathlon', { exact: true }).filter({ visible: true }).first().click();

    const boldBox = page.locator('[data-bold-tri-goal]');
    const olympic = page.getByRole('radio', { name: /Olympisch/ }).filter({ visible: true }).first();
    await expect(olympic).toBeVisible();

    if (!isMobile) {
        await expect(boldBox).toHaveCount(0);
        return;
    }

    await expect(boldBox).toBeVisible();
    await expect(olympic).toHaveClass(/bg-surface/);
    await olympic.click();
    await expect(olympic).toHaveAttribute('aria-checked', 'true');
});

// Das Testkonto hat keine Uhr, also keinen Reiter „Erholung“: der Test legt
// den Reiter und 30 Tage Werte in die Antwort des Servers.
test('Vorschau: Statistik zeigt „Locker und hart“ und die Erholung im neuen Look', async ({ page, isMobile }) => {
    test.skip(!isMobile, 'Ab lg bleibt der alte Stand.');

    const series = Array.from({ length: 30 }, (_, i) => {
        const k = (i * 7) % 11;

        return {
            date: new Date(Date.now() - (29 - i) * 864e5).toISOString().slice(0, 10),
            hrv: 52 + k, resting_hr: 47 + (k % 5), sleep_hours: 6.6 + (k % 4) * 0.4, sleep_score: 68 + k * 2,
            body_battery_low: 12 + k, body_battery_high: 70 + k * 2, recovery_score: null,
            stress_avg: 28 + k, steps: 7000 + k * 500, vo2max: null,
        };
    });
    const tab = { value: 'erholung', label: 'Erholung' };

    await page.route(/\/statistics\?tab=(form|erholung)$/, async (route) => {
        const response = await route.fetch();
        const text = (await response.text())
            .replace('&quot;bold&quot;:false', '&quot;bold&quot;:true')
            .replace('"bold":false', '"bold":true');

        if (!(response.headers()['content-type'] ?? '').includes('json')) {
            // Erste Seite: die Props stehen als Attribut im HTML.
            const body = text.replace(
                '{&quot;value&quot;:&quot;form&quot;,&quot;label&quot;:&quot;Form&quot;}]',
                '{&quot;value&quot;:&quot;form&quot;,&quot;label&quot;:&quot;Form&quot;},{&quot;value&quot;:&quot;erholung&quot;,&quot;label&quot;:&quot;Erholung&quot;}]',
            );

            return route.fulfill({ response, body });
        }

        const data = JSON.parse(text);
        data.props.tabs = [...data.props.tabs.filter((t) => t.value !== tab.value), tab];
        if (route.request().url().endsWith('erholung')) {
            data.props.tab = tab.value;
            data.props.recovery = { metrics: { latest: series.at(-1), series, source: 'Garmin' }, activities: [] };
        }

        await route.fulfill({ response, body: JSON.stringify(data) });
    });

    await page.goto('/statistics?tab=form');

    const intensity = page.getByTestId('bold-stats-intensity');
    await expect(intensity).toBeVisible();
    await expect(intensity.getByRole('heading', { name: 'Locker und hart' })).toBeVisible();
    await expect(intensity.getByText('Locker', { exact: true })).toBeVisible();
    await expect(intensity.getByText('Hart', { exact: true })).toBeVisible();

    await page.getByTestId('bold-stats-head').getByRole('tab', { name: 'Erholung' }).click();

    const recovery = page.getByTestId('bold-stats-recovery');
    await expect(recovery).toBeVisible();
    await expect(recovery.getByText('Deine Erholung')).toBeVisible();
    await expect(recovery.getByRole('heading', { name: 'HRV' })).toBeVisible();
    await expect(recovery.getByRole('heading', { name: 'Ruhepuls' })).toBeVisible();
    await expect(recovery.getByRole('heading', { name: 'Body Battery' })).toBeVisible();

    // Der Zeitraum wechselt über die Pillen, die Rohdaten klappen auf.
    await recovery.getByRole('button', { name: '14 Tage' }).click();
    await expect(recovery.getByRole('button', { name: '14 Tage' })).toHaveAttribute('aria-pressed', 'true');
    await recovery.getByRole('button', { name: /Rohdaten/ }).click();
    await expect(recovery.getByRole('columnheader', { name: 'Schlafwert' })).toBeVisible();
});

test('Vorschau: Statistik zeigt am Telefon die Farbfläche mit dem Umfang und die Form als Rechnung', async ({ page, isMobile }) => {
    await page.goto('/statistics');

    const head = page.getByTestId('bold-stats-head');

    if (!isMobile) {
        await expect(head).toBeVisible();
        await expect(page.getByTestId('bold-stats-volume')).toBeVisible();
        const wideDesk = await page.evaluate(() => document.documentElement.scrollWidth > window.innerWidth + 1);
        expect(wideDesk).toBe(false);
        return;
    }

    await expect(head).toBeVisible();
    const volume = page.getByTestId('bold-stats-volume');
    await expect(volume).toBeVisible();
    await expect(volume.getByText(/bis heute/)).toBeVisible();
    await expect(volume.getByText('Einheiten', { exact: true }).first()).toBeVisible();

    // Der Zeitraum wechselt über die Pillen.
    await volume.getByRole('button', { name: 'Woche' }).click();
    await expect(page).toHaveURL(/period=week/);
    await expect(page.getByTestId('bold-stats-volume')).toBeVisible();

    // „Form“ zeigt die Rechnung, die Schwelle und die Prognosen.
    await page.getByTestId('bold-stats-head').getByRole('tab', { name: 'Form' }).click();
    const form = page.getByTestId('bold-stats-form');
    await expect(form).toBeVisible();
    await expect(form.getByText('Schwelle', { exact: true })).toBeVisible();
    await expect(form.getByRole('heading', { name: 'Prognosen' })).toBeVisible();

    await form.getByRole('button', { name: 'Zone 4' }).click();
    await expect(page.getByTestId('bold-zone-range')).toBeVisible();

    const overflow = await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
    expect(overflow).toBeLessThanOrEqual(1);
});

// Schwelle im Verlauf (30.12.2026): sechs Messungen über fünf Monate
// (`CreateTestDevUser::thresholdHistory()`). Der Server rechnet die Karte nur
// für Konten, die das mutige Design sehen (`seesBold()`); das Umdrehen von
// `auth.bold` reicht dafür nicht. Darum meldet sich dieser Test als
// `testpunkte` an (Vorschau an), das Testkonto bleibt ohne.
test.describe('Schwelle im Verlauf', () => {
    test.use({ storageState: { cookies: [], origins: [] } });

    test('Vorschau: Statistik → Form zeigt die Schwelle im Verlauf mit Zeitraum', async ({ page }) => {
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

        await page.goto('/statistics?tab=form');

        const card = page.locator('[data-threshold-trend]').filter({ visible: true });
        await expect(card).toHaveCount(1);
        await expect(card.locator('[data-trend-range="6"]')).toHaveAttribute('aria-pressed', 'true');
        // Von 5:03 (galt zu Beginn) auf 4:45 heute.
        await expect(card.locator('[data-trend-sticker]')).toHaveText('−18 s');
        await expect(card.locator('[data-trend-point="measurement"]')).toHaveCount(6);

        // Drei Monate: nur die Messungen der letzten drei Monate.
        await card.locator('[data-trend-range="3"]').click();
        await expect(card.locator('[data-trend-range="3"]')).toHaveAttribute('aria-pressed', 'true');
        await expect(card.locator('[data-trend-point="measurement"]')).toHaveCount(3);

        // Ein Tipp auf einen Punkt nennt Datum, Pace und Herkunft.
        await card.locator('[data-trend-point="measurement"]').last().click();
        await expect(card.locator('[data-trend-tip]')).toContainText('4:45');
        await expect(card.locator('[data-trend-tip]')).toContainText('gemessen aus deinen Läufen');

        await card.locator('[data-trend-range="12"]').click();
        await expect(card.locator('[data-trend-point="measurement"]')).toHaveCount(6);

        const overflow = await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
        expect(overflow).toBeLessThanOrEqual(1);
    });
});

test('Vorschau: Workouts stehen am Telefon als Farbkarten je Sportart', async ({ page, isMobile }) => {
    await page.goto('/workouts');

    const bold = page.getByTestId('bold-workouts');

    if (!isMobile) {
        await expect(bold).toBeVisible();
        await expect(bold.getByTestId('bold-workout').first()).toBeVisible();
        const wideDesk = await page.evaluate(() => document.documentElement.scrollWidth > window.innerWidth + 1);
        expect(wideDesk).toBe(false);
        return;
    }

    await expect(bold).toBeVisible();
    await expect(bold.getByRole('link', { name: 'Neu' })).toBeVisible();
    const cards = bold.getByTestId('bold-workout');
    await expect(cards).toHaveCount(4);
    await expect(bold.getByText('Schwelle 3 × 10 min')).toBeVisible();

    // Der Filter zeigt nur eine Sportart.
    await bold.getByRole('tab', { name: 'Rad' }).click();
    await expect(cards).toHaveCount(1);
    await expect(cards.first()).toContainText('Sweet Spot');
    await expect(cards.first()).toContainText('TSS');

    await bold.getByRole('tab', { name: 'Kraft' }).click();
    await expect(cards.first()).toContainText('Übungen');

    // Ein Tipp auf die Karte öffnet die Aktionen wie bisher.
    await bold.getByRole('tab', { name: 'Alle' }).click();
    await cards.first().click();
    await expect(page.getByRole('dialog').filter({ visible: true }).first()).toBeVisible();

    const overflow = await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
    expect(overflow).toBeLessThanOrEqual(1);
});

test('Vorschau: Freunde zeigen am Telefon Farbkarten, Bestenliste und die Crew in Lila', async ({ page, isMobile }) => {
    await page.goto('/freunde');

    const head = page.getByTestId('bold-friends-head');

    if (!isMobile) {
        // Am Desktop zwei Spalten: links Neues und was ansteht, rechts Gelaufenes.
        await expect(head).toBeVisible();
        await expect(page.getByTestId('bold-friends-done')).toBeVisible();
        const wideDesk = await page.evaluate(() => document.documentElement.scrollWidth > window.innerWidth + 1);
        expect(wideDesk).toBe(false);
        await page.goto('/freunde/crew/1');
        await expect(page.getByRole('heading', { name: 'Morgenläufer' }).filter({ visible: true }).first()).toBeVisible();
        return;
    }

    await expect(head).toBeVisible();
    await expect(head.getByRole('link', { name: 'Einladen' })).toBeVisible();
    await expect(page.locator('[data-friends-news]')).toContainText('Neu für dich');
    await expect(page.getByTestId('bold-upcoming').first()).toContainText('Lena');
    const done = page.getByTestId('bold-done').first();
    await expect(done).toContainText('Lena');
    await expect(done.getByRole('button', { name: 'Reagieren' })).toBeVisible();

    let overflow = await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
    expect(overflow).toBeLessThanOrEqual(1);

    // Bestenliste: Pillen und die Zeile für mich in Orange.
    await page.goto('/freunde?tab=bestenliste');
    const board = page.getByTestId('bold-board');
    await expect(board).toBeVisible();
    await expect(board.getByRole('button', { name: 'Plantreue' })).toHaveAttribute('aria-pressed', 'true');
    await expect(page.getByText('Gezählt wird, wer seinen Plan einhält')).toBeVisible();
    await board.getByRole('button', { name: 'Bewegung' }).click();
    await expect(page.getByText('Zeit in Bewegung')).toBeVisible();

    // Crew: Wochenziel als Karte mit allen Mitgliedern, der Schalter führt in den Chat.
    await page.goto('/freunde/crew/1');
    await expect(page.getByTestId('bold-crew-head')).toContainText('Morgenläufer');
    const week = page.getByTestId('bold-crew-week');
    await expect(week).toContainText('Wochenziel');
    await expect(week).toContainText('Lena');
    overflow = await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
    expect(overflow).toBeLessThanOrEqual(1);
    await page.getByRole('tab', { name: /Chat/ }).click();
    await expect(page.getByRole('tab', { name: /Chat/ })).toHaveAttribute('aria-selected', 'true');
});

test('Vorschau: Der Coach-Chat zeigt runde Blasen und den Vorschlag als Farbkarte', async ({ page, isMobile }) => {
    const now = new Date().toISOString();
    await page.route('**/api/coach/messages*', (route) => route.fulfill({ json: { messages: [
        { id: 1, role: 'assistant', content: 'Der Tempolauf gestern saß.', created_at: now, actions: [] },
        { id: 2, role: 'user', content: 'Schwer. Kann ich die Intervalle leichter machen?', created_at: now, actions: [] },
        { id: 3, role: 'assistant', content: 'Ja. Mein Vorschlag für Samstag:', created_at: now, actions: [{
            type: 'proposal', recommendation_id: 4711, when: 'Sa 26. Dez.', status: 'pending', reason: 'Die Beine sind schwer.',
            before: { type: 'interval', title: 'Intervalle 6 × 800' },
            after: { type: 'easy_run', title: 'Locker mit Steigerungen', duration_min: 45, pace_target: '5:40' },
        }] },
    ] } }));
    await page.goto('/dashboard');
    await page.waitForLoadState('networkidle');
    const open = page.getByRole('button', { name: /Chat mit|Frag/ }).filter({ visible: true }).first();
    await expect(async () => {
        if (!(await page.getByText('Der Tempolauf gestern saß.').isVisible())) await open.click({ timeout: 2_000 });
        await expect(page.getByText('Der Tempolauf gestern saß.')).toBeVisible({ timeout: 2_000 });
    }).toPass({ timeout: 20_000 });


    await expect(page.locator('[data-bold-chat]')).toHaveCount(1);
    const card = page.getByTestId('bold-proposal');
    await expect(card).toContainText('Locker mit Steigerungen');
    await expect(card).toContainText('45');
    await expect(card.getByRole('button', { name: 'Annehmen' })).toBeVisible();
    const radius = await page.locator('.bubble').first().evaluate((el) => getComputedStyle(el).borderBottomRightRadius);
    expect(radius).toBe('22px');
    expect(await page.locator('.bubble.them').first().evaluate((el) => getComputedStyle(el).borderTopLeftRadius)).toBe('6px');
});

// Das Onboarding läuft mit dem leeren Konto, also ohne die gespeicherte
// Anmeldung. Der Test schließt nicht ab: nach ihm läuft der alte Weg weiter.
// Teilen (Jan, 24.12.2026: „Guck dir die teilen Funktion auch an“): die
// Story-Bilder tragen in der Vorschau die neuen Farben. Geprüft am Bild
// selbst: die Marke über der Überschrift ist die orange Fläche.
test('Vorschau: die Woche als Story trägt die orange Marke', async ({ page, isMobile }) => {
    test.skip(!isMobile, 'Die mutige Wochenkarte gibt es nur am Telefon.');
    await page.goto('/dashboard');
    await page.waitForLoadState('networkidle');
    const open = page.getByRole('button', { name: 'Woche teilen' }).filter({ visible: true }).first();
    await expect(async () => {
        await open.click();
        await expect(page.getByTestId('week-share').getByRole('img')).toBeVisible({ timeout: 2000 });
    }).toPass();
    const img = page.getByTestId('week-share').getByRole('img');
    await expect.poll(async () => await img.evaluate((el) => el.complete && el.naturalWidth > 0)).toBe(true);
    const orange = await img.evaluate((el) => {
        const c = document.createElement('canvas');
        c.width = el.naturalWidth; c.height = el.naturalHeight;
        const ctx = c.getContext('2d');
        ctx.drawImage(el, 0, 0);
        const d = ctx.getImageData(0, 0, c.width, c.height).data;
        let n = 0;
        for (let i = 0; i < d.length; i += 16) if (d[i] === 255 && d[i + 1] === 122 && d[i + 2] === 26) n++;
        return n;
    });
    expect(orange).toBeGreaterThan(500);
    expect(problems).toEqual([]);
});

/**
 * Texte, die ihre Box abschneidet: Elemente mit eigenem Text, die breiter
 * sind, als sie zeigen. Nur für Vorlesende gedachte Texte zählen nicht.
 */
async function clippedTexts(scope) {
    return scope.evaluate((root) => [...root.querySelectorAll('*')]
        .filter((el) => !el.closest('.sr-only') && el.getClientRects().length > 0)
        .filter((el) => [...el.childNodes].some((n) => n.nodeType === 3 && n.textContent.trim()))
        .filter((el) => getComputedStyle(el).overflowX !== 'visible' && el.scrollWidth > el.clientWidth + 1)
        .map((el) => el.textContent.trim().slice(0, 60)));
}

// Jan, 30.12.2026, vor dem großen Update: bei 320 px waren im mutigen Stand
// Texte abgeschnitten („/km · Läu…“, „Lena · m…“) und „45 / min“ umbrochen.
test('Vorschau: bei 320 px ist am Telefon nichts abgeschnitten', async ({ page, isMobile }) => {
    test.skip(!isMobile, 'Die Breite gibt es nur am Telefon.');
    await page.setViewportSize({ width: 320, height: 640 });
    const sideways = () => page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);

    await page.goto('/statistics');
    const volume = page.getByTestId('bold-stats-volume');
    await expect(volume).toBeVisible();
    // Die Läufe des Testkontos liegen 1, 3 und 6 Tage zurück: am Monatsersten ist der
    // Monat (die Vorgabe) noch leer und zeigt kein Tempo (01.01.2027 rot).
    const firstOfMonth = new Date().toLocaleString('de-DE', { day: 'numeric', timeZone: 'Europe/Berlin' }) === '1';
    if (!firstOfMonth) await expect(volume.getByText('/km · Läufe')).toBeVisible();
    expect(await clippedTexts(volume)).toEqual([]);
    expect(await sideways()).toBeLessThanOrEqual(1);

    await page.goto('/freunde');
    const upcoming = page.getByTestId('bold-upcoming').first();
    await expect(upcoming).toBeVisible();
    expect(await clippedTexts(upcoming)).toEqual([]);
    const meetup = page.getByRole('link', { name: /Lockere Runde am See/ }).filter({ visible: true }).first();
    await expect(meetup).toBeVisible();
    expect(await clippedTexts(meetup)).toEqual([]);
    expect(await sideways()).toBeLessThanOrEqual(1);

    await page.goto('/activities');
    const row = page.locator('a[href*="/activities/"]').filter({ visible: true }).first();
    await expect(row).toBeVisible();
    expect(await clippedTexts(row)).toEqual([]);
    expect(await sideways()).toBeLessThanOrEqual(1);

    // „Mit Einheit verbinden“: Zahl und Einheit bleiben in einer Zeile.
    await row.click();
    await page.waitForURL(/\/activities\/\d+/);
    const link = page.getByRole('button', { name: /Verbinden/ }).filter({ visible: true }).first();
    await expect(link).toBeVisible();
    const broken = await splitUnits(link);
    expect(broken).toEqual([]);
    expect(await sideways()).toBeLessThanOrEqual(1);
});

// Jan, 30.12.2026, der Rest aus dem Testlauf: „Schwelle 3 × 10 / min“ brach
// zwischen Zahl und Einheit um (Crew-Seite, „Steht an“, „Deine Freunde“), die
// erledigte Einheit auf Heute endete mit „Locker a…“, und auf der Crew-Seite
// begann eine Zeile mit „· Gründer“.
test('Vorschau: bei den Freunden bleiben Zahl und Einheit zusammen, keine Zeile beginnt mit dem Trennpunkt', async ({ page, isMobile }) => {
    test.skip(!isMobile, 'Die Breiten gibt es nur am Telefon.');
    const sideways = () => page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);

    // „Steht an“ bei 390 px.
    await page.goto('/freunde');
    const upcoming = page.getByTestId('bold-upcoming').filter({ hasText: 'Schwelle' }).first();
    await expect(upcoming).toBeVisible();
    expect(await splitUnits(upcoming)).toEqual([]);

    await page.setViewportSize({ width: 320, height: 640 });
    await expect(upcoming).toBeVisible();
    expect(await splitUnits(upcoming)).toEqual([]);

    // „Deine Freunde“ auf Heute: die kommende Einheit und die erledigte.
    await page.goto('/dashboard');
    const friends = page.getByRole('region', { name: 'Deine Freunde' }).filter({ visible: true }).first();
    await expect(friends).toContainText('Schwelle');
    expect(await splitUnits(friends)).toEqual([]);
    const title = friends.locator('[data-friend-card-title]').first();
    await expect(title).toContainText('Locker am Kanal');
    // Nichts endet mit „…“: Titel und Satz zeigen ihren ganzen Text.
    for (const part of [title, friends.locator('[data-friend-card-note]').first()]) {
        const cut = await part.evaluate((el) => el.scrollHeight > el.clientHeight + 1 || el.scrollWidth > el.clientWidth + 1);
        expect(cut).toBe(false);
    }
    expect(await clippedTexts(friends.locator('article').filter({ has: page.locator('[data-friend-card-title]') }).first())).toEqual([]);
    expect(await sideways()).toBeLessThanOrEqual(1);

    // Crew-Seite: „Als Nächstes: Morgen, Schwelle 3 × 10 min“ und „Lena · Gründer“.
    await page.goto('/freunde/crew/1');
    const week = page.getByTestId('bold-crew-week');
    await expect(week).toContainText('Als Nächstes');
    expect(await splitUnits(week)).toEqual([]);
    const founder = week.locator('[data-crew-founder]').first();
    await expect(founder).toBeVisible();
    // Der Trennpunkt steht im linken Innenabstand der Marke. Steht die Marke in
    // einer eigenen Zeile, liegt dieser Abstand außerhalb des Ausschnitts.
    const dot = await founder.evaluate((el) => {
        const name = el.previousElementSibling.getBoundingClientRect();
        const own = el.getBoundingClientRect();
        const clip = el.closest('[data-crew-name]');
        const count = clip.nextElementSibling.getBoundingClientRect();
        const card = el.closest('section').getBoundingClientRect();
        return {
            wrapped: own.top >= name.bottom - 2,
            visible: own.left >= clip.getBoundingClientRect().left - 0.5,
            clips: getComputedStyle(clip).clipPath,
            // „Gründer“ selbst steht ganz da: in der Karte und nicht auf der Zahl.
            inside: own.right <= card.right,
            onCount: own.right > count.left && own.left < count.right && own.bottom > count.top + 2 && own.top < count.bottom - 2,
        };
    });
    expect(dot.clips).toMatch(/^inset\(/);
    expect(dot.inside).toBe(true);
    expect(dot.onCount).toBe(false);
    expect(dot.wrapped && dot.visible).toBe(false);
    expect(await sideways()).toBeLessThanOrEqual(1);
});

test.describe('Vorschau: Onboarding', () => {
    test.use({ storageState: { cookies: [], origins: [] } });

    test('Vorschau: das Onboarding zeigt am Telefon die mutigen Schritte bis vor „Plan erstellen“', async ({ page, isMobile }) => {
        test.skip(!isMobile, 'Am Desktop bleibt das Onboarding beim alten Stand.');

        await page.goto('/login');
        await page.waitForLoadState('networkidle');
        await expect(async () => {
            if (!(await page.locator('#password').isVisible())) {
                await page.getByRole('button', { name: 'Anmelden', exact: true }).click({ timeout: 2_000 });
            }
            await expect(page.locator('#password')).toBeVisible({ timeout: 1_000 });
        }).toPass({ timeout: 20_000 });
        await page.locator('#email').fill('testneu@zone3.test');
        await page.locator('#password').fill('testneu-passwort');
        await page.locator('#password').press('Enter');
        await page.waitForURL(/onboarding/);
        // Die Weiterleitung nach der Anmeldung kommt ohne Vorschau an.
        await page.goto('/onboarding');

        await expect(page.locator('[data-bold-onboarding="welcome"]')).toBeVisible();
        await expect(page.getByText('2 Minuten')).toBeVisible();

        // Am kleinsten Telefon steht „Los geht’s“ ohne Scrollen im Bild
        // (Jan, 30.12.2026: bei 320 px lag der Knopf unter dem Bildrand).
        const usual = page.viewportSize();
        for (const size of [{ width: 320, height: 568 }, { width: 320, height: 640 }]) {
            await page.setViewportSize(size);
            const go = page.getByRole('button', { name: 'Los geht’s' });
            await expect.poll(async () => {
                const box = await go.boundingBox();
                return box ? Math.round(box.y + box.height) : Infinity;
            }, { message: `„Los geht’s“ im Bild bei ${size.width}×${size.height}` }).toBeLessThanOrEqual(size.height);
            expect(await page.evaluate(() => window.scrollY)).toBe(0);
            expect(await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth)).toBeLessThanOrEqual(1);
        }
        await page.setViewportSize(usual);

        await page.getByRole('button', { name: 'Los geht’s' }).click();

        await expect(page.locator('[data-bold-onboarding="goal"]')).toBeVisible();
        await expect(page.getByRole('heading', { name: 'Worauf trainierst du?' })).toBeVisible();
        await expect(page.locator('[data-bold-stepbar]')).toBeVisible();
        await page.getByRole('radio', { name: 'Ohne Rennen' }).click();
        await page.getByRole('radio', { name: /Fit bleiben/ }).click();
        await page.locator('[data-bold-next]').click();

        await expect(page.getByRole('heading', { name: 'Wann hast du Zeit?' })).toBeVisible();
        await page.getByRole('radio', { name: /10–25 km/ }).click();
        await page.locator('[data-bold-next]').click();

        await expect(page.getByRole('heading', { name: 'Welche Uhr trägst du?' })).toBeVisible();
        await page.locator('[data-bold-next]').click();

        await expect(page.getByRole('heading', { name: 'Wer coacht dich?' })).toBeVisible();
        await expect(page.getByTestId('bold-coach-active')).toBeVisible();
        await expect(page.locator('[data-bold-next]')).toHaveText(/Plan erstellen/);

        // Bei 320 px steht der Schwerpunkt jedes Coaches ganz da („Motivator“).
        await page.setViewportSize({ width: 320, height: 640 });
        expect(await clippedTexts(page.locator('[data-bold-onboarding]'))).toEqual([]);
    });
    // Triathlon (geschlossene Beta) im mutigen Design, seit 24.12.2026. Der
    // Test dreht `auth.triathlon` in der Antwort um und bleibt im Ziel-Schritt:
    // speichern würde der Server ohne den Schalter am Konto ablehnen.
    test('Vorschau: das Triathlon-Ziel steht am Telefon im mutigen Design', async ({ page, isMobile }) => {
        test.skip(!isMobile, 'Am Desktop bleibt das Onboarding beim alten Stand.');
        await page.route(/\/onboarding(\?.*)?$/, async (route) => {
            const response = await route.fetch();
            const body = (await response.text())
                .replace('&quot;bold&quot;:false', '&quot;bold&quot;:true').replace('"bold":false', '"bold":true')
                .replace('&quot;triathlon&quot;:false', '&quot;triathlon&quot;:true').replace('"triathlon":false', '"triathlon":true');
            await route.fulfill({ response, body });
        });

        await page.goto('/login');
        await page.waitForLoadState('networkidle');
        await expect(async () => {
            if (!(await page.locator('#password').isVisible())) {
                await page.getByRole('button', { name: 'Anmelden', exact: true }).click({ timeout: 2_000 });
            }
            await expect(page.locator('#password')).toBeVisible({ timeout: 1_000 });
        }).toPass({ timeout: 20_000 });
        await page.locator('#email').fill('testneu@zone3.test');
        await page.locator('#password').fill('testneu-passwort');
        await page.locator('#password').press('Enter');
        await page.waitForURL(/onboarding/);
        await page.goto('/onboarding');
        await page.getByRole('button', { name: 'Los geht’s' }).click();

        await page.getByRole('radio', { name: /Triathlon/ }).click();
        await expect(page.getByRole('heading', { name: 'Was willst du finishen?' })).toBeVisible();
        await expect(page.locator('[data-bold-onboarding="goal"]')).toBeVisible();
        await expect(page.locator('[data-bold-stepbar]')).toBeVisible();
        await expect(page.locator('[data-bold-next]')).toBeVisible();
        // Papier bzw. Nacht aus den Tokens, nicht mehr das feste Dunkel aus T1.
        const card = page.getByRole('radio', { name: /Olympisch/ });
        await expect(card).toHaveClass(/bg-surface/);
        await card.click();
        await expect(page.getByRole('radio', { name: /Olympisch/ })).toHaveAttribute('aria-checked', 'true');
        await page.getByRole('radio', { name: 'Laufen' }).click();
        await expect(page.getByRole('heading', { name: 'Worauf trainierst du?' })).toBeVisible();
    });
});
