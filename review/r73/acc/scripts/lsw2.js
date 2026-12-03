const L = require('./lib.js');
(async () => { const b = await L.chromium.launch(); const ctx = await b.newContext({baseURL:L.BASE}); const p = await ctx.newPage(); const log=[]; L.watch(p,log);
 await p.goto('/?lang=en'); const rej = p.locator('#cc-banner [value=banner_reject_all]'); if (await rej.isVisible().catch(()=>false)) { await rej.click(); await p.waitForLoadState(); }
 console.log('links', JSON.stringify((await p.locator('main a, nav a').evaluateAll(as=>as.map(a=>a.getAttribute('href')))).slice(0,12)));
 await Promise.all([p.waitForLoadState(), p.locator('main a[href*="/product/"]').first().click()]);
 console.log('clicked product ->', p.url(), await p.getAttribute('html','lang'), await p.locator('h1').innerText());
 await Promise.all([p.waitForLoadState(), p.locator('nav a').nth(1).click()]); console.log('clicked nav ->', p.url(), await p.getAttribute('html','lang'));
 await p.goto('/?lang=en'); await p.fill('input[name=q]', 'shirt'); await Promise.all([p.waitForLoadState(), p.keyboard.press('Enter')]); console.log('search ->', p.url(), await p.getAttribute('html','lang'), (await p.locator('main').innerText()).replace(/\s+/g,' ').slice(0,120));
 const r = await p.goto('/product/black-t-shirt-classic?lang=en'); console.log('en slug w/ lang ->', p.url(), await p.getAttribute('html','lang'), await p.locator('h1').innerText());
 console.log(log.join('\n')); await b.close(); })();
