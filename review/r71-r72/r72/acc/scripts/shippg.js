const L = require('./lib.js');
(async () => { const b = await L.chromium.launch(); const ctx = await L.adminContext(b, {viewport:{width:+(process.env.W||1280), height:800}}); const p = await ctx.newPage(); const log=[]; L.watch(p,log);
 await p.goto('/admin.php?p=shipping'); const c = p.locator('[data-shipping-file-methods]');
 console.log('CARD', (await c.innerText()).slice(0, Number(process.env.LEN||1500)));
 for (const s of ['[data-shipping-file-edited]','[data-shipping-methods-file-invalid]','[data-shipping-file-other-currency]']) { const e = p.locator(s); if (await e.count()) console.log(s, 'y=', Math.round((await e.boundingBox()).y), 'pageH=', await p.evaluate(()=>document.documentElement.scrollHeight)); }
 console.log('OVERFLOW', JSON.stringify(await L.overflow(p)), 'RAW', JSON.stringify(await L.rawKeys(p)));
 if (process.env.SHOT) await p.screenshot({path:L.S+'/shots/'+process.env.SHOT+'.png', fullPage:true});
 console.log(log.join('\n')); await b.close(); })();
