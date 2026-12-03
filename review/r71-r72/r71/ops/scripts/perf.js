// node perf.js <base> <statefile> <orderId> [reps=8]: median server time of storefront/checkout/admin pages (ctx.request, cookies shared)
const { chromium } = require('playwright'); const crypto = require('node:crypto'); const fs = require('node:fs');
const [base, statePath, orderId, repsArg] = process.argv.slice(2); const reps = Number(repsArg || 8);
const state = JSON.parse(fs.readFileSync(statePath, 'utf8'));
function totp(secret, step) { const a = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567'; let bits = '';
  for (const c of secret.replace(/[=\s-]/g, '').toUpperCase()) bits += a.indexOf(c).toString(2).padStart(5, '0');
  const key = Buffer.alloc(Math.floor(bits.length / 8)); for (let i = 0; i < key.length; i++) key[i] = parseInt(bits.slice(i * 8, i * 8 + 8), 2);
  const m = Buffer.alloc(8); m.writeBigUInt64BE(BigInt(step)); const d = crypto.createHmac('sha1', key).update(m).digest(); const o = d[19] & 15;
  return String((d.readUInt32BE(o) & 0x7fffffff) % 1e6).padStart(6, '0'); }
async function time(req, url, label) { const t = []; let st = 0, len = 0;
  for (let i = 0; i < reps; i++) { const s = performance.now(); const r = await req.get(url, { maxRedirects: 0 }); const b = await r.body(); t.push(performance.now() - s); st = r.status(); len = b.length; }
  t.sort((a, b) => a - b); console.log(`${label.padEnd(22)} status ${st} len ${String(len).padStart(7)} median ${t[Math.floor(t.length / 2)].toFixed(0).padStart(6)} ms  min ${t[0].toFixed(0)}`); }
(async () => {
  const b = await chromium.launch(); const ctx = await b.newContext({ baseURL: base }); const p = await ctx.newPage();
  await p.goto('/'); const rej = p.locator('#cc-reject'); if (await rej.isVisible().catch(() => false)) await rej.click();
  const prod = await p.locator('a[href*="product"]').first().getAttribute('href').catch(() => null);
  await time(ctx.request, '/', 'home');
  if (prod) await time(ctx.request, prod, 'product');
  await p.locator('[data-storefront-action="cart-add"]').first().click(); await p.waitForTimeout(800);
  await time(ctx.request, '/?page=cart', 'cart');
  await time(ctx.request, '/?page=checkout', 'checkout');
  const a = await b.newContext({ baseURL: base }); const q = await a.newPage();
  await q.goto('/admin.php'); await q.locator('input[name="admin_username"]').fill(state.admin.username); await q.locator('input[name="admin_password"]').fill(state.admin.password);
  const stepFile = statePath + '.totp'; const last = fs.existsSync(stepFile) ? Number(fs.readFileSync(stepFile, 'utf8')) : -1;
  const wait = (last + 1) * 30000 - Date.now(); if (wait > 0) await new Promise(r => setTimeout(r, wait + 300));
  const step = Math.floor(Date.now() / 30000); fs.writeFileSync(stepFile, String(step));
  await q.locator('input[name="admin_mfa"]').fill(totp(state.admin.secret, step)); await q.locator('button[type="submit"]').click(); await q.waitForLoadState();
  for (const [u, l] of [['/admin.php?p=dashboard', 'admin dashboard'], ['/admin.php?p=orders', 'admin orders'], ['/admin.php?p=orders&status=shipped', 'admin orders shipped'],
    ['/admin.php?p=orders&q=BIG-150000', 'admin orders search'], ['/admin.php?p=order&id=' + orderId, 'admin order'], ['/admin.php?p=rma', 'admin rma'], ['/admin.php?p=reports', 'admin reports']])
    await time(a.request, u, l);
  await b.close();
})().catch(e => { console.log('PERF EXC', e.message); process.exit(2); });
