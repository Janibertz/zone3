// Smoke-Tests der Kernseiten mit dem Testkonto (php artisan testdev:create),
// angemeldet über auth.setup.js. Jede Seite: kein Serverfehler, kein
// JS-Fehler in der Konsole, und das Kernelement ist sichtbar.
import { test, expect } from '@playwright/test';
import { boldOf, dismissPointsMoment, splitUnits } from './helpers.js';

// Fehler, die nichts mit der App zu tun haben: Kartenkacheln von außen sind im
// Testlauf nicht erreichbar oder werden beim Seitenwechsel abgebrochen.
const IGNORED = [
    /openfreemap\.org/,
    /Failed to load resource: net::ERR_/,
];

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
    // Der Hinweis „Zone3 als App“ liegt am iPhone über der Tab-Leiste.
    await page.addInitScript(() => localStorage.setItem('pwa_install_dismissed_at', String(Date.now())));
    await dismissPointsMoment(page);
});

test.afterEach(async () => {
    expect(problems, problems.join('\n')).toEqual([]);
});

/** Sichtbarer Text — Seitenleiste (Desktop) und Tab-Leiste (iPhone) gibt es beide im DOM. */
const visible = (page, text) => page.getByText(text).filter({ visible: true }).first();

/**
 * Tippen, bis es wirkt. Auf GitHub und lokal ging gelegentlich ein Tipp direkt
 * nach dem Laden verloren (die Seite baute sich noch einmal auf) — einmal
 * klicken hiess dann 30 s warten und rot. Erst wenn `done` stimmt, gilt es.
 */
async function tapUntil(page, target, done) {
    await page.waitForLoadState('networkidle');
    await expect(async () => {
        if (!(await done())) await target().click({ timeout: 2_000 });
        expect(await done()).toBe(true);
    }).toPass({ timeout: 20_000, intervals: [500, 1_000, 2_000] });
}

test('Heute zeigt die Einheit des Tages', async ({ page }) => {
    await page.goto('/dashboard');
    await expect(page.getByRole('region', { name: /^Heute:/ })).toBeVisible();
    await expect(visible(page, 'Erste Schritte')).toBeVisible();
});

test('Details der Einheit zeigen den Ablauf', async ({ page }) => {
    await page.goto('/dashboard');
    // Montags und freitags ist im Testplan Ruhetag, dann hat „Heute“ keinen
    // Details-Knopf zur Planseite — dann die erste Kachel unter „Als Nächstes“.
    // Nur „Details“, die zur Planseite führen: nach der Fahrt in ride.spec steht an
    // einem Ruhetag die erledigte Fahrt vorn, und ihr „Details“ führt zur Aktivität
    // (25.12.2026, freitags rot).
    await tapUntil(page, () => page.locator('a[href*="/plan"]').filter({ hasText: 'Details' })
            .or(page.getByRole('list', { name: 'Nächste Einheiten' }).getByRole('listitem'))
            .filter({ visible: true }).first(),
        async () => /\/events\/\d+\/plan/.test(page.url()));
    const sheet = page.getByRole('dialog').filter({ visible: true });
    // Nur die Überschrift: „Ablauf wird geladen…“ trägt dasselbe Wort.
    await expect(sheet.getByRole('heading', { name: 'Ablauf' })).toBeVisible();
    await expect(sheet.getByText('Ablauf wird geladen')).toBeHidden();
    await expect(sheet.getByText('Kein Training')).toBeVisible();
});

test('Plan zeigt Rennen und Wochen', async ({ page }) => {
    await page.goto('/plan');
    await expect(page.getByRole('heading', { level: 1, name: 'Plan' }).filter({ visible: true })).toBeVisible();
    await expect(visible(page, /Testdev-Halbmarathon/)).toBeVisible();
    await expect(visible(page, 'Diese Woche')).toBeVisible();
});

// Plan und Kalender sind ein Tab (Dezember 2026): „Woche | Monat“ schaltet um,
// der Kopf bleibt derselbe.
test('Plan wechselt zwischen Woche und Monat', async ({ page }) => {
    await page.goto('/plan');
    const views = page.getByRole('navigation', { name: 'Ansicht des Plans' }).filter({ visible: true });
    await expect(views.getByRole('link', { name: 'Woche' })).toHaveAttribute('aria-current', 'page');

    await tapUntil(page, () => views.getByRole('link', { name: 'Monat' }), async () => /\/calendar$/.test(page.url()));
    const month = new Date().toLocaleString('de-DE', { month: 'long', timeZone: 'Europe/Berlin' });
    await expect(page.getByRole('heading', { name: month }).filter({ visible: true }).first()).toBeVisible();
    await expect(page.getByRole('heading', { level: 1, name: 'Plan' }).filter({ visible: true })).toBeVisible();
    await expect(views.getByRole('link', { name: 'Monat' })).toHaveAttribute('aria-current', 'page');

    await tapUntil(page, () => views.getByRole('link', { name: 'Woche' }), async () => /\/events\/\d+\/plan/.test(page.url()));
    await expect(visible(page, 'Diese Woche')).toBeVisible();
});

