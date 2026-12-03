// node perf1.js <base> <statefile> <reps> <url...>: admin login then time each URL
const { chromium } = require('playwright'); const crypto = require('node:crypto'); const fs = require('node:fs');
const [base, statePath, repsArg, ...urls] = process.argv.slice(2); const reps = Number(repsArg);
const state = JSON.parse(fs.readFileSync(statePath, 'utf8'));
function totp(secret, step) { const a = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567'; let bits = '';
  for (const c of secret.replace(/[=\s-]/g, '').toUpperCase()) bits += a.indexOf(c).toString(2).padStart(5, '0');
  const key = Buffer.alloc(Math.floor(bits.length / 8)); for (let i = 0; i < key.length; i++) key[i] = parseInt(bits.slice(i * 8, i * 8 + 8), 2);
  const m = Buffer.alloc(8); m.writeBigUInt64BE(BigInt(step)); const d = crypto.createHmac('sha1', key).update(m).digest(); const o = d[19] & 15;
  return String((d.readUInt32BE(o) & 0x7fffffff) % 1e6).padStart(6, '0'); }
(async () => {
  const b = await chromium.launch(); const a = await b.newContext({ baseURL: base }); const q = await a.newPage();
  await q.goto('/admin.php'); await q.locator('input[name="admin_username"]').fill(state.admin.username); await q.locator('input[name="admin_password"]').fill(state.admin.password);
  const stepFile = statePath + '.totp'; const last = fs.existsSync(stepFile) ? Number(fs.readFileSync(stepFile, 'utf8')) : -1;
  const wait = (last + 1) * 30000 - Date.now(); if (wait > 0) await new Promise(r => setTimeout(r, wait + 300));
  const step = Math.floor(Date.now() / 30000); fs.writeFileSync(stepFile, String(step));
  await q.locator('input[name="admin_mfa"]').fill(totp(state.admin.secret, step)); await q.locator('button[type="submit"]').click(); await q.waitForLoadState();
  for (const u of urls) { const t = []; let st;
    for (let i = 0; i < reps; i++) { const s = performance.now(); const r = await a.request.get(u, { timeout: 300000 }); await r.body(); st = r.status(); t.push(performance.now() - s); }
    t.sort((x, y) => x - y); console.log(u, 'status', st, 'median', t[Math.floor(t.length / 2)].toFixed(0), 'ms'); }
  await b.close();
})().catch(e => { console.log('EXC', e.message); process.exit(2); });
