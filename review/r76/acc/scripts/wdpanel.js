// admin order page: the withdrawal panel and the invoices table. node wdpanel.js ORDER_ID [shot]
const L = require('./lib.js');
(async () => { const b = await L.chromium.launch(); const ctx = await L.adminContext(b); const p = await ctx.newPage(); const log = []; L.watch(p, log);
 await p.goto('/admin.php?p=order&id=' + process.argv[2] + (process.env.LANGQ || ''));
 const w = p.locator('#withdrawals'); console.log('PANEL', await w.count() ? (await w.getAttribute('style')) + ' settled=' + (await w.getAttribute('data-withdrawals-settled')) + '\n' + (await w.innerText()).replace(/[ \t]+/g, ' ') : '(none)');
 const inv = p.locator('.card:has(h3) table:has(a[href*="invoice_pdf"])'); console.log('INVOICES\n' + (await inv.first().innerText().catch(()=> '(none)')).replace(/[ \t]+/g, ' '));
 console.log('RAW', JSON.stringify(await L.rawKeys(p))); if (process.argv[3]) await p.screenshot({ path: L.S + '/shots/' + process.argv[3] + '.png', fullPage: true });
 if (log.length) console.log(log.join('\n')); await b.close(); })();
