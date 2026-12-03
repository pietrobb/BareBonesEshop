// 375 px + languages: CZ cart with a line not sold in CZK, checkout, withdrawal review
const L = require('./lib.js');
(async () => { const b = await L.chromium.launch(); const ctx = await b.newContext({baseURL:L.BASE, viewport:{width:375,height:740}}); const p = await ctx.newPage(); const log=[]; L.watch(p,log);
 for (const slug of ['samsung-galaxy-a55', 'cierne-tricko-classic']) { await p.goto('/product/' + slug); const rej = p.locator('#cc-banner [value=banner_reject_all]'); if (await rej.isVisible().catch(()=>false)) { await rej.click(); await p.waitForLoadState(); }
   await p.locator('button.btn-cart, form[id^=cart-add] button').first().click(); await p.waitForTimeout(800); }
 for (const lang of ['cs', 'sk', 'en']) for (const u of ['/cz/?page=cart', '/cz/?page=checkout']) { await p.goto(u + '&lang=' + lang); await p.waitForTimeout(800);
   const txt = (await p.locator('main').innerText()).replace(/\s+/g,' ');
   console.log(lang, u, 'OVERFLOW', JSON.stringify(await L.overflow(p)), 'RAW', JSON.stringify(await L.rawKeys(p)), '|', (txt.match(/(Samsung Galaxy A55.{0,60})/)||[''])[0]);
   await p.screenshot({path: L.S + '/shots/mix375-' + lang + u.replace(/\W+/g,'_') + '.png', fullPage: true}); }
 if (process.argv[2]) { await p.goto('/?page=withdrawal'); await p.fill('#withdrawal-order', process.argv[2]); await p.fill('#withdrawal-email', process.argv[3]);
   await Promise.all([p.waitForLoadState(), p.locator('main form button[type=submit]').first().click()]); console.log('withdrawal review OVERFLOW', JSON.stringify(await L.overflow(p))); await p.screenshot({path: L.S + '/shots/wd375.png', fullPage: true}); }
 console.log(log.join('\n')); await b.close(); })();
