const L = require('./lib.js');
(async () => { const b = await L.chromium.launch(); const ctx = await b.newContext({baseURL:L.BASE}); const p = await ctx.newPage(); const log=[]; L.watch(p,log);
 await p.goto('/'); const rej = p.locator('#cc-banner [value=banner_reject_all]'); if (await rej.isVisible().catch(()=>false)) { await rej.click(); await p.waitForLoadState(); }
 const sw = await p.locator('a[hreflang], [class*=lang] a, a[href*="lang="]').evaluateAll(as=>as.map(a=>a.innerText.trim()+'->'+a.getAttribute('href')));
 console.log('SWITCHER', JSON.stringify(sw));
 const en = p.locator('a[hreflang=en], a[href*="lang=en"]').first(); if (await en.count()) { await Promise.all([p.waitForLoadState(), en.click()]); }
 console.log('after EN click', p.url(), await p.getAttribute('html','lang'));
 await p.goto('/product/zelena-mikina-lahka'); console.log('product in EN session:', p.url(), await p.getAttribute('html','lang'), (await p.locator('h1').innerText()));
 await p.goto('/product/black-t-shirt-classic'); console.log('EN slug:', p.url(), await p.getAttribute('html','lang'), (await p.locator('h1').innerText()));
 await p.goto('/category/oblecenie'); console.log('cat', await p.getAttribute('html','lang'), (await p.locator('main').innerText()).replace(/\s+/g,' ').slice(0,300));
 await p.goto('/?page=cart'); console.log('cart', (await p.locator('main').innerText()).replace(/\s+/g,' ').slice(0,200));
 const lk = await p.locator('link[rel=alternate][hreflang]').evaluateAll(ls=>ls.map(l=>l.hreflang+'='+l.href)); console.log('HREFLANG', JSON.stringify(lk));
 console.log(log.join('\n')); await b.close(); })();
