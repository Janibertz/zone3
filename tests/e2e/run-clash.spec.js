// Eine Einheit auf einen Tag legen, an dem schon ein Lauf steht (Jan,
// 02.01.2027): für alle fragt ein Blatt „Tauschen oder zusätzlich?“.
// Als `testpunkte` (ein Konto reicht, der Schalter ist weg). Der Test bricht im Blatt ab und prüft, dass
// nichts verschoben wurde; Tauschen und Zusätzlich prüft RunClashMoveTest.
import { test, expect } from '@playwright/test';

const IGNORED = [/openfreemap\.org/, /Failed to load resource: net::ERR_/, /409 \(Conflict\)/];

let problems;

test.use({ storageState: { cookies: [], origins: [] }, serviceWorkers: 'block' });

test.beforeEach(async ({ page }) => {
    problems = [];
    await page.addInitScript(() => localStorage.setItem('pwa_install_dismissed_at', String(Date.now())));
    page.on('pageerror', (e) => problems.push(`JS-Fehler: ${e.message}`));
    page.on('console', (msg) => {
        if (msg.type() !== 'error') return;
        if (IGNORED.some((re) => re.test(msg.text()))) return;
        problems.push(`Konsole: ${msg.text()}`);
    });
    page.on('response', (res) => {
        if (res.status() >= 500) problems.push(`HTTP ${res.status()}: ${res.url()}`);
    });
    // Die Punkte-Karte nur verstecken: schließen verbraucht sie für points.spec.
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

test.afterEach(() => {
    expect(problems, problems.join('\n')).toEqual([]);
});

const RUNS = ['easy_run', 'long_run', 'tempo_run', 'interval', 'recovery_run'];

test('Anderer Tag auf einen Tag mit Lauf fragt „Tauschen oder zusätzlich?“', async ({ page }) => {
    await page.goto('/plan');
    await page.waitForLoadState('networkidle');
    const sessions = await page.evaluate(() => JSON.parse(document.getElementById('app').dataset.page).props.sessions ?? []);
    const d = new Date();
    const today = `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
    const runs = sessions.filter((s) => s.status === 'planned' && RUNS.includes(s.type) && String(s.planned_date).slice(0, 10) >= today);
    test.skip(runs.length < 2, 'Es stehen keine zwei kommenden Läufe im Plan.');
    const [first, second] = [runs[0], runs.find((s) => String(s.planned_date).slice(0, 10) !== String(runs[0].planned_date).slice(0, 10))];
    const target = String(second.planned_date).slice(0, 10);

    // /plan leitet auf die Planseite des Rennens um und verliert dabei ?open.
    const planUrl = new URL(page.url());
    await page.goto(`${planUrl.pathname}?open=${first.id}`);
    await page.waitForLoadState('networkidle');
    await page.getByRole('button', { name: 'Anderer Tag' }).filter({ visible: true }).first().click();
    const moveSheet = page.getByRole('dialog').filter({ has: page.locator('#plan-move-date') });
    await moveSheet.locator('#plan-move-date').fill(target);
    await moveSheet.getByRole('button', { name: 'Verschieben' }).click();

    const clash = page.locator('[data-run-clash]').filter({ visible: true });
    await expect(clash).toBeVisible();
    await expect(clash).toContainText(second.title);
    await expect(clash.locator('[data-run-clash-swap]')).toBeVisible();
    await expect(clash.locator('[data-run-clash-extra]')).toBeVisible();
    await page.screenshot({ path: test.info().outputPath('tauschen-oder-zusaetzlich.png') });

    // Abbrechen: nichts wird verschoben.
    await page.getByRole('dialog').filter({ has: clash }).getByRole('button', { name: 'Abbrechen' }).click();
    await expect(clash).toBeHidden();
    const after = await page.request.get(`/training-sessions/${first.id}`, { headers: { Accept: 'application/json' } });
    const body = await after.json();
    expect(String((body.session ?? body).planned_date).slice(0, 10)).toBe(String(first.planned_date).slice(0, 10));
});

// Im Monat am Desktop (mutiges Design) steckt der Titel im Knopf der Zelle;
// useDragToDay brach dort bis 02.01.2027 sofort ab, gezogen wurde nie.
test('Im Monat am Desktop lässt sich ein Lauf auf einen Tag mit Lauf ziehen', async ({ page, isMobile }) => {
    test.skip(isMobile, 'Der Griff im Titel ist die Desktop-Ansicht.');
    await page.goto('/calendar');
    await page.waitForLoadState('networkidle');
    const handles = page.locator('button[data-drop-date] span.cursor-grab').filter({ visible: true });
    test.skip((await handles.count()) < 2, 'Im Monat stehen keine zwei verschiebbaren Einheiten.');
    const from = handles.nth(0);
    const target = handles.nth(1).locator('xpath=ancestor::button[@data-drop-date][1]');
    const a = await from.boundingBox();
    const b = await target.boundingBox();
    await page.mouse.move(a.x + a.width / 2, a.y + a.height / 2);
    await page.mouse.down();
    await page.mouse.move(a.x + a.width / 2 + 20, a.y + a.height / 2 + 5, { steps: 4 });
    await page.mouse.move(b.x + b.width / 2, b.y + b.height / 2, { steps: 10 });
    const moved = page.waitForResponse((r) => r.url().includes('/move'), { timeout: 5_000 });
    await page.mouse.up();

    // Steht dort ein Lauf, fragt das Blatt; sonst hat das Ziehen verschoben.
    const clash = page.locator('[data-run-clash]').filter({ visible: true });
    const res = await moved;
    if (res.status() === 409) {
        await expect(clash).toBeVisible();
        await page.getByRole('dialog').filter({ has: clash }).getByRole('button', { name: 'Abbrechen' }).click();
        await expect(clash).toBeHidden();
    } else {
        expect(res.status()).toBe(200);
    }
});
