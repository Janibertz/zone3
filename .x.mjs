import { chromium, devices } from 'playwright';
const out = process.argv[2]; const path = process.argv[3] || '/calendar';
const b = await chromium.launch();
for (const [w, scheme] of [[390,'dark'],[390,'light'],[320,'dark']]) {
  const ctx = await b.newContext({ ...devices['iPhone 14'], viewport:{width:w,height:844}, colorScheme: scheme, baseURL:'http://127.0.0.1:8123', serviceWorkers:'block' });
  const page = await ctx.newPage();
  page.on('pageerror', e => console.log('JS', e.message));
  await page.addInitScript(() => localStorage.setItem('pwa_install_dismissed_at', String(Date.now())));
  await page.route(/^http:\/\/127\.0\.0\.1:8123\/(?!build|login|images|fonts).*/, async (route) => {
    if (route.request().method() !== 'GET') return route.continue();
    const r = await route.fetch(); const ct = r.headers()['content-type'] || '';
    if (!/html|json/.test(ct)) return route.fulfill({ response: r });
    const body = (await r.text()).replace('&quot;preview&quot;:false','&quot;preview&quot;:true').replace('"preview":false','"preview":true');
    await route.fulfill({ response: r, body });
  });
  await page.goto('/login'); await page.waitForLoadState('networkidle');
  for (let i=0;i<8;i++){ if (await page.locator('#password').isVisible()) break; await page.getByRole('button',{name:'Anmelden',exact:true}).click({timeout:2000}).catch(()=>{}); await page.waitForTimeout(500); }
  await page.locator('#email').fill('testdev@zone3.test'); await page.locator('#password').fill('testdev-passwort'); await page.locator('#password').press('Enter'); await page.waitForURL(/dashboard/);
  await page.goto(path); await page.waitForLoadState('networkidle'); await page.waitForTimeout(600); await page.addStyleTag({content:'[class*="bottom-floating-tabbar"]{display:none!important}'});
  await page.screenshot({ path: `${out}-${w}-${scheme}.png`, fullPage: true });
  await ctx.close();
}
await b.close();
