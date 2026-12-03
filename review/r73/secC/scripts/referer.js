// node referer.js <url>... : loads each bearer-link page and prints the Referer of its same-origin subresource requests
// (adapted from pkg/r72/secA/scripts/referer.js; also prints the page's Referrer-Policy response header)
const { chromium } = require('playwright');
(async () => {
  const b = await chromium.launch(); const p = await b.newPage();
  p.on('request', r => { const ref = r.headers()['referer']; if (r.resourceType() !== 'document' && ref) console.log('  ', r.resourceType(), r.url().slice(0, 60), 'Referer=' + ref); });
  for (const u of process.argv.slice(2)) {
    console.log('== ' + u);
    const resp = await p.goto(u, { waitUntil: 'networkidle' });
    console.log('  status', resp.status(), 'Referrer-Policy:', resp.headers()['referrer-policy'], '| iban form:', await p.locator('input[name=refund_iban]').count(), '| confirm form:', await p.locator('[data-stock-notify-confirm] form').count());
  }
  await b.close();
})();
