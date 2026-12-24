// Wochenvorschau (Jan, 23.12.2026): ab Donnerstag „Nächste Woche“ auf der
// Planseite, nach dem Sonntag „Deine Woche steht“. Beides gibt es nur mit
// Vorschau-Schalter und nur an bestimmten Tagen; dieser Test legt die Daten
// in die Antwort des Servers, wie `WeekPreview::present()` sie liefert. Das
// Konto und die Datenbank bleiben, wie sie sind (WeekPreviewTest prüft die
// Rechnung).
import { test, expect } from '@playwright/test';

const IGNORED = [/openfreemap\.org/, /Failed to load resource: net::ERR_/];
test.use({ serviceWorkers: 'block' });

function nextMonday() {
    const d = new Date();
    d.setDate(d.getDate() + ((8 - d.getDay()) % 7 || 7));
    return d;
}
const iso = (d) => `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;

function fixture() {
    const monday = nextMonday();
    const day = (i) => { const d = new Date(monday); d.setDate(d.getDate() + i); return iso(d); };
    const rows = [
        ['Mo', 'easy_run', null, 'Locker', '+ Kraft', 70, null, false, false],
        ['Di', 'easy_run', null, 'Locker', 'Laufclub', 60, null, false, false],
        ['Mi', 'tempo_run', null, 'Schwelle', '', 55, null, true, false],
        ['Do', 'easy_run', null, 'Locker', '', 45, null, false, false],
        ['Fr', 'rest', null, 'Ruhe', '', 0, null, false, false],
        ['Sa', 'cross_training', 'VirtualRide', 'Rad locker', '', 60, null, false, false],
        ['So', 'long_run', null, 'Langer Lauf', '', 120, 20, false, true],
    ].map(([weekday, type, sport, title, note, minutes, km, hard, long], i) => ({
        date: day(i), weekday, type, sport, title, note, minutes, km, hard, long,
        run: !['rest', 'cross_training'].includes(type),
        purpose: type === 'rest' ? null : 'Wofür dieser Tag da ist.',
        amount: type === 'rest' ? null : (long ? `ca. ${km} km` : `ca. ${minutes} min`),
        main_note: note.startsWith('+') ? '' : note,
        day_minutes: minutes,
        extras: [],
    }));
    // Montag: Lauf mit Rad daneben, wie in Jans Woche (24.12.2026).
    Object.assign(rows[0], { note: '+ Rad · ca. 55 min', day_minutes: 125, extras: [
        { type: 'cross_training', sport: 'VirtualRide', title: 'Rad', minutes: 55, amount: 'ca. 55 min', purpose: 'Ausdauer auf dem Rad, die Beine bekommen eine Pause vom Aufprall.' },
    ] });

    return {
        preview: {
            state: 'preview', week: day(0), until: day(6), phase: 'Grundlage', recovery: false, plan_week: { week: 5, weeks: 19 },
            totals: { runs: 5, run_km: 52, minutes: 410, hours: '6:50', long_km: 20, long_weekday: 7, hard: [] },
            rows, sentence: '5 Läufe, ca. 52 km.',
        },
        settled: {
            state: 'settled', week: day(0), until: day(6),
            totals: { runs: 5, run_km: 50, minutes: 400, hours: '6:40', long_km: 20, long_weekday: 7, hard: [] },
            changes: [{ label: 'Mi · Do', text: 'Der Tempolauf auf Donnerstag, weil du Mittwoch gesperrt hast.', dates: [day(2), day(3)] }],
            dates: [day(2), day(3)],
        },
    };
}

let problems;

async function withPreview(page, value, { bold = false } = {}) {
    const json = JSON.stringify(value);
    const html = json.replace(/&/g, '&amp;').replace(/"/g, '&quot;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
    await page.route(/\/(plan|events\/\d+\/plan)(\?.*)?$/, async (route) => {
        const response = await route.fetch();
        let body = (await response.text())
            .replace('&quot;weekPreview&quot;:null', `&quot;weekPreview&quot;:${html}`)
            .replace('"weekPreview":null', `"weekPreview":${json}`);
        if (bold) {
            body = body.replace('&quot;preview&quot;:false', '&quot;preview&quot;:true').replace('"preview":false', '"preview":true');
        }
        await route.fulfill({ response, body });
    });
}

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

test('Ab Donnerstag zeigt die Planseite die nächste Woche als Vorschau', async ({ page }) => {
    await withPreview(page, fixture().preview);
    await page.goto('/plan');

    const card = page.locator('[data-week-preview]').filter({ visible: true });
    await expect(card).toBeVisible();
    await expect(card.getByRole('heading', { name: 'Nächste Woche' })).toBeVisible();
    await expect(card.getByText('ca. 52 km')).toBeVisible();
    await expect(card.locator('[data-preview-day]')).toHaveCount(7);
    // Die Karte „noch nicht geplant“ steht nicht daneben.
    await expect(page.locator('[data-later-weeks]').filter({ visible: true })).toHaveCount(0);

    // Nichts läuft aus dem Bildschirm.
    const wide = await page.evaluate(() => document.documentElement.scrollWidth > window.innerWidth + 1);
    expect(wide).toBe(false);

    // Der lange Lauf öffnet das Blatt mit km und „noch nicht fest“.
    await card.locator('[data-preview-day]').last().click();
    const sheet = page.locator('[data-preview-sheet]');
    await expect(sheet).toBeVisible();
    await expect(sheet.getByText('noch nicht fest')).toBeVisible();
    await expect(sheet.getByText('ca. 20 km').first()).toBeVisible();

    // Ein Lauf mit Rad daneben: das Rad steht im Blatt mit eigener Dauer und
    // eigenem Zweck (vorher las man dort nur „Locker laufen …“).
    await page.keyboard.press('Escape');
    await expect(sheet).toBeHidden();
    await card.locator('[data-preview-day]').first().click();
    const extra = page.locator('[data-preview-sheet] [data-preview-extra]');
    await expect(extra).toHaveCount(1);
    await expect(extra.getByText('Ausdauer auf dem Rad')).toBeVisible();
    await expect(extra.getByText('ca. 55 min')).toBeVisible();
    await page.screenshot({ path: test.info().outputPath('vorschau-lauf-und-rad.png') });

    // „Zeiten für diese Woche ändern“ öffnet das Blatt der Verfügbarkeit.
    await sheet.getByRole('button', { name: 'Zeiten für diese Woche ändern' }).click();
    await expect(page.getByRole('button', { name: 'Woche danach' })).toBeVisible();
});

test('Nach dem Sonntag sagt die Planseite, was anders kam als die Vorschau', async ({ page }) => {
    await withPreview(page, fixture().settled);
    await page.goto('/plan');

    const settled = page.locator('[data-week-settled]').filter({ visible: true });
    await expect(settled).toBeVisible();
    await expect(settled.getByText('Deine Woche steht')).toBeVisible();
    await expect(settled.getByText('Anders als die Vorschau')).toBeVisible();
    await expect(settled.getByText('weil du Mittwoch gesperrt hast')).toBeVisible();
});

// Mit Vorschau-Schalter zeigt die Planseite am Telefon die Woche als Balken;
// auch dort trägt ein geänderter Tag „geändert“.
test('Geänderte Tage sind auch in den Balken markiert', async ({ page }, testInfo) => {
    test.skip(testInfo.project.name !== 'iphone', 'Die Balken gibt es nur am Telefon.');
    const value = fixture().settled;
    const monday = new Date();
    monday.setDate(monday.getDate() - ((monday.getDay() + 6) % 7));
    value.dates = [...Array(7)].map((_, i) => { const d = new Date(monday); d.setDate(d.getDate() + i); return iso(d); });
    value.week = value.dates[0];
    await withPreview(page, value, { bold: true });
    await page.goto('/plan');

    await expect(page.locator('[data-week-settled]').filter({ visible: true })).toBeVisible();
    await expect(page.getByTestId('bold-plan-weeks')).toBeVisible();
    await expect(page.getByTestId('bold-plan-weeks').locator('[data-preview-changed]').first()).toBeVisible();
    const wide = await page.evaluate(() => document.documentElement.scrollWidth > window.innerWidth + 1);
    expect(wide).toBe(false);
});
