// node page.js URL [shot] [selector]: admin page main text
const L = require('./lib.js');
(async () => { const b = await L.chromium.launch(); const ctx = await L.adminContext(b, { who: process.env.WHO || 'admin', ...(process.env.W ? { viewport: { width: +process.env.W, height: 800 } } : {}) }); const p = await ctx.newPage(); const log = []; L.watch(p, log);
 await p.goto(process.argv[2]); const sel = process.argv[4] || 'main';
 console.log((await p.locator(sel).first().innerText()).replace(/[ \t]+/g, ' ').replace(/\n\s*\n+/g, '\n'));
 if (process.argv[3]) await p.screenshot({ path: L.S + '/shots/' + process.argv[3] + '.png', fullPage: true });
 if (process.env.W) console.log('OVERFLOW', JSON.stringify(await L.overflow(p)));
 console.log('RAW', JSON.stringify(await L.rawKeys(p))); if (log.length) console.log(log.join('\n')); await b.close(); })();