// Urlaub vorab eintragen (Dezember 2026): wo der Plan aufhört, steht „Ab …
// noch nicht geplant“ bzw. „deine Zeiten sind eingetragen“; dazu ein Knopf
// im Kopf von Woche und Monat. Spätere eingetragene Wochen nennt die Karte.
// iPhone und Desktop laufen gegen dieselbe Datenbank, also je eine eigene Woche.
// Der Knopf im Kopf heißt je nach Stand „Zeit für spätere Wochen eintragen“
// (Symbol) oder am Desktop im mutigen Design „Zeiten ändern“: gesucht wird die Marke.
test('Spätere Wochen lassen sich vorab eintragen', async ({ page }, testInfo) => {
    await page.goto('/calendar');
    await expect(page.locator('[data-later-weeks-header]').filter({ visible: true })).toBeVisible();
    await page.waitForLoadState('networkidle');

    await page.goto('/plan');
    await expect(page.locator('[data-later-weeks-header]').filter({ visible: true })).toBeVisible();
    await tapUntil(page, () => page.getByRole('button', { name: /noch nicht geplant|deine Zeiten sind eingetragen/ }).filter({ visible: true }).first(),
        () => page.getByRole('dialog').filter({ visible: true }).first().isVisible());
    const sheet = page.getByRole('dialog').filter({ visible: true });
    await expect(sheet.getByText(/Wie im Wochenraster|Angepasst/)).toBeVisible();

    // iPhone und Desktop laufen gegen dieselbe Datenbank: weiterblättern,
    // bis eine Woche noch wie im Wochenraster steht. Nach jedem Tipp warten,
    // bis die neue Woche geladen ist; sonst landet eine späte Antwort erst
    // nach dem Umschalten eines Tages und setzt das Blatt zurück.
    const heading = sheet.locator('p.font-rounded').first();
    const forward = sheet.getByRole('button', { name: 'Woche danach' });
    await expect(forward).toBeEnabled();
    const ahead = testInfo.project.name.toLowerCase().includes('iphone') ? 2 : 3;
    for (let i = 0; i < ahead || await sheet.getByText('Angepasst', { exact: true }).isVisible(); i++) {
        const before = await heading.innerText();
        await forward.click();
        await expect(heading).not.toHaveText(before);
        await expect(forward).toBeEnabled();
    }

    const monday = (await heading.innerText()).match(/^\d+/)[0];
    await expect(sheet.getByRole('button', { name: new RegExp(`^Mo, ${monday}\\.`) })).toBeVisible();
    await sheet.getByRole('button', { pressed: true }).first().click();
    await expect(sheet.getByRole('button', { name: 'Zurück auf mein Wochenraster' })).toBeVisible();
    await sheet.getByRole('button', { name: 'Woche speichern' }).click();
    await expect(sheet.getByText('Angepasst', { exact: true })).toBeVisible();
    // Eine Woche, die noch nicht im Plan steht, entsteht am Sonntag davor.
    await expect(sheet.getByText(/^Gespeichert\. Zone3 plant diese Woche am Sonntag, \d\d\.\d\d\., mit deinen Zeiten/)).toBeVisible();

    // Zu: die Karte nennt die gespeicherte Woche als „Außerdem eingetragen“.
    await page.keyboard.press('Escape');
    await expect(page.locator('[data-later-others]').filter({ visible: true }).first()).toContainText('Außerdem eingetragen');
});

// Vier Tabs: Heute, Plan, Aktivitäten, Ich. „Kalender“ und „Mehr“ gibt es
// als Tab nicht mehr.
test('Die Leiste hat vier Tabs', async ({ page }) => {
    await page.goto('/dashboard');
    const tabs = page.getByRole('navigation').filter({ visible: true }).filter({ has: page.getByRole('link', { name: 'Aktivitäten' }) }).first();
    for (const name of ['Heute', 'Plan', 'Aktivitäten', 'Ich']) {
        await expect(tabs.getByRole('link', { name, exact: true })).toBeVisible();
    }
    await expect(tabs.getByRole('link', { name: 'Kalender', exact: true })).toHaveCount(0);
    await expect(tabs.getByRole('link', { name: 'Mehr', exact: true })).toHaveCount(0);
});

test('Aktivitäten listen die Läufe und öffnen einen', async ({ page }) => {
    await page.goto('/activities');
    await tapUntil(page, () => visible(page, 'Langer Lauf'),
        async () => /\/activities\/\d+/.test(page.url()));
    await expect(visible(page, /16,1/)).toBeVisible();
});

test('Aktivitäten sammeln Spaziergänge in einer Zeile', async ({ page }) => {
    await page.goto('/activities');
    await expect(visible(page, 'Langer Lauf')).toBeVisible();
    const walks = () => page.getByText(/Mittagsrunde|Abendrunde/).filter({ visible: true });
    await expect(walks()).toHaveCount(0);
    await tapUntil(page, () => page.getByRole('button', { name: /^Gehen/ }).filter({ visible: true }).first(),
        async () => (await walks().count()) === 2);
    // Unter „Alle“ steht jede Aktivität einzeln.
    await page.getByRole('tab', { name: 'Alle' }).filter({ visible: true }).first().click();
    await expect(walks()).toHaveCount(2);
});

test('Coach-Chat öffnet mit der Nachricht', async ({ page }) => {
    await page.goto('/dashboard');
    await tapUntil(page, () => page.getByRole('button', { name: /Chat mit|Frag/ }).filter({ visible: true }).first(),
        () => visible(page, /Willkommen im Testkonto/).isVisible());
});

test('Tagesform öffnet sich', async ({ page }) => {
    await page.goto('/dashboard');
    await tapUntil(page, () => page.getByRole('button', { name: 'Tagesform eintragen' }).filter({ visible: true }),
        () => page.getByRole('dialog').filter({ visible: true }).first().isVisible());
});

test('Heute zeigt Woche, Coach und die nächsten Einheiten', async ({ page }) => {
    await page.goto('/dashboard');
    await expect(page.getByRole('region', { name: 'Deine Woche' })).toBeVisible();
    await expect(visible(page, 'Als Nächstes')).toBeVisible();
    await expect(visible(page, 'Zuletzt')).toBeVisible();
    // Form und Tempo stehen nicht mehr auf Heute, nur der Weg dorthin.
    await expect(visible(page, /in der Statistik/)).toBeVisible();
    await expect(page.getByText('Schwellenpace')).toHaveCount(0);
});

