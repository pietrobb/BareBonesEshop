// admin page in each admin language: title, h1 and raw keys. node admlang.js '/admin.php?p=gdpr' [langs]
const L = require('./lib.js');
(async () => { const b = await L.chromium.launch(); const ctx = await L.adminContext(b); const p = await ctx.newPage(); const log = []; L.watch(p, log);
 for (const l of (process.argv[3] || 'sk,cs,hu,en,de,pl').split(',')) { await p.goto(process.argv[2] + '&lang=' + l);
   console.log(l, '| title:', await p.title(), '| h1:', (await p.locator('main h1, h1').first().innerText().catch(() => '-')).trim(), '| html lang', await p.getAttribute('html', 'lang'), '| RAW', JSON.stringify(await L.rawKeys(p))); }
 if (log.length) console.log(log.join('\n')); await b.close(); })();
