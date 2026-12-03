// node sancheck.js file.json -> report outputs whose browser parse contains disallowed nodes/attrs
const { chromium } = require('playwright'); const fs = require('fs');
(async () => { const data = JSON.parse(fs.readFileSync(process.argv[2]));
 const b = await chromium.launch(); const p = await b.newPage(); await p.setContent('<!doctype html><body><div id=r></div></body>');
 const bad = await p.evaluate((data) => { const allowed = new Set(['P','BR','STRONG','EM','B','I','U','UL','OL','LI','H2','H3','H4','H5','H6','BLOCKQUOTE','CODE','PRE','A']);
   const res = []; const r = document.getElementById('r');
   for (const [inp, out] of data) { r.innerHTML = '<div>' + out + '</div>';
     const probs = []; r.firstChild.querySelectorAll('*').forEach(e => { if (!allowed.has(e.tagName) || e.namespaceURI !== 'http://www.w3.org/1999/xhtml') probs.push('tag:' + e.tagName);
       for (const a of e.attributes) { if (!(e.tagName === 'A' && (a.name === 'href' || a.name === 'title'))) probs.push('attr:' + e.tagName + '.' + a.name);
         if (a.name === 'href' && !/^(https?:|mailto:|tel:)/i.test(e.protocol || '') ) { try { const u = new URL(a.value, 'https://shop.example/'); if (!/^(https?:|mailto:|tel:)$/.test(u.protocol)) probs.push('href:' + a.value); } catch (x) {} } } });
     // also check re-serialization stability (outerHTML round trip through a second parse)
     const again = document.createElement('div'); again.innerHTML = r.firstChild.innerHTML; again.querySelectorAll('*').forEach(e => { if (!allowed.has(e.tagName)) probs.push('rt-tag:' + e.tagName); for (const a of e.attributes) if (!(e.tagName === 'A' && (a.name==='href'||a.name==='title'))) probs.push('rt-attr:'+a.name); });
     if (probs.length) res.push({inp, out, probs}); }
   return res; }, data);
 console.log(JSON.stringify(bad.slice(0, 15), null, 1)); console.log('bad', bad.length, 'of', data.length); await b.close(); })();