test('Statistik zeigt Umfang und Form', async ({ page }) => {
    await page.goto('/statistics');
    await expect(page.getByRole('tab', { name: 'Umfang' })).toHaveAttribute('aria-selected', 'true');
    // Unter „Form“ stehen die Schwelle und „Locker und hart“; die Überschriften
    // heißen im alten Stand „Schwellenpace“ und „Locker / Hart“, im mutigen
    // Design „Schwelle“ und „Locker und hart“.
    const threshold = () => page.getByRole('heading', { name: /^Schwelle(npace)?$/ }).or(page.getByText('Schwellenpace', { exact: true }))
        .filter({ visible: true }).first();
    await tapUntil(page, () => page.getByRole('tab', { name: 'Form' }).filter({ visible: true }).first(),
        () => threshold().isVisible());
    await expect(visible(page, /^Locker (\/|und) [Hh]art$/)).toBeVisible();
});

test('Ich zeigt Form, Rennen und Monat', async ({ page }) => {
    await page.goto('/mehr');
    await expect(page.getByRole('heading', { level: 1, name: 'Ich' }).filter({ visible: true })).toBeVisible();
    await expect(visible(page, /^Form: /)).toBeVisible();
    await expect(visible(page, 'Statistik')).toBeVisible();
    await expect(visible(page, 'Geräte & Apps')).toBeVisible();
});

test('Einstellungen führen ins Profil und zurück', async ({ page }) => {
    await page.goto('/mehr');
    await tapUntil(page, () => page.getByRole('link', { name: /^Einstellungen/ }).filter({ visible: true }).first(),
        async () => /\/mehr\/einstellungen$/.test(page.url()));
    await expect(visible(page, 'Verbindungen')).toBeVisible();
    await expect(visible(page, 'Abmelden')).toBeVisible();
});

/** Der Knopf, der die Suche unter „Ich“ öffnet: im alten Stand ein graues Feld, im mutigen Design eine Pille. */
const searchButton = (page) => page.getByRole('button', { name: /^(Suchen: Rad, FTP, Laufclub …|FTP, Schwelle, Hügel suchen)$/ })
    .filter({ visible: true }).first();

test('Ich zeigt Woche, Sportarten und die Suche', async ({ page }) => {
    await page.goto('/mehr');
    await expect(visible(page, 'Deine Sportarten')).toBeVisible();
    await expect(searchButton(page)).toBeVisible();
});

test('Die Suche findet die FTP und führt zum Rad', async ({ page }) => {
    await page.goto('/mehr');
    await tapUntil(page, () => searchButton(page),
        () => page.getByRole('searchbox', { name: 'Einstellungen suchen' }).isVisible());
    await page.getByRole('searchbox', { name: 'Einstellungen suchen' }).fill('ftp');
    await page.keyboard.press('Enter');
    await expect(page).toHaveURL(/\/mehr\/rad\?feld=ftp/);
    await expect(visible(page, 'Zusätzlich zum Laufen')).toBeVisible();
});

for (const [path, text] of [['/mehr/woche', 'h pro Woche'], ['/mehr/laufen', 'Woher die Schwelle kommt'], ['/mehr/kraft', 'Kraft und Rumpf'], ['/mehr/rad', 'Zusätzlich zum Laufen'], ['/mehr/schwimmen', 'Für deine Schwimm-Workouts']]) {
    test(`Dein Training: ${path} lädt`, async ({ page }) => {
        await page.goto(path);
        await expect(visible(page, text)).toBeVisible();
    });
}

// Impressum, Datenschutz und Nutzungsbedingungen stehen außerhalb der
// App-Hülle. In der App gibt es keine Browserleiste: ohne „Zurück“ kam man
// von dort nicht mehr weg (05.12.2026).
for (const [name, heading] of [['Impressum', 'Impressum'], ['Nutzungsbedingungen', 'Nutzungsbedingungen'], ['Datenschutz', 'Datenschutz']]) {
    test(`${name} führt zurück zur Hilfe`, async ({ page }) => {
        await page.goto('/mehr/hilfe');
        await tapUntil(page, () => page.getByRole('link', { name, exact: true }).filter({ visible: true }).first(),
            () => page.getByRole('heading', { level: 1, name: heading }).isVisible());
        await expect(page.getByRole('link', { name: 'Anmelden' })).toHaveCount(0);

        await page.getByRole('button', { name: 'Zurück' }).click();
        await expect(page).toHaveURL(/\/mehr\/hilfe$/);
        await expect(visible(page, 'Rechtliches')).toBeVisible();
    });
}

test('Gedächtnis zeigt, was der Coach sich merkt', async ({ page }) => {
    await page.goto('/mehr/gedaechtnis');
    await expect(visible(page, 'Läuft ungern vor 7 Uhr')).toBeVisible();
    await expect(visible(page, /Knie zwickt/)).toBeVisible();
});

test('Geräte & Apps zeigt die Kacheln', async ({ page }) => {
    await page.goto('/mehr/geraete');
    // Seit 04.12.2026 steht dort das Logo, kein Schriftzug.
    await expect(page.getByRole('img', { name: 'Garmin' }).locator('visible=true').first()).toBeVisible();
});

test('Profil lädt', async ({ page }) => {
    await page.goto('/profile');
    await expect(visible(page, /Dein Training/)).toBeVisible();
});

