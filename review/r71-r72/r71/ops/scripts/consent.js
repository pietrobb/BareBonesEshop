const { chromium } = require('playwright');
(async () => { const b = await chromium.launch(); const p = await (await b.newContext({ baseURL: process.argv[2] })).newPage();
  await p.goto('/'); const r = p.waitForResponse(x => x.url().includes('cookie_consent'));
  await p.locator('#cc-reject').click(); const resp = await r; console.log('cookie_consent', resp.status(), (await resp.text()).slice(0, 300)); await b.close(); })();
