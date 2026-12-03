// Loads a bearer-link page and prints the Referer header of its same-origin subresource requests.
const { chromium } = require('playwright');
(async () => {
  const b = await chromium.launch(); const p = await b.newPage();
  p.on('request', r => { const ref = r.headers()['referer']; if (r.resourceType() !== 'document' && ref) console.log(r.resourceType(), r.url().slice(0, 70), 'Referer=' + ref); });
  for (const u of process.argv.slice(2)) { console.log('== ' + u); await p.goto(u, { waitUntil: 'networkidle' }); console.log('form shown:', await p.locator('input[name=refund_iban]').count()); }
  await b.close();
})();