test('Rennen zeigen das Ziel', async ({ page }) => {
    await page.goto('/events');
    await expect(visible(page, 'Testdev-Halbmarathon')).toBeVisible();
});

// ── Freunde (Paket A, 09.12.2026) ────────────────────────────────────────
test('Heute zeigt die Freunde und wer anfeuert', async ({ page }) => {
    await page.goto('/dashboard');
    await expect(visible(page, 'Lena feuert dich an')).toBeVisible();
    await expect(page.getByRole('heading', { name: 'Deine Freunde' }).filter({ visible: true })).toBeVisible();
    await expect(page.getByRole('link', { name: /^Freunde/ }).filter({ visible: true }).first()).toBeVisible();
});

// Jan, 30.12.2026: bei 320 px stand „Lena läuft morgen Schwelle 3 × 10“ in
// der einen und „min“ in der nächsten Zeile, mit und ohne mutiges Design.
// Steht vor „Eine Freundin lässt sich anfeuern“: danach zeigt Heute Lenas
// kommende Einheit nicht mehr (angefeuert), und es gäbe nichts zu prüfen.
test('Heute hält bei 320 px Zahl und Einheit in „Deine Freunde“ zusammen', async ({ page, isMobile }) => {
    test.skip(!isMobile, 'Die Breite gibt es nur am Telefon.');
    await page.setViewportSize({ width: 320, height: 640 });
    await page.goto('/dashboard');
    const friends = page.getByRole('region', { name: 'Deine Freunde' }).filter({ visible: true }).first();
    await expect(friends).toContainText(/Schwelle 3\s×\s10\smin/);
    expect(await splitUnits(friends)).toEqual([]);
    expect(await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth)).toBeLessThanOrEqual(1);
});

// 01.01.2027 (App-Test mit 320 px): „Nutzungsbedingungen“ und
// „Benachrichtigungen“ liefen als Überschrift rechts aus dem Bild, der Kopf von
// FAQ, Blog und Ratgeber war breiter als der Bildschirm, und Zeiten und „80/20“
// standen über den Rand ihrer Kachel (Rennen, Ich → Laufen).
test('Bei 320 px bleiben Überschriften und Kachelzahlen im Bild', async ({ page, isMobile }) => {
    test.skip(!isMobile, 'Die Breite gibt es nur am Telefon.');
    await page.setViewportSize({ width: 320, height: 640 });
    for (const path of ['/faq', '/blog', '/ratgeber', '/nutzungsbedingungen', '/impressum', '/profile?section=notifications', '/mehr/laufen', '/events']) {
        await page.goto(path);
        await page.waitForLoadState('networkidle');
        // Fest 320, nicht innerWidth: am Telefon wächst der Viewport mit, wenn etwas übersteht.
        const out = await page.evaluate((width) => {
            const found = [];
            if (document.documentElement.scrollWidth > width + 1) found.push(`Seite ${document.documentElement.scrollWidth} px breit`);
            for (const el of document.querySelectorAll('h1, h2, .rounded-card *')) {
                if (el.children.length || !el.textContent.trim() || !el.getClientRects().length) continue;
                const r = el.getBoundingClientRect();
                const card = el.closest('.rounded-card');
                const right = card ? card.getBoundingClientRect().right : width;
                if (r.right > right + 1) found.push(el.textContent.trim().slice(0, 40));
            }
            return found;
        }, 320);
        expect(out, path).toEqual([]);
    }
});

test('Freunde zeigen Timeline, Liste und Bestenliste', async ({ page }) => {
    await page.goto('/freunde');
    await expect(page.getByRole('heading', { level: 1, name: 'Freunde' }).filter({ visible: true })).toBeVisible();
    await expect(visible(page, 'Schwelle 3 × 10 min')).toBeVisible();
    await expect(visible(page, 'Endlich wieder ohne Regen.')).toBeVisible();
    // „Neu für dich“ erklärt die Zahl am Freunde-Knopf (Jan, 19.12.2026). Die
    // Crew-Einladung bleibt, bis man antwortet, also auch im zweiten Durchgang.
    await expect(page.locator('[data-friends-news]').filter({ visible: true })).toBeVisible();
    await expect(visible(page, 'Tim lädt dich in die Crew „Feierabendrunde“ ein')).toBeVisible();
    // Die Summe steht im alten Stand als „N am Freunde-Knopf“ über der Liste,
    // im mutigen Design trägt jede Zeile ihre Zahl.
    const news = page.locator('[data-friends-news]').filter({ visible: true });
    if (await boldOf(page)) await expect(news.getByRole('link', { name: /Feierabendrunde/ })).toContainText(/\d+$/);
    else await expect(news.getByText(/\d+ am Freunde-Knopf/)).toBeVisible();

    // Über die Reiter wechseln, wie am Telefon: ein goto direkt nach dem ersten
    // Laden kann mit dem Neuladen des Service Workers zusammenfallen.
    // Der Reiter heißt im alten Stand „Freunde · 1“, im mutigen Design „Freunde“.
    await tapUntil(page, () => page.locator('a[href*="tab=freunde"]').filter({ hasText: /^\s*Freunde(\s·\s\d+)?\s*$/ }).filter({ visible: true }).first(),
        async () => /tab=freunde/.test(page.url()));
    await expect(visible(page, 'Lena Testfreundin')).toBeVisible();
    await expect(visible(page, 'Freund hinzufügen')).toBeVisible();
    // Freundescode: der eigene steht da, ein falscher wird abgelehnt.
    await expect(page.getByTestId('friend-code').filter({ visible: true })).toContainText(/[A-Z2-9]{4}-[A-Z2-9]{4}/);
    await page.locator('#friend-code-input').fill('zzzz-zzzz');
    await page.getByRole('button', { name: 'Weiter' }).filter({ visible: true }).click();
    await expect(visible(page, /Diesen Code gibt es nicht/)).toBeVisible();

    // „Bestenliste“ bzw. im mutigen Design „Besten“.
    await tapUntil(page, () => page.locator('a[href*="tab=bestenliste"]').filter({ visible: true }).first(),
        async () => /tab=bestenliste/.test(page.url()));
    // Tempo zählt nicht, und die eigene Zeile ist markiert: „Lena (du)“ bzw. „Du“.
    await expect(visible(page, /Tempo (zählt hier nicht|und Kilometer zählen hier nicht)/)).toBeVisible();
    await expect(visible(page, /^\s*(\(du\)|Du)\s*$/)).toBeVisible();
});

