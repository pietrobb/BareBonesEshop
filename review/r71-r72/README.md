# R71 + R72 review: full text and repro scripts (main @ 8362b95)

Review-only material for the instance that fixes the R71 and R72 findings. **Do not merge this folder into main.** It
is not part of the shop, `eslint .` fails on the `*.js` helpers, and the scripts carry hard-coded local paths. Copy
what you need into a scratch directory and run it from there.

- `R71.md`: full R71 report (Slovak). It covers the 83d9afb..8362b95 diff, plus the status of the R63 a–h findings.
- `R72.md`: full R72 report (Slovak). It is a second, whole-codebase pass on the same commit. Each finding names its
  repro script.
- `r71/`, `r72/`: the review agents' scripts (`*.php`, `*.sh`, `*.js`, `*.py`, `*.sql`, `*.md`). Shop trees,
  databases, logs, screenshots and captured mail are not included. `r7x/brief.md` is the brief the agents worked
  from.

## Conventions

- Most PHP scripts take a shop tree as `$argv[1]`. Build it with `git archive 8362b95`, copy `vendor/bbf`, and create
  `config.php` from `config.example.php`; set `vat_validator => MockVatIdValidator` where VAT IDs are involved. The
  scripts then require `$argv[1]/src/autoload.php`. Money repros take `sqlite <file>` or `mysql <db>`.
- MySQL in the review ran in docker (`bbe-mysql`, 127.0.0.1:3306, root/`update-root`, user `bbe_ci`/`bbe-ci-pass`).
  These are throwaway local test credentials. The passwords inside the scripts (e.g. `R72-owner-password`) are test
  data too.
- Hard-coded scratch paths look like
  `/tmp/claude-0/-home-user-BareBonesEshop/0d748840-4251-5787-841e-a11f82aad9b2/scratchpad/r7x/<area>/`. Replace them
  with your own directory:
  `grep -rl /tmp/claude-0 . | xargs sed -i 's#/tmp/claude-0/[^ "'"'"']*/scratchpad/#'"$PWD"'/#g'`.
- Playwright scripts (`acc/scripts/*.js`, `secB/scripts/*.js`, `secA/scripts/referer.js`) expect a shop served with
  `php -S 127.0.0.1:<port>`. The port is in the script header.
- Python helpers that read untrusted mail/HTML (`emlhtml.py`, `attacker.py`) are local listeners and parsers only.

## Main repro map

| Round / # | Finding | Script |
|---|---|---|
| R71 1 | `iban_confirmed_at = ''` → MySQL 1292 | `r71/money/n/rp71_ibantoken.php` |
| R71 2 | staging refresh/purge TOCTOU | `r71/secA/scripts/purgerace.sh`, `detachrace.sh` |
| R71 12 | API v1 status vs order edit reservations | `r71/money/dlrun.sh ae` |
| R72 1 | e-mail template secret guard bypass, `claim_url` | `r72/secB/scripts/email_leak_e2e.js`, `emailleak.php`, `emailleak_all.php`; `r72/secA/scripts/tpl_leak.sh`, `offer.php` |
| R72 2 | mail delivery without re-auth | `r72/secA/scripts/mail_redirect.sh` |
| R72 3 | shared catalog edited from one store | `r72/secA/scripts/catalog_cross.sh` |
| R72 4, 5 | B2B credit exposure, paying a part-shipped cancelled order | `r72/money/rp_credit.php` |
| R72 6 | backorder allocation full scan | `r72/ops/lab/importstock.php`, `writeprobe.php` |
| R72 7 | mail dead-lettered after ~20 s | `r72/ops/lab/mailretry.php` |
| R72 8, 9 | store switch 500, new store public / "free shipping" | `r72/acc/scripts/cz500.js`, `czco.js` |
| R72 10 | price list paste lost | `r72/acc/scripts/plkeep.js` |
| R72 11 | Referer token, recovery MFA brute force, `msg=` text | `r72/secA/scripts/referer.js`, `recovery_mfa_brute.php`; `r72/secB/scripts/returns_msg.js` |
| R72 12 | part-shipped + cancelled: revenue, coupon, withdrawal | `r72/money/rp_sd.php`, `rp_coupon.php` |
| R72 13 | gift promotion | `r72/money/rp_gift.php` |
| R72 14 | SQLite/MySQL divergences | `r72/ops/lab/divergence.php`, `feedalerts.php`; `r72/acc/scripts/ostat.js` |

## Regression guards that passed

- Checkout price fuzzer, identical on SQLite and MySQL: `r72/money/fzp.php`, `pv.php`, `runfzp.sh`.
- Credit-note property tests and sales_daily: `r71/money/n/`, `r71/money/b/`.
