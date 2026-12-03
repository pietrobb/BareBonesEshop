// node webrestore.js <base> <statefile> <phase: restore|recover|backup> [pathSubstring]: Admin → Backups via the browser
const { chromium } = require('playwright'); const crypto = require('node:crypto'); const fs = require('node:fs');
const [base, statePath, phase, pick] = process.argv.slice(2);
const state = JSON.parse(fs.readFileSync(statePath, 'utf8'));
function totp(secret, step) { const a = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567'; let bits = '';
  for (const c of secret.replace(/[=\s-]/g, '').toUpperCase()) bits += a.indexOf(c).toString(2).padStart(5, '0');
  const key = Buffer.alloc(Math.floor(bits.length / 8)); for (let i = 0; i < key.length; i++) key[i] = parseInt(bits.slice(i * 8, i * 8 + 8), 2);
  const m = Buffer.alloc(8); m.writeBigUInt64BE(BigInt(step)); const d = crypto.createHmac('sha1', key).update(m).digest(); const o = d[19] & 15;
  return String((d.readUInt32BE(o) & 0x7fffffff) % 1e6).padStart(6, '0'); }
const log = (...a) => console.log(...a);
(async () => {
  const b = await chromium.launch(); const ctx = await b.newContext({ baseURL: base }); const q = await ctx.newPage();
  let r = await q.goto('/admin.php'); log('GET /admin.php', r.status());
  if (!(await q.locator('input[name="admin_username"]').count())) { log('NO LOGIN FORM:', (await q.innerText('body')).slice(0, 600)); await b.close(); process.exit(3); }
  await q.locator('input[name="admin_username"]').fill(state.admin.username); await q.locator('input[name="admin_password"]').fill(state.admin.password);
  const stepFile = statePath + '.totp'; const last = fs.existsSync(stepFile) ? Number(fs.readFileSync(stepFile, 'utf8')) : -1;
  const wait = (last + 1) * 30000 - Date.now(); if (wait > 0) await new Promise(res => setTimeout(res, wait + 300));
  const step = Math.floor(Date.now() / 30000); fs.writeFileSync(stepFile, String(step));
  const mfa = q.locator('input[name="admin_mfa"]'); if (await mfa.count()) await mfa.fill(totp(state.admin.secret, step));
  await q.locator('button[type="submit"]').first().click(); await q.waitForLoadState();
  if (await q.locator('input[name="admin_username"]').count()) { log('LOGIN FAILED:', (await q.innerText('body')).slice(0, 500)); await b.close(); process.exit(4); }
  log('signed in, at', q.url());
  r = await q.goto('/admin.php?p=backups'); log('backups page', r.status()); const body = await q.innerText('main').catch(() => q.innerText('body'));
  log('PAGE:', body.replace(/\s+/g, ' ').slice(0, 700));
  if (phase === 'show') { log('FLASH:', (await q.locator('.flash').allInnerTexts()).join(' / ')); await b.close(); return; }
  if (phase === 'backup') { await q.locator('form[action*="action=create"] input[name="current_password"]').fill(state.admin.password).catch(() => {});
    await q.locator('form[action*="action=create"] button[type="submit"]').click(); await q.waitForLoadState(); log('AFTER CREATE:', (await q.innerText('body')).replace(/\s+/g, ' ').slice(0, 300)); await b.close(); return; }
  const radios = await q.locator('input[name="path"]').evaluateAll(n => n.map(x => x.value)); log('radios', radios.join(' | '));
  const target = radios.find(v => pick && v.includes(pick)) || radios[0];
  await q.locator(`input[name="path"][value="${target}"]`).check();
  const pw = q.locator('form[action*="action=download"] input[name="current_password"]'); if (await pw.count()) await pw.fill(state.admin.password);
  await q.locator('input[name="confirm_restore"]').check();
  log('restoring', target, 'at', new Date().toISOString());
  try { await Promise.all([q.waitForLoadState('load', { timeout: 300000 }), q.locator('button[formaction*="action=restore"]').click({ timeout: 300000 })]);
    await q.waitForLoadState(); log('AFTER RESTORE:', q.url(), (await q.innerText('body')).replace(/\s+/g, ' ').slice(0, 900));
  } catch (e) { log('RESTORE REQUEST ENDED:', e.message.split('\n')[0]); }
  await b.close();
})().catch(e => { console.log('EXC', e.message); process.exit(2); });