test('Eine Freundin lässt sich anfeuern', async ({ page }) => {
    await page.goto('/freunde');
    // iPhone und Desktop laufen nacheinander gegen dieselbe Datenbank: beim
    // zweiten Durchgang ist schon angefeuert, dann wird der Satz geändert.
    const open = () => page.getByRole('button', { name: /^(Anfeuern|Angefeuert)/ }).filter({ visible: true }).first();
    const message = page.locator('#cheer-message').filter({ visible: true });
    await tapUntil(page, open, async () => await message.count() > 0);
    await message.locator('xpath=ancestor::div[contains(@class,"space-y-4")]').getByRole('button').click();
    await expect(visible(page, 'Angefeuert')).toBeVisible();
});

// ── Freunde, Paket B: zusammen laufen ────────────────────────────────────
test('Ein gemeinsamer Lauf steht auf Heute und öffnet den Treffpunkt', async ({ page }) => {
    await page.goto('/dashboard');
    await page.waitForLoadState('networkidle');
    await tapUntil(page, () => visible(page, 'Lockere Runde am See'), async () => /\/freunde\/treffen\/\d+/.test(page.url()));
    await expect(page.getByRole('heading', { level: 1, name: 'Lockere Runde am See' }).filter({ visible: true })).toBeVisible();
    await expect(visible(page, /Treffpunkt · /)).toBeVisible();
    await expect(page.getByRole('button', { name: /Bin dabei|Dabei ✓/ }).filter({ visible: true })).toBeVisible();
    await expect(visible(page, 'Gastgeber')).toBeVisible();
    await expect(visible(page, /niemand wird geortet/)).toBeVisible();

    // „Vielleicht“ lässt den Plan in Ruhe und steht danach auf der Liste.
    await page.getByRole('button', { name: 'Vielleicht' }).filter({ visible: true }).click();
    await expect(visible(page, 'Vielleicht ist notiert.')).toBeVisible();
});

test('Das Blatt „Zusammen laufen“ kennt Freunde, Tag und Ort', async ({ page }) => {
    await page.goto('/freunde');
    await page.waitForLoadState('networkidle');
    const name = page.getByLabel('Name des Treffpunkts').filter({ visible: true });
    await tapUntil(page, () => page.getByRole('button', { name: 'Lauf planen' }).filter({ visible: true }).first(),
        async () => await name.count() > 0);
    await expect(page.getByRole('button', { name: /Lena$/ }).filter({ visible: true })).toBeVisible();
    await expect(page.getByRole('button', { name: 'Einladung senden' }).or(page.getByRole('button', { name: 'Lauf anlegen' })).filter({ visible: true })).toBeDisabled();
    await name.fill('Am Kanal');
    await page.getByRole('button', { name: /Lena$/ }).filter({ visible: true }).click();
    await expect(page.getByRole('button', { name: 'Einladung senden' }).filter({ visible: true })).toBeEnabled();
    await expect(visible(page, /keine Ortung/)).toHaveCount(0);
    await page.getByRole('button', { name: 'Punkt auf der Karte setzen' }).filter({ visible: true }).click();
    await expect(visible(page, /Nur ein Punkt, keine Ortung/)).toBeVisible();
    // Die Kartenfläche hat eine Höhe (09.12.2026: MapLibre setzte den absolut
    // gelegten Container auf position: relative, die Karte war 0 px hoch).
    const map = page.locator('.maplibregl-map').filter({ visible: true });
    await expect(map).toHaveCount(1, { timeout: 15000 });
    await expect.poll(async () => (await map.boundingBox())?.height ?? 0).toBeGreaterThan(150);
    await expect(map.locator('canvas')).toBeVisible();
});

