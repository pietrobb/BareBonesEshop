const L = require('./lib.js');
(async () => { const b = await L.chromium.launch(); const p = await b.newPage(); const log=[]; L.watch(p,log);
 for (const pg of ['privacy','imprint','terms','withdrawal','cookies','accessibility','complaint']) { await p.goto(L.BASE + '/?page=' + pg); const t = await p.innerText('main').catch(()=>p.innerText('body'));
  const lines = t.split('\n').filter(l => /\d{4}\.?\s*\d{1,2}\.\s*\d{1,2}|\d{1,2}\.\s*\d{1,2}\.\s*\d{4}|\d{4}-\d\d-\d\d/.test(l)); console.log(`== ${pg}: ` + JSON.stringify(lines.map(l=>l.slice(0,140))) + (/\.\.(\s|$)/.test(t) ? ' DOUBLEDOT' : '')); }
 console.log(log.join('\n')); await b.close(); })();
