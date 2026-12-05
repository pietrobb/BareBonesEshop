// node forms.js ORDER_ID: payment card forms of the admin order page (inputs with values/placeholders) + the payment card text
const L = require('./lib.js');
(async () => { const b = await L.chromium.launch(); const ctx = await L.adminContext(b); const p = await ctx.newPage();
 await p.goto('/admin.php?p=order&id=' + process.argv[2] + (process.env.LANGQ || '&lang=en'));
 const forms = await p.locator('main form').evaluateAll(fs => fs.map(f => (f.getAttribute('action') || '').replace(/^.*action=/, '') + ': ' + [...f.querySelectorAll('input:not([type=hidden]),select,button')].map(e => e.tagName === 'SELECT' ? 'select[' + [...e.options].map(o => o.text).join('|') + ']' : e.tagName === 'BUTTON' ? 'btn(' + e.innerText.trim() + ')' : e.name + '=' + JSON.stringify(e.value) + (e.placeholder ? ' ph=' + JSON.stringify(e.placeholder) : '')).join(' ') + ' ' + [...f.querySelectorAll('span.muted')].map(s => '«' + s.innerText.trim() + '»').join(' ')).filter(s => /payment|refund/.test(s)));
 console.log(forms.join('\n')); await b.close(); })();