test('Die Ortssuche im Feld „Wo“ findet Orte und öffnet die Karte dort', async ({ page }) => {
    // Der Suchdienst wird im Test nie gefragt; die Antwort des eigenen Servers ist nachgebaut.
    await page.route('**/freunde/treffen/ort-suchen*', (route) => route.fulfill({
        json: { places: [
            { name: 'Maschsee', detail: 'Hannover, Niedersachsen', lat: 52.35281, lng: 9.74437 },
            { name: 'Maschsee', detail: 'Nordufer, Südstadt, Hannover', lat: 52.36202, lng: 9.73595 },
        ] },
    }));
    await page.goto('/freunde');
    await page.waitForLoadState('networkidle');
    const name = page.getByLabel('Name des Treffpunkts').filter({ visible: true });
    await tapUntil(page, () => page.getByRole('button', { name: 'Lauf planen' }).filter({ visible: true }).first(),
        async () => await name.count() > 0);
    await name.pressSequentially('Maschsee');
    const hits = page.getByRole('list', { name: 'Gefundene Orte' }).filter({ visible: true });
    // Gesucht wird erst mit „Suchen“ (oder Enter), nicht beim Tippen.
    await expect(hits).toHaveCount(0);
    await page.getByRole('button', { name: 'Suchen', exact: true }).filter({ visible: true }).click();
    await expect(hits.getByRole('button')).toHaveCount(2);
    // Die Karte geht schon am ersten Treffer auf; der Punkt ist noch nicht gesetzt.
    const map = page.locator('.maplibregl-map').filter({ visible: true });
    await expect(map).toHaveCount(1, { timeout: 15000 });
    await hits.getByRole('button', { name: /Nordufer/ }).click();
    await expect(hits).toHaveCount(0);
    await expect(name).toHaveValue('Maschsee');
    await expect(visible(page, /Tippe auf die Karte, um den Punkt zu setzen/)).toBeVisible();
    await expect(page.locator('.z3-point-marker')).toHaveCount(0);

    // Findet der Dienst nichts, sagt das Blatt es (statt still zu bleiben).
    await page.unroute('**/freunde/treffen/ort-suchen*');
    await page.route('**/freunde/treffen/ort-suchen*', (route) => route.fulfill({ json: { places: [] } }));
    await name.fill('Gibtesnichtweg 99');
    await name.press('Enter');
    await expect(visible(page, /Zu „Gibtesnichtweg 99“ haben wir nichts gefunden/)).toBeVisible();
});

test('Der offene Lauf zeigt Zeit und Ort, aber keine Namensliste', async ({ page }) => {
    await page.goto('/lauf/testlauf-offen-0000000000000000');
    await expect(page.getByRole('heading', { level: 1, name: 'Lockere Runde am See' })).toBeVisible();
    await expect(visible(page, /Offener Lauf · /)).toBeVisible();
    await expect(visible(page, 'Maschsee Nordufer').first()).toBeVisible();
    await expect(visible(page, /Von Lena/)).toBeVisible();
    await expect(page.getByRole('button', { name: 'Zurück' })).toBeVisible();
    await expect(visible(page, 'Testfreundin')).toHaveCount(0);
});

test('Die Seite der Freundin und die Sichtbarkeit laden', async ({ page }) => {
    await page.goto('/freunde?tab=freunde');
    await tapUntil(page, () => visible(page, 'Lena Testfreundin'), async () => /\/freunde\/\d+/.test(page.url()));
    await expect(visible(page, 'Lenas Woche')).toBeVisible();
    await expect(visible(page, /Tagesform und Uhrwerte sieht niemand/)).toBeVisible();

    await page.waitForLoadState('networkidle');
    await page.goto('/freunde/einstellungen');
    await expect(visible(page, 'Erledigte Einheiten teilen')).toBeVisible();
    await expect(visible(page, 'Nie sichtbar')).toBeVisible();
});

// ── Freunde, Paket C: Crew mit Wochenziel (11.12.2026) ───────────────────
/** Adresse der Crew-Karte unter „Crew“ (mit `?tab=chat`, wenn Ungelesenes da ist). */
async function crewHref(page, name) {
    return await page.locator('a', { hasText: name }).filter({ visible: true }).first().getAttribute('href');
}

test('Der Reiter Crew zeigt Einladung, eigene Crew und führt zur Crew-Seite', async ({ page }, testInfo) => {
    await page.goto('/freunde?tab=crew');
    await page.waitForLoadState('networkidle');
    await expect(visible(page, 'Deine Crews')).toBeVisible();
    await expect(visible(page, 'Einladung')).toBeVisible();
    await expect(visible(page, 'Feierabendrunde')).toBeVisible();
    await expect(page.getByRole('button', { name: 'Beitreten' }).filter({ visible: true })).toBeVisible();
    await expect(page.getByRole('link', { name: 'Crew gründen' }).filter({ visible: true })).toBeVisible();
    await page.screenshot({ path: testInfo.outputPath('crew-reiter.png'), fullPage: true });

    // Ungelesenes (16.12.2026): Zahl am Reiter und an der Crew, ein Tipp öffnet den Chat.
    // Nur solange die Nachricht aus dem Testkonto ungelesen ist (iPhone läuft vor Desktop).
    if (await page.locator('[data-crew-unread]').filter({ visible: true }).count()) {
        await expect(page.locator('[data-crew-card-unread]').filter({ visible: true }).first()).toBeVisible();
        expect(await crewHref(page, 'Morgenläufer')).toMatch(/tab=chat/);
    }

    await page.goto(new URL(await crewHref(page, 'Morgenläufer'), page.url()).pathname);
    await page.waitForLoadState('networkidle');
    await expect(page.getByRole('heading', { level: 1, name: 'Morgenläufer' }).filter({ visible: true })).toBeVisible();
    // Wochenziel, Mitglieder und die letzten Wochen: im alten Stand drei
    // Abschnitte, im mutigen Design stehen die Mitglieder in der Wochenkarte.
    const goal = page.getByRole('region', { name: 'Wochenziel' }).filter({ visible: true });
    await expect(goal).toContainText(/Wochenziel/);
    const members = (await boldOf(page)) ? goal : page.getByRole('region', { name: 'Wer ist dran' }).filter({ visible: true });
    await expect(members).toContainText('Lena');
    await expect(members).toContainText('Tim');
    await expect(page.getByRole('region', { name: 'Letzte Wochen' }).filter({ visible: true })).toBeVisible();
    await expect(visible(page, /Tagesform, Puls und der Grund einer Pause bleiben bei dir/)).toBeVisible();
    await page.screenshot({ path: testInfo.outputPath('crew-seite.png'), fullPage: true });

    // Die abgeschlossene Woche als Vollbild.
    await tapUntil(page, () => page.locator('a[href*="/woche/"]').filter({ hasText: /90\s%\s*geschafft/ }).filter({ visible: true }).first(), async () => /\/woche\/\d{4}-\d{2}-\d{2}$/.test(page.url()));
    await expect(visible(page, 'Ziel geschafft. Zusammen.')).toBeVisible();
    await expect(visible(page, /Lena und Tim haben alles geschafft/)).toBeVisible();
    await page.screenshot({ path: testInfo.outputPath('crew-woche.png'), fullPage: true });
});

// ── Crew-Chat (13.12.2026) ──────────────────────────────────────────────
test('Der Crew-Chat zeigt den Verlauf, nimmt eine Nachricht an und lässt sich stummschalten', async ({ page }, testInfo) => {
    await page.goto('/freunde?tab=crew');
    await page.waitForLoadState('networkidle');
    // Mit Ungelesenem führt die Karte direkt in den Chat; hier zuerst „Woche“.
    await page.goto(new URL(await crewHref(page, 'Morgenläufer'), page.url()).pathname);
    await page.waitForLoadState('networkidle');

    // Auf „Woche“ steht die letzte Nachricht und der Schalter für die Mitteilungen.
    await expect(page.getByRole('button', { name: 'Zum Chat' }).filter({ visible: true })).toBeVisible();
    await expect(visible(page, 'Chat-Mitteilungen')).toBeVisible();
    await page.screenshot({ path: testInfo.outputPath('crew-woche-mit-chat.png'), fullPage: true });

    await tapUntil(page, () => page.getByRole('tab', { name: /Chat/ }).filter({ visible: true }).first(), async () => /tab=chat/.test(page.url()));
    const chat = page.getByTestId('crew-chat');
    await expect(chat).toBeVisible();
    await expect(chat.getByText('Morgen 6:30 am See, wer ist dabei?')).toBeVisible();
    await expect(chat.getByText('Ich bin dabei.')).toBeVisible();
    await page.waitForTimeout(800);
    await page.screenshot({ path: testInfo.outputPath('crew-chat.png') });

    const field = chat.getByPlaceholder('Nachricht an die Crew');
    await field.fill('Dann bis morgen um 7.');
    await chat.getByRole('button', { name: 'Senden' }).click();
    await expect(chat.getByText('Dann bis morgen um 7.')).toBeVisible();
    await expect(field).toHaveValue('');

    // Ein Tipp auf eine Nachricht öffnet Reaktionen, Kopieren und Melden.
    await chat.getByText('Morgen 6:30 am See, wer ist dabei?').click();
    await expect(page.getByRole('button', { name: 'Melden', exact: true }).filter({ visible: true })).toBeVisible();
    await expect(page.getByRole('button', { name: 'Kopieren' }).filter({ visible: true })).toBeVisible();
    await page.waitForTimeout(600);
    await page.screenshot({ path: testInfo.outputPath('crew-chat-aktionen.png') });
});

test('Crew gründen kennt Freunde und das Wochenziel', async ({ page }, testInfo) => {
    await page.goto('/freunde/crew/neu');
    await page.waitForLoadState('networkidle');
    await expect(page.getByRole('heading', { level: 1, name: 'Crew gründen' }).filter({ visible: true })).toBeVisible();
    const create = page.getByRole('button', { name: 'Crew gründen und einladen' }).filter({ visible: true });
    await expect(create).toBeDisabled();

    await page.getByLabel('Name').filter({ visible: true }).fill('Testrunde');
    await page.getByRole('button', { name: /Lena Testfreundin/ }).filter({ visible: true }).click();
    await page.getByRole('button', { name: /Tim Testfreund/ }).filter({ visible: true }).click();
    await page.getByRole('button', { name: 'Ziel erhöhen' }).filter({ visible: true }).click();
    await expect(visible(page, /^85\s%$/)).toBeVisible();
    await expect(create).toBeEnabled();
    await page.screenshot({ path: testInfo.outputPath('crew-gruenden.png'), fullPage: true });
});

test('Heute zeigt die Crew mit ihrem Wochenziel', async ({ page }, testInfo) => {
    await page.goto('/dashboard');
    await page.waitForLoadState('networkidle');
    const row = page.getByRole('link', { name: /Crew\s*Morgenläufer/ }).filter({ visible: true }).first();
    await expect(row).toBeVisible();
    await row.scrollIntoViewIfNeeded();
    await page.screenshot({ path: testInfo.outputPath('crew-heute.png') });
});

// Einheiten teilen (14.12.2026, Mockups „Zone3 Einheiten teilen“): das Teilen-
// Symbol in den Details öffnet das Blatt mit Freunden, Crews und Story.
test('Das Teilen-Symbol in den Details öffnet das Teilen-Blatt', async ({ page }, testInfo) => {
    await page.goto('/dashboard');
    await page.waitForLoadState('networkidle');
    await tapUntil(page, () => page.locator('a[href*="/plan"]').filter({ hasText: 'Details' })
            .or(page.getByRole('list', { name: 'Nächste Einheiten' }).getByRole('listitem'))
            .filter({ visible: true }).first(),
        async () => /\/events\/\d+\/plan/.test(page.url()));
    const details = page.getByRole('dialog').filter({ visible: true });
    await expect(details.getByRole('heading', { name: 'Ablauf' })).toBeVisible();
    await expect(details.getByText('Ablauf wird geladen')).toBeHidden();
    await page.waitForTimeout(500);
    await page.screenshot({ path: testInfo.outputPath('teilen-details.png') });

    await tapUntil(page, () => page.getByTestId('share-button').filter({ visible: true }).first(),
        async () => await page.getByTestId('share-sheet').isVisible());
    const sheet = page.getByTestId('share-sheet');
    await expect(sheet.getByText('An Freunde und Crews')).toBeVisible();
    await expect(sheet.getByText('Morgenläufer')).toBeVisible();
    await page.waitForTimeout(600);
    await page.screenshot({ path: testInfo.outputPath('teilen-blatt.png') });

    // Story-Bild mit der Vorlage „Foto“ (14.12.2026: zeichnete nie, die Knöpfe blieben tot).
    await sheet.getByRole('button', { name: /Story-Bild/ }).click();
    const story = page.getByTestId('share-story');
    await expect(story.getByAltText('Vorschau des Story-Bilds')).toBeVisible();
    await expect(story.getByRole('radio', { name: 'Foto' })).toHaveAttribute('aria-checked', 'true');
    await expect(story.getByText('Das Bild konnte nicht erstellt werden.')).toHaveCount(0);
    const loaded = await story.getByAltText('Vorschau des Story-Bilds').evaluate((img) => img.complete && img.naturalWidth > 0);
    expect(loaded).toBe(true);
    await page.waitForTimeout(400);
    await page.screenshot({ path: testInfo.outputPath('teilen-story-foto.png') });

    // Banner (22.12.2026, Jan: „diese Bilder der Einheit auch teilen“): der Kopf der Details als Bild.
    await page.getByRole('button', { name: 'Zurück' }).filter({ visible: true }).last().click();
    await sheet.getByRole('button', { name: /Banner/ }).click();
    const banner = page.getByTestId('share-banner');
    await expect(banner.getByAltText('Vorschau des Banners')).toBeVisible();
    await expect(banner.getByText('Das Bild konnte nicht erstellt werden.')).toHaveCount(0);
    const bannerLoaded = await banner.getByAltText('Vorschau des Banners').evaluate((img) => img.complete && img.naturalWidth === 1080);
    expect(bannerLoaded).toBe(true);
    await expect(banner.getByRole('button', { name: 'Teilen' })).toBeEnabled();
    await page.waitForTimeout(400);
    await page.screenshot({ path: testInfo.outputPath('teilen-banner.png') });
});

test('Eine geteilte Einheit steht als Karte im Crew-Chat', async ({ page }, testInfo) => {
    await page.goto('/freunde?tab=crew');
    await page.waitForLoadState('networkidle');
    await tapUntil(page, () => visible(page, 'Morgenläufer'), async () => /\/freunde\/crew\/\d+/.test(page.url()));
    await tapUntil(page, () => page.getByRole('tab', { name: /Chat/ }).filter({ visible: true }).first(), async () => /tab=chat/.test(page.url()));
    const chat = page.getByTestId('crew-chat');
    await expect(chat.getByText('Wer kommt mit?')).toBeVisible();
    await expect(chat.getByRole('button', { name: 'Übernehmen' })).toBeVisible();
    await page.waitForTimeout(800);
    await page.screenshot({ path: testInfo.outputPath('teilen-crew-chat.png') });

    // „Übernehmen“ öffnet das Blatt mit Tag und eigenem Tempo.
    await chat.getByRole('button', { name: 'Übernehmen' }).click();
    await expect(page.getByRole('dialog').filter({ visible: true }).getByText(/In deinem Tempo|Statt|Zusätzlich/).first()).toBeVisible();
    await page.waitForTimeout(600);
    await page.screenshot({ path: testInfo.outputPath('teilen-uebernehmen.png') });
});

test('Der öffentliche Link zeigt den Ablauf ohne Konto', async ({ browser, baseURL }, testInfo) => {
    const guest = await browser.newContext({ storageState: { cookies: [], origins: [] }, baseURL, viewport: { width: 390, height: 844 } });
    const page = await guest.newPage();
    const response = await page.goto('/e/testteilen000001');
    expect(response.status()).toBe(200);
    await expect(page.getByText('Schwelle 3 × 10 min').first()).toBeVisible();
    await expect(page.getByRole('link', { name: 'Mit Zone3 laufen' })).toBeVisible();
    await page.waitForTimeout(500);
    await page.screenshot({ path: testInfo.outputPath('teilen-link-gast.png'), fullPage: true });
    await guest.close();
});

test('Die Woche lässt sich als Story teilen', async ({ page }, testInfo) => {
    await page.goto('/dashboard');
    await page.waitForLoadState('networkidle');
    // Der Knopf sitzt an der Wochenkarte; die mutige Karte am Telefon ist ein eigener Baustein.
    await tapUntil(page, () => page.getByRole('button', { name: 'Woche teilen' }).filter({ visible: true }).first(),
        async () => await page.getByTestId('week-share').isVisible());
    await expect(page.getByTestId('week-share').getByRole('img')).toBeVisible();
    await page.waitForTimeout(600);
    await page.screenshot({ path: testInfo.outputPath('teilen-woche.png') });
});

test('Der Rückblick läuft als Story und schließt wieder', async ({ page }) => {
    await page.goto('/dashboard');
    await page.waitForLoadState('networkidle');
    await page.goto('/rueckblick');
    await expect(visible(page, 'Einzelner Monat')).toBeVisible();
    // Mit Training geht es weiter, ohne steht der Satz für das leere Jahr.
    const start = page.getByRole('button', { name: 'Los geht’s' });
    if (await start.isVisible()) {
        await start.click();
        await expect(page.locator('.bars i').nth(1)).toBeVisible();
    } else {
        await expect(visible(page, /gibt es noch kein Training/)).toBeVisible();
    }
    await tapUntil(page, () => page.getByRole('button', { name: 'Schließen' }),
        async () => !page.url().includes('/rueckblick'));
});
